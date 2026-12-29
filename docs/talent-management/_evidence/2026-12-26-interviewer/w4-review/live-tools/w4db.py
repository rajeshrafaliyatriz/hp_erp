"""Runs ONE command against ONE of the two shared database hosts, from the clean scratch back-end tree, with the credentials of the owner's main `.env` passed to the CHILD PROCESS only
(never printed, never written to a file, never put on a command line).  Talent interviewer programme, wave 4, 28 Dec 2026.

    python w4db.py dev  -- php <tool.php> dev  ...        # dev  = 202.47.117.220 (the connection `mysql`, `DB_*` of the .env)
    python w4db.py live -- php <tool.php> live ...        # live = 128.199.17.97, "db3" (the connection `live`, `DB3_*` of the .env)

The child gets NO `DB_*` / `DB2_*` / `DB3_*` of this shell (so the local clone's environment can never leak in) and exactly the host asked for as BOTH its default connection `mysql` and, for
`live`, its connection `live`; nothing else of the .env is passed.  A tool must still prove the host it reached (the PHP tools check the address against the label before they do anything).
Like Laravel (phpdotenv, immutable), the FIRST definition of a repeated variable in the .env wins."""
import os
import subprocess
import sys

MAIN_ENV = r'C:\Users\MILAN\Downloads\hp_erp\.env'
SCRATCH = r'D:\dev\w1-scratch\hp_erp'
EXPECT = {'dev': '202.47.117.220', 'live': '128.199.17.97'}


def read_env(path=MAIN_ENV):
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
            values.setdefault(key, value)   # first definition wins
    return values


def child_env(host):
    if host not in EXPECT:
        raise SystemExit('host must be dev or live')
    env_file = read_env()
    out = {k: v for k, v in os.environ.items() if not k.startswith(('DB_', 'DB2_', 'DB3_', 'DB4_', 'DB5_'))}
    prefix = 'DB_' if host == 'dev' else 'DB3_'
    chosen = {}
    for name in ('HOST', 'PORT', 'DATABASE', 'USERNAME', 'PASSWORD'):
        key = prefix + name
        if name == 'PORT':
            chosen[name] = env_file.get(key, '3306')
        else:
            if key not in env_file or env_file[key] == '':
                raise SystemExit(f'the .env has no {key}')
            chosen[name] = env_file[key]
    if EXPECT[host] not in chosen['HOST']:
        raise SystemExit(f'REFUSED: the .env says the {host} host is not {EXPECT[host]} (it names a different address): nothing was run')
    out['DB_CONNECTION'] = 'mysql'
    for name, value in chosen.items():
        out['DB_' + name] = value
        if host == 'live':
            out['DB3_' + name] = value
    out.update({
        'APP_ENV': 'local', 'APP_DEBUG': 'false', 'APP_KEY': 'base64:' + __import__('base64').b64encode(os.urandom(32)).decode(),
        'CACHE_STORE': 'array', 'CACHE_DRIVER': 'array', 'SESSION_DRIVER': 'array', 'QUEUE_CONNECTION': 'sync', 'MAIL_MAILER': 'array', 'LOG_CHANNEL': 'stderr',
        'COMM_FLOOR': 'enforce',
    })
    return out


def run(host, command, timeout=900, extra_env=None):
    env = child_env(host)
    if extra_env:
        env.update(extra_env)
    result = subprocess.run(command, cwd=SCRATCH, env=env, capture_output=True, text=True, timeout=timeout)
    return result.returncode, result.stdout + result.stderr


if __name__ == '__main__':
    if len(sys.argv) < 4 or sys.argv[2] != '--':
        raise SystemExit(__doc__)
    code, text = run(sys.argv[1], sys.argv[3:])
    print(text)
    raise SystemExit(code)
