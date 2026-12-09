[CmdletBinding()]
param([Parameter(Mandatory=$true)][ValidateSet('start','stop','status')][string]$Action)

$ErrorActionPreference = 'Stop'
Set-StrictMode -Version Latest

$platform = 'H:\EZStudio_plateforme'
$exe = 'H:\EZS_LLAMA\runtime\llama-server.exe'
$model = 'H:\EZS_LLAMA\models\ministral-3b-q4.gguf'
$cudaBin = 'H:\CUDAv12.8\bin'
$port = 18976
$stateDir = Join-Path $platform 'var\runtime\ezs_lab\llama'
$ledger = Join-Path $stateDir 'owner.json'

function Fail([string]$why) { throw "EZS_LLAMA_$why" }

function Proc([int]$processId) {
    @(Get-CimInstance Win32_Process -Filter "ProcessId = $processId" -ErrorAction Stop) |
        Select-Object -First 1
}

function ListenPid {
    $listeners = @(Get-NetTCPConnection -State Listen -LocalPort $port -ErrorAction SilentlyContinue)
    if ($listeners.Count -eq 0) { return 0 }

    $owners = @($listeners | Select-Object -ExpandProperty OwningProcess -Unique)
    if ($owners.Count -ne 1 -or [int]$owners[0] -le 0) { Fail 'PORT_OWNER_AMBIGUOUS' }

    return [int]$owners[0]
}

function Healthy {
    try {
        $r = Invoke-RestMethod -Uri "http://127.0.0.1:$port/health" -TimeoutSec 2 -ErrorAction Stop
        return ($r.status -eq 'ok' -or $r.status -eq 'ready')
    }
    catch {
        return $false
    }
}

function ReadOwner {
    if (!(Test-Path -LiteralPath $ledger -PathType Leaf)) { return $null }

    try {
        $o = Get-Content -LiteralPath $ledger -Raw -Encoding UTF8 | ConvertFrom-Json
        if ([int]$o.pid -le 0 -or [string]::IsNullOrWhiteSpace([string]$o.creation)) {
            Fail 'LEDGER_INVALID'
        }
        return $o
    }
    catch {
        Fail 'LEDGER_INVALID'
    }
}

