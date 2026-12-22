@echo off
cd /d C:\xampp\htdocs\hp_erp
php artisan schedule:work >> storage\logs\schedule-work.log 2>&1
