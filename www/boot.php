<?php
declare(strict_types=1);
if (!defined('APP_RUNNING')) {
    define('APP_RUNNING', true);
}
// Server: private/ sits inside the webroot (blocked by .htaccess). Locally: next to www/.
$privDir = is_file(__DIR__ . '/private/lib.php') ? __DIR__ . '/private' : __DIR__ . '/../private';
require $privDir . '/lib.php';
require $privDir . '/layout.php';
if (!empty(cfg()['app']['debug'])) {
    ini_set('display_errors', '1');
    error_reporting(E_ALL);
} else {
    ini_set('display_errors', '0');
}
