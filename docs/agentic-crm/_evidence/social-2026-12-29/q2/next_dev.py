"""Track Q2: start / stop / status of MY Next dev server on :3110, pointed at the Q1 Laravel stack (127.0.0.1:8100).

    python next_dev.py start     starts `node node_modules/next/dist/bin/next dev -p 3110` from g2gv0, detached, with NEXT_PUBLIC_API_BASE_URL_DEV=http://127.0.0.1:8100
    python next_dev.py stop      stops it (and its children) by the pid file
    python next_dev.py status

The API address is passed as an environment variable of the child only (a process variable beats .env). Log: D:\\dev\\e2e-social\\logs\\next-q2.log (the browser talks to
Laravel directly, so no token reaches this log; it is grepped at the end anyway).
"""
import os
import pathlib
import re
import subprocess
import sys
import time
import urllib.request

G2G = pathlib.Path(r'C:\Users\MILAN\Downloads\g2gv0')
LOGS = pathlib.Path(r'D:\dev\e2e-social\logs')
RUN = pathlib.Path(r'D:\dev\e2e-social\run')
PID = RUN / 'next-q2.pid'
DETACHED = 0x00000200 | 0x08000000   # CREATE_NEW_PROCESS_GROUP | CREATE_NO_WINDOW (NOT DETACHED_PROCESS: Next exited a few seconds after "Ready" without a console)


def listening(port):
    out = subprocess.run(['netstat', '-ano', '-p', 'TCP'], capture_output=True, text=True).stdout
    for line in out.splitlines():
        parts = line.split()
        if len(parts) >= 5 and parts[0] == 'TCP' and parts[3] == 'LISTENING' and re.search(r'(127\.0\.0\.1|0\.0\.0\.0|\[::\]|\[::1\]):%d$' % port, parts[1]):
            return int(parts[4])
    return None


def start():
    LOGS.mkdir(parents=True, exist_ok=True)
    RUN.mkdir(parents=True, exist_ok=True)
    holder = listening(3110)
    if holder:
        raise SystemExit(f'port 3110 is held by pid {holder}: stop it first')
    env = dict(os.environ)
    env['NEXT_PUBLIC_API_BASE_URL_DEV'] = 'http://127.0.0.1:8100'
    env['NEXT_TELEMETRY_DISABLED'] = '1'
    log = open(LOGS / 'next-q2.log', 'ab')
    log.write(f'\n===== start {time.strftime("%Y-%m-%d %H:%M:%S")} =====\n'.encode())
    log.flush()
    proc = subprocess.Popen(['node', 'node_modules/next/dist/bin/next', 'dev', '-p', '3110'], cwd=str(G2G), env=env, stdin=subprocess.DEVNULL, stdout=log, stderr=subprocess.STDOUT,
                            creationflags=DETACHED, close_fds=True)
    PID.write_text(str(proc.pid))
    print(f'next dev started, pid {proc.pid}; waiting for http://localhost:3110/login ...')
    end = time.time() + 180
    while time.time() < end:
        try:
            with urllib.request.urlopen('http://localhost:3110/login', timeout=60) as r:
                if r.status == 200:
                    print('ready (login page 200)')
                    return
        except Exception as e:
            last = e
        time.sleep(2)
    print('NOT ready after 180 s; see the log')


def stop():
    try:
        pid = int(PID.read_text().strip())
    except Exception:
        pid = None
    if pid:
        subprocess.run(['taskkill', '/PID', str(pid), '/T', '/F'], capture_output=True)
        print(f'stopped pid {pid}')
        try:
            PID.unlink()
        except FileNotFoundError:
            pass
    time.sleep(1)
    holder = listening(3110)
    print('port 3110: ' + (f'STILL held by pid {holder}' if holder else 'free'))


if __name__ == '__main__':
    cmd = sys.argv[1] if len(sys.argv) > 1 else ''
    if cmd == 'start':
        start()
    elif cmd == 'stop':
        stop()
    elif cmd == 'status':
        h = listening(3110)
        print('port 3110: ' + (f'listening, pid {h}' if h else 'free'))
    else:
        print(__doc__)
