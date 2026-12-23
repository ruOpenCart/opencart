param([Parameter(Mandatory)][string] $Archive, [Parameter(Mandatory)][string] $Envelope)
$ErrorActionPreference = 'Stop'
Add-Type -AssemblyName System.Security
$sealed = [IO.File]::ReadAllBytes((Resolve-Path -LiteralPath $Envelope).Path)
$secret = [Security.Cryptography.ProtectedData]::Unprotect($sealed, $null, 'CurrentUser')
try {
    $json = [Text.Encoding]::UTF8.GetString($secret)
    if ((Get-FileHash -LiteralPath $Archive).Hash -ne ($json | ConvertFrom-Json).archive) { throw 'Wrong file' }
    $json | python "$PSScriptRoot/vault6.py" $Archive
    if ($LASTEXITCODE) { throw 'Cloud rehearsal failed' }
} finally {
    [Array]::Clear($secret, 0, $secret.Length)
    $json = $null
}
