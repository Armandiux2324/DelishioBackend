param([string]$ProjectPath = (Split-Path $PSScriptRoot -Parent))
$ErrorActionPreference = 'Stop'
$envPath = Join-Path $ProjectPath '.env'
$contents = [IO.File]::ReadAllText($envPath)
function Read-StripeSetting([string]$Name) {
    $matches = [regex]::Matches($contents, '(?m)^' + [regex]::Escape($Name) + '=(.*)\r?$')
    if ($matches.Count -ne 1) { throw "Configura una sola variable $Name en .env." }
    return $matches[0].Groups[1].Value.Trim().Trim('"').Trim("'")
}
$key = Read-StripeSetting 'STRIPE_SECRET_KEY'
if ($key -notmatch '^(sk|rk)_test_[A-Za-z0-9]+$' -or (Read-StripeSetting 'STRIPE_LIVEMODE') -ne 'false') {
    throw 'Este listener local requiere claves de prueba y STRIPE_LIVEMODE=false.'
}
$previousKey = $env:STRIPE_API_KEY
try {
    # Bind CLI to the backend sandbox, independently of the account selected by stripe login.
    $env:STRIPE_API_KEY = $key
    $events = 'payment_intent.amount_capturable_updated,payment_intent.succeeded,payment_intent.canceled'
    $result = & stripe listen --events $events --print-secret 2>&1
    if ($LASTEXITCODE -ne 0) { throw 'Stripe CLI no pudo obtener la firma. Revisa instalación, conexión y permisos.' }
    $secret = $result | ForEach-Object { "$($_)" } | Where-Object { $_ -match '^whsec_[A-Za-z0-9]+$' } | Select-Object -First 1
    if (-not $secret) { throw 'Stripe CLI no devolvió una firma válida.' }
    $current = Read-StripeSetting 'STRIPE_CONNECT_WEBHOOK_SECRET'
    if ($secret -ne $current) {
        $updated = [regex]::Replace($contents, '(?m)^STRIPE_CONNECT_WEBHOOK_SECRET=.*\r?$', 'STRIPE_CONNECT_WEBHOOK_SECRET=' + $secret)
        [IO.File]::WriteAllText($envPath, $updated)
        Push-Location $ProjectPath
        try { & php artisan config:clear; if ($LASTEXITCODE -ne 0) { throw 'No se pudo limpiar la configuración.' } }
        finally { Pop-Location }
        Write-Output 'Firma local sincronizada. Reinicia schedule:work y el backend si mantenían configuración anterior.'
    }
    Write-Output 'Escuchando eventos del sandbox configurado en el backend. Mantén esta terminal abierta.'
    & stripe listen --events $events --forward-connect-to http://localhost:8000/api/v1/stripe/webhook 2>&1 |
        ForEach-Object { "$_" -replace '(?:sk|rk|pk)_(?:test|live)_[A-Za-z0-9]+|whsec_[A-Za-z0-9]+', '[credencial oculta]' }
    if ($LASTEXITCODE -ne 0) { throw 'Stripe CLI se detuvo con error.' }
}
finally { $env:STRIPE_API_KEY = $previousKey }
