param(
    # Environnement : dev ou prod. Deux répertoires distincts, deux serveurs FrankenPHP
    # distincts, deux ports distincts (voir $EZS_CONFIGS). Sans env -> affiche l'aide.
    [Parameter(Position = 0)]
    [string]$Env = "",
    [Parameter(Position = 1)]
    [string]$Action = "help",
    [Alias("help")][switch]$h,
    # ezs <env> start -Profiler : APP_DEBUG=1 + profiler collect pour le debug (lent).
    # Par défaut (sans -Profiler) : APP_DEBUG=0, profiler off -> rapide.
    [switch]$Profiler
)

$ErrorActionPreference = "Stop"

# ezs tout court = aide
if ($Env -eq "" -or $Env -in @("-h", "--help", "help", "/?")) {
    $Env = "dev"  # valeur d'affichage par defaut dans l'aide
    $Action = "help"
}

# Config par environnement : racine dédiée + port web dédié (le port est porté par le
# Caddyfile de chaque racine : config/frankenphp/Caddyfile). Ne JAMAIS mélanger dev et prod
# sur le même répertoire ni le même port.
$EZS_CONFIGS = @{
    dev  = @{ Root = "H:\EZStudio_plateforme_DEV";  WebPort = 8000 }
    prod = @{ Root = "H:\EZStudio_plateforme_PROD"; WebPort = 8100 }
}
$Env = $Env.ToLower()
if ($EZS_CONFIGS.Keys -notcontains $Env) {
    Write-Host "Environnement inconnu : '$Env' (attendu : dev ou prod). Utilitaire : 'ezs' tout court pour l'aide." -ForegroundColor Red
    exit 1
}
$PlatformRoot = $EZS_CONFIGS[$Env].Root
$WebPort      = $EZS_CONFIGS[$Env].WebPort

if ($h -or ($Action -in @("-h", "--help", "help", "/?"))) {
    Write-Host "EZStudio Plateforme - Lanceur unifie (v6.0)" -ForegroundColor Cyan
    Write-Host ""
    Write-Host "Usage :" -ForegroundColor Yellow
    Write-Host "  ezs <dev|prod> <commande> [-Profiler]"
    Write-Host ""
    Write-Host "Environnements :" -ForegroundColor Yellow
    Write-Host ("  dev   racine $($EZS_CONFIGS['dev'].Root)   - FrankenPHP port $($EZS_CONFIGS['dev'].WebPort)")
    Write-Host ("  prod  racine $($EZS_CONFIGS['prod'].Root)  - FrankenPHP port $($EZS_CONFIGS['prod'].WebPort)")
    Write-Host ""
    Write-Host "Commandes disponibles :" -ForegroundColor Yellow
    Write-Host "  start     Demarre FrankenPHP (port $WebPort) et le consommateur Orchestrator (llama-server désactivé, EZS_LLAMA_AUTOSTART=1 pour réactiver)"
    Write-Host "  start -Profiler   Idem avec APP_DEBUG=1 + profiler (lent, pour debuguer)"
    Write-Host "  stop      Arrete proprement FrankenPHP, Orchestrator et llama-server"
    Write-Host "  restart   Redemarre l ensemble de la plateforme"
    Write-Host "  status    Affiche l etat des services (FrankenPHP, Orchestrator Queue, llama-server)"
    Write-Host "  -h        Affiche cette aide"
    exit 0
}

$frankenBin = "H:\FRANKENPHP\bin\frankenphp.exe"
$caddyConfig = "$PlatformRoot\config\frankenphp\Caddyfile"
$phpBin = "H:\FRANKENPHP\bin\php.exe"

# Filtre scoping sur la racine de l'env courant : ne JAMAIS toucher au serveur de l'autre env.
$rootPattern = [regex]::Escape($PlatformRoot)
function Get-FrankenProcess {
    Get-CimInstance Win32_Process -Filter "Name = 'frankenphp.exe'" -ErrorAction SilentlyContinue |
        Where-Object { $_.CommandLine -match $rootPattern }
}

function Get-OrchestratorQueueProcess {
    Get-CimInstance Win32_Process -Filter "Name = 'php.exe'" -ErrorAction SilentlyContinue |
        Where-Object { $_.CommandLine -match "orchestrator:queue:consume" }
}

