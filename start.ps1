# Launch Maseno SmartMarket locally using PHP's built-in server
$Port = if ($args.Count -ge 1) { $args[0] } else { 8080 }
$Root = $PSScriptRoot
$IniPath = Join-Path $Root "php.ini"
$PublicDir = Join-Path $Root "public"
$RouterPath = Join-Path $PublicDir "router.php"

Write-Host "Starting MSU Plug at http://127.0.0.1:$Port" -ForegroundColor Green
Write-Host "Press Ctrl+C to stop the server." -ForegroundColor Yellow

& php -c $IniPath -S "127.0.0.1:$Port" -t $PublicDir $RouterPath
