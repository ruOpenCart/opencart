# Windows operator only. Keep the DPAPI envelope separate from the encrypted file.
$ErrorActionPreference = 'Stop'
Add-Type -AssemblyName System.Security
$dir = Join-Path $PSScriptRoot '../build/backup7'
[IO.Directory]::CreateDirectory($dir) | Out-Null
$base = Join-Path $dir ('RE2-' + [DateTime]::UtcNow.ToString('yyyyMMdd-HHmmss'))
$key = [byte[]]::new(32)
[Security.Cryptography.RandomNumberGenerator]::Fill($key)
$container = 're-fix-4360-web-1'
try {
    $json = [Convert]::ToBase64String($key) | docker exec -i -u www-data $container php /opt/re-backup/export.php
    if ($LASTEXITCODE) { throw 'Backup export failed' }
    $meta = $json | ConvertFrom-Json
    if ($meta.path -notmatch '^/tmp/re2-[0-9a-f]{24}\.ocnbk$') { throw 'Invalid staging path' }
    try {
        docker cp "$($container):$($meta.path)" "$base.ocnbk"
        if ($LASTEXITCODE -or (Get-FileHash "$base.ocnbk").Hash -ne $meta.archive) { throw 'Archive checksum' }
        $secret = [Text.Encoding]::UTF8.GetBytes((@{
            key = [Convert]::ToBase64String($key)
            id = $meta.id
            sha256 = $meta.sha256
            archive = $meta.archive
        } | ConvertTo-Json -Compress))
        $sealed = [Security.Cryptography.ProtectedData]::Protect($secret, $null, 'CurrentUser')
        [IO.File]::WriteAllBytes("$base.dpapi", $sealed)
        Write-Output ([IO.Path]::GetFileName("$base.ocnbk"))
        Write-Output $meta.archive
    } finally {
        docker exec -u www-data $container unlink $meta.path
    }
} finally {
    [Array]::Clear($key, 0, $key.Length)
}
