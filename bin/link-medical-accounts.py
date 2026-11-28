"""Apply Wade's explicit existing-account mapping; no email matching or provisioning."""
import base64,json
from pathlib import Path
from importlib.util import spec_from_file_location,module_from_spec
spec=spec_from_file_location('registration',Path(__file__).with_name('register-medical-identity.py'));m=module_from_spec(spec);spec.loader.exec_module(m)
IDENTITIES=r'''
import importlib.util,json,os,subprocess
from pathlib import Path
root=Path('/var/lib/dyg-identity')
cfg=json.loads(subprocess.check_output(['docker','exec','dyg-identity-management','php','-r',"$c=require getenv('DYGI_MANAGEMENT_CONFIG');echo json_encode(['owner'=>$c['owner']]);"]))
p=json.loads(subprocess.check_output(['docker','inspect','dyg-identity-pocket-1']))[0]
spec=importlib.util.spec_from_file_location('native','/opt/dyg-identity/management-v1/deploy/techroom/management-native.py');n=importlib.util.module_from_spec(spec);spec.loader.exec_module(n)
with Path('/proc/'+str(p['State']['Pid'])+'/ns/net').open('rb') as ns:os.setns(ns.fileno(),os.CLONE_NEWNET)
users=n.request('GET','/api/users?pagination%5Blimit%5D=100')['data']
owner=[u for u in users if u['id']==cfg['owner'] and not u['disabled']]
catherine=[u for u in users if u['firstName'].casefold()=='catherine' and u['lastName'].casefold()=='ashley' and not u['disabled']]
assert len(owner)==len(catherine)==1 and owner[0]['id']!=catherine[0]['id']
value={'issuer':'https://login.dygiphy.com.au','owner':cfg['owner'],'links':[{'id':2,'role':'super_admin','subject':owner[0]['id']},{'id':3,'role':'readonly','subject':catherine[0]['id']}],'approval':'Wade confirmed ID 2 is Wade and ID 3 is Catherine Ashley, 2026-11-28'}
file=root/'management/medical-results/approved-links.json';assert not file.exists();file.write_text(json.dumps(value));file.chmod(0o600);print(json.dumps(value))
'''
LINK=r'''<?php
umask(0077);
try {
define('APP_ROOT','/home/dygiphyc/apps.dygiphy.com.au/medical-results');$_SERVER['HTTP_HOST']='apps.dygiphy.com.au';
require APP_ROOT.'/config/config.php';require APP_ROOT.'/includes/auth-init.php';
$db=StandaloneAuth\Core\Database::getConnection();$root='/home/dygiphyc/.medical-results-identity';
$input=json_decode(base64_decode('LINK_BASE64'),true,16,JSON_THROW_ON_ERROR);
if(defined('MEDICAL_IDENTITY_CONFIG') || file_exists($root.'/links-receipt.json'))throw new RuntimeException('Inspect prior links/config.');
function witness(PDO $db):array{$out=[];foreach(['admin_users','blood_tests','test_results','ai_analyses'] as $t){$rows=$db->query('SELECT * FROM '.$t.' ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);$out[$t]=['rows'=>count($rows),'sha256'=>hash('sha256',json_encode($rows,JSON_THROW_ON_ERROR))];}return $out;}
$before=witness($db);
$accounts=$db->query('SELECT id,role,is_active FROM admin_users ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
if(count($accounts)!==2 || (int)$db->query('SELECT count(*) FROM medical_identity_links')->fetchColumn()!==0)throw new RuntimeException('Account/link count changed.');
foreach($input['links'] as $link){$found=array_values(array_filter($accounts,fn($a)=>(int)$a['id']===$link['id'] && $a['role']===$link['role'] && (int)$a['is_active']===1));if(count($found)!==1)throw new RuntimeException('Native account changed.');}
file_put_contents($root.'/approved-links.json',json_encode($input,JSON_THROW_ON_ERROR));chmod($root.'/approved-links.json',0600);
$db->beginTransaction();
try{$q=$db->prepare('INSERT INTO medical_identity_links (issuer,subject,admin_user_id) VALUES (?,?,?)');foreach($input['links'] as $link)$q->execute([$input['issuer'],$link['subject'],$link['id']]);if(witness($db)!==$before)throw new RuntimeException('Account/data changed.');$db->commit();}catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
$path=APP_ROOT.'/config/config.php';$bytes=file_get_contents($path);$backup=$root.'/config.before-identity.php';if(file_exists($backup))throw new RuntimeException('Prior config backup.');file_put_contents($backup,$bytes);chmod($backup,0600);
$code=(str_ends_with(rtrim($bytes),'?>')?"\n<?php\n":"\n")."// Medical Results app-only private Identity configuration.\ndefine('MEDICAL_IDENTITY_CONFIG', '/home/dygiphyc/.medical-results-identity/settings.json');\n";
$candidate=$path.'.medical-pending';file_put_contents($candidate,$bytes.$code);chmod($candidate,fileperms($path)&0777);
token_get_all(file_get_contents($candidate),TOKEN_PARSE);
if(file_get_contents($path)!==$bytes)throw new RuntimeException('Concurrent configuration edit.');rename($candidate,$path);
$record=['links'=>2,'native_accounts_and_data_preserved'=>$before===witness($db),'witness'=>$before,'configuration_before_sha256'=>hash('sha256',$bytes),'configuration_after_sha256'=>hash_file('sha256',$path),'login_enabled'=>false,'provisioning_enabled'=>false];
file_put_contents($root.'/links-receipt.json',json_encode($record,JSON_THROW_ON_ERROR));chmod($root.'/links-receipt.json',0600);
unset($record['witness']);echo json_encode($record),PHP_EOL;
}catch(Throwable $e){echo json_encode(['error_type'=>get_class($e),'line'=>$e->getLine(),'inspect_private_state_before_retry'=>true]);exit(1);}
'''
if __name__=='__main__':
 identities=json.loads(m.remote('worddrift-pilot','sudo -n python3 -B -',IDENTITIES))
 print(m.remote('dygiphy','/opt/alt/php84/usr/bin/php',LINK.replace('LINK_BASE64',base64.b64encode(json.dumps(identities).encode()).decode())).decode())
