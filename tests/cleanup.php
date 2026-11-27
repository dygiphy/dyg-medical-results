<?php
/** Remove only the config and database created by this app's isolated synthetic setup. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/config/config.php';
if (!preg_match('/^medical_auth_test_[a-f0-9]{12}$/D', DB_NAME)
    || DB_HOST !== '127.0.0.1' || IS_PRODUCTION !== false) {
    throw new RuntimeException('Refusing to remove a non-fixture database.');
}
$db = new PDO('mysql:host=127.0.0.1;charset=utf8mb4', DB_USER, DB_PASS,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec('DROP DATABASE `' . DB_NAME . '`');
unlink(APP_ROOT . '/config/config.php');
echo "Removed disposable Medical Results fixture database and synthetic config.\n";