function Show-Status {
    $fp = Get-FrankenProcess
    $oq = Get-OrchestratorQueueProcess
    $llama = & "$PlatformRoot\bin\ezs_llama.ps1" status
    $modeFile = "$PlatformRoot\var\tmp\ezs_mode.txt"
    if (Test-Path $modeFile) { $mode = (Get-Content $modeFile -Raw).Trim() } else { $mode = "inconnu (arret?)" }
    $modeLabel = if ($mode -eq 'debug=1') { "$mode (lent, profiler actif - ezs start --debug)" } else { "$mode (rapide, profiler off)" }
    $modeColor = if ($mode -eq 'debug=1') { 'Yellow' } else { 'Green' }
    Write-Host "=== Statut EZStudio Plateforme ===" -ForegroundColor Cyan
    Write-Host ("Mode : " + $modeLabel) -ForegroundColor $modeColor
    Write-Host ("Serveur Web FrankenPHP ($WebPort) [$Env] : " + $(if ($fp) { "ACTIF (PID $($fp.ProcessId -join ', '))" } else { "ARRETE" })) -ForegroundColor $(if ($fp) { "Green" } else { "Red" })
    Write-Host ("Orchestrator Queue Consumer   : " + $(if ($oq) { "ACTIF (PID $($oq.ProcessId -join ', '))" } else { "ARRETE" })) -ForegroundColor $(if ($oq) { "Green" } else { "Yellow" })
    Write-Host ("llama-server (mistral, 18976) : " + $llama) -ForegroundColor Green
}

