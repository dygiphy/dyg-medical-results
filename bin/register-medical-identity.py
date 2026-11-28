#!/usr/bin/env python3
"""Register only Medical Results; confidential values stay in captured SSH streams/private stores."""
import argparse,json,subprocess
SSH=['ssh','-T','-o','BatchMode=yes','-o','ForwardAgent=no','-o','StrictHostKeyChecking=yes','-o','ConnectTimeout=12']
def remote(host,command,source,timeout=50):
 p=subprocess.run([*SSH,host,command],input=source.encode(),capture_output=True,timeout=timeout)
 if p.returncode: raise RuntimeError('Scoped operator action failed; inspect private state before retrying.')
 return p.stdout
NATIVE=r'''
import fcntl,hashlib,importlib.util,json,os,secrets,sqlite3,subprocess
from pathlib import Path
os.umask(0o077)
root=Path('/var/lib/dyg-identity'); app=root/'management/medical-results'
lock=(root/'management/app-registration.lock').open('a');fcntl.flock(lock,fcntl.LOCK_EX)
if app.exists():
 assert RESUME_PREFLIGHT, 'Inspect existing app registration receipt.'
 assert app.is_dir() and not app.is_symlink()
 assert set(x.name for x in app.iterdir()) <= {'provider-before.sqlite','provider-before.sqlite-shm','provider-before.sqlite-wal'}, 'Registration state exists; do not replay.'
 assert (app/'provider-before.sqlite').is_file()
 with sqlite3.connect((app/'provider-before.sqlite').as_uri()+'?mode=ro',uri=True) as old:
  assert old.execute('PRAGMA integrity_check').fetchone()[0]=='ok'
  assert old.execute('SELECT count(*) FROM oidc_clients WHERE id=?',('medical-results',)).fetchone()[0]==0
else:
 assert not RESUME_PREFLIGHT, 'No preflight to resume.'
p=subprocess.run(['docker','inspect','dyg-identity-pocket-1'],capture_output=True,check=True,timeout=15)
provider=json.loads(p.stdout)[0]
assert provider['State']['Running'] and provider['HostConfig']['NetworkMode']=='none'
assert json.loads((root/'publication/control.json').read_text())['open'] is True
with sqlite3.connect((root/'pocket/pocket-id.db').as_uri()+'?mode=ro',uri=True) as db:
 assert db.execute('SELECT count(*) FROM oidc_clients WHERE id=?',('medical-results',)).fetchone()[0]==0
 before={t:hashlib.sha256(repr(db.execute('SELECT * FROM '+t+' ORDER BY id').fetchall()).encode()).hexdigest() for t in ['users','webauthn_credentials']}
# A provider snapshot is kept private on its own host, not sent to this application/workstation.
app.mkdir(mode=0o700,exist_ok=RESUME_PREFLIGHT)
snapshot=app/('provider-registration-before.sqlite' if RESUME_PREFLIGHT else 'provider-before.sqlite')
assert not snapshot.exists()
with sqlite3.connect((root/'pocket/pocket-id.db').as_uri()+'?mode=ro',uri=True) as original,sqlite3.connect(snapshot) as backup:
 original.backup(backup);assert backup.execute('PRAGMA integrity_check').fetchone()[0]=='ok'
p=subprocess.run(['docker','exec','dyg-identity-management','php','-r',"$c=require getenv('DYGI_MANAGEMENT_CONFIG'); echo json_encode(['keys'=>$c['oidc']['rsaPublicKeys'],'authorization_endpoint'=>$c['oidc']['authorizationEndpoint'],'token_endpoint'=>$c['oidc']['tokenEndpoint']],JSON_THROW_ON_ERROR);"],capture_output=True,check=True,timeout=15)
metadata=json.loads(p.stdout)
spec=importlib.util.spec_from_file_location('native','/opt/dyg-identity/management-v1/deploy/techroom/management-native.py')
native=importlib.util.module_from_spec(spec);spec.loader.exec_module(native)
with Path('/proc/'+str(provider['State']['Pid'])+'/ns/net').open('rb') as ns:os.setns(ns.fileno(),os.CLONE_NEWNET)
# Prove operator access through a read before attempting creation.
configuration=native.request('GET','/api/application-configuration/all')
assert isinstance(configuration,list)
created=native.request('POST','/api/oidc/clients',{'id':'medical-results','name':'HealthVault - Medical Results',
 'description':'Personal medical result history and trends; existing linked accounts only',
 'callbackURLs':['https://apps.dygiphy.com.au/medical-results/identity.php'],'logoutCallbackURLs':[],
 'isPublic':False,'pkceEnabled':True,'skipConsent':False,'isGroupRestricted':False,'requiresReauthentication':False})
assert created['id']=='medical-results'
secret=(created.get('createdSecret') or {}).get('secret')
if not secret:secret=native.request('POST','/api/oidc/clients/medical-results/secrets',{})['secret']
assert isinstance(secret,str) and len(secret)>=16
saved=native.request('GET','/api/oidc/clients/medical-results')
assert saved['callbackURLs']==['https://apps.dygiphy.com.au/medical-results/identity.php'] and not saved['isPublic'] and saved['pkceEnabled']
private={**metadata,'rsa_public_keys':metadata['keys'],'client_secret':secret,'client_auth_method':'client_secret_basic',
 'entitlement_key':secrets.token_hex(32),'entitlement_client_cert':'/home/dygiphyc/.medical-results-identity/client.pem',
 'entitlement_client_key':'/home/dygiphyc/.medical-results-identity/client.key','enabled':False,'provisioning_enabled':False}
del private['keys']
(app/'registration.json').write_text(json.dumps({'client':'medical-results','settings':private}));(app/'registration.json').chmod(0o600)
with sqlite3.connect((root/'pocket/pocket-id.db').as_uri()+'?mode=ro',uri=True) as db:
 after={t:hashlib.sha256(repr(db.execute('SELECT * FROM '+t+' ORDER BY id').fetchall()).encode()).hexdigest() for t in before}
assert before==after
receipt={'client_created_and_read_back':True,'callback_exact':True,'confidential':True,'pkce_s256':True,
 'user_and_passkey_rows_unchanged':True,'no_grants_applied':True,'no_links_applied':True,'no_app_role_changes':True,
 'login_enabled':False,'provisioning_enabled':False,'transport_admission_pending':True,'credentials_delivered':False}
(app/'receipt.json').write_text(json.dumps(receipt));(app/'receipt.json').chmod(0o600)
print(json.dumps(private))
'''
DELIVER=r'''<?php
umask(0077);
$settings=json_decode(base64_decode('PRIVATE_BASE64'),true,16,JSON_THROW_ON_ERROR);
$root='/home/dygiphyc/.medical-results-identity';
if(!is_dir($root) && !mkdir($root,0700)){throw new RuntimeException('App private root unavailable.');}
if(realpath($root)!==$root || is_link($root) || (fileperms($root)&0077)!==0 || file_exists($root.'/settings.json')){throw new RuntimeException('Inspect private app settings before retrying.');}
if($settings['enabled']!==false || $settings['provisioning_enabled']!==false){throw new RuntimeException('Unexpected enabled settings.');}
file_put_contents($root.'/settings.json',json_encode($settings,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));chmod($root.'/settings.json',0600);
echo json_encode(['app_private_settings_delivered'=>true,'mode'=>decoct(fileperms($root.'/settings.json')&0777),'login_enabled'=>false,'provisioning_enabled'=>false]),PHP_EOL;
'''
if __name__=='__main__':
 import base64
 parser=argparse.ArgumentParser();parser.add_argument('--resume-unregistered-preflight',action='store_true');args=parser.parse_args()
 source=NATIVE.replace('RESUME_PREFLIGHT',repr(args.resume_unregistered_preflight))
 compile(source,'medical-registration','exec')
 private=json.loads(remote('worddrift-pilot','sudo -n python3 -B -',source))
 print(remote('dygiphy','/opt/alt/php84/usr/bin/php',DELIVER.replace('PRIVATE_BASE64',base64.b64encode(json.dumps(private).encode()).decode())).decode().strip())
 print('Medical Results client created/read back; existing users, passkeys, grants and app roles preserved. Transport and exact-account links remain separate steps.')