function Matches([object]$p, [object]$o) {
    if ($null -eq $p) { return $false }
    if ([int]$p.ProcessId -ne [int]$o.pid) { return $false }
    if (([string]$p.ExecutablePath).Replace('/', '\') -ine $exe.Replace('/', '\')) { return $false }
    if ([string]$p.CreationDate -ne [string]$o.creation) { return $false }

    $cmd = [string]$p.CommandLine
    if ($cmd -notmatch "(?i)(?:^|\s)--port\s+$port(?:\s|$)") { return $false }
    if ($cmd.IndexOf($model, [StringComparison]::OrdinalIgnoreCase) -lt 0) { return $false }

    return $true
}

function CurrentOwner {
    $o = ReadOwner
    if ($null -eq $o) { return $null }

    $p = Proc ([int]$o.pid)
    if ($null -eq $p) {
        return [pscustomobject]@{ ledger = $o; process = $null; valid = $true }
    }

    return [pscustomobject]@{ ledger = $o; process = $p; valid = (Matches $p $o) }
}

if ($Action -eq 'status') {
    $pidListen = ListenPid
    $own = CurrentOwner
    $managed = ($null -ne $own -and $own.valid -and $null -ne $own.process -and [int]$own.ledger.pid -eq $pidListen)
    $health = Healthy

    Write-Host "EZS_LLAMA_STATUS PORT=$port LISTENER_PID=$pidListen HEALTH=$health MANAGED=$managed"
    exit 0
}

if ($Action -eq 'start') {
    if (!(Test-Path -LiteralPath $exe -PathType Leaf)) { Fail 'EXE_MISSING' }
    if (!(Test-Path -LiteralPath $model -PathType Leaf)) { Fail 'MODEL_MISSING' }

    # Inject CUDA into this process environment before Start-Process.
    # The llama-server child inherits this PATH even when EZS was launched
    # from a PowerShell session with an outdated PATH.
    if (!(Test-Path -LiteralPath $cudaBin -PathType Container)) { Fail 'CUDA_BIN_MISSING' }

    $cudaDlls = @(
        'cudart64_12.dll',
        'cublas64_12.dll',
        'cublasLt64_12.dll'
    )

    foreach ($dll in $cudaDlls) {
        if (!(Test-Path -LiteralPath (Join-Path $cudaBin $dll) -PathType Leaf)) {
            Fail "CUDA_DLL_MISSING_$dll"
        }
    }

    $env:PATH = "$cudaBin;$env:PATH"

    $own = CurrentOwner
    if ($null -ne $own -and !$own.valid) { Fail 'LEDGER_PID_REUSED_OR_IDENTITY_CHANGED' }

    $listener = ListenPid
    if ($listener -ne 0) {
        if ($null -ne $own -and $null -ne $own.process -and [int]$own.ledger.pid -eq $listener -and (Healthy)) {
            Write-Host "EZS_LLAMA_ALREADY_MANAGED_READY PID=$listener"
            exit 0
        }
        Fail "PORT_${port}_IN_USE_PID_${listener}_NOT_MANAGED"
    }

    if ($null -ne $own -and $null -ne $own.process) { Fail 'OWNED_PROCESS_WITHOUT_LISTENER_REFUSED' }

    $running = @(Get-CimInstance Win32_Process -Filter "Name = 'llama-server.exe'" -ErrorAction SilentlyContinue)
    if ($running.Count -gt 0) { Fail 'OTHER_LLAMA_PROCESS_PRESENT' }

    if (!(Test-Path -LiteralPath $stateDir -PathType Container)) {
        New-Item -ItemType Directory -Path $stateDir -Force | Out-Null
    }

    $logDir = Join-Path $platform 'var\log\ezs_lab\llama'
    if (!(Test-Path -LiteralPath $logDir -PathType Container)) {
        New-Item -ItemType Directory -Path $logDir -Force | Out-Null
    }

    $stamp = Get-Date -Format 'yyyyMMdd-HHmmss'
    $stdout = Join-Path $logDir "llama-$stamp.out.log"
    $stderr = Join-Path $logDir "llama-$stamp.err.log"
    $argsLine = '-m "' + $model + '" --host 127.0.0.1 --port ' + $port + ' --ctx-size 16384 --parallel 1 -ngl 99'

    $child = Start-Process `
        -FilePath $exe `
        -ArgumentList $argsLine `
        -WorkingDirectory (Split-Path $exe) `
        -WindowStyle Hidden `
        -PassThru `
        -RedirectStandardOutput $stdout `
        -RedirectStandardError $stderr

    $owner = $null
    for ($i = 0; $i -lt 50; $i++) {
        Start-Sleep -Milliseconds 100
        $p = Proc ([int]$child.Id)
        if ($null -eq $p) { Fail 'SPAWN_EXITED_BEFORE_IDENTITY_CAPTURE' }
        if (-not $p.CreationDate) { continue }

        $candidate = [ordered]@{
            pid = [int]$p.ProcessId
            creation = [string]$p.CreationDate
            exe = $exe
            model = $model
            port = $port
        }

        if (Matches $p ([pscustomobject]$candidate)) {
            $owner = $candidate
            break
        }
    }

    if ($null -eq $owner) { Fail 'SPAWN_IDENTITY_MISMATCH' }

    $owner | ConvertTo-Json -Depth 3 | Set-Content -LiteralPath $ledger -Encoding UTF8

    for ($i = 0; $i -lt 240; $i++) {
        $now = Proc ([int]$owner.pid)
        if ($null -eq $now) { Fail "SPAWN_EXITED_LOG_$stderr" }
        if (!(Matches $now ([pscustomobject]$owner))) { Fail 'SPAWN_IDENTITY_CHANGED' }

        $portPid = ListenPid
        if ($portPid -ne 0 -and $portPid -ne [int]$owner.pid) { Fail 'PORT_FOREIGN_DURING_START' }

        if ($portPid -eq [int]$owner.pid -and (Healthy)) {
            Write-Host "EZS_LLAMA_MANAGED_READY PID=$($owner.pid) PORT=$port MODEL=MINISTRAL_3B_Q4"
            exit 0
        }

        Start-Sleep -Milliseconds 500
    }

    Fail "START_TIMEOUT_LOG_$stderr"
}

if ($Action -eq 'stop') {
    $own = CurrentOwner

    if ($null -eq $own) {
        if ((ListenPid) -ne 0) { Write-Warning 'LLAMA_FOREIGN_LISTENER_LEFT_UNTOUCHED' }
        Write-Host 'EZS_LLAMA_NOT_MANAGED'
        exit 0
    }

    if (!$own.valid) { Fail 'STOP_REFUSED_PID_REUSED_OR_IDENTITY_CHANGED' }

    if ($null -eq $own.process) {
        Remove-Item -LiteralPath $ledger -Force
        Write-Host 'EZS_LLAMA_STALE_LEDGER_CLEARED'
        exit 0
    }

    $listener = ListenPid
    if ($listener -ne 0 -and $listener -ne [int]$own.ledger.pid) { Fail 'STOP_REFUSED_FOREIGN_PORT' }

    Stop-Process -Id ([int]$own.ledger.pid) -ErrorAction Stop

    for ($i = 0; $i -lt 30; $i++) {
        Start-Sleep -Milliseconds 200
        if ($null -eq (Proc ([int]$own.ledger.pid))) { break }
    }

    if ($null -ne (Proc ([int]$own.ledger.pid))) { Fail 'STOP_PROCESS_STILL_RUNNING' }

    Remove-Item -LiteralPath $ledger -Force
    Write-Host "EZS_LLAMA_MANAGED_STOPPED PID=$($own.ledger.pid)"
}
