<?php
/** App-only private recovery copy. Run over SSH; never place under the document root. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
umask(0077);
$app='/home/dygiphyc/apps.dygiphy.com.au/medical-results';
$root='/home/dygiphyc/.medical-results-rollout';
if(realpath($app)!==$app || is_link($app)){throw new RuntimeException('Unexpected app root.');}
if(!is_dir($root) && !mkdir($root,0700)){throw new RuntimeException('Private recovery root unavailable.');}
if(realpath($root)!==$root || is_link($root) || (fileperms($root)&0077)!==0){throw new RuntimeException('Unsafe recovery root.');}
$lock=fopen($root.'/release.lock','c');
if(!$lock || !flock($lock,LOCK_EX|LOCK_NB)){throw new RuntimeException('Another Medical Results operation is active.');}
$tag=gmdate('Ymd\THis\Z').'-'.bin2hex(random_bytes(4));
$dir=$root.'/'.$tag;
if(!mkdir($dir,0700)){throw new RuntimeException('Recovery directory unavailable.');}
require $app.'/config/config.php';
$db=new PDO('mysql:host='.DB_HOST.';port='.DB_PORT.';dbname='.DB_NAME.';charset=utf8mb4',DB_USER,DB_PASS,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$engines=$db->query('SELECT TABLE_NAME,ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()')->fetchAll(PDO::FETCH_KEY_PAIR);
if(count($engines)!==7 || array_diff($engines,['InnoDB'])){throw new RuntimeException('Reconcile current tables/transaction support first.');}
foreach(['ROUTINES','EVENTS'] as $kind){$schema=$kind==='ROUTINES'?'ROUTINE_SCHEMA':'EVENT_SCHEMA';$q=$db->prepare('SELECT COUNT(*) FROM information_schema.'.$kind.' WHERE '.$schema.'=?');$q->execute([DB_NAME]);if((int)$q->fetchColumn()!==0){throw new RuntimeException('Stored programs need an explicit recovery manifest.');}}
function witness(PDO $db): array {
 $result=['accounts'=>$db->query('SELECT id,role,is_active FROM admin_users ORDER BY id')->fetchAll()];
 foreach(['blood_tests','test_results','ai_analyses'] as $t){$result[$t]=['rows'=>(int)$db->query('SELECT COUNT(*) FROM '.$t)->fetchColumn(),'sha256'=>hash('sha256',json_encode($db->query('SELECT * FROM '.$t.' ORDER BY id')->fetchAll(),JSON_THROW_ON_ERROR))];}
 return $result;
}
$before=witness($db);
function runPrivate(array $command,string $output,string $error): void {
 $p=proc_open($command,[0=>['file','/dev/null','r'],1=>['file',$output,'w'],2=>['file',$error,'w']],$pipes);
 if(!is_resource($p) || proc_close($p)!==0){throw new RuntimeException('Private recovery command failed; inspect its protected diagnostics.');}
 chmod($output,0600);chmod($error,0600);
}
function option(string $s): string{return '"'.str_replace(["\\","\"","\n","\r"],["\\\\","\\\"","\\n","\\r"],$s).'"';}
$cnf=$dir.'/mysql.private.cnf';
file_put_contents($cnf,"[client]\nhost=".option(DB_HOST)."\nport=".DB_PORT."\nuser=".option(DB_USER)."\npassword=".option(DB_PASS)."\n");chmod($cnf,0600);
try {
 runPrivate(['/usr/bin/mysqldump','--defaults-extra-file='.$cnf,'--single-transaction','--skip-lock-tables','--quick','--hex-blob','--default-character-set=utf8mb4',DB_NAME],$dir.'/database.sql',$dir.'/database.stderr');
} finally {unlink($cnf);}
$dump=file_get_contents($dir.'/database.sql');
if(!is_string($dump) || !str_contains($dump,'-- Dump completed') || substr_count($dump,'CREATE TABLE `')!==7){throw new RuntimeException('Incomplete database recovery copy.');}
runPrivate(['/usr/bin/tar','-czf',$dir.'/source.tar.gz','-C',dirname($app),'medical-results'],$dir.'/archive.stdout',$dir.'/archive.stderr');
runPrivate(['/usr/bin/tar','-tzf',$dir.'/source.tar.gz'],$dir.'/archive.inventory',$dir.'/verify.stderr');
$after=witness($db);
if($before!==$after){throw new RuntimeException('Medical ownership/data changed during backup; reconcile before release.');}
$source=[];
foreach(['.htaccess','login.php','logout.php','includes/auth-init.php','includes/require-auth.php','config/config.php'] as $f){$source[$f]=hash_file('sha256',$app.'/'.$f);}
$receipt=['app'=>'medical-results','created_at'=>gmdate(DATE_ATOM),'database_tables'=>count($engines),'all_tables_innodb'=>true,
 'data_and_account_witnesses_unchanged_during_copy'=>true,'witnesses'=>$before,'source_hashes'=>$source,
 'source_archive_sha256'=>hash_file('sha256',$dir.'/source.tar.gz'),'database_sha256'=>hash_file('sha256',$dir.'/database.sql'),
 'source_archive_entries'=>count(file($dir.'/archive.inventory')),'source_archive_verified'=>true,'database_dump_complete'=>true,
 'actual_database_restore_rehearsed'=>false,'runtime_changed'=>false,'data_left_server'=>false];
file_put_contents($dir.'/receipt.json',json_encode($receipt,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));chmod($dir.'/receipt.json',0600);
echo json_encode(['recovery_directory'=>$dir,'receipt_sha256'=>hash_file('sha256',$dir.'/receipt.json'),
 'source_archive_verified'=>true,'database_dump_complete'=>true,'tables'=>7,'account_count'=>count($before['accounts']),
 'ownership_unchanged'=>true,'runtime_changed'=>false,'data_left_server'=>false,'actual_restore_rehearsed'=>false],JSON_THROW_ON_ERROR),PHP_EOL;
