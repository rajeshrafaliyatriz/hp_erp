"""QA-STACK rehearsal stack (social agent, 29 Dec 2026). Never prints a secret.

    python qas_stack.py start [KEY=VALUE ...]   starts the stand-in (127.0.0.1:8420), the media server (:8430) and the Laravel app (:8410, `php -S` with the framework router),
                                                each detached; the optional KEY=VALUE pairs are extra environment variables for the Laravel server only
    python qas_stack.py stop                    stops all three and deletes the throw-away key
    python qas_stack.py restart-laravel [KEY=VALUE ...]   restarts only the Laravel server (e.g. SOCIAL_REQUIRE_SECOND_APPROVER=true)
    python qas_stack.py status | env | proof
    python qas_stack.py seed                    the throw-away data on the DEV database (tenant 99502 + one user of 99512): tokens go to the scratchpad (*.secret), never printed
    python qas_stack.py cleanup                 removes every row and file the rehearsal wrote and prints before / after counts (exit 0 only when every count equals the picture before)
    python qas_stack.py php <script.php> [args]   any helper of this folder with the child environment
    python qas_stack.py artisan <command> [args]  php artisan with the child environment (add --env KEY=VALUE before the command for one-off variables)
"""
import json
import os
import re
import subprocess
import sys
import time
import urllib.request

import qas_env
from qas_env import HP, QA, WORK, STACK, MEDIA_ROOT, TMP_DIR, LOGS, RUN, PHP, NODE, PORTS

DETACHED = 0x00000008 | 0x00000200 | 0x08000000   # DETACHED_PROCESS | CREATE_NEW_PROCESS_GROUP | CREATE_NO_WINDOW
SECRET_FILES = ('token-admin.secret', 'token-writer.secret', 'token-outsider.secret', 'fake-platform-tokens.secret')


def ensure_dirs():
    for d in (STACK, MEDIA_ROOT, TMP_DIR, LOGS, RUN, WORK):
        d.mkdir(parents=True, exist_ok=True)


def listening(port):
    out = subprocess.run(['netstat', '-ano', '-p', 'TCP'], capture_output=True, text=True).stdout
    for line in out.splitlines():
        parts = line.split()
        if len(parts) >= 5 and parts[0] == 'TCP' and parts[3] == 'LISTENING' and re.search(r'(127\.0\.0\.1|0\.0\.0\.0|\[::\]|\[::1\]):%d$' % port, parts[1]):
            return int(parts[4])
    return None


def pid_of(name):
    try:
        return int((RUN / f'{name}.pid').read_text().strip())
    except Exception:
        return None


def alive(pid):
    if not pid:
        return False
    out = subprocess.run(['tasklist', '/FI', f'PID eq {pid}', '/FO', 'CSV', '/NH'], capture_output=True, text=True).stdout
    return f'"{pid}"' in out


def spawn(name, cmd, cwd, env):
    log = open(LOGS / f'{name}.log', 'ab')
    log.write(f'\n===== start {time.strftime("%Y-%m-%d %H:%M:%S")} =====\n'.encode())
    log.flush()
    proc = subprocess.Popen(cmd, cwd=str(cwd), env=env, stdin=subprocess.DEVNULL, stdout=log, stderr=subprocess.STDOUT, creationflags=DETACHED, close_fds=True)
    (RUN / f'{name}.pid').write_text(str(proc.pid))
    return proc.pid


def spawn_scrubbed(name, cmd, cwd, env):
    """Everything the process writes goes through qas_logscrub.mjs first (a request line carries the query string, which may hold token=)."""
    logfile = LOGS / f'{name}.log'
    with open(logfile, 'ab') as handle:
        handle.write(f'\n===== start {time.strftime("%Y-%m-%d %H:%M:%S")} (tokens are removed from every line) =====\n'.encode())
    scrubber = subprocess.Popen([NODE, str(QA / 'qas_logscrub.mjs'), str(logfile)], stdin=subprocess.PIPE, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, creationflags=DETACHED, close_fds=True)
    proc = subprocess.Popen(cmd, cwd=str(cwd), env=env, stdin=subprocess.DEVNULL, stdout=scrubber.stdin, stderr=subprocess.STDOUT, creationflags=DETACHED, close_fds=True)
    (RUN / f'{name}.pid').write_text(str(proc.pid))
    (RUN / f'{name}-scrub.pid').write_text(str(scrubber.pid))
    return proc.pid


def wait_http(url, seconds, expect=200):
    end = time.time() + seconds
    last = None
    while time.time() < end:
        try:
            with urllib.request.urlopen(url, timeout=30) as r:
                if r.status == expect:
                    return True
        except Exception as e:
            last = e
        time.sleep(0.5)
    print(f'  not ready: {url} ({last})')
    return False


def laravel_cmd():
    return [PHP, '-d', 'zend_extension=php_opcache.dll', '-d', 'opcache.enable_cli=1', '-d', 'opcache.memory_consumption=256', '-d', 'opcache.max_accelerated_files=30000',
            '-d', 'opcache.revalidate_freq=1', '-d', 'memory_limit=1024M', '-d', 'upload_max_filesize=64M', '-d', 'post_max_size=64M', '-d', 'max_execution_time=0', '-d', 'variables_order=EGPCS',
            '-S', f'127.0.0.1:{PORTS["laravel"]}', str(HP / 'vendor' / 'laravel' / 'framework' / 'src' / 'Illuminate' / 'Foundation' / 'resources' / 'server.php')]


