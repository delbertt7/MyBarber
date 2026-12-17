<?php

declare(strict_types=1);

use BarberQueue\Notification\NotificationService;

$root = dirname(__DIR__);
$environmentFile = $root . '/.env';
if (is_file($environmentFile)) {
    foreach (file($environmentFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
            continue;
        }
        [$name, $value] = array_map('trim', explode('=', $line, 2));
        $value = trim($value, "\"'");
        if (getenv($name) === false) {
            putenv($name . '=' . $value);
            $_ENV[$name] = $value;
        }
    }
}

date_default_timezone_set(getenv('APP_TIMEZONE') ?: 'Asia/Manila');
$storage = $root . '/storage';
if (!is_dir($storage) && !mkdir($storage, 0775, true) && !is_dir($storage)) {
    throw new RuntimeException('The storage directory could not be created.');
}

$databaseDriver = strtolower(getenv('DB_DRIVER') ?: 'sqlite');
if ($databaseDriver === 'mysql') {
    $mysqlHost = getenv('DB_HOST') ?: '127.0.0.1';
    $mysqlName = getenv('DB_NAME') ?: 'barberqueue';
    $mysqlPort = getenv('DB_PORT') ?: '3306';
    $mysqlCharset = getenv('DB_CHARSET') ?: 'utf8mb4';
    $db = new PDO(
        "mysql:host={$mysqlHost};port={$mysqlPort};dbname={$mysqlName};charset={$mysqlCharset}",
        getenv('DB_USER') ?: 'root',
        getenv('DB_PASSWORD') ?: '',
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );
    $schemaFile = $root . '/database/schema.mysql.sql';
} elseif ($databaseDriver === 'sqlite') {
    $databasePath = getenv('DB_PATH') ?: $storage . '/barberqueue.sqlite';
    $databasePathIsAbsolute = str_starts_with($databasePath, '/')
        || str_starts_with($databasePath, '\\')
        || preg_match('/^[A-Za-z]:/', $databasePath) === 1;
    if (!$databasePathIsAbsolute) {
        $databasePath = $root . DIRECTORY_SEPARATOR . $databasePath;
    }
    $db = new PDO('sqlite:' . $databasePath);
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $schemaFile = $root . '/database/schema.sql';
} else {
    throw new RuntimeException('DB_DRIVER must be sqlite or mysql.');
}
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
if (!is_file($schemaFile)) {
    throw new RuntimeException('The database schema is missing for the configured driver.');
}
$schemaSql = (string) file_get_contents($schemaFile);
if ($databaseDriver === 'mysql') {
    foreach (explode(';', $schemaSql) as $statement) {
        if (trim($statement) !== '') {
            $db->exec($statement);
        }
    }
} else {
    $db->exec($schemaSql);
}

function ensureDatabaseColumn(PDO $database, string $table, string $column, string $sqliteDefinition, string $mysqlDefinition): void
{
    if ($database->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
        $columns = $database->query('PRAGMA table_info(' . $table . ')')->fetchAll(PDO::FETCH_COLUMN, 1);
        $exists = in_array($column, $columns, true);
    } else {
        $query = $database->prepare('SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?');
        $query->execute([$table, $column]);
        $exists = (int) $query->fetchColumn() > 0;
    }
    if (!$exists) {
        $definition = $database->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? $sqliteDefinition : $mysqlDefinition;
        $database->exec('ALTER TABLE ' . $table . ' ADD COLUMN ' . $definition);
    }
}

ensureDatabaseColumn($db, 'services', 'sample_image', 'sample_image TEXT', 'sample_image TEXT NULL');
ensureDatabaseColumn($db, 'appointments', 'manage_token_hash', 'manage_token_hash TEXT', 'manage_token_hash CHAR(64) NULL');
ensureDatabaseColumn($db, 'queue_entries', 'manage_token_hash', 'manage_token_hash TEXT', 'manage_token_hash CHAR(64) NULL');
if ($databaseDriver === 'sqlite') {
    $db->exec('CREATE INDEX IF NOT EXISTS idx_appointments_manage_token ON appointments(manage_token_hash)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_queue_manage_token ON queue_entries(manage_token_hash)');
}

if (is_file($root . '/vendor/autoload.php')) {
    require_once $root . '/vendor/autoload.php';
}
foreach (NotificationService::defaults() as $settingKey => $settingValue) {
    $column = $databaseDriver === 'mysql' ? '`key`' : '"key"';
    $settingQuery = $db->prepare('SELECT value FROM settings WHERE ' . $column . ' = ?');
    $settingQuery->execute([$settingKey]);
    if ($settingQuery->fetchColumn() === false) {
        NotificationService::setSetting($db, $settingKey, $settingValue);
    }
}

return ['root' => $root, 'storage' => $storage, 'db' => $db, 'databaseDriver' => $databaseDriver];
