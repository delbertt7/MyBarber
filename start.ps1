$php = Get-Command php -ErrorAction SilentlyContinue
if (-not $php) {
  Write-Error 'PHP 8.2+ was not found on PATH. Install PHP with PDO SQLite enabled, reopen PowerShell, then run .\start.ps1 again.'
  exit 1
}
php -S localhost:8080 -t public public/index.php
