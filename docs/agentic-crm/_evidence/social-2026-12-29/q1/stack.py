"""Q1 rehearsal stack: start, stop and look after the three servers and the throw-away data (Social Media Publishing round 2, track Q1).  Never prints a secret.

    python stack.py start            starts the stand-in platform server (127.0.0.1:8200), the media server (127.0.0.1:8300) and the Laravel server (127.0.0.1:8100,
                                     `php -S` from hp_erp/public with the framework router), each detached, logs under D:\\dev\\e2e-social\\logs, pids under D:\\dev\\e2e-social\\run.
                                     Makes the throw-away APP_KEY (app-key.secret) when there is none.
    python stack.py stop             stops all three (by their pid files) and deletes app-key.secret.   python stack.py status
    python stack.py proof            prints and saves config-proof.txt: where the publish bases point, which database, what `live` is, what an HTTPS request does
    python stack.py seed             the throw-away data on the DEV database (tenant 99502): writer, connectors, tokens (*.secret files, never shown)
    python stack.py session          session-admin.secret / session-writer.secret: the object a real sign-in gives the front end ({"userData", "gtgSession"}), for a browser (track Q2)
    python stack.py cleanup          removes every row the run wrote, prints before / after counts, deletes the *.secret token files
    python stack.py php <script.php> [args]      any helper of this folder (dbh.php ...) with the child environment
    python stack.py artisan <command> [args]     php artisan with the child environment      python stack.py run-due     = artisan social:publish-due (one scheduler minute)
    python stack.py env              the child environment: key names and harmless values only

Order for a run:  start -> proof -> seed -> (python run-scenarios.py) -> cleanup -> stop.   Run `cleanup` even when a scenario failed.
Nothing here sends anything anywhere but 127.0.0.1: see q1env.py for the locks (platform bases, dead `live` connection, dead HTTPS proxy).
"""
import json
import os
import re
import subprocess
import sys
import time
import urllib.request

import q1env
from q1env import HP, Q1, STACK, MEDIA_ROOT, LOGS, RUN, PHP, NODE, PORTS

DETACHED = 0x00000008 | 0x00000200 | 0x08000000   # DETACHED_PROCESS | CREATE_NEW_PROCESS_GROUP | CREATE_NO_WINDOW


def ensure_dirs():
    for d in (STACK, MEDIA_ROOT, LOGS, RUN):
        d.mkdir(parents=True, exist_ok=True)


def listening(port):
    """pid listening on 127.0.0.1:port (or 0.0.0.0), or None."""
    out = subprocess.run(['netstat', '-ano', '-p', 'TCP'], capture_output=True, text=True).stdout
    for line in out.splitlines():
        parts = line.split()
        if len(parts) >= 5 and parts[0] == 'TCP' and parts[3] == 'LISTENING' and re.search(r'(127\.0\.0\.1|0\.0\.0\.0|\[::\]|\[::1\]):%d$' % port, parts[1]):
            return int(parts[4])
    return None


def pid_of(name):
    f = RUN / f'{name}.pid'
    try:
        return int(f.read_text().strip())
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
    """Like spawn(), but everything the process writes goes through logscrub.mjs first (a request line carries the query string, and the front end puts `token=` in it)."""
    logfile = LOGS / f'{name}.log'
    with open(logfile, 'ab') as handle:
        handle.write(f'\n===== start {time.strftime("%Y-%m-%d %H:%M:%S")} (tokens are removed from every line) =====\n'.encode())
    scrubber = subprocess.Popen([NODE, str(Q1 / 'logscrub.mjs'), str(logfile)], stdin=subprocess.PIPE, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, creationflags=DETACHED, close_fds=True)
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


def start():
    ensure_dirs()
    q1env.app_key()   # makes it when missing
    plain = {k: v for k, v in os.environ.items()}
    todo = [
        ('standin', PORTS['standin'], [NODE, str(Q1 / 'stand-in.mjs')], Q1, plain, f'http://127.0.0.1:{PORTS["standin"]}/__stats'),
        ('media', PORTS['media'], [NODE, str(Q1 / 'media-server.mjs'), str(MEDIA_ROOT)], Q1, plain, f'http://127.0.0.1:{PORTS["media"]}/__log'),
        ('laravel', PORTS['laravel'], [PHP, '-d', 'zend_extension=php_opcache.dll', '-d', 'opcache.enable_cli=1', '-d', 'opcache.memory_consumption=256', '-d', 'opcache.max_accelerated_files=30000',
                                       '-d', 'opcache.revalidate_freq=1', '-d', 'memory_limit=1024M', '-d', 'upload_max_filesize=64M', '-d', 'post_max_size=64M', '-d', 'max_execution_time=0',
                                       '-S', f'127.0.0.1:{PORTS["laravel"]}', str(HP / 'vendor' / 'laravel' / 'framework' / 'src' / 'Illuminate' / 'Foundation' / 'resources' / 'server.php')],
         HP / 'public', q1env.child_env(), f'http://127.0.0.1:{PORTS["laravel"]}/up'),
    ]
    for name, port, cmd, cwd, env, health in todo:
        holder = listening(port)
        if holder:
            if holder == pid_of(name):
                print(f'{name}: already running (pid {holder}, port {port})')
                continue
            raise SystemExit(f'{name}: port {port} is held by pid {holder}, which is not ours: nothing started for it (stop it, or ask who owns it)')
        pid = (spawn_scrubbed if name == 'laravel' else spawn)(name, cmd, cwd, env)
        print(f'{name}: started pid {pid} on 127.0.0.1:{port}')
        if not wait_http(health, 120):
            raise SystemExit(f'{name}: did not become ready; see {LOGS / (name + ".log")}')
    status()


