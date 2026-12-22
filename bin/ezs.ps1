param(
    # ezs <commande> <dev|prod> [on|off] : start/stop/restart/status + on|off (maintenance).
    # ezs tout court = aide ; ezs status = statut des DEUX instances franken.
    [Parameter(Position = 0)]
    [string]$Action = "help",
    [Parameter(Position = 1)]
    [string]$Env = "",
    [Parameter(Position = 2)]
    [string]$Mode = "",
    [Alias("help")][switch]$h,
    # ezs start <env> -Profiler : APP_DEBUG=1 + profiler collect pour le debug (lent).
    # Par défaut (sans -Profiler) : APP_DEBUG=0, profiler off -> rapide.
    [switch]$Profiler
)

$ErrorActionPreference = "Stop"

if ($Host.Name -eq 'ConsoleHost' -and -not [Console]::IsOutputRedirected) {
    Clear-Host
}

# ezs tout court = aide
if ($Action -in @("", "-h", "--help", "help", "/?")) { $Action = "help" }

# ezs status (sans env) = statut des DEUX instances franken
if ($Action -eq "status" -and $Env -eq "") {
    foreach ($e in @("dev", "prod")) { & $PSCommandPath status $e }
    exit 0
}

# Config par environnement : racine dédiée + port web dédié (le port est porté par le
# Caddyfile de chaque racine : config/frankenphp/Caddyfile). Ne JAMAIS mélanger dev et prod
# sur le même répertoire ni le même port.
$EZS_CONFIGS = @{
    dev  = @{ Root = "H:\EZStudio_plateforme_DEV";  WebPort = 8000; Caddyfile = "Caddyfile.dev" }
    prod = @{ Root = "H:\EZStudio_plateforme_PROD"; WebPort = 8100; Caddyfile = "Caddyfile" }
}
$Env = $Env.ToLower()
if ($Action -ne "help" -and $EZS_CONFIGS.Keys -notcontains $Env) {
    Write-Host "Environnement inconnu : '$Env' (attendu : dev ou prod). Utilitaire : 'ezs' tout court pour l'aide." -ForegroundColor Red
    exit 1
}
$PlatformRoot = $EZS_CONFIGS[$Env].Root
$WebPort      = $EZS_CONFIGS[$Env].WebPort

if ($h -or ($Action -in @("-h", "--help", "help", "/?"))) {
    Write-Host "EZStudio Plateforme - Lanceur unifie (v6.0)" -ForegroundColor Cyan
    Write-Host ""
    Write-Host "Usage :" -ForegroundColor Yellow
    Write-Host "  ezs <commande> <dev|prod> [on|off] [-Profiler]"
    Write-Host "  ezs start dev on   -> dev démarrée normale ;  ezs start dev off -> dev démarrée en maintenance 503"
    Write-Host "  ezs stop dev       -> dev arrêtée ; idem pour prod ;  ezs status -> statut des 2 instances"
    Write-Host ""
    Write-Host "Environnements :" -ForegroundColor Yellow
    Write-Host ("  dev   racine $($EZS_CONFIGS['dev'].Root)   - FrankenPHP port $($EZS_CONFIGS['dev'].WebPort)")
    Write-Host ("  prod  racine $($EZS_CONFIGS['prod'].Root)  - FrankenPHP port $($EZS_CONFIGS['prod'].WebPort)")
    Write-Host ""
    Write-Host "Commandes disponibles :" -ForegroundColor Yellow
    Write-Host "  start [on|off]   Demarre FrankenPHP (port $WebPort) + consommateur ; on = en ligne, off = maintenance 503 ; sans argument, reprend le mode persisté (flag var/maintenance.<env>.on)"
    Write-Host "  start -Profiler   Idem avec APP_DEBUG=1 + profiler (lent, pour debuguer)"
    Write-Host "  stop <env>    Arrete proprement FrankenPHP et le consommateur Orchestrator de l'env"
    Write-Host "  restart   Redemarre l ensemble de la plateforme"
    Write-Host "  status    Affiche l etat des 2 instances (FrankenPHP, Orchestrator Queue, maintenance)"
    Write-Host "  on|off    Maintenance de CET env : 'ezs dev off' / 'ezs prod off' (on = en ligne, off = 503)"
    Write-Host "  -h        Affiche cette aide"
    exit 0
}

