$ErrorActionPreference = 'Stop'
$project = Join-Path ([IO.Path]::GetTempPath()) ('delishio-listener-' + [guid]::NewGuid())
New-Item -ItemType Directory -Path $project | Out-Null
$envFile = Join-Path $project '.env'
$script = Join-Path $PSScriptRoot '../scripts/stripe-listen.ps1'
$originalKey = $env:STRIPE_API_KEY
function global:stripe {
    if ($env:STRIPE_API_KEY -ne 'sk_test_fixture') { throw 'Listener used the wrong sandbox key' }
    $global:LASTEXITCODE = 0
    if ($args -contains '--print-secret') { 'whsec_fixture' } else { 'Ready whsec_fixture' }
}
function global:php { $global:LASTEXITCODE = 0 }
try {
    [IO.File]::WriteAllText($envFile, "STRIPE_SECRET_KEY=sk_test_fixture`nSTRIPE_LIVEMODE=false`nSTRIPE_CONNECT_WEBHOOK_SECRET=whsec_old`nUNRELATED=value`n")
    $env:STRIPE_API_KEY = 'previous'
    $output = & $script -ProjectPath $project
    if (($output -join "`n") -match 'whsec_fixture|sk_test_fixture') { throw 'Secret exposed in output' }
    if ([IO.File]::ReadAllText($envFile) -notmatch 'STRIPE_CONNECT_WEBHOOK_SECRET=whsec_fixture') { throw 'Signature not synchronized' }
    if ($env:STRIPE_API_KEY -ne 'previous') { throw 'Environment not restored' }
    [IO.File]::WriteAllText($envFile, "STRIPE_SECRET_KEY=sk_live_fixture`nSTRIPE_LIVEMODE=true`nSTRIPE_CONNECT_WEBHOOK_SECRET=whsec_old`n")
    $blocked = $false
    try { & $script -ProjectPath $project } catch { $blocked = $_.Exception.Message -match 'requiere claves de prueba' }
    if (-not $blocked) { throw 'Live listener was not blocked' }
    'Stripe listener checks passed'
}
finally {
    $env:STRIPE_API_KEY = $originalKey
    Remove-Item Function:/stripe, Function:/php
    Remove-Item -LiteralPath $envFile
    Remove-Item -LiteralPath $project
}
