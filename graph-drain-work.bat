@echo off
cd /d C:\xampp\htdocs\hp_erp
:loop
php artisan g2g:graph-drain >> storage\logs\graph-drain-work.log 2>&1
timeout /t 60 /nobreak >nul
goto loop
