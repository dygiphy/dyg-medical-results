"""Issue Medical Results' app-only mTLS pair; private keys never leave their hosts."""
import base64,json
from pathlib import Path
from importlib.util import spec_from_file_location,module_from_spec
spec=spec_from_file_location('registration',Path(__file__).with_name('register-medical-identity.py'))
m=module_from_spec(spec);spec.loader.exec_module(m)
CSR=r'''
import os,subprocess
from pathlib import Path
os.umask(0o077)
p=Path('/home/dygiphyc/.medical-results-identity')
assert p.resolve()==p and p.stat().st_mode&0o077==0
assert not any((p/n).exists() for n in ['client.key','client.csr','client.pem'])
for args in [['openssl','genpkey','-algorithm','EC','-pkeyopt','ec_paramgen_curve:P-256','-out',str(p/'client.key')],['openssl','req','-new','-sha256','-key',str(p/'client.key'),'-subj','/CN=medical-results','-out',str(p/'client.csr')]]:
 r=subprocess.run(args,stdout=subprocess.PIPE,stderr=subprocess.PIPE,timeout=15);assert r.returncode==0
print((p/'client.csr').read_text(),end='')
'''
SIGN=r'''
import base64,hashlib,json,os,secrets,subprocess
from pathlib import Path
os.umask(0o077)
p=Path('/var/lib/dyg-identity-client-ca/medical-results');assert not p.exists();p.mkdir(mode=0o700)
(p/'client.csr').write_bytes(base64.b64decode('CSR_BASE64'))
(p/'client.ext').write_text('basicConstraints=critical,CA:FALSE\nkeyUsage=critical,digitalSignature\nextendedKeyUsage=clientAuth\nsubjectKeyIdentifier=hash\nauthorityKeyIdentifier=keyid,issuer\n')
serial=secrets.token_hex(16).upper().lstrip('0')
commands=[['openssl','genpkey','-algorithm','EC','-pkeyopt','ec_paramgen_curve:P-256','-out',str(p/'ca.key')],['openssl','req','-new','-x509','-sha256','-key',str(p/'ca.key'),'-days','365','-subj','/CN=Medical Results app client CA','-addext','basicConstraints=critical,CA:TRUE','-addext','keyUsage=critical,keyCertSign,cRLSign','-out',str(p/'ca.pem')],['openssl','x509','-req','-sha256','-in',str(p/'client.csr'),'-CA',str(p/'ca.pem'),'-CAkey',str(p/'ca.key'),'-set_serial','0x'+serial,'-days','90','-extfile',str(p/'client.ext'),'-out',str(p/'client.pem')],['openssl','verify','-purpose','sslclient','-CAfile',str(p/'ca.pem'),str(p/'client.pem')]]
for args in commands:
 r=subprocess.run(args,stdout=subprocess.PIPE,stderr=subprocess.PIPE,timeout=15);assert r.returncode==0
def der(name):return subprocess.check_output(['openssl','x509','-in',str(p/name),'-outform','DER'])
pair={'leaf_pem':(p/'client.pem').read_text(),'issuer_pem':(p/'ca.pem').read_text(),'serial':serial,'leaf_sha256':hashlib.sha256(der('client.pem')).hexdigest(),'issuer_sha256':hashlib.sha256(der('ca.pem')).hexdigest()}
(p/'public.json').write_text(json.dumps(pair));print(json.dumps(pair))
'''
DELIVER=r'''
import base64,hashlib,json,os,subprocess
from pathlib import Path
os.umask(0o077);p=Path('/home/dygiphyc/.medical-results-identity')
pair=json.loads(base64.b64decode('PAIR_BASE64'));assert not (p/'client.pem').exists()
(p/'client.pem').write_text(pair['leaf_pem']);(p/'client-ca.pem').write_text(pair['issuer_pem'])
def pub(args):return subprocess.check_output(args)
key=pub(['openssl','pkey','-in',str(p/'client.key'),'-pubout','-outform','DER'])
leaf=pub(['openssl','x509','-in',str(p/'client.pem'),'-pubkey','-noout'])
r=subprocess.run(['openssl','pkey','-pubin','-outform','DER'],input=leaf,stdout=subprocess.PIPE,stderr=subprocess.PIPE);assert r.returncode==0 and key==r.stdout
assert hashlib.sha256(pub(['openssl','x509','-in',str(p/'client.pem'),'-outform','DER'])).hexdigest()==pair['leaf_sha256']
(p/'certificate-receipt.json').write_text(json.dumps({k:pair[k] for k in ['serial','leaf_sha256','issuer_sha256']}))
print(json.dumps({'app_certificate_installed':True,'key_matches':True,'private_key_transferred':False,'serial':pair['serial']}))
'''
if __name__=='__main__':
 csr=m.remote('dygiphy','python3 -B -',CSR)
 pair=json.loads(m.remote('dyg@192.168.87.26','sudo -n python3 -B -',SIGN.replace('CSR_BASE64',base64.b64encode(csr).decode())))
 print(m.remote('dygiphy','python3 -B -',DELIVER.replace('PAIR_BASE64',base64.b64encode(json.dumps(pair).encode()).decode())).decode())