$frankenBin = "H:\FRANKENPHP\bin\frankenphp.exe"
$caddyConfig = "$PlatformRoot\config\frankenphp\$($EZS_CONFIGS[$Env].Caddyfile)"
$phpBin = "H:\FRANKENPHP\bin\php.exe"

# Filtre scoping sur la racine de l'env courant : ne JAMAIS toucher au serveur de l'autre env.
# Filtre robuste : on matche le NOM du dossier racine (ex. EZStudio_plateforme_DEV),
# insensible aux séparateurs \ ou / dans la ligne de commande.
$rootPattern = [regex]::Escape((Split-Path $PlatformRoot -Leaf))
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
    $modeFile = "$PlatformRoot\var\tmp\ezs_mode.txt"
    if (Test-Path $modeFile) { $mode = (Get-Content $modeFile -Raw).Trim() } else { $mode = "inconnu (arret?)" }
    $modeLabel = if ($mode -eq 'debug=1') { "$mode (lent, profiler actif - ezs start --debug)" } else { "$mode (rapide, profiler off)" }
    $modeColor = if ($mode -eq 'debug=1') { 'Yellow' } else { 'Green' }
    Write-Host "=== Statut EZStudio Plateforme ===" -ForegroundColor Cyan
    Write-Host ("Mode : " + $modeLabel) -ForegroundColor $modeColor
    Write-Host ("Serveur Web FrankenPHP ($WebPort) [$Env] : " + $(if ($fp) { "ACTIF (PID $($fp.ProcessId -join ', '))" } else { "ARRETE" })) -ForegroundColor $(if ($fp) { "Green" } else { "Red" })
    Write-Host ("Orchestrator Queue Consumer   : " + $(if ($oq) { "ACTIF (PID $($oq.ProcessId -join ', '))" } else { "ARRETE" })) -ForegroundColor $(if ($oq) { "Green" } else { "Yellow" })
    $mLocal = Test-Path "$PlatformRoot\var\maintenance.dev.on"
    $mPublic = Test-Path "$PlatformRoot\var\maintenance.prod.on"
    $http = 0
    if ($fp) {
        try { $http = (Invoke-WebRequest -Uri "http://127.0.0.1:$WebPort/login" -UseBasicParsing -TimeoutSec 3).StatusCode } catch { $http = 0 }
    }
    Write-Host ("Maintenance (503) [$Env]       : " + $(if ($mLocal -or $mPublic) { "OUI" } else { "non" }) + "  HTTP=$http") -ForegroundColor $(if ($mLocal -or $mPublic) { "Yellow" } else { "Green" })
}

