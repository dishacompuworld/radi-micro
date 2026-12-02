param(
    [string]$NssmPath = 'C:\nssm\win64\nssm.exe',
    [string]$ServiceName = 'RadiHuaweiOltSnmpTrap',
    [string]$DisplayName = 'Radi Huawei OLT SNMP Trap Listener'
)

$ErrorActionPreference = 'Stop'

if (-not (Test-Path $NssmPath)) {
    throw "NSSM not found at $NssmPath. Install NSSM or pass its path with -NssmPath."
}

$projectRoot = Split-Path -Parent $PSScriptRoot
$phpExe = (Get-Command php -ErrorAction Stop).Source
$artisan = Join-Path $projectRoot 'artisan'
$outputLog = Join-Path $projectRoot 'storage\logs\huawei-olt-snmp-trap-service.log'
$errorLog = Join-Path $projectRoot 'storage\logs\huawei-olt-snmp-trap-service-error.log'
$modules = & $phpExe -m
if ($modules -notcontains 'sockets') {
    throw "The PHP CLI used by this service does not have the sockets extension enabled."
}

$service = Get-Service -Name $ServiceName -ErrorAction SilentlyContinue
if (-not $service) {
    & $NssmPath install $ServiceName $phpExe
    if ($LASTEXITCODE -ne 0) {
        throw "NSSM could not install service $ServiceName."
    }
}

& $NssmPath set $ServiceName AppParameters "`"$artisan`" huawei-olt:listen-traps"
if ($LASTEXITCODE -ne 0) { throw 'NSSM could not set AppParameters.' }
& $NssmPath set $ServiceName AppDirectory $projectRoot
if ($LASTEXITCODE -ne 0) { throw 'NSSM could not set AppDirectory.' }
& $NssmPath set $ServiceName DisplayName $DisplayName
if ($LASTEXITCODE -ne 0) { throw 'NSSM could not set DisplayName.' }
& $NssmPath set $ServiceName Description 'Huawei OLT SNMP trap UDP receiver'
if ($LASTEXITCODE -ne 0) { throw 'NSSM could not set the service description.' }
& $NssmPath set $ServiceName Start SERVICE_AUTO_START
if ($LASTEXITCODE -ne 0) { throw 'NSSM could not set automatic startup.' }
& $NssmPath set $ServiceName AppExit Default Restart
if ($LASTEXITCODE -ne 0) { throw 'NSSM could not configure service restart.' }
& $NssmPath set $ServiceName AppStdout $outputLog
if ($LASTEXITCODE -ne 0) { throw 'NSSM could not configure standard output logging.' }
& $NssmPath set $ServiceName AppStderr $errorLog
if ($LASTEXITCODE -ne 0) { throw 'NSSM could not configure standard error logging.' }
& $NssmPath set $ServiceName AppRotateFiles 1
if ($LASTEXITCODE -ne 0) { throw 'NSSM could not configure output rotation.' }
& $NssmPath set $ServiceName AppRotateBytes 10485760
if ($LASTEXITCODE -ne 0) { throw 'NSSM could not configure output rotation size.' }

$service = Get-Service -Name $ServiceName -ErrorAction SilentlyContinue
if ($service -and $service.Status -eq 'Running') {
    Restart-Service -Name $ServiceName
} else {
    Start-Service -Name $ServiceName
}

Get-Service -Name $ServiceName | Format-List Name, DisplayName, Status, StartType
