@echo off
rem Removes the scheduled gold price refresh created by install-gold-price-task.cmd.

schtasks /Delete /F /TN "Musagh gold price refresh"
