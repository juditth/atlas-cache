"""Use temporary static document roots and unprivileged loopback ports."""
from pathlib import Path
import os, socket, subprocess, sys, tempfile, time, urllib.request

prefix = Path(sys.argv[1]).resolve() / 'usr'
plugin = Path(__file__).resolve().parents[2]
os.environ['LD_LIBRARY_PATH'] = str(prefix/'lib/x86_64-linux-gnu') + ':' + os.getenv('LD_LIBRARY_PATH','')
modules = prefix/'lib/apache2/modules'
def probe(server):
    with tempfile.TemporaryDirectory() as work:
        root = Path(work)
        www = root/'www'
        www.mkdir()
        (www/'test.css').write_text('body{}')
        (www/'test.html').write_text('public')
        rules = www/'.htaccess'
        original = '# kept by owner\n'
        rules.write_text(original)
        def change(action):
            subprocess.run(['php','-r', 'require $argv[1]; require $argv[2]; (new AtlasCache\\WordPress\\HtaccessBrowserCacheRules($argv[3]))->'+action+'();',
                            plugin/'src/Config/BrowserCacheGroups.php',plugin/'src/WordPress/HtaccessBrowserCacheRules.php',rules],check=True)
        with socket.socket() as sock:
            sock.bind(('127.0.0.1',0))
            addr = '127.0.0.1:'+str(sock.getsockname()[1])
        conf = root/'server.conf'
        if server == 'apache2':
            loads = ''.join(f'LoadModule {name}_module {modules}/mod_{name}.so\n' for name in ['mpm_event','authz_core','headers'])
            conf.write_text(loads+f'''ServerRoot "{root}"
ServerName localhost
Listen {addr}
PidFile "{root}/pid"
ErrorLog {root}/apache.log
DocumentRoot "{www}"
<Directory "{www}">
AllowOverride FileInfo
Require all granted
</Directory>
''')
            cmd = [prefix/'sbin/apache2','-f',conf,'-DFOREGROUND']
        else:
            conf.write_text(f'''daemon off;
pid {root}/pid;
error_log stderr;
events {{}}
http {{
access_log off;
client_body_temp_path body;
proxy_temp_path proxy;
fastcgi_temp_path fastcgi;
uwsgi_temp_path uwsgi;
scgi_temp_path scgi;
server {{listen {addr}; root "{www}";}}
}}
''')
            cmd = [prefix/'sbin/nginx','-p',root,'-c',conf,'-e','stderr']
        proc = subprocess.Popen(cmd,cwd=root)
        def fetch(ext):
            with urllib.request.urlopen(f'http://{addr}/test.{ext}',timeout=2) as res:
                return res.headers.get('Cache-Control')
        try:
            for _ in range(60):
                if proc.poll() is not None: raise RuntimeError(server+' failed to start')
                try:
                    before = fetch('css')
                    break
                except urllib.error.URLError: time.sleep(.05)
            else: raise RuntimeError('startup timeout')
            change('install')
            expected = 'public, max-age=86400' if server=='apache2' else before
            if fetch('css') != expected or fetch('html') is not None: raise RuntimeError('unexpected cache policy')
            change('uninstall')
            if fetch('css') != before or rules.read_text()!=original: raise RuntimeError('restore failed')
            print('PASS',server,'static CSS, HTML, .htaccess restoration')
        finally:
            proc.terminate()
            proc.wait(timeout=5)
for server in ('apache2','nginx'): probe(server)
