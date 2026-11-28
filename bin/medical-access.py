"""Confirm approved existing links and grant only those accounts, then test cPanel SDK."""
import base64,json
from pathlib import Path
from importlib.util import spec_from_file_location,module_from_spec
spec=spec_from_file_location('registration',Path(__file__).with_name('register-medical-identity.py'));m=module_from_spec(spec);spec.loader.exec_module(m)
WITNESS=r'''<?php
define('APP_ROOT','/home/dygiphyc/apps.dygiphy.com.au/medical-results');$_SERVER['HTTP_HOST']='apps.dygiphy.com.au';require APP_ROOT.'/config/config.php';require APP_ROOT.'/includes/auth-init.php';
$db=StandaloneAuth\Core\Database::getConnection();$root='/home/dygiphyc/.medical-results-identity';$input=json_decode(file_get_contents($root.'/approved-links.json'),true,16,JSON_THROW_ON_ERROR);
$q=$db->prepare('SELECT u.id,u.role,u.is_active FROM medical_identity_links l JOIN admin_users u ON u.id=l.admin_user_id WHERE l.issuer=? AND l.subject=?');
foreach($input['links'] as $l){$q->execute([$input['issuer'],$l['subject']]);$row=$q->fetch(PDO::FETCH_ASSOC);if(!$row||(int)$row['id']!==$l['id']||$row['role']!==$l['role']||(int)$row['is_active']!==1)throw new RuntimeException('Link witness failed.');}
$baseline=json_decode(file_get_contents('/home/dygiphyc/.medical-results-rollout/20261127T034240Z-c0daf03b/receipt.json'),true,16,JSON_THROW_ON_ERROR)['witnesses'];
foreach(['blood_tests','test_results','ai_analyses'] as $t){$rows=$db->query('SELECT * FROM '.$t.' ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);if(['rows'=>count($rows),'sha256'=>hash('sha256',json_encode($rows,JSON_THROW_ON_ERROR))]!==$baseline[$t])throw new RuntimeException('Medical baseline changed; reconcile.');}
if(!defined('MEDICAL_IDENTITY_CONFIG')||(int)$db->query('select count(*) from admin_users')->fetchColumn()!==2)throw new RuntimeException('Runtime witness failed.');
$input['app_links_verified']=true;$input['medical_baseline_preserved']=true;echo json_encode($input);
'''
GRANT=r"""
import base64,fcntl,hashlib,json,os,sqlite3,subprocess
from pathlib import Path
os.umask(0o077);root=Path('/var/lib/dyg-identity');app=root/'management/medical-results'
lock=(root/'management/app-registration.lock').open('a');fcntl.flock(lock,fcntl.LOCK_EX)
input=json.loads(base64.b64decode('WITNESS_BASE64'));assert input['app_links_verified'] and input['medical_baseline_preserved']
approved=json.loads((app/'approved-links.json').read_text());assert input['links']==approved['links'] and input['owner']==approved['owner']
receipt=app/'access-receipt.json';assert not receipt.exists()
for path,name in [(root/'authority/ledger.sqlite','ledger-before-access.sqlite'),(root/'matrix-runtime/assignments/access.sqlite','assignments-before-access.sqlite')]:
 with sqlite3.connect(path.as_uri()+'?mode=ro',uri=True) as db,sqlite3.connect(app/name) as backup:db.backup(backup);assert backup.execute('PRAGMA integrity_check').fetchone()[0]=='ok'
code=r'''
require '/code/management/bootstrap.php';
$c=(managementRuntime())['config'];$p=Dygiphy\Identity\PocketDirectory::isolatedStatus($c['status_socket']);
$authority=new Dygiphy\Identity\GrantAuthority($c['ledger'],$c['control'],$c['lock']);
$db=new PDO('sqlite:'.$c['assignments'],null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);$a=new Dygiphy\Identity\AccessAssignments($db);
$input=json_decode(base64_decode('WITNESS_BASE64'),true,16,JSON_THROW_ON_ERROR);
$ledger=new PDO('sqlite:'.$c['ledger']);$before=$ledger->query("SELECT * FROM identity_grants WHERE client<>'medical-results' ORDER BY client,subject")->fetchAll(PDO::FETCH_ASSOC);
$other=$db->query("SELECT * FROM access_assignments WHERE client<>'medical-results' ORDER BY client,subject")->fetchAll(PDO::FETCH_ASSOC);
foreach($input['links'] as $l){if($a->cell('medical-results',$l['subject'])!==null||$authority->readCurrent('medical-results',$l['subject'],$p->enabled(...))!==null)throw new RuntimeException('Existing access needs inspection.');}
$ops=[];foreach($input['links'] as $l){$op=bin2hex(random_bytes(16));$authority->grant('medical-results',$l['subject'],$p->enabled(...));$version=$authority->readCurrent('medical-results',$l['subject'],$p->enabled(...));if(!is_string($version))throw new RuntimeException('Grant readback failed.');$a->begin($op,'medical-results',$l['subject'],$l['role'],0,$input['owner'],['super_admin','readonly']);$a->finish($op,true);$a->report('medical-results',$l['subject'],['linked'=>true,'active'=>true,'role'=>$l['role'],'revision'=>hash('sha256',json_encode($l))]);$ops[]=$op;}
if($before!==$ledger->query("SELECT * FROM identity_grants WHERE client<>'medical-results' ORDER BY client,subject")->fetchAll(PDO::FETCH_ASSOC)||$other!==$db->query("SELECT * FROM access_assignments WHERE client<>'medical-results' ORDER BY client,subject")->fetchAll(PDO::FETCH_ASSOC))throw new RuntimeException('Sibling drift; inspect.');
echo json_encode(['approved_grants'=>2,'confirmed_assignments'=>2,'sibling_access_preserved'=>true,'operations'=>$ops,'app_links_and_medical_baseline_verified'=>true]);
'''
r=subprocess.run(['docker','exec','-i','dyg-identity-management','php','-r',code],capture_output=True,timeout=30)
assert r.returncode==0,'Inspect access state before retry.'
value=json.loads(r.stdout);receipt.write_text(json.dumps(value));print(json.dumps(value))
"""
SDK=r'''<?php
require '/home/dygiphyc/apps.dygiphy.com.au/medical-results/standalone-auth-package/src/autoload.php';$root='/home/dygiphyc/.medical-results-identity';$s=json_decode(file_get_contents($root.'/settings.json'),true,16,JSON_THROW_ON_ERROR);$links=json_decode(file_get_contents($root.'/approved-links.json'),true);
$r=new Dygiphy\Auth\Identity\GrantReader('https://identity-grants.dygiphy.com.au/v1/grants/check','medical-results',$links['issuer'],$s['entitlement_key'],null,$s['entitlement_client_cert'],$s['entitlement_client_key']);$checks=[];
foreach($links['links'] as $l){$v=$r('medical-results',new Dygiphy\Auth\Identity\Subject($links['issuer'],$l['subject']));if(!is_string($v))throw new RuntimeException('Approved grant missing.');$checks[]=['native_id'=>$l['id'],'role'=>$l['role'],'fresh_grant'=>true];}
if($r('medical-results',new Dygiphy\Auth\Identity\Subject($links['issuer'],'00000000-0000-4000-8000-000000000001'))!==null)throw new RuntimeException('Unassigned denial failed.');
$record=['positive'=>$checks,'unassigned_denied'=>true,'mTLS_and_HMAC'=>true,'enabled'=>$s['enabled'],'checked_at'=>gmdate(DATE_ATOM)];file_put_contents($root.'/sdk-receipt.json',json_encode($record));chmod($root.'/sdk-receipt.json',0600);echo json_encode($record);
'''
if __name__=='__main__':
 witness=m.remote('dygiphy','/opt/alt/php84/usr/bin/php',WITNESS)
 print(m.remote('worddrift-pilot','sudo -n python3 -B -',GRANT.replace('WITNESS_BASE64',base64.b64encode(witness).decode())).decode())
 print(m.remote('dygiphy','/opt/alt/php84/usr/bin/php',SDK).decode())