def parse_kv(items):
    extra = {}
    for item in items:
        if '=' in item:
            k, _, v = item.partition('=')
            extra[k] = v
    return extra


def start(extra=None, only=None):
    ensure_dirs()
    qas_env.app_key()
    plain = {k: v for k, v in os.environ.items()}
    todo = [
        ('standin', PORTS['standin'], [NODE, str(QA / 'qas_standin.mjs')], QA, plain, f'http://127.0.0.1:{PORTS["standin"]}/__stats'),
        ('media', PORTS['media'], [NODE, str(QA / 'qas_media_server.mjs'), str(MEDIA_ROOT)], QA, plain, f'http://127.0.0.1:{PORTS["media"]}/__log'),
        ('laravel', PORTS['laravel'], laravel_cmd(), HP / 'public', qas_env.child_env(extra), f'http://127.0.0.1:{PORTS["laravel"]}/up'),
    ]
    for name, port, cmd, cwd, env, health in todo:
        if only and name not in only:
            continue
        holder = listening(port)
        if holder:
            if holder == pid_of(name):
                print(f'{name}: already running (pid {holder}, port {port})')
                continue
            raise SystemExit(f'{name}: port {port} is held by pid {holder}, which is not ours: nothing started for it')
        pid = (spawn_scrubbed if name == 'laravel' else spawn)(name, cmd, cwd, env)
        print(f'{name}: started pid {pid} on 127.0.0.1:{port}')
        if not wait_http(health, 120):
            raise SystemExit(f'{name}: did not become ready; see {LOGS / (name + ".log")}')
    status()


def stop(only=None):
    for name in ('laravel', 'media', 'standin'):
        if only and name not in only:
            continue
        pid = pid_of(name)
        if pid and alive(pid):
            subprocess.run(['taskkill', '/PID', str(pid), '/T', '/F'], capture_output=True)
            print(f'{name}: stopped pid {pid}')
        else:
            print(f'{name}: not running')
        for suffix in ('', '-scrub'):
            if suffix:
                sp = pid_of(name + suffix)
                if sp and alive(sp):
                    subprocess.run(['taskkill', '/PID', str(sp), '/T', '/F'], capture_output=True)
            try:
                (RUN / f'{name}{suffix}.pid').unlink()
            except FileNotFoundError:
                pass
    time.sleep(1)
    for name, port in PORTS.items():
        if only and name not in only:
            continue
        holder = listening(port)
        if holder:
            print(f'WARNING: port {port} ({name}) is still held by pid {holder}')
    if not only:
        try:
            qas_env.APP_KEY_FILE.unlink()
            print('app-key.secret deleted')
        except FileNotFoundError:
            pass


def status():
    for name, port in PORTS.items():
        holder = listening(port)
        print(f'{name:8s} port {port}: ' + (f'listening, pid {holder}' + ('' if holder == pid_of(name) else ' (NOT started by this script)') if holder else 'down'))
    return {name: listening(port) for name, port in PORTS.items()}


def run_helper(script, *args, quiet=False, extra_env=None):
    code, out, err = qas_env.run_php(QA / script if not os.path.isabs(script) else script, *args, extra_env=extra_env)
    if not quiet:
        sys.stdout.write(out)
        if err.strip():
            sys.stderr.write(err)
    return code, out, err


def need_running():
    s = {n: listening(p) for n, p in PORTS.items()}
    if not all(s.values()):
        raise SystemExit('the stack is not running (python qas_stack.py start)')


def main(argv):
    qas_env.utf8_stdout()
    cmd = argv[1] if len(argv) > 1 else ''
    rest = argv[2:]
    if cmd == 'start':
        start(parse_kv(rest))
    elif cmd == 'stop':
        stop()
    elif cmd == 'restart-laravel':
        stop(only=('laravel',))
        start(parse_kv(rest), only=('laravel',))
    elif cmd == 'status':
        status()
    elif cmd == 'env':
        print(json.dumps(qas_env.describe_env(), indent=2))
    elif cmd == 'proof':
        need_running()
        code, out, err = run_helper('qas_proof.php', quiet=True)
        (QA / 'config-proof.txt').write_text(out, encoding='utf-8')
        print(out)
        if err.strip():
            print(err[:800])
        return code
    elif cmd == 'seed':
        need_running()
        return run_helper('qas_seed.php')[0]
    elif cmd == 'cleanup':
        code, out, err = run_helper('qas_cleanup.php', quiet=True)
        (QA / 'cleanup-output.txt').write_text(out, encoding='utf-8')
        print(out)
        if err.strip():
            print(err[:800])
        if code == 0 or '--force-secrets' in argv:
            for f in SECRET_FILES:
                p = WORK / f
                if p.exists():
                    p.unlink()
                    print(f'{f} deleted')
        else:
            print('cleanup was INCOMPLETE: the *.secret files are kept. Look at the differences above, then run cleanup again.')
        return code
    elif cmd == 'php':
        return run_helper(rest[0], *rest[1:])[0]
    elif cmd == 'artisan':
        extra = {}
        while rest and rest[0] == '--env':
            extra.update(parse_kv([rest[1]]))
            rest = rest[2:]
        code, out, err = qas_env.run_php(HP / 'artisan', *rest, extra_env=extra)
        sys.stdout.write(out)
        sys.stderr.write(err)
        return code
    else:
        print(__doc__)
        return 1
    return 0


if __name__ == '__main__':
    sys.exit(main(sys.argv) or 0)
