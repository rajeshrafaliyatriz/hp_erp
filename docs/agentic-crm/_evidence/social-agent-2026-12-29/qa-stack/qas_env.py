"""QA-STACK (social agent, 29 Dec 2026): the environment of every child process of the rehearsal stack. Adapted from the Q1 stack (q1env.py); Q1's files are not modified.

The ONLY place that reads the owner's main `.env` (for the DEV database keys DB_*). Everything the agent could call goes to the local stand-in:

  DeepSeek / Gemini / Hugging Face / Cloudflare / Pollinations -> http://127.0.0.1:8420/<service>/...   (every key is a DUMMY, never the real one: the dummy is set here
  and Laravel's `.env` loader never overrides a variable that is already in the process environment)
  Meta / LinkedIn / YouTube publish APIs                       -> the same stand-in (/meta): a publish is never expected; the stand-in COUNTS any call
  Storage disk (digitalocean) -> the LOCAL driver at D:\\dev\\e2e-social-agent\\media, served as http://127.0.0.1:8430
  every HTTPS call -> a dead proxy (127.0.0.1:9) as a second lock; the `live` database connection and DB2..DB5 -> a dead address

Nothing here prints a secret. describe_env() prints key names and harmless values only.
"""
import base64
import os
import pathlib
import subprocess
import sys

HP = pathlib.Path(r'C:\Users\MILAN\Downloads\hp_erp')
QA = HP / 'docs' / 'agentic-crm' / '_evidence' / 'social-agent-2026-12-29' / 'qa-stack'
WORK = pathlib.Path(r'C:\Users\MILAN\AppData\Local\Temp\claude\c--Users-MILAN-Downloads-hp-erp\8d09326b-a769-4256-9619-a4b42a033709\scratchpad\qas-work')
STACK = pathlib.Path(r'D:\dev\e2e-social-agent')
MEDIA_ROOT = STACK / 'media'
TMP_DIR = STACK / 'tmp'            # SOCIAL_AGENT_TMP_DIR: every temp picture / card / video the agent makes lands here, so "deleted afterwards" is countable
LOGS = STACK / 'logs'
RUN = STACK / 'run'
MAIN_ENV = HP / '.env'
PHP = r'C:\xampp\php\php.exe'
NODE = 'node'

DEV_HOST = '202.47.117.220'
TENANT = 99502            # the sentinel organisation ("FS TEST ORG B (delete me)"): same as Q1
OUTSIDER_TENANT = 99512   # ONE user + ONE token (the "another organisation" checks)
PORTS = {'laravel': 8410, 'standin': 8420, 'media': 8430}
BASE = 'http://127.0.0.1:8410'
STAND_IN = 'http://127.0.0.1:8420'
MEDIA = 'http://127.0.0.1:8430'

APP_KEY_FILE = WORK / 'app-key.secret'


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
    """A throw-away application key (the fake connector tokens are encrypted with it; no other installation can read them)."""
    WORK.mkdir(parents=True, exist_ok=True)
    if APP_KEY_FILE.exists():
        return APP_KEY_FILE.read_text(encoding='utf-8').strip()
    key = 'base64:' + base64.b64encode(os.urandom(32)).decode()
    APP_KEY_FILE.write_text(key + '\n', encoding='utf-8')
    return key


# Everything an inherited shell variable could use to reach something real or to change the run is dropped first.
_STRIP = ('DB_', 'DB2_', 'DB3_', 'DB4_', 'DB5_', 'APP_', 'SOCIAL_', 'DO_', 'MAIL_', 'QUEUE_', 'CACHE_', 'LOG_', 'SESSION_', 'MENU_RIGHTS', 'AUDIT_', 'COMM_', 'META_', 'LINKEDIN_',
          'HTTPS_PROXY', 'HTTP_PROXY', 'NO_PROXY', 'ALL_PROXY', 'DEEPSEEK_', 'GEMINI_', 'HF_', 'CLOUDFLARE_', 'POLLINATIONS_', 'AI_', 'OPENROUTER_', 'FFMPEG_', 'FFPROBE_', 'QAS_', 'YOUTUBE_',
          'GOOGLE_')

