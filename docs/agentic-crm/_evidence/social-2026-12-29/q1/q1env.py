"""Shared pieces of the Q1 rehearsal stack (Social Media Publishing round 2, back-end end-to-end).

The ONLY place that reads the owner's main `.env`.  It builds the environment of every CHILD process (the Laravel server on :8100, `php artisan`, the PHP helper scripts):

  * the DEV database host (202.47.117.220, connection `mysql`) from the `DB_*` keys of the main `.env` - credentials go to the child process only, never to a file, a command line or the screen;
  * the other database connections (`DB2_*` .. `DB5_*`, among them `live`) are overwritten with a dead address (127.0.0.1:9), so no process of this stack can ever reach the live database;
  * the platform bases point at the stand-in server (127.0.0.1:8200), media is served from 127.0.0.1:8300, every HTTPS call is routed to a dead proxy (127.0.0.1:9) as a second lock;
  * a throw-away APP_KEY (file `app-key.secret`, deleted by cleanup) so the fake connector tokens of this rehearsal are encrypted with a key that opens nothing real.

Never put a value of the child environment into a log line.  `describe_env()` prints key names and the harmless values only.
"""
import base64
import hashlib
import json
import os
import pathlib
import re
import subprocess
import sys

HP = pathlib.Path(r'C:\Users\MILAN\Downloads\hp_erp')
Q1 = HP / 'Docs' / 'agentic-crm' / '_evidence' / 'social-2026-12-29' / 'q1'
SCRATCH = pathlib.Path(r'C:\Users\MILAN\AppData\Local\Temp\claude\c--Users-MILAN-Downloads-hp-erp\8d09326b-a769-4256-9619-a4b42a033709\scratchpad\q1')
STACK = pathlib.Path(r'D:\dev\e2e-social')
MEDIA_ROOT = STACK / 'media'
LOGS = STACK / 'logs'
RUN = STACK / 'run'
MAIN_ENV = HP / '.env'
PHP = r'C:\xampp\php\php.exe'
NODE = 'node'

DEV_HOST = '202.47.117.220'
TENANT = 99502            # the throw-away organisation that owns every row of the run
OUTSIDER_TENANT = 99512   # only ONE user + ONE token live here (scenario H, "another tenant")
PORTS = {'laravel': 8100, 'standin': 8200, 'media': 8300}
BASE = 'http://127.0.0.1:8100'
STAND_IN = 'http://127.0.0.1:8200'
MEDIA = 'http://127.0.0.1:8300'

APP_KEY_FILE = Q1 / 'app-key.secret'


def read_env(path=MAIN_ENV):
    """The `.env` as a dict. Like Laravel (phpdotenv, immutable) the FIRST definition of a repeated variable wins."""
    values = {}
    with open(path, encoding='utf-8', errors='replace') as handle:
        for line in handle:
            line = line.strip()
            if not line or line.startswith('#') or '=' not in line:
                continue
            key, _, value = line.partition('=')
            key = key.strip()
            value = value.strip()
            if len(value) >= 2 and value[0] == value[-1] and value[0] in '"\'':
                value = value[1:-1]
            values.setdefault(key, value)
    return values


def app_key():
    """A throw-away application key, made once and kept in app-key.secret (deleted by cleanup)."""
    if APP_KEY_FILE.exists():
        return APP_KEY_FILE.read_text(encoding='utf-8').strip()
    key = 'base64:' + base64.b64encode(os.urandom(32)).decode()
    APP_KEY_FILE.write_text(key + '\n', encoding='utf-8')
    return key


_STRIP = ('DB_', 'DB2_', 'DB3_', 'DB4_', 'DB5_', 'APP_', 'SOCIAL_', 'DO_', 'MAIL_', 'QUEUE_', 'CACHE_', 'LOG_', 'SESSION_', 'MENU_RIGHTS', 'AUDIT_', 'COMM_', 'META_', 'LINKEDIN_',
          'HTTPS_PROXY', 'HTTP_PROXY', 'NO_PROXY', 'ALL_PROXY', 'Q1_')

#: what the rehearsal changes against a normal install (all of it is an environment variable: no file of the product is touched)
FIXED = {
    'APP_ENV': 'local', 'APP_DEBUG': 'false', 'APP_URL': 'http://127.0.0.1:8100',
    'SOCIAL_META_GRAPH_BASE': 'http://127.0.0.1:8200', 'SOCIAL_LINKEDIN_API_BASE': 'http://127.0.0.1:8200',
    'DO_SPACES_DRIVER': 'local', 'DO_SPACES_LOCAL_ROOT': str(MEDIA_ROOT), 'DO_PATH': 'http://127.0.0.1:8300',
    'QUEUE_CONNECTION': 'sync', 'CACHE_STORE': 'file', 'SESSION_DRIVER': 'array', 'LOG_CHANNEL': 'stderr', 'LOG_LEVEL': 'info', 'MAIL_MAILER': 'array',
    'COMM_FLOOR': 'enforce',
    # Side effects that are not part of the module under test and would leave rows that cannot be taken away again (an audit row per change, a rights-shadow log):
    'MENU_RIGHTS_MODE': 'off', 'AUDIT_FLOOR': 'off',
    # Small numbers so that waiting and giving up can be rehearsed in seconds (the product's defaults are 5 / 20 / 5 / 2 / 2):
    'SOCIAL_MAX_ATTEMPTS': '3', 'SOCIAL_VIDEO_MAX_ATTEMPTS': '4', 'SOCIAL_CONTAINER_POLLS': '3', 'SOCIAL_CONTAINER_POLL_SECONDS': '1', 'SOCIAL_VIDEO_POLLS': '2',
    'SOCIAL_MAX_VIDEO_KB': '30720',
    # Second lock: any HTTPS request (every real Meta / LinkedIn address is HTTPS) goes to a dead proxy and fails; the stand-in and the media server are plain http on 127.0.0.1.
    'HTTPS_PROXY': 'http://127.0.0.1:9', 'NO_PROXY': '127.0.0.1,localhost,::1',
}

