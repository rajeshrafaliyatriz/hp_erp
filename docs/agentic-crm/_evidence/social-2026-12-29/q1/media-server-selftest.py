"""Checks media-server.mjs against a temporary folder (never the real media root): types, HEAD, Range (what a <video> element sends), traversal, host check."""
import os
import pathlib
import subprocess
import sys
import time

import requests

Q1 = pathlib.Path(__file__).resolve().parent
root = Q1 / '_media-test-root'
(root / 'public' / 'g2g_social' / '99502').mkdir(parents=True, exist_ok=True)
data = os.urandom(10000)
(root / 'public' / 'g2g_social' / '99502' / 'v.mp4').write_bytes(data)
(root / 'public' / 'g2g_social' / '99502' / 'p.jpg').write_bytes(b'\xff\xd8\xff' + os.urandom(100))
(root.parent / 'secret-outside.txt').write_text('outside the root')
proc = subprocess.Popen(['node', str(Q1 / 'media-server.mjs'), str(root)], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
ok = True


def check(name, cond, detail=''):
    global ok
    ok &= bool(cond)
    print(('PASS' if cond else 'FAIL'), name, detail)


try:
    time.sleep(1.5)
    B = 'http://127.0.0.1:8300'
    r = requests.get(B + '/public/g2g_social/99502/p.jpg')
    check('GET a JPEG: 200, image/jpeg', r.status_code == 200 and r.headers['content-type'] == 'image/jpeg' and len(r.content) == 103, f'{r.status_code} {r.headers.get("content-type")}')
    r = requests.get(B + '/public/g2g_social/99502/v.mp4')
    check('GET an MP4: 200, video/mp4, accept-ranges, whole file', r.status_code == 200 and r.headers['content-type'] == 'video/mp4' and r.headers['accept-ranges'] == 'bytes' and r.content == data)
    r = requests.head(B + '/public/g2g_social/99502/v.mp4')
    check('HEAD: 200 with the length and no body', r.status_code == 200 and r.headers['content-length'] == '10000' and r.content == b'')
    r = requests.get(B + '/public/g2g_social/99502/v.mp4', headers={'Range': 'bytes=0-99'})
    check('Range 0-99: 206 with 100 bytes (what a video element asks first)', r.status_code == 206 and r.content == data[:100] and r.headers['content-range'] == 'bytes 0-99/10000')
    r = requests.get(B + '/public/g2g_social/99502/v.mp4', headers={'Range': 'bytes=9000-'})
    check('Range 9000-: 206 with the tail', r.status_code == 206 and r.content == data[9000:])
    r = requests.get(B + '/public/g2g_social/99502/v.mp4', headers={'Range': 'bytes=-500'})
    check('Range -500: the last 500 bytes', r.status_code == 206 and r.content == data[-500:])
    r = requests.get(B + '/public/g2g_social/99502/v.mp4', headers={'Range': 'bytes=20000-'})
    check('Range past the end: 416', r.status_code == 416)
    r = requests.get(B + '/public/g2g_social/99502/missing.jpg')
    check('a missing file is 404', r.status_code == 404)
    r = requests.get(B + '/..%2f..%2fsecret-outside.txt')
    check('a path that climbs out of the root is refused', r.status_code in (403, 404) and 'outside the root' not in r.text, str(r.status_code))
    r = requests.get(B + '/public/g2g_social/99502/../../../../secret-outside.txt')
    check('a literal ../ is normalised by the client or refused', 'outside the root' not in r.text, str(r.status_code))
    r = requests.post(B + '/public/g2g_social/99502/p.jpg')
    check('POST is refused (405)', r.status_code == 405)
    r = requests.get(B + '/public/g2g_social/99502/p.jpg', headers={'Host': 'media.example.com'})
    check('a request addressed to another host is refused (500)', r.status_code == 500)
    r = requests.get(B + '/__log')
    check('the log lists the requests', r.status_code == 200 and len(r.json()['entries']) >= 8)
finally:
    proc.terminate()
    time.sleep(0.5)
    import shutil
    shutil.rmtree(root, ignore_errors=True)
    (root.parent / 'secret-outside.txt').unlink(missing_ok=True)
sys.exit(0 if ok else 1)
