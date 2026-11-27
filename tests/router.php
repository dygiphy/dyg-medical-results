<?php
/** Test-only router for an ephemeral loopback server. Never deploy this file. */
if (PHP_SAPI !== 'cli-server') { http_response_code(404); exit; }
$path=parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH);
if (preg_match('~^/(?:config|includes|standalone-auth-package|bin|docs|tests|logs|schema|tools)(/|$)|/\.~',$path)) {http_response_code(403); return true;}
if (!str_starts_with($path,'/__central/')) { return false; }
define('APP_ROOT',dirname(__DIR__));
require APP_ROOT.'/config/config.php'; require APP_ROOT.'/includes/auth-init.php';
require APP_ROOT.'/includes/browser-auth.php'; require APP_ROOT.'/includes/identity-handler.php';
use Dygiphy\Auth\Identity\{BrowserLogin,Config,Encoding,RememberedSession,SessionGate,GrantUnavailable};
use StandaloneAuth\Auth\{AdminAuth,AdminSessionManager,RememberMeManager};
use StandaloneAuth\Core\Database;
AdminSessionManager::init();
$db=Database::getConnection();
$key=openssl_pkey_new(['private_key_bits'=>2048,'private_key_type'=>OPENSSL_KEYTYPE_RSA,'config'=>getenv('OPENSSL_CONF') ?: dirname(PHP_BINARY).'/extras/ssl/openssl.cnf']);
$cfg=new Config(true,'https://login.fixture.invalid','medical-results-test','synthetic-secret',
 'https://login.fixture.invalid/authorize','https://login.fixture.invalid/token','https://app.fixture.invalid/identity.php',
 ['fixture'=>openssl_pkey_get_details($key)['key']],'client_secret_basic','form_post');
$nonce=$_SESSION[BrowserLogin::PENDING_KEY]['nonce']??'';
$exchange=static function()use($cfg,$key,$nonce):array {
 $header=Encoding::encode(json_encode(['alg'=>'RS256','kid'=>'fixture','typ'=>'JWT']));
 $claims=Encoding::encode(json_encode(['iss'=>$cfg->issuer,'sub'=>'subject-fixture','aud'=>$cfg->clientId,
  'iat'=>time(),'exp'=>time()+120,'nonce'=>$nonce]));
 openssl_sign($header.'.'.$claims,$signature,$key,OPENSSL_ALGO_SHA256);
 return ['id_token'=>$header.'.'.$claims.'.'.Encoding::encode($signature),'access_token'=>'synthetic-access','token_type'=>'Bearer'];
};
$gate=new SessionGate($cfg,static function() use($db): ?string {
 $v=$db->query("SELECT version FROM fixture_grants WHERE id=1")->fetchColumn();
 if($v==='outage'){throw new GrantUnavailable('Synthetic outage');} return $v==='denied'?null:$v;
},medical_identity_link(...),static fn(int $id):bool=>Database::findOne('admin_users',['id'=>$id,'is_active'=>1])!==null);
$runtime=['login'=>new BrowserLogin($cfg,$exchange),'gate'=>$gate,'remember'=>new RememberedSession($db,$gate,
 MEDICAL_IDENTITY_COOKIE,'/',RememberMeManager::getTokenLifetimeDays(),static function($name,$value,$options):bool {
 // Loopback HTTP fixture alone clears Secure so its cookie jar can rehearse persistence.
 $options['secure']=false; return setcookie($name,$value,$options);
})];
if($path==='/__central/identity') { medical_identity_handle($runtime); return true; }
if($path==='/__central/login') {
 define('AUTH_USE_SHARED_LOGIN',true); define('AUTH_UI_ASSET_URL','/assets/auth');
 define('AUTH_IDENTITY_LOGIN_URL','/__central/identity'); define('AUTH_IDENTITY_LOGIN_METHOD','POST');
 define('AUTH_IDENTITY_LOGIN_FIELDS',['intent'=>'begin']); require APP_ROOT.'/standalone-auth-package/ui/login.php'; return true;
}
if($path==='/__central/protected') {
 $user=medical_browser_user(static fn():array=>$runtime);
 http_response_code($user?200:401); header('Content-Type: application/json');
 echo json_encode($user?['id'=>(int)$user['id'],'role'=>$user['role']]:['denied'=>true]); return true;
}
http_response_code(404); return true;