_DEAD = {'HOST': '127.0.0.1', 'PORT': '9', 'DATABASE': 'blocked', 'USERNAME': 'blocked', 'PASSWORD': 'blocked'}


def child_env(extra=None):
    """The environment of every child process of the stack. Exits (nothing is run) when the main .env does not name the DEV host."""
    env_file = read_env()
    out = {k: v for k, v in os.environ.items() if not k.upper().startswith(_STRIP)}
    chosen = {}
    for name in ('HOST', 'PORT', 'DATABASE', 'USERNAME', 'PASSWORD'):
        key = 'DB_' + name
        if name == 'PORT':
            chosen[name] = env_file.get(key, '3306') or '3306'
        else:
            if not env_file.get(key):
                raise SystemExit(f'the main .env has no {key}: nothing was run')
            chosen[name] = env_file[key]
    if DEV_HOST not in chosen['HOST']:
        raise SystemExit(f'REFUSED: DB_HOST of the main .env is not the dev host ({DEV_HOST}): nothing was run')
    out['DB_CONNECTION'] = 'mysql'
    for name, value in chosen.items():
        out['DB_' + name] = value
    for prefix in ('DB2_', 'DB3_', 'DB4_', 'DB5_'):
        for name, value in _DEAD.items():
            out[prefix + name] = value
        out[prefix + 'CONNECTION'] = 'mysql'
    out['APP_KEY'] = app_key()
    out.update(FIXED)
    out['PYTHONUTF8'] = '1'
    if extra:
        out.update(extra)
    return out


def describe_env():
    """Key names and harmless values only."""
    env = child_env()
    show = {k: env[k] for k in sorted(FIXED)}
    show['DB_HOST'] = env['DB_HOST']
    show['DB_DATABASE'] = env['DB_DATABASE']
    show['DB3_HOST/PORT (the `live` connection)'] = env['DB3_HOST'] + ':' + env['DB3_PORT']
    show['credentials'] = 'DB_USERNAME / DB_PASSWORD / APP_KEY are set in the child process only (not shown)'
    return show


def php_args(*args, memory='1024M'):
    return [PHP, '-d', f'memory_limit={memory}', *args]


def run_php(script_or_args, *args, extra_env=None, timeout=900, cwd=None):
    """Runs `php <script> <args>` (or `php artisan ...`) with the child environment. Returns (exit_code, stdout, stderr)."""
    cmd = php_args(str(script_or_args), *map(str, args))
    done = subprocess.run(cmd, cwd=str(cwd or HP), env=child_env(extra_env), capture_output=True, timeout=timeout)
    return done.returncode, done.stdout.decode('utf-8', 'replace'), done.stderr.decode('utf-8', 'replace')


def php_json(script, *args, extra_env=None, timeout=300):
    """Runs a helper that prints exactly one JSON document on stdout; returns it parsed. A non-zero exit or a broken answer raises."""
    code, out, err = run_php(HP / 'Docs' / 'agentic-crm' / '_evidence' / 'social-2026-12-29' / 'q1' / script, *args, extra_env=extra_env, timeout=timeout)
    text = out.strip()
    start = text.find('{')
    if code != 0 or start < 0:
        raise RuntimeError(f'{script} {" ".join(map(str, args))} exited {code}: {err.strip()[:600] or text[:600]}')
    try:
        return json.loads(text[start:])
    except ValueError as exc:
        raise RuntimeError(f'{script}: the answer is not JSON ({exc}): {text[:300]}')


def fingerprint(token):
    """What the stand-in logs instead of a token: the first 10 hex characters of its SHA-256 (the same function in stand-in.mjs)."""
    return hashlib.sha256(token.encode('utf-8')).hexdigest()[:10]


def utf8_stdout():
    try:
        sys.stdout.reconfigure(encoding='utf-8', errors='replace')
        sys.stderr.reconfigure(encoding='utf-8', errors='replace')
    except Exception:
        pass


_SCRUB = [(re.compile(r'([?&](?:access_|refresh_|id_)?token=)[^&\s"\'#]+', re.I), r'\1[redacted]'), (re.compile(r'(Bearer\s+)[A-Za-z0-9._|~+/=-]+'), r'\1[redacted]')]


def scrub(text):
    """Takes token values out of a piece of output before it is shown or written (the same rules as logscrub.mjs)."""
    for pattern, repl in _SCRUB:
        text = pattern.sub(repl, text)
    return text
