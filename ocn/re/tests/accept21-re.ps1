#Requires -Version 7.4
# Isolated RE2 acceptance. With -InspectSeconds, place inspection-finished in the printed project to finish early.
param([switch]$AI, [switch]$CheckLogs, [ValidateRange(0,3600)][int]$InspectSeconds=0,
    [string]$Archive='ocn/re/dist/opencart-4.1.0.4.RE2-local.zip')
$ErrorActionPreference = 'Stop'
$PSNativeCommandUseErrorActionPreference = $true
$OutputEncoding = [Text.UTF8Encoding]::new($false)
$project = 're-accept21-' + [guid]::NewGuid().ToString('N').Substring(0,10)
$label = "label=com.docker.compose.project=$project"
$port = if ($AI) {4422} else {4420}
$dc = @('compose','-p',$project,'-f','ocn/re/install-test/compose.yml')
Push-Location "$PSScriptRoot/../../.."
try {
    if (([Net.NetworkInformation.IPGlobalProperties]::GetIPGlobalProperties().GetActiveTcpListeners().Port | Where-Object {$_ -in $port,($port+1)}) -or
        (Test-Path "ocn/re/build/$project") -or (docker ps -a -q --filter $label) -or (docker network ls -q --filter $label)) {
        throw 'Two free ports and a fresh project are required'
    }
    $install = if ($AI) {'all'} else {
        ((Get-Content ocn/re/release.json -Raw | ConvertFrom-Json).packages | Where-Object {$_.choice -and $_.code -ne 'ocn_theme_ai_simple'} | ForEach-Object {$_.code}) -join ','
    }
    try {
        php -d extension=zip ocn/re/install-test.php $archive --language=en-gb --install=$install --php=8.1.34 --db=mariadb:11.4 --port=$port --name=$project --keep |
            Where-Object { $_ -match '^(OK |ERROR|FAIL|Ошибка|Установка|Распаковка|Запуск стенда|Повтор GET|витрина:|админка:)' }
        foreach ($file in 'config.php','admin/config.php') {
            $path = (Resolve-Path "ocn/re/build/$project/upload/$file").Path
            [IO.File]::WriteAllText($path,[IO.File]::ReadAllText($path).Replace("http://localhost:${port}/","http://127.0.0.1:${port}/"))
        }
        $finish = "ocn/re/build/$project/inspection-finished"
        if ($InspectSeconds -gt 0) {
            Write-Output "Ready $project at http://127.0.0.1:${port}/admin/ for up to $InspectSeconds seconds"
            $deadline = [DateTime]::UtcNow.AddSeconds($InspectSeconds)
            while ([DateTime]::UtcNow -lt $deadline -and !(Test-Path -LiteralPath $finish)) {
                Start-Sleep -Seconds 2
            }
        }
        foreach ($test in 'accept21-forms','accept21-front') {
            docker cp "ocn/re/tests/$test.php" "${project}-web-1:/tmp/$test.php"
            docker exec --user www-data -e APP_PORT=$port -e AI_SIMPLE=$([int]$AI.IsPresent) "$project-web-1" php "/tmp/$test.php"
        }
        if ($CheckLogs) {
            node ocn/re/tests/diagnostics.cjs $port
        }
    } finally {
        docker @dc down -v
        if ((docker ps -a -q --filter $label) -or (docker network ls -q --filter $label)) {
            throw "Temporary project remains: $project"
        }
        Write-Output "Cleaned $project"
    }
} finally {
    Pop-Location
}
