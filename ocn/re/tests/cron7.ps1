#Requires -Version 7.4
$ErrorActionPreference = 'Stop'
$PSNativeCommandUseErrorActionPreference = $true
$env:RE_CRON7_PASS = [guid]::NewGuid().ToString('N')
$env:RE_CRON7_ROOT = [guid]::NewGuid().ToString('N')
try {
    foreach ($pair in @(@('mysql:8.4.13','ocn-php:8.6.1'),@('mariadb:11.4','ocn-php:8.1.34'))) {
        $env:RE_CRON7_DB, $env:RE_CRON7_PHP = $pair
        $project = 're7-cron-' + [guid]::NewGuid().ToString('N').Substring(0,10)
        $dc = @('compose','-p',$project,'-f',"$PSScriptRoot/cron7.yml")
        try {
            docker @dc up -d --pull never --wait db
            docker @dc run --rm --no-deps --pull never test
        } finally {
            docker @dc down
            $label = "label=com.docker.compose.project=$project"
            if ((docker ps -a -q --filter $label) -or (docker network ls -q --filter $label)) {
                throw "Cleanup required for $project"
            }
            Write-Output "Cleaned $project"
        }
    }
} finally {
    Remove-Item Env:RE_CRON7_PASS, Env:RE_CRON7_ROOT, Env:RE_CRON7_PHP, Env:RE_CRON7_DB -ErrorAction SilentlyContinue
}