def stop():
    for name in ('laravel', 'media', 'standin'):
        pid = pid_of(name)
        if pid and alive(pid):
            subprocess.run(['taskkill', '/PID', str(pid), '/T', '/F'], capture_output=True)
            print(f'{name}: stopped pid {pid}')
        else:
            print(f'{name}: not running')
        try:
            (RUN / f'{name}.pid').unlink()
        except FileNotFoundError:
            pass
        sp = pid_of(f'{name}-scrub')
        if sp and alive(sp):
            subprocess.run(['taskkill', '/PID', str(sp), '/T', '/F'], capture_output=True)
        try:
            (RUN / f'{name}-scrub.pid').unlink()
        except FileNotFoundError:
            pass
    time.sleep(1)
    for name, port in PORTS.items():
        holder = listening(port)
        if holder:
            print(f'WARNING: port {port} ({name}) is still held by pid {holder}')
    try:
        q1env.APP_KEY_FILE.unlink()
        print('app-key.secret deleted')
    except FileNotFoundError:
        pass


def status():
    for name, port in PORTS.items():
        holder = listening(port)
        print(f'{name:8s} port {port}: ' + (f'listening, pid {holder}' + ('' if holder == pid_of(name) else ' (NOT started by this script)') if holder else 'down'))
    return {name: listening(port) for name, port in PORTS.items()}


def run_helper(script, *args, quiet=False):
    code, out, err = q1env.run_php(Q1 / script if not os.path.isabs(script) else script, *args)
    if not quiet:
        sys.stdout.write(out)
        if err.strip():
            sys.stderr.write(err)
    return code, out, err


def need_running():
    s = {n: listening(p) for n, p in PORTS.items()}
    if not all(s.values()):
        raise SystemExit('the stack is not running (python stack.py start)')


def main(argv):
    q1env.utf8_stdout()
    cmd = argv[1] if len(argv) > 1 else ''
    if cmd == 'start':
        start()
    elif cmd == 'stop':
        stop()
    elif cmd == 'status':
        status()
    elif cmd == 'restart':
        stop()
        start()
    elif cmd == 'env':
        print(json.dumps(q1env.describe_env(), indent=2))
    elif cmd == 'proof':
        need_running()
        code, out, err = run_helper('proof.php', quiet=True)
        (Q1 / 'config-proof.txt').write_text(out, encoding='utf-8')
        print(out)
        if err.strip():
            print(err[:800])
        return code
    elif cmd == 'seed':
        need_running()
        return run_helper('seed.php')[0]
    elif cmd == 'session':
        return run_helper('session.php')[0]
    elif cmd == 'cleanup':
        code, out, err = run_helper('cleanup.php', quiet=True)
        (Q1 / 'cleanup-output.txt').write_text(out, encoding='utf-8')
        print(out)
        if err.strip():
            print(err[:800])
        if code == 0 or '--force-secrets' in argv:
            for f in ('token-admin.secret', 'token-writer.secret', 'token-outsider.secret', 'fake-platform-tokens.secret', 'session-admin.secret', 'session-writer.secret'):
                p = Q1 / f
                if p.exists():
                    p.unlink()
                    print(f'{f} deleted')
        else:
            print('cleanup was INCOMPLETE: the *.secret files are kept (the rows they belong to still exist). Look at the differences above, then run cleanup again.')
        return code
    elif cmd == 'php':
        return run_helper(argv[2], *argv[3:])[0]
    elif cmd == 'artisan':
        code, out, err = q1env.run_php(HP / 'artisan', *argv[2:])
        sys.stdout.write(q1env.scrub(out))
        sys.stderr.write(q1env.scrub(err))
        return code
    elif cmd == 'run-due':
        code, out, err = q1env.run_php(HP / 'artisan', 'social:publish-due')
        sys.stdout.write(q1env.scrub(out))
        sys.stderr.write(q1env.scrub(err))
        return code
    else:
        print(__doc__)
        return 1
    return 0


if __name__ == '__main__':
    sys.exit(main(sys.argv) or 0)
