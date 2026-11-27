<?php
/** Disposable synthetic setup. Never reads application or production data. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
if (is_file(dirname(__DIR__) . '/config/config.php')) {
    throw new RuntimeException('Existing config protected. Clean up the recorded disposable fixture first, or use a fresh isolated worktree.');
}
require dirname(__DIR__) . '/standalone-auth-package/src/autoload.php';
$db = new PDO('mysql:host=127.0.0.1;charset=utf8mb4', 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$name = 'medical_auth_test_' . bin2hex(random_bytes(6));
$db->exec("CREATE DATABASE `$name` CHARACTER SET utf8mb4");
$db->exec("USE `$name`");
$sql = file_get_contents(dirname(__DIR__) . '/standalone-auth-package/schema/auth_tables.sql');
$sql = preg_replace('/INSERT INTO `admin_users`.*?;/s', '', $sql);
// Rehearse the legacy auth_tokens upgrade rather than beginning with the new column.
$sql = preg_replace('/^.*`second_factor_verified`.*\R/m', '', $sql);
$db->exec($sql);
$db->exec(file_get_contents(dirname(__DIR__) . '/schema/schema.sql'));
foreach ([['owner','super_admin'],['member','readonly']] as $i => [$username,$role]) {
    $q = $db->prepare('INSERT INTO admin_users (id,username,email,display_name,role,is_active,password_hash) VALUES (?,?,?,?,?,1,?)');
    $q->execute([$i+2,$username,$username.'@fixture.invalid','Synthetic '.ucfirst($username),$role,password_hash('Synthetic-password-123',PASSWORD_BCRYPT)]);
    $db->exec("INSERT INTO blood_tests (id,user_id,test_date,lab_name) VALUES (".($i+2).",".($i+2).",'2026-01-01','Synthetic lab')");
    $db->exec("INSERT INTO test_results (blood_test_id,test_code,value_numeric) VALUES (".($i+2).",'fixture',".(10+$i).")");
    $db->exec("INSERT INTO ai_analyses (user_id,prompt_hash,response_text) VALUES (".($i+2).",'fixture".$i."','Synthetic report')");
}
$config = <<<'CONFIG'
<?php
if (!defined('APP_ROOT')) { define('APP_ROOT',dirname(__DIR__)); }
define('IS_PRODUCTION',false);
define('BASE_URL','/');
define('LOGS_PATH',APP_ROOT.'/logs');
define('DB_HOST','127.0.0.1'); define('DB_PORT',3306); define('DB_NAME','__DATABASE__');
define('DB_USER','root'); define('DB_PASS',''); define('DB_CHARSET','utf8mb4');
define('APP_DEBUG',false); define('APP_VERSION','auth-rehearsal'); define('SITE_TITLE','HealthVault');
define('AUTH_APP_NAME','HealthVault'); define('AUTH_APP_TAGLINE','Your personal health record');
define('AUTH_LOGIN_URL','/login.php'); define('AUTH_DEFAULT_REDIRECT','/index.php');
define('AUTH_FORGOT_PASSWORD_URL','/forgot-password.php'); define('AUTH_RESET_PASSWORD_URL','/reset-password.php');
define('AUTH_USERS_API_URL','/api/users.php'); define('AUTH_EMAIL_FROM','fixture@example.invalid');
CONFIG;
file_put_contents(dirname(__DIR__).'/config/config.php', str_replace('__DATABASE__',$name,$config));
echo "Created disposable synthetic database $name\n";