switch ($Action.ToLower()) {
    "start" {
        Write-Host "[EZS] Demarrage de la plateforme sur FrankenPHP..." -ForegroundColor Cyan
        # APP_DEBUG=0 pour tout le start (web + CLI) : en debug, chaque requête fait un
        # check de fraîcheur du conteneur (centaines de stat) — avec les polls 2-4 s,
        # frankenphp saturait le CPU. Le cache est pré-chauffé ici, plus de rebuild à
        # la volée donc plus de course au rename. Restauration en fin de bloc.
        $prevDebug = $env:APP_DEBUG
        $prevProfiler = $env:EZS_PROFILER_COLLECT
        # GEMINI_API_KEY : une variable de PROCESS (session shell) masquerait la variable
        # User / .env.local et provoquerait des 401 (clé morte héritée). On la retire pour
        # les enfants (frankenphp + consumer) : la source de vérité reste .env.local.
        $prevGeminiKey = $env:GEMINI_API_KEY
        if ($null -ne $prevGeminiKey) { Remove-Item Env:GEMINI_API_KEY -ErrorAction SilentlyContinue }
        if ($Profiler) {
            # Mode debug à la demande : profiler collect + pages d'erreur détaillées.
            # Le cache est pré-chauffé dans le MEME mode (debug=true) -> pas de course au rename.
            $env:APP_DEBUG = "1"
            $env:EZS_PROFILER_COLLECT = "0"
        } else {
            $env:APP_DEBUG = "0"
            $env:EZS_PROFILER_COLLECT = "0"
        }
        "debug=$($env:APP_DEBUG)" | Out-File -FilePath "$PlatformRoot\var\tmp\ezs_mode.txt" -Encoding ascii
        try {
        if (-not (Get-FrankenProcess)) {
            # Purge des caches si aucun worker ne tourne (ex. crash de FrankenPHP sans
            # stop propre) : sinon le prochain boot peut planter sur "Cannot rename ...
            # Acces refuse" ou servir un cache perime en debug=0.
            Remove-Item -Path "$PlatformRoot\var\cache\*" -Recurse -Force -ErrorAction SilentlyContinue
            # Pre-chauffe les caches en CLI (process unique, opcache off, aucun worker) :
            # sinon plusieurs workers reconstruisent var/cache en parallele au 1er
            # demarrage et le rename() echoue sur Windows ("Acces refuse", code 5).
            foreach ($appId in @('ezs_lab', 'orchestrator')) {
                $env:APP_ID = $appId
                & $phpBin -d opcache.enable_cli=0 "$PlatformRoot\bin\console" cache:warmup 2>$null
                Remove-Item Env:APP_ID -ErrorAction SilentlyContinue
            }
            Start-Process -FilePath $frankenBin -ArgumentList "run", "--config", $caddyConfig, "--adapter", "caddyfile" -WorkingDirectory $PlatformRoot -WindowStyle Hidden
            Start-Sleep -Seconds 2
        }
        if (-not (Get-OrchestratorQueueProcess)) {
            $env:APP_ID = "orchestrator"
            # Cache DEDIE au consumer CLI : jamais de rebuild concurrent avec les workers
            # web du meme noyau (sinon rename Windows en course -> "Acces refuse", 500).
            $env:EZS_CACHE_SUFFIX = "cli"
            Start-Process -FilePath $phpBin -ArgumentList "bin/console", "orchestrator:queue:consume", "--loop" -WorkingDirectory $PlatformRoot -WindowStyle Hidden
            Remove-Item Env:APP_ID -ErrorAction SilentlyContinue
            Remove-Item Env:EZS_CACHE_SUFFIX -ErrorAction SilentlyContinue
            Start-Sleep -Seconds 1
        }
        # Reprise auto après arrêt ezs : ne lève QUE la barrière source=ezs_stop
        # (une pause manuelle reste active). Les jobs 'paused' repartent en file tout seuls.
        try {
            $env:APP_ID = 'orchestrator'
            & $phpBin -d opcache.enable_cli=0 "$PlatformRoot\bin\console" orchestrator:queue:pause resume --source=ezs_stop 2>$null | Out-Null
        } catch { Write-Host "[EZS] resume auto (start) ignoré: $($_.Exception.Message)" -ForegroundColor DarkYellow }
        Remove-Item Env:APP_ID -ErrorAction SilentlyContinue
        # llama-server ne sert plus : autostart désactivé (rien n'est supprimé, le binaire
        # reste pilotable via bin/ezs_llama.ps1 ; remettre EZS_LLAMA_AUTOSTART=1 pour réactiver).
        if ($env:EZS_LLAMA_AUTOSTART -eq '1') {
            Write-Host "[EZS] Demarrage llama-server (mistral, port 18976)..." -ForegroundColor Cyan
            & "$PlatformRoot\bin\ezs_llama.ps1" start
        }
        Show-Status
        } finally {
            if ($null -eq $prevDebug) { Remove-Item Env:APP_DEBUG -ErrorAction SilentlyContinue } else { $env:APP_DEBUG = $prevDebug }
            if ($null -eq $prevProfiler) { Remove-Item Env:EZS_PROFILER_COLLECT -ErrorAction SilentlyContinue } else { $env:EZS_PROFILER_COLLECT = $prevProfiler }
            if ($null -ne $prevGeminiKey) { $env:GEMINI_API_KEY = $prevGeminiKey }
        }
    }
    "stop" {
        Write-Host "[EZS] Arret de la plateforme..." -ForegroundColor Yellow
        # Pause volontaire auto (source=ezs_stop) AVANT de tuer le consumer : le job en
        # cours passe en 'paused' (suspendu, pas annulé) et repartira auto au prochain start.
        try {
            $env:APP_ID = 'orchestrator'
            & $phpBin -d opcache.enable_cli=0 "$PlatformRoot\bin\console" orchestrator:queue:pause pause --reason="arrêt ezs (stop)" --source=ezs_stop 2>$null | Out-Null
        } catch { Write-Host "[EZS] pause auto (stop) ignorée: $($_.Exception.Message)" -ForegroundColor DarkYellow }
        Remove-Item Env:APP_ID -ErrorAction SilentlyContinue
        Get-FrankenProcess | ForEach-Object { Stop-Process -Id $_.ProcessId -Force -ErrorAction SilentlyContinue }
        Get-OrchestratorQueueProcess | ForEach-Object { Stop-Process -Id $_.ProcessId -Force -ErrorAction Stop }
        Get-CimInstance Win32_Process -Filter "Name = 'python.exe'" -ErrorAction SilentlyContinue | Where-Object { $_.CommandLine -match $rootPattern } | ForEach-Object { Stop-Process -Id $_.ProcessId -Force -ErrorAction SilentlyContinue }
        & "$PlatformRoot\bin\ezs_llama.ps1" stop
        Start-Sleep -Seconds 1
        if (Get-OrchestratorQueueProcess) { throw 'EZS_CONSUMER_STOP_FAILED' }
        $previousApp = $env:APP_ID
        $previousSuffix = $env:EZS_CACHE_SUFFIX
        $previousDebug = $env:APP_DEBUG
        try {
            $env:APP_ID = 'orchestrator'
            $env:EZS_CACHE_SUFFIX = 'cli'
            $env:APP_DEBUG = '0'
            & $phpBin -d opcache.enable_cli=0 "$PlatformRoot\bin\console" orchestrator:queue:consume --seal-interrupted
            if ($LASTEXITCODE -ne 0) { throw 'EZS_STOP_SEAL_FAILED' }
        } finally {
            $env:APP_ID = $previousApp
            # Restaure impérativement : un suffixe oublié fuirait dans la session PowerShell
            # et le prochain "start" lancerait les workers web sur le cache -cli partagé.
            if ($null -eq $previousSuffix) { Remove-Item Env:EZS_CACHE_SUFFIX -ErrorAction SilentlyContinue } else { $env:EZS_CACHE_SUFFIX = $previousSuffix }
            if ($null -eq $previousDebug) { Remove-Item Env:APP_DEBUG -ErrorAction SilentlyContinue } else { $env:APP_DEBUG = $previousDebug }
        }
        # Purge des caches de TOUS les noyaux tant qu'aucun worker FrankenPHP ne tourne :
        # sinon un worker garde les fichiers ouverts et le prochain boot plante en
        # "Cannot rename ... Accès refusé (code: 5)" (var/cache/<app_id>/).
        Remove-Item -Path "$PlatformRoot\var\cache\*" -Recurse -Force -ErrorAction SilentlyContinue
        Remove-Item -Path "$PlatformRoot\var\tmp\ezs_mode.txt" -ErrorAction SilentlyContinue
        Write-Host "[EZS] Plateforme arretee." -ForegroundColor Green
    }
    "restart" {
        & $PSCommandPath $Env stop
        & $PSCommandPath $Env start
    }
    "status" {
        Show-Status
    }
    default {
        Write-Host "Commande inconnue : $Action (utilisez 'ezs $Env -h' pour l aide)" -ForegroundColor Red
        exit 1
    }
}