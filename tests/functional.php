<?php
/** App-specific synthetic migration, linking, ownership, native and central lifecycle checks. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ob_start();
require dirname(__DIR__).'/config/config.php';
if (!preg_match('/^medical_auth_test_[a-f0-9]{12}$/D',DB_NAME)) { throw new RuntimeException('Disposable DB required.'); }
require APP_ROOT.'/includes/auth-init.php';
require APP_ROOT.'/includes/browser-auth.php';
require APP_ROOT.'/includes/identity-schema.php';
require APP_ROOT.'/includes/db.php';
require APP_ROOT.'/includes/functions.php';
use StandaloneAuth\Auth\{AdminAuth,AdminSessionManager,RememberMeManager};
use StandaloneAuth\Core\Database;
use Dygiphy\Auth\Identity\{Config,SessionGate,Subject,RememberedSession,GrantUnavailable};
$_SERVER['SCRIPT_NAME']='/login.php'; $_SERVER['HTTP_HOST']='localhost';
AdminSessionManager::init();
$db=Database::getConnection(); $count=0;
function check(bool $ok,string $name): void { global $count; if(!$ok){throw new RuntimeException($name);} $count++; }
function snapshot(PDO $db): string {
    $rows=[]; foreach(['admin_users','blood_tests','test_results','ai_analyses'] as $t){$rows[$t]=$db->query("SELECT * FROM $t ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);}
    return hash('sha256',json_encode($rows));
}
$before=snapshot($db); medical_install_identity_schema($db); medical_install_identity_schema($db);
check(snapshot($db)===$before,'Repeat migration preserves accounts, password hashes, roles and all medical data');
check(getBloodTest($db,2,1)===null,'Cross-account read denied');
check(count(getBloodTestList($db,1))===1 && count(getBloodTestList($db,2))===1,'Each account owns its original records');
$login=AdminAuth::authenticate('member','Synthetic-password-123','127.0.0.1');
check($login['user']['role']==='readonly' && (int)$login['user']['id']===2,'Native ID and role preserved');
AdminSessionManager::store($login['session'],$login['user']);
check(medical_browser_user()['role']==='readonly','Actual app resolver accepts native account');
check(!AdminAuth::hasRole('readonly','admin') && AdminAuth::hasRole('super_admin','admin'),'Original administrator boundary');
AdminAuth::destroySession($login['session']['session_id']); $_SESSION=[];
// Native and central remembered credentials remain separate.
RememberMeManager::createToken(2,'127.0.0.1','fixture','',false);
$token=$db->query('SELECT * FROM auth_tokens WHERE user_id=2')->fetch(PDO::FETCH_ASSOC);
check($token!==false,'Native remembered credential issued');
// Fixture gate uses explicit links and a mutable synthetic grant authority.
$cfg=new Config(true,'https://login.fixture.invalid','medical-results-test','synthetic-secret',
    'https://login.fixture.invalid/authorize','https://login.fixture.invalid/token',
    'https://app.fixture.invalid/identity.php',['fixture'=>"-----BEGIN PUBLIC KEY-----\nfixture"],'client_secret_basic','form_post');
$version='grant-1'; $outage=false; $active=true;
$db->prepare('REPLACE INTO medical_identity_links VALUES (?,?,?)')->execute([$cfg->issuer,'subject-fixture',2]);
$gate=new SessionGate($cfg,static function() use (&$version,&$outage): ?string {if($outage){throw new GrantUnavailable('fixture');} return $version;},
    medical_identity_link(...),static function(int $id) use ($db,&$active): bool {return $active && (bool)$db->query('SELECT is_active FROM admin_users WHERE id='.(int)$id)->fetchColumn();});
$cookie=null;
$remember=new RememberedSession($db,$gate,MEDICAL_IDENTITY_COOKIE,'/',RememberMeManager::getTokenLifetimeDays(),
    static function($name,$value,$options) use (&$cookie):bool {$cookie=$value; return true;});
$runtime=['gate'=>$gate,'remember'=>$remember];
check($gate->establish($_SESSION,new Subject($cfg->issuer,'unlinked'))===null,'No email or implicit account linking');
check($gate->establish($_SESSION,new Subject($cfg->issuer,'subject-fixture'))===2,'Exact case-sensitive link maps existing account');
$user=Database::findOne('admin_users',['id'=>2]); medical_identity_start($user,false);
check(medical_identity_user($user,$runtime)['role']==='readonly','Central gate preserves original role');
check($db->query('SELECT COUNT(*) FROM dyg_identity_remember')->fetchColumn()==0,'Unchecked central login is session-only');
$remember->issue($_SESSION); $savedCookie=$cookie; $_COOKIE[MEDICAL_IDENTITY_COOKIE]=$savedCookie;
check((int)$db->query('SELECT COUNT(*) FROM dyg_identity_remember')->fetchColumn()===1,'Checked central login issues separate credential');
$state=$_SESSION; $outage=true;
try {medical_identity_user($user,$runtime); throw new LogicException('Outage permitted');} catch(GrantUnavailable){}
check($_SESSION===$state && $db->query('SELECT COUNT(*) FROM dyg_identity_remember')->fetchColumn()==1,'Outage blocks without retiring valid credentials');
$outage=false;
check(medical_identity_user($user,$runtime)!==null,'Transient outage recovers on fresh check');
AdminAuth::destroySession(AdminSessionManager::getSessionId()); $_SESSION=[];
check((int)medical_identity_user(null,$runtime)['id']===2,'Lost PHP/native session restores marked central account');
$version='grant-2';
check(medical_identity_user(Database::findOne('admin_users',['id'=>2]),$runtime)===null,'Regrant cannot revive old central session');
check(SessionGate::isFederated($_SESSION),'Denied marker prevents native fallback');
check($db->query('SELECT COUNT(*) FROM dyg_identity_remember')->fetchColumn()==0,'Definitive denial revokes central credential');
$_SESSION=[]; $_COOKIE=[];
$gate->establish($_SESSION,new Subject($cfg->issuer,'subject-fixture')); medical_identity_start($user,false);
$active=false;
check(medical_identity_user($user,$runtime)===null,'Inactive account denied');
$active=true; $_SESSION=[];
$gate->establish($_SESSION,new Subject($cfg->issuer,'subject-fixture')); medical_identity_start($user,false);
check(medical_identity_user($user,null)===null,'Flag off invalidates existing central native session');
// Explicit legacy plaintext and new marked reset tokens both work without sending mail.
$legacy=bin2hex(random_bytes(32));
$db->prepare('UPDATE admin_users SET password_reset_token=?,password_reset_expires=DATE_ADD(UTC_TIMESTAMP(),INTERVAL 1 HOUR) WHERE id=2')->execute([$legacy]);
check(AdminAuth::resetPasswordWithToken($legacy,'Synthetic-password-123'),'Outstanding legacy reset survives upgrade');
$new=AdminAuth::requestPasswordReset('member@fixture.invalid');
check(is_string($new) && AdminAuth::resetPasswordWithToken($new,'Synthetic-password-123'),'New marked reset compatible with upgrade');
check(!AdminAuth::resetPasswordWithToken($new,'Synthetic-password-123'),'Reset is single use');
ob_end_clean(); echo "$count Medical Results synthetic checks passed.\n";