function Set-Maintenance {
    param([string]$Target, [string]$Sw)
    # ezs <env> maintenance local on|off  /  public on|off
    #   on  = site en ligne (flag retiré)   off = maintenance 503 (flag posé)
    $sw = $Sw.ToLower()
    if ($Target -notin @("dev", "prod")) {
        Write-Host "Usage : ezs $Env maintenance dev|prod on|off" -ForegroundColor Red
        exit 1
    }
    if ($sw -notin @("on", "off")) {
        Write-Host "Usage : ezs $Env maintenance $Target on|off" -ForegroundColor Red
        exit 1
    }
    $flag = "$PlatformRoot\var\maintenance.$Target.on"
    if ($sw -eq "off") {
        New-Item -ItemType File -Force -Path $flag | Out-Null
        Write-Host "[EZS] $($Target.ToUpper()) OFF : maintenance 503" -ForegroundColor Yellow
    } else {
        Remove-Item $flag -Force -ErrorAction SilentlyContinue
        Write-Host "[EZS] $($Target.ToUpper()) ON : site en ligne" -ForegroundColor Green
    }
    Show-Status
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
        if (-not (Test-Path "$PlatformRoot\var\tmp")) { New-Item -ItemType Directory -Path "$PlatformRoot\var\tmp" -Force | Out-Null }
        "debug=$($env:APP_DEBUG)" | Out-File -FilePath "$PlatformRoot\var\tmp\ezs_mode.txt" -Encoding ascii
        try {
        if (-not (Get-FrankenProcess)) {
            # Purge des caches si aucun worker ne tourne (ex. crash de FrankenPHP sans
            # stop propre) : sinon le prochain boot peut planter sur "Cannot rename ...
            # Acces refuse" ou servir un cache perime en debug=0.
            Remove-Item -Path "$PlatformRoot\var\cache\*" -Recurse -Force -ErrorAction SilentlyContinue
            # Nettoyage au START (pas au stop : si ezs tombe, le prochain start nettoie) :
            # logs, caches, et tout var/tmp sauf le fichier mode en cours d'ecriture.
            Get-ChildItem -Path "$PlatformRoot\var\log" -Recurse -Filter '*.log' -File -ErrorAction SilentlyContinue | Remove-Item -Force -ErrorAction SilentlyContinue
            if (Test-Path "$PlatformRoot\var\tmp") {
                Get-ChildItem -Path "$PlatformRoot\var\tmp" -Force -ErrorAction SilentlyContinue | Where-Object { $_.Name -ne 'ezs_mode.txt' } | Remove-Item -Recurse -Force -ErrorAction SilentlyContinue
            }
            # Pre-chauffe les caches en CLI (process unique, opcache off, aucun worker) :
            # sinon plusieurs workers reconstruisent var/cache en parallele au 1er
            # demarrage et le rename() echoue sur Windows ("Acces refuse", code 5).
            # Deprecations off : en PS 5.1, un warning natif sur stderr (deprecation Symfony)
            # fait avorter le start avec ErrorActionPreference=Stop -> prod resterait sans cache.
            $env:SYMFONY_DEPRECATIONS_HELPER = 'disabled'
            foreach ($appId in @('ezs_lab', 'orchestrator')) {
                $env:APP_ID = $appId
                try { & $phpBin -d opcache.enable_cli=0 "$PlatformRoot\bin\console" cache:warmup 2>&1 | Out-Null } catch { }
                Remove-Item Env:APP_ID -ErrorAction SilentlyContinue
            }
            Remove-Item Env:SYMFONY_DEPRECATIONS_HELPER -ErrorAction SilentlyContinue
            Start-Process -FilePath $frankenBin -ArgumentList "run", "--config", $caddyConfig, "--adapter", "caddyfile" -WorkingDirectory $PlatformRoot -WindowStyle Hidden
            Start-Sleep -Seconds 2
            # health check HTTP (comme ezscore) : attend une reponse sur /login
            $ok = $false
            for ($i = 0; $i -lt 20; $i++) {
                Start-Sleep -Milliseconds 500
                try {
                    $r = Invoke-WebRequest -Uri "http://127.0.0.1:$WebPort/login" -UseBasicParsing -TimeoutSec 3
                    if ($r.StatusCode -lt 500) { $ok = $true; break }
                } catch { }
            }
            if ($ok) { Write-Host "[EZS] HTTP OK sur http://127.0.0.1:$WebPort/login" -ForegroundColor Green }
            else { Write-Host "[EZS] ATTENTION : pas de reponse sur :$WebPort pour l'instant" -ForegroundColor Yellow }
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
        # Mode maintenance persisté : sans argument on|off, on reprend l'état du flag
        # var/maintenance.<env>.on (existant = maintenance, absent = en ligne).
        $effMode = $Mode
        if ($effMode -notin @("on", "off")) {
            if (Test-Path "$PlatformRoot\var\maintenance.$Env.on") { $effMode = "off" } else { $effMode = "on" }
        }
        Set-Maintenance $Env $effMode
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
        & $PSCommandPath stop $Env
        & $PSCommandPath start $Env $Mode
    }
    "status" {
        Show-Status
    }
    default {
        Write-Host "Commande inconnue : $Action (utilisez 'ezs $Env -h' pour l aide)" -ForegroundColor Red
        exit 1
    }
}