#Requires -Version 7.4
# Run against a fresh locally built RE2, never an existing shop.
param([ValidateRange(0,1800)][int]$InspectSeconds=0, [switch]$Stable21)
$port = if ($Stable21) { 4396 } else { 4386 }
$ErrorActionPreference = 'Stop'
$PSNativeCommandUseErrorActionPreference = $true
$OutputEncoding = [Text.UTF8Encoding]::new($false)
$project = 're7-service-' + [guid]::NewGuid().ToString('N').Substring(0,10)
$label = "label=com.docker.compose.project=$project"
$archive = 'ocn/re/dist/opencart-4.1.0.4.RE2-local.zip'
$dc = @('compose','-p',$project,'-f','ocn/re/install-test/compose.yml')
Push-Location "$PSScriptRoot/../../.."
try {
    if (([Net.NetworkInformation.IPGlobalProperties]::GetIPGlobalProperties().GetActiveTcpListeners().Port | Where-Object {$_ -in $port,($port+1)}) -or
        (Test-Path "ocn/re/build/$project") -or (docker ps -a -q --filter $label) -or (docker network ls -q --filter $label)) {
        throw 'Two free ports and a fresh project are required'
    }
    try {
        php -d extension=zip ocn/re/install-test.php $archive --language=en-gb --install=all --php=8.1.34 --db=mariadb:11.4 --port=$port --name=$project --keep |
            Where-Object { $_ -match '^(OK |ERROR|FAIL|Ошибка|Установка|Распаковка|Запуск стенда|Повтор GET|витрина:|админка:)' }
        foreach ($lang in 'en-gb','ru-ru') {
            Get-Content -Raw -Encoding UTF8 ocn/re/tests/service.php |
                docker exec -i -e RE_SERVICE_TEST=1 -e RE_STAGE7=1 -e RE_LANG=$lang "$project-web-1" php
        }
        if ($Stable21) {
            Get-Content -Raw -Encoding UTF8 ocn/re/tests/stable21-ui.php |
                docker exec -i -e RE_SERVICE_TEST=1 "$project-web-1" php
        }
        if ($InspectSeconds -gt 0) {
            # Keep the browser session separate from any persistent localhost shop.
            foreach ($file in 'config.php','admin/config.php') {
                $path = (Resolve-Path "ocn/re/build/$project/upload/$file").Path
                [IO.File]::WriteAllText($path,[IO.File]::ReadAllText($path).Replace("http://localhost:${port}/","http://127.0.0.1:${port}/"))
            }
            $finish = "ocn/re/build/$project/inspection-finished"
            Write-Output "Ready $project at http://127.0.0.1:${port}/admin/ for up to $InspectSeconds seconds"
            $deadline = [DateTime]::UtcNow.AddSeconds($InspectSeconds)
            while ([DateTime]::UtcNow -lt $deadline -and !(Test-Path -LiteralPath $finish)) {
                Start-Sleep -Seconds 2
            }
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
