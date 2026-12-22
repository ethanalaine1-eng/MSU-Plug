@echo off
set PORT=%1
if "%PORT%"=="" set PORT=8080
echo Starting Maseno SmartMarket at http://127.0.0.1:%PORT%
php -c "%~dp0php.ini" -S 127.0.0.1:%PORT% -t "%~dp0public"
