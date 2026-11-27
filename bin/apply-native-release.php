<?php
/** Apply the exact reviewed native-capable release; central login remains disabled. SSH/CLI only. */
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
umask(0077);
$root='/home/dygiphyc/.medical-results-rollout/20261127T034240Z-c0daf03b';
$app='/home/dygiphyc/apps.dygiphy.com.au/medical-results';$stage=$root.'/stage';
if(realpath($root)!==$root || realpath($app)!==$app || (fileperms($root)&0077)!==0){throw new RuntimeException('Unexpected release roots.');}
$lock=fopen(dirname($root).'/release.lock','c');if(!$lock || !flock($lock,LOCK_EX|LOCK_NB)){throw new RuntimeException('App release already active.');}
if(file_exists($root.'/apply-receipt.json')){throw new RuntimeException('Inspect recorded apply result before another operation.');}
$recovery=json_decode(file_get_contents($root.'/receipt.json'),true,32,JSON_THROW_ON_ERROR);
$staged=json_decode(file_get_contents($root.'/stage-receipt.json'),true,16,JSON_THROW_ON_ERROR);
if(empty($recovery['source_restore_rehearsed']) || empty($staged['hashes_verified'])){throw new RuntimeException('Recovery or stage verification missing.');}
$expected=[];
foreach(file($root.'/payload.sha256',FILE_IGNORE_NEW_LINES) as $line){$name=substr($line,66);if(preg_match('~(^|/)\.\.(/|$)~',$name) || str_starts_with($name,'/')){throw new RuntimeException('Unsafe payload path.');}$expected[$name]=substr($line,0,64);if(hash_file('sha256',$stage.'/'.$name)!==$expected[$name]){throw new RuntimeException('Payload hash mismatch.');}}
if(count($expected)!==97){throw new RuntimeException('Unexpected payload.');}
foreach($recovery['source_hashes'] as $name=>$hash){if(hash_file('sha256',$app.'/'.$name)!==$hash){throw new RuntimeException('Live source changed; reconcile first.');}}
define('APP_ROOT',$stage);require $app.'/config/config.php';
if(defined('MEDICAL_IDENTITY_CONFIG')){throw new RuntimeException('Inspect newly configured Identity before applying.');}
require $stage.'/standalone-auth-package/src/autoload.php';
\StandaloneAuth\Core\Database::init(['host'=>DB_HOST,'port'=>DB_PORT,'database'=>DB_NAME,'username'=>DB_USER,'password'=>DB_PASS,'charset'=>DB_CHARSET,'options'=>[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]]);
$db=\StandaloneAuth\Core\Database::getConnection();
function medicalReleaseWitness(PDO $db): array {
 $r=['accounts'=>$db->query('SELECT id,role,is_active FROM admin_users ORDER BY id')->fetchAll()];
 foreach(['admin_users','blood_tests','test_results','ai_analyses'] as $t){$r[$t]=['rows'=>(int)$db->query('SELECT COUNT(*) FROM '.$t)->fetchColumn(),'sha256'=>hash('sha256',json_encode($db->query('SELECT * FROM '.$t.' ORDER BY id')->fetchAll(),JSON_THROW_ON_ERROR))];}
 return $r;
}
function medicalReleaseWrite(string $path,string $bytes,int $mode=0644): void {
 $tmp=$path.'.medical-release-'.bin2hex(random_bytes(5));
 if(file_put_contents($tmp,$bytes,LOCK_EX)===false){throw new RuntimeException('Release write unavailable.');}chmod($tmp,$mode);
 if(!rename($tmp,$path)){throw new RuntimeException('Release replacement unavailable.');}
}
$before=medicalReleaseWitness($db);$original=[];$changed=$root.'/changed-files';
if(!mkdir($changed,0700)){throw new RuntimeException('Inspect prior changed-file recovery state.');}
foreach($expected as $name=>$hash){
 $target=$app.'/'.$name;$parent=dirname($target);
 if(is_dir($parent) && !str_starts_with(realpath($parent).'/', $app.'/')){throw new RuntimeException('Payload parent escaped app root.');}
 if(is_link($target)){throw new RuntimeException('Payload target is a symlink.');}
 $original[$name]=is_file($target);
 if($original[$name]){if(!is_dir(dirname($changed.'/'.$name))){mkdir(dirname($changed.'/'.$name),0700,true);}copy($target,$changed.'/'.$name);chmod($changed.'/'.$name,0600);}
}
file_put_contents($root.'/changed-file-map.json',json_encode($original,JSON_THROW_ON_ERROR));
$oldHtaccess=file_get_contents($app.'/.htaccess');$applied=[];$success=false;$failure=null;$started=microtime(true);
try {
 // Block only this application's requests while package/wrappers are switched.
 medicalReleaseWrite($app.'/.htaccess',"<IfModule mod_rewrite.c>\nRewriteEngine On\nRewriteRule ^ - [R=503,L]\n</IfModule>\n".$oldHtaccess);
 $ch=curl_init('https://apps.dygiphy.com.au/medical-results/login.php');
 curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_TIMEOUT=>10,CURLOPT_PROXY=>'',CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2]);curl_exec($ch);$code=curl_getinfo($ch,CURLINFO_RESPONSE_CODE);curl_close($ch);
 if($code!==503){throw new RuntimeException('App maintenance response was not verified.');}
 require $stage.'/includes/identity-schema.php';
 medical_install_identity_schema($db);medical_install_identity_schema($db);
 if(medicalReleaseWitness($db)!==$before){throw new RuntimeException('Account or medical data changed during additive migration.');}
 foreach($expected as $name=>$hash){if($name==='.htaccess'){continue;}$target=$app.'/'.$name;
  if(!is_dir(dirname($target))){mkdir(dirname($target),0755,true);}
  medicalReleaseWrite($target,file_get_contents($stage.'/'.$name));$applied[]=$name;
  if(hash_file('sha256',$target)!==$hash){throw new RuntimeException('Installed file hash mismatch.');}
 }
 medicalReleaseWrite($app.'/.htaccess',file_get_contents($stage.'/.htaccess'));$applied[]='.htaccess';
 // LiteSpeed may cache same-second maintenance rules. Force a distinct final mtime.
 touch($app.'/.htaccess',time()+1);
 if(medicalReleaseWitness($db)!==$before){throw new RuntimeException('Account or medical data changed during apply.');}
 $success=true;
} catch(Throwable $error){
 $failure=get_class($error);
 foreach(array_reverse($applied) as $name){if($name==='.htaccess'){continue;}$target=$app.'/'.$name;if($original[$name]){medicalReleaseWrite($target,file_get_contents($changed.'/'.$name));}elseif(is_file($target)){unlink($target);}}
 medicalReleaseWrite($app.'/.htaccess',$oldHtaccess);
}
$r=['applied'=>$success,'source_rolled_back'=>!$success,'failure_type'=>$failure,'files'=>count($expected),
 'duration_seconds'=>round(microtime(true)-$started,3),'central_enabled'=>false,'provisioning_enabled'=>false,
 'accounts_and_medical_data_unchanged'=>medicalReleaseWitness($db)===$before,'account_count'=>count($before['accounts']),
 'private_configuration_unchanged'=>hash_file('sha256',$app.'/config/config.php')===$recovery['source_hashes']['config/config.php'],
 'package_pin'=>'e33940fd1bb0c8cafa293fd00d54a63dbbe1d80b','runtime_commit'=>'063275ab9b041982dd45a2f074492edbb8157d79'];
file_put_contents($root.'/apply-receipt.json',json_encode($r,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));chmod($root.'/apply-receipt.json',0600);
echo json_encode($r,JSON_THROW_ON_ERROR),PHP_EOL;
if(!$success){exit(1);}