SA = STAND_IN
FIXED = {
    'APP_ENV': 'local', 'APP_DEBUG': 'false', 'APP_URL': BASE,
    # --- the model, picture and publishing services: all the local stand-in, all keys dummy
    'DEEPSEEK_API_KEY': 'qas-dummy-deepseek-key', 'DEEPSEEK_BASE_URL': SA + '/v1', 'DEEPSEEK_MODEL': 'deepseek-flash',
    'GEMINI_API_KEY': 'qas-dummy-gemini-key', 'GEMINI_API_KEYS': '', 'GEMINI_BASE_URL': SA + '/gemini/v1beta', 'GEMINI_MODEL': 'gemini-qas-stand-in',
    'HF_API_TOKEN': 'qas-dummy-hf-token', 'HF_BASE_URL': SA + '/hf/models',
    'CLOUDFLARE_ACCOUNT_ID': 'qasaccount0000', 'CLOUDFLARE_API_TOKEN': 'qas-dummy-cf-token', 'CLOUDFLARE_BASE_URL': SA + '/cf/client/v4',
    'POLLINATIONS_ENABLED': 'true', 'POLLINATIONS_BASE_URL': SA + '/pol',
    'SOCIAL_META_GRAPH_BASE': SA + '/meta', 'SOCIAL_LINKEDIN_API_BASE': SA + '/meta',
    'SOCIAL_YOUTUBE_API_BASE': SA + '/meta', 'SOCIAL_YOUTUBE_UPLOAD_BASE': SA + '/meta',
    # --- storage: the local driver behind the `digitalocean` disk (nothing goes to DigitalOcean Spaces)
    'DO_SPACES_DRIVER': 'local', 'DO_SPACES_LOCAL_ROOT': str(MEDIA_ROOT), 'DO_PATH': MEDIA,
    'SOCIAL_AGENT_TMP_DIR': str(TMP_DIR),
    'QUEUE_CONNECTION': 'sync', 'CACHE_STORE': 'file', 'SESSION_DRIVER': 'array', 'LOG_CHANNEL': 'stderr', 'LOG_LEVEL': 'info', 'MAIL_MAILER': 'array',
    'COMM_FLOOR': 'enforce',
    # side effects that are not part of the module under test and leave rows that cannot be taken away again (an audit row per change, a rights-shadow log)
    'MENU_RIGHTS_MODE': 'off', 'AUDIT_FLOOR': 'off',
    # the agent: the day's limit high enough for a long rehearsal, a short picture timeout so a dead source costs seconds
    'SOCIAL_AGENT_MAX_PER_DAY': '200', 'SOCIAL_AGENT_PICTURE_TIMEOUT': '20', 'SOCIAL_AGENT_VIDEO_TIMEOUT': '120', 'SOCIAL_AGENT_RECENT_POSTS': '3',
    'AI_PROVIDER': 'gemini', 'DEEPSEEK_MIN_BALANCE_USD': '0.5',
    'HTTPS_PROXY': 'http://127.0.0.1:9', 'NO_PROXY': '127.0.0.1,localhost,::1',
    # keys of the main .env that other features use: made inert, so no side path can reach a real service
    'N8N_TASK_WEBHOOK_URL': '', 'GAMMA_API_KEY': '', 'GOOGLE_API_KEY': '', 'MAIL_HOST': '127.0.0.1', 'MAIL_PORT': '9', 'GTM_OUTREACH_SENDING_ENABLED': 'false',
    'AWS_ACCESS_KEY_ID': '', 'AWS_SECRET_ACCESS_KEY': '', 'DO_SPACES_KEY': '', 'DO_SPACES_SECRET': '', 'DO_SPACES_ENDPOINT': '',
}

_DEAD = {'HOST': '127.0.0.1', 'PORT': '9', 'DATABASE': 'blocked', 'USERNAME': 'blocked', 'PASSWORD': 'blocked'}


def child_env(extra=None):
    """The environment of every child process. Exits (nothing is run) when the main .env does not name the DEV host."""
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
    # the numbered Gemini keys of .env must not be picked up either
    for n in range(1, 21):
        out[f'GEMINI_API_KEY_{n}'] = ''
    out['APP_KEY'] = app_key()
    out.update(FIXED)
    out['PYTHONUTF8'] = '1'
    if extra:
        out.update(extra)
    return out


def describe_env():
    env = child_env()
    show = {k: (v if 'KEY' not in k and 'TOKEN' not in k else '(dummy value, set)') for k, v in FIXED.items()}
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
    import json
    code, out, err = run_php(QA / script, *args, extra_env=extra_env, timeout=timeout)
    text = out.strip()
    start = text.find('{')
    if code != 0 or start < 0:
        raise RuntimeError(f'{script} {" ".join(map(str, args))} exited {code}: {err.strip()[:600] or text[:600]}')
    try:
        return json.loads(text[start:])
    except ValueError as exc:
        raise RuntimeError(f'{script}: the answer is not JSON ({exc}): {text[:300]}')


def utf8_stdout():
    try:
        sys.stdout.reconfigure(encoding='utf-8', errors='replace')
        sys.stderr.reconfigure(encoding='utf-8', errors='replace')
    except Exception:
        pass
