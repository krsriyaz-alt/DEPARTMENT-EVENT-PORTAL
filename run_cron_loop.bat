@echo off
REM ==========================================================
REM  SIMPLE CRON LOOP - No Task Scheduler needed
REM
REM  HOW TO USE:
REM   1. Change the URL below if your folder name is different
REM      (it currently points to http://localhost/IGNORIZ/cron_check.php)
REM   2. Double-click this file to run it.
REM   3. A black window will open and stay open - LEAVE IT OPEN.
REM      As long as this window is open, it will call cron_check.php
REM      every 60 seconds, forever, automatically.
REM   4. To stop it, just close this black window.
REM   5. You can even put a shortcut to this file in your Windows
REM      "Startup" folder so it starts automatically every time you
REM      turn on your computer (Win+R -> shell:startup -> paste a
REM      shortcut to this .bat file there).
REM ==========================================================

set URL=http://localhost/IGNORIZ/cron_check.php

:loop
echo Checking at %date% %time% ...
curl -s "%URL%"
echo.
echo Waiting 60 seconds...
timeout /t 60 /nobreak > nul
goto loop
