# Requires pwsh 7.4+, Docker Desktop Linux amd64, PHP with zip, and a built RE2-local.
# Only for the disposable integration project. No SMTP port is exposed.
#Requires -Version 7.4
$ErrorActionPreference = 'Stop'
$PSNativeCommandUseErrorActionPreference = $true
$OutputEncoding = [System.Text.UTF8Encoding]::new($false)
$project = 're3-mail-4396'
$web = "$project-web-1"
$base = 'ocn/re/build/re3-mail-4396'
$dc = @('compose', '-p', $project, '-f', 'ocn/re/install-test/compose.yml', '-f', 'ocn/re/tests/mailcron.yml')
function Invoke-ReMailCronCheck([string]$phase) {
    $result = Get-Content -Raw -Encoding UTF8 ocn/re/tests/mailcron.php | docker exec -i -e RE_MAILCRON=1 -e PHASE=$phase $web php
    if ($phase -ne 'setup' -and "$result" -notlike "OK $phase *") { throw "Unexpected test result $result" }
    Write-Output $result
}

Push-Location "$PSScriptRoot/../../.."
try {
    if ((docker ps -a --filter label=com.docker.compose.project=$project -q) -or
        (docker network ls --filter label=com.docker.compose.project=$project -q)) {
        throw 'The disposable project is in use'
    }
    try {
        php -d extension=zip ocn/re/install-test.php ocn/re/dist/opencart-4.1.0.4.RE2-local.zip --php=8.3.38 --db=mariadb:11.4 --port=4396 --name=re3-mail-4396 --keep
        docker @dc up -d --no-deps clock smtp
        # Borrow the standalone crond applet and musl loader without rebuilding the shop image.
        docker cp "$project-clock-1:/bin/busybox" "$base/busybox"
        docker cp "$project-clock-1:/lib/ld-musl-x86_64.so.1" "$base/loader"
        docker cp "$base/busybox" "${web}:/tmp/busybox"
        docker cp "$base/loader" "${web}:/tmp/loader"
        docker exec $web sh -ec 'chmod +x /tmp/busybox /tmp/loader; mkdir /tmp/crontabs; echo "* * * * * /usr/local/bin/php /var/www/html/cron.php >>/tmp/ticks 2>&1" >/tmp/crontabs/www-data'
        Invoke-ReMailCronCheck setup
        docker exec -d $web /tmp/loader /tmp/busybox crond -f -L /tmp/clock.log -l 2 -c /tmp/crontabs
        Invoke-ReMailCronCheck mail
        Start-Sleep -Seconds 133
        Invoke-ReMailCronCheck clock
        docker exec $web sh -ec 'test -f /tmp/ticks && test ! -s /tmp/ticks && test ! -s system/storage/logs/error.log'
    } finally {
        docker @dc down
        if ((docker ps -a --filter label=com.docker.compose.project=$project -q) -or
            (docker network ls --filter label=com.docker.compose.project=$project -q)) {
            throw 'Temporary containers or network remain'
        }
    }
} finally {
    Pop-Location
}
