"""App-scoped gateway registration and immutable certificate operation.

No proxy files, network memberships or shared process restarts are permitted.
"""
import argparse
from pathlib import Path
from importlib.util import spec_from_file_location,module_from_spec
spec=spec_from_file_location('registration',Path(__file__).with_name('register-medical-identity.py'));m=module_from_spec(spec);spec.loader.exec_module(m)
REGISTER=r'''
import copy,fcntl,hashlib,json,os,pwd,subprocess,sys
from pathlib import Path
os.umask(0o077);sys.path.insert(0,'/usr/local/lib/dyg-gateway')
from integration.factory import validate_configuration
from gateway.marker import CurrentPolicyMarker
from gateway.models import request_digest,parse_request
lock=Path('/var/lib/dyg-gateway/control/change.lock').open('r+');fcntl.flock(lock,fcntl.LOCK_EX|fcntl.LOCK_NB)
root=Path('/var/lib/dyg-identity-client-ca/medical-results');receipt=root/'gateway-registration.json'
assert not receipt.exists()
cfgpath=Path('/etc/dyg-gateway/manager.json');raw=cfgpath.read_bytes();cfg=json.loads(raw);validate_configuration(cfg)
assert 'medical-results' not in cfg['apps']
caller='dyg-gw-medical-results'
try:pwd.getpwnam(caller);raise AssertionError('Existing caller needs inspection.')
except KeyError:pass
before=copy.deepcopy(cfg)
subprocess.run(['/usr/sbin/useradd','--system','--no-create-home','--home-dir','/nonexistent','--shell','/usr/sbin/nologin',caller],check=True,capture_output=True)
user=pwd.getpwnam(caller);assert str(user.pw_uid) not in cfg['actors']
actions=['admit','inspect','remove','rollback','rotate']
cfg['apps']['medical-results']={'actions':actions,'routes':['check']}
cfg['actors'][str(user.pw_uid)]={'role':'app','app_id':'medical-results','actions':actions}
validate_configuration(cfg)
test=copy.deepcopy(cfg);del test['apps']['medical-results'];del test['actors'][str(user.pw_uid)];assert test==before
backup=root/'manager.before-registration.json';backup.write_bytes(raw)
sudo=Path('/etc/sudoers.d/dyg-gw-medical-results');assert not sudo.exists()
candidate=root/'sudoers.candidate';candidate.write_text(caller+' ALL=(root) NOPASSWD: NOSETENV: /usr/local/sbin/dyg-gateway-manage ""\n');candidate.chmod(0o440)
r=subprocess.run(['/usr/sbin/visudo','-cf',str(candidate)],capture_output=True,timeout=10);assert r.returncode==0
pending=cfgpath.with_name('manager.medical-pending.json');assert not pending.exists();pending.write_text(json.dumps(cfg,sort_keys=True,indent=2)+'\n');pending.chmod(0o600)
assert cfgpath.read_bytes()==raw
sudo.write_bytes(candidate.read_bytes());sudo.chmod(0o440);pending.replace(cfgpath)
receipt.write_text(json.dumps({'caller':caller,'uid':user.pw_uid,'app_id':'medical-results','actions':actions,'sibling_authority_unchanged':True,'before_sha256':hashlib.sha256(raw).hexdigest(),'after_sha256':hashlib.sha256(cfgpath.read_bytes()).hexdigest(),'no_proxy_or_network_changes':True}))
print(json.dumps({'app_caller_registered':True,'caller':caller,'uid':user.pw_uid,'sibling_authority_unchanged':True,'no_restart':True}))
'''
OPERATION=r'''
import json,os,subprocess,sys,uuid
from pathlib import Path
os.umask(0o077);sys.path.insert(0,'/usr/local/lib/dyg-gateway')
from gateway.marker import CurrentPolicyMarker
from gateway.models import request_digest,parse_request
p=Path('/var/lib/dyg-identity-client-ca/medical-results');file=p/'admission-request.json'
command='COMMAND'
if command=='plan' and not file.exists():
 marker=CurrentPolicyMarker(Path('/var/lib/dyg-gateway/current-policy')).read()['current_evidence'];assert marker['pending_operation'] is None
 request={'schema':1,'operation_id':str(uuid.uuid4()),'request_digest':'0'*64,'app_id':'medical-results','action':'admit','certificate':json.loads((p/'public.json').read_text()),'replaces':None,'expected':{k:marker[k] for k in ['generation','config_sha256','trust_sha256','policy_sha256']},'rollback_of':None}
 request['request_digest']=request_digest(request);parse_request(request);file.write_text(json.dumps(request))
request=json.loads(file.read_text());parse_request(request)
envelope={'schema':1,'command':command,'request':request}
r=subprocess.run(['sudo','-n','-u','dyg-gw-medical-results','/usr/bin/sudo','-n','/usr/local/sbin/dyg-gateway-manage'],input=json.dumps(envelope).encode(),capture_output=True,timeout=55)
out=json.loads(r.stdout);(p/('gateway-'+command+'.json')).write_text(json.dumps(out))
print(json.dumps(out));assert r.returncode==0
'''
if __name__=='__main__':
 parser=argparse.ArgumentParser();parser.add_argument('phase',choices=['register','plan','apply','verify','outcome','recover']);args=parser.parse_args()
 source=REGISTER if args.phase=='register' else OPERATION.replace('COMMAND',args.phase)
 print(m.remote('dyg@192.168.87.26','sudo -n python3 -B -',source,timeout=65).decode())
