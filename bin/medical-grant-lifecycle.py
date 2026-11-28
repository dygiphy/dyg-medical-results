"""Bounded owner-only revoke/regrant acceptance; never changes roles or siblings."""
import argparse
from pathlib import Path
from importlib.util import spec_from_file_location,module_from_spec
spec=spec_from_file_location('registration',Path(__file__).with_name('register-medical-identity.py'));m=module_from_spec(spec);spec.loader.exec_module(m)
SOURCE=r"""
import fcntl,json,os,subprocess
from pathlib import Path
os.umask(0o077);root=Path('/var/lib/dyg-identity');app=root/'management/medical-results'
lock=(root/'management/app-registration.lock').open('a');fcntl.flock(lock,fcntl.LOCK_EX)
links=json.loads((app/'approved-links.json').read_text());owner=links['owner'];assert links['links'][0]['id']==2 and links['links'][0]['subject']==owner
phase='PHASE';receipt=app/'owner-lifecycle.json'
if phase=='revoke':assert not receipt.exists();record={'phase':'revoke-intent'}
else:record=json.loads(receipt.read_text());assert record['phase']=='revoked'
receipt.write_text(json.dumps(record))
code=r'''
require '/code/management/bootstrap.php';$c=managementRuntime()['config'];$status=Dygiphy\Identity\PocketDirectory::isolatedStatus($c['status_socket']);$a=new Dygiphy\Identity\GrantAuthority($c['ledger'],$c['control'],$c['lock']);
$owner='OWNER';$db=new PDO('sqlite:'.$c['ledger']);$q=$db->prepare("SELECT * FROM identity_grants WHERE NOT(client='medical-results' AND subject=?) ORDER BY client,subject");$q->execute([$owner]);$before=$q->fetchAll(PDO::FETCH_ASSOC);$v=$a->readCurrent('medical-results',$owner,$status->enabled(...));
if('PHASE'==='revoke'){if(!is_string($v))throw new RuntimeException('Missing owner grant.');$old=hash('sha256',$v);$a->revoke('medical-results',$owner);if($a->readCurrent('medical-results',$owner,$status->enabled(...))!==null)throw new RuntimeException('Revoke unconfirmed.');$out=['phase'=>'revoked','previous_version_sha256'=>$old];}
else{if($v!==null)throw new RuntimeException('Unexpected grant; do not replay.');$a->grant('medical-results',$owner,$status->enabled(...));$v=$a->readCurrent('medical-results',$owner,$status->enabled(...));if(!is_string($v))throw new RuntimeException('Regrant unconfirmed.');$out=['phase'=>'regranted','new_version_sha256'=>hash('sha256',$v)];}
$q->execute([$owner]);if($before!==$q->fetchAll(PDO::FETCH_ASSOC))throw new RuntimeException('Other grant drift.');$out['all_other_grants_preserved']=true;echo json_encode($out);
'''.replace('OWNER',owner)
r=subprocess.run(['docker','exec','dyg-identity-management','php','-r',code],capture_output=True,timeout=30);assert r.returncode==0,'Inspect lifecycle state; never replay uncertain operation.'
out=json.loads(r.stdout)
if phase=='regrant':assert out['new_version_sha256']!=record['previous_version_sha256'];out['previous_version_sha256']=record['previous_version_sha256']
receipt.write_text(json.dumps(out));print(json.dumps(out))
"""
if __name__=='__main__':
 parser=argparse.ArgumentParser();parser.add_argument('phase',choices=['revoke','regrant']);args=parser.parse_args()
 print(m.remote('worddrift-pilot','sudo -n python3 -B -',SOURCE.replace('PHASE',args.phase)).decode())
