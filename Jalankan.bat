@echo off
title Filter Formasi SSCASN
cd /d "%~dp0"
where python >nul 2>nul
if %errorlevel%==0 (
  python server.py
) else (
  py server.py
)
pause
