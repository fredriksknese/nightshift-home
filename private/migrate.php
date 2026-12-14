<?php
// Run from the shell only:  php private/migrate.php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('Forbidden'); }
define('APP_RUNNING', true);
require __DIR__ . '/lib.php';

$sql = file_get_contents(__DIR__ . '/schema.sql');
foreach (array_filter(array_map('trim', explode(';', preg_replace('/^--.*$/m', '', $sql)))) as $stmt) {
    db()->exec($stmt);
}
echo "Tables: " . implode(', ', db()->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN)) . "\n";
