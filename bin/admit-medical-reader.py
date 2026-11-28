"""Add this registered client to the private reader/operator; preserve every sibling."""
from pathlib import Path
from importlib.util import spec_from_file_location,module_from_spec
spec=spec_from_file_location('registration',Path(__file__).with_name('register-medical-identity.py'));m=module_from_spec(spec);spec.loader.exec_module(m)
SOURCE=r'''
import fcntl,hashlib,json,os,subprocess
from pathlib import Path
os.umask(0o077);root=Path('/var/lib/dyg-identity');app=root/'management/medical-results'
lock=(root/'management/app-registration.lock').open('a');fcntl.flock(lock,fcntl.LOCK_EX)
receipt=app/'reader-admission.json';assert not receipt.exists()
settings=json.loads((app/'registration.json').read_text())['settings'];assert settings['enabled'] is False
plans=[(Path('/opt/dyg-identity/wish-reader-v1/config/reader.php'),"$cfg['clients']['medical-results']=['issuer'=>'https://login.dygiphy.com.au','key'=>hex2bin('"+settings['entitlement_key']+"')];"),(root/'management/operator.php',"$cfg['permitted_clients'][]='medical-results';")]
records=[]
image=json.loads(subprocess.check_output(['docker','inspect','dyg-identity-management']))[0]['Image']
for path,addition in plans:
 assert path.resolve(strict=True)==path and b'medical-results' not in path.read_bytes()
 old=path.with_name(path.name+'.before-medical');candidate=path.with_name(path.name+'.medical-pending')
 assert not old.exists() and not candidate.exists()
 data=path.read_bytes();stat=path.stat();old.write_bytes(data)
 candidate.write_text("<?php $cfg=require __DIR__ . '/"+old.name+"'; "+addition+" return $cfg;\n")
 for file in [old,candidate]:os.chown(file,stat.st_uid,stat.st_gid);file.chmod(stat.st_mode&0o777)
 base=['docker','run','--rm','--pull=never','--network=none','--read-only','--cap-drop=ALL','--log-driver=none','--user='+str(stat.st_uid)+':'+str(stat.st_gid),'--mount','type=bind,src='+str(path.parent)+',dst=/m,readonly','--entrypoint=php',image]
 code="$a=require '/m/"+old.name+"';$b=require '/m/"+candidate.name+"';"
 if path.name=='reader.php':code+="if(!isset($b['clients']['medical-results']))exit(1);unset($b['clients']['medical-results']);"
 else:code+="if(array_pop($b['permitted_clients'])!=='medical-results')exit(1);"
 code+="if($a!==$b)exit(2);echo 'preserved';"
 r=subprocess.run(base+['-r',code],capture_output=True,timeout=20)
 assert r.returncode==0 and r.stdout==b'preserved','Candidate evaluation failed; no settings replaced.'
 if path.name=='operator.php':
  # Authority mounts this file alone: flatten includes into the protected export.
  r=subprocess.run(base+['-r',"$c=require '/m/"+candidate.name+"';echo '<?php return '.var_export($c,true).';';"],capture_output=True,timeout=20)
  assert r.returncode==0 and r.stdout.startswith(b'<?php return ')
  candidate.write_bytes(r.stdout)
 records.append({'path':str(path),'before_sha256':hashlib.sha256(data).hexdigest(),'after_sha256':hashlib.sha256(candidate.read_bytes()).hexdigest(),'backup':str(old)})
for path,_ in plans:path.with_name(path.name+'.medical-pending').replace(path)
receipt.write_text(json.dumps({'changes':records,'sibling_configuration_preserved':True,'no_grants_or_roles_changed':True}))
print(json.dumps({'reader_and_operator_admitted':True,'sibling_configuration_preserved':True,'no_grants_changed':True}))
'''
if __name__=='__main__':print(m.remote('worddrift-pilot','sudo -n python3 -B -',SOURCE).decode())
