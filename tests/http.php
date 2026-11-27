<?php
/** Actual HTTP entry-point acceptance with synthetic accounts and a non-network provider substitute. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__).'/config/config.php';
if(!preg_match('/^medical_auth_test_[a-f0-9]{12}$/D',DB_NAME)){throw new RuntimeException('Disposable DB required.');}
$db=new PDO('mysql:host=127.0.0.1;dbname='.DB_NAME,'root','',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec('CREATE TABLE IF NOT EXISTS fixture_grants (id INT PRIMARY KEY, version VARCHAR(32)) ENGINE=InnoDB');
$db->exec("REPLACE INTO fixture_grants VALUES (1,'grant-a')");
$db->exec("REPLACE INTO medical_identity_links VALUES ('https://login.fixture.invalid','subject-fixture',3)");
$accountBaseline=$db->query('SELECT id,role,is_active FROM admin_users ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
$count=0;
function check(bool $ok,string $why):void {global $count; if(!$ok){throw new RuntimeException($why);} $count++;}
$jar=[];
function request(string $path,?array $post=null,array $headers=[]):array {
 global $jar;
 $ch=curl_init('http://127.0.0.1:18764'.$path); $raw='';
 $options=[CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROXY=>'',CURLOPT_HTTPHEADER=>$headers,
 CURLOPT_COOKIE=>implode('; ',array_map(static fn($k,$v)=>$k.'='.$v,array_keys($jar),$jar)),
 CURLOPT_HEADERFUNCTION=>static function($ch,$line) use(&$jar,&$raw):int {
  $raw.=$line;
  if(preg_match('/^Set-Cookie: ([^=]+)=([^;]*)/i',$line,$m)){if($m[2]===''||$m[2]==='deleted'){unset($jar[$m[1]]);}else{$jar[$m[1]]=urldecode($m[2]);}}
  return strlen($line);
 }];
 if($post!==null){$options[CURLOPT_POST]=true;$options[CURLOPT_POSTFIELDS]=http_build_query($post);}
 curl_setopt_array($ch,$options);$body=curl_exec($ch); if($body===false){throw new RuntimeException(curl_error($ch));}
 return [curl_getinfo($ch,CURLINFO_RESPONSE_CODE),$body,$raw];
}
function csrf(string $page):string {preg_match('/name="csrf_token" value="([^"]+)"/',$page,$m);return $m[1]??'';}
function native(string $username,bool $remember=false):void {
 $r=request('/login.php');$r=request('/login.php',['username'=>$username,'password'=>'Synthetic-password-123','csrf_token'=>csrf($r[1])]+($remember?['remember_me'=>'1']:[]));check($r[0]===302,'Native HTTP login');
}
$r=request('/index.php');check($r[0]===302,'Anonymous SPA redirects');
$r=request('/api/blood-tests.php',null,['Accept: application/json']);check($r[0]===401,'Anonymous API denied');
check(request('/api/users.php')[0]===401,'Anonymous user API keeps JSON denial without Accept header');
foreach(['/config/config.php','/includes/identity.php','/standalone-auth-package/src/autoload.php','/tests/router.php'] as $p){check(request($p)[0]===403,'Private path blocked by fixture router');}
native('member',true);check(isset($jar['healthvault_remember']),'Native checked cookie');
check(request('/index.php')[0]===200,'User entry-point SPA renders');
$r=request('/api/blood-tests.php');$data=json_decode($r[1],true)['data'];check(count($data)===1&&(int)$data[0]['id']===3,'HTTP API returns only own records');
$r=request('/api/users.php');check($r[0]===403,'Readonly cannot administer users');
$r=request('/api/blood-tests.php?id=2');check($r[0]===404,'Cross-account HTTP object access denied');
unset($jar['ADMIN_SESSION']);check(request('/index.php')[0]===200,'Native cookie restores lost PHP session');
check(request('/logout.php')[0]===302,'Logout works');check(request('/api/blood-tests.php',null,['Accept: application/json'])[0]===401,'Logout removes access');
$jar=[];native('owner');check(!isset($jar['healthvault_remember']),'Unchecked native no persistent credential');check(request('/api/users.php')[0]===200,'Super admin keeps administration');request('/logout.php');$jar=[];
$r=request('/forgot-password.php');$r=request('/forgot-password.php',['email'=>'unknown@fixture.invalid','csrf_token'=>csrf($r[1])]);check($r[0]===200&&str_contains($r[1],"If that address is registered"),'Generic recovery response; no mail');
$token=bin2hex(random_bytes(32));$db->prepare('UPDATE admin_users SET password_reset_token=?,password_reset_expires=DATE_ADD(UTC_TIMESTAMP(),INTERVAL 1 HOUR) WHERE id=3')->execute([$token]);
$r=request('/reset-password.php?token='.$token);$r=request('/reset-password.php',['token'=>$token,'csrf_token'=>csrf($r[1]),'password'=>'Synthetic-password-123','password_confirm'=>'Synthetic-password-123']);check($r[0]===200&&str_contains($r[1],'Your password has been updated'),'Actual reset form accepts outstanding token');
function central(bool $remember):array {
 global $jar;$jar=[];$r=request('/__central/login');check(str_contains($r[1],'Continue with Dygiphy'),'Shared chooser renders');
 $r=request('/__central/identity',['intent'=>'begin','csrf_token'=>csrf($r[1]),'remember_me'=>$remember?'1':'0']);
 check($r[0]===303,'Protected launch');preg_match('/^Location: (.+)\r?$/mi',$r[2],$m);parse_str(parse_url(trim($m[1]),PHP_URL_QUERY),$q);
 check($q['code_challenge_method']==='S256'&&$q['response_mode']==='form_post','PKCE and body callback');
 $r=request('/__central/identity',['state'=>$q['state'],'code'=>'fixture-code']);check($r[0]===303,'Signed synthetic callback through real app handler');
 $r=request('/__central/protected');check($r[0]===200&&json_decode($r[1],true)===['id'=>3,'role'=>'readonly'],'Every first/repeated central callback maps to original member ID 3');
 return $q;
}
$jar=[];
$r=request('/__central/login');
check(request('/__central/identity',['intent'=>'begin','csrf_token'=>'invalid','remember_me'=>'0'])[0]===400,'Bad central CSRF denied');
$r=request('/__central/login');
check(request('/__central/identity',['intent'=>'begin','csrf_token'=>csrf($r[1]),'remember_me'=>'99'])[0]===400,'Non-boolean central persistence denied');
$r=request('/__central/login');
check(request('/__central/identity',['intent'=>'begin','csrf_token'=>csrf($r[1])])[0]===400,'Missing central persistence choice denied');
$q=central(false);check(!isset($jar['healthvault_identity_remember']),'Unchecked central cookie absent');
$r=request('/__central/protected');check($r[0]===200&&json_decode($r[1],true)===['id'=>3,'role'=>'readonly'],'Central HTTP resolver preserves existing account and role');
$recordCount=$db->query('SELECT COUNT(*) FROM blood_tests')->fetchColumn();
check(request('/api/blood-tests.php',[],['X-Requested-With: XMLHttpRequest'])[0]===401,'Disabled central runtime blocks actual app mutation before native fallback');
check($db->query('SELECT COUNT(*) FROM blood_tests')->fetchColumn()===$recordCount,'Denied app mutation preserves records');
native('owner');check(request('/api/users.php')[0]===200,'Explicit native administrator fallback works after flag-off denial');request('/logout.php');
check(request('/__central/identity',['state'=>$q['state'],'code'=>'fixture-code'])[0]===400,'Callback replay rejected');
$db->exec("UPDATE fixture_grants SET version='grant-b' WHERE id=1");central(true);check(isset($jar['healthvault_identity_remember']),'Checked central cookie issued');
$db->exec("UPDATE fixture_grants SET version='outage' WHERE id=1");check(request('/__central/protected')[0]===503,'Outage blocks current request');
$db->exec("UPDATE fixture_grants SET version='grant-b' WHERE id=1");check(request('/__central/protected')[0]===200,'Outage recovery retains session');
unset($jar['ADMIN_SESSION']);check(request('/__central/protected')[0]===200,'Central remember restores lost PHP/native session');
$db->exec("UPDATE fixture_grants SET version='grant-c' WHERE id=1");check(request('/__central/protected')[0]===401,'Regrant denies previous credential');
$db->exec("UPDATE fixture_grants SET version='grant-d' WHERE id=1");central(true);request('/logout.php');check(request('/__central/protected')[0]===401,'Central logout removes access');
foreach(['/assets/auth/css/sign-in.css','/assets/auth/js/identity-option.js','/assets/auth/identity/dygiphy-monogram.svg'] as $p){check(request($p)[0]===200,'Shared assets load');}
check($db->query('SELECT id,role,is_active FROM admin_users ORDER BY id')->fetchAll(PDO::FETCH_ASSOC)===$accountBaseline,'First and repeated central logins preserve original IDs, roles and active state');
check((int)$db->query('SELECT COUNT(*) FROM admin_users')->fetchColumn()===2,'No duplicate accounts created by repeated central sign-in');
echo "$count Medical Results HTTP checks passed.\n";
