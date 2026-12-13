@echo off
REM ==========================================================
REM  CRON LOOP (PowerShell version) - No curl needed
REM  Use this if curl.exe is not available on your system.
REM
REM  HOW TO USE: Same as before -
REM   1. Change the URL below if your folder name is different.
REM   2. Double-click this file to run it.
REM   3. Leave the black window open - closes = stops checking.
REM ==========================================================

set URL=http://localhost/IGNORIZ/cron_check.php

:loop
echo Checking at %date% %time% ...
powershell -Command "try { (Invoke-WebRequest -Uri '%URL%' -UseBasicParsing).Content } catch { Write-Host 'FAILED: ' $_.Exception.Message }"
echo.
echo Waiting 60 seconds...
timeout /t 60 /nobreak > nul
goto loop
