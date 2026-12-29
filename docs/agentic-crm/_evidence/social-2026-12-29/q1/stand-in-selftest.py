"""The stand-in's own strictness, proved by breaking the request on purpose (the harness's equivalent of a mutation proof: each wrong request must be refused and the right one accepted).
It matters because a stand-in that accepts everything would make every scenario pass.  Run it with the stack up and no scenario running; it ends with a reset of the stand-in.

    python stand-in-selftest.py          prints one line per check and saves stand-in-selftest.txt
"""
import hashlib
import json
import os
import pathlib
import shutil
import sys

import requests

import q1env

q1env.utf8_stdout()
SI = 'http://127.0.0.1:8200'
OK = {'Authorization': 'Bearer selftest-token', 'Linkedin-Version': '202610', 'X-Restli-Protocol-Version': '2.0.0'}
LINES, FAILED = [], []
ORG = 'urn:li:organization:123456'


def check(name, cond, detail=''):
    LINES.append(f'{"PASS" if cond else "FAIL"}  {name}' + (f'   [{detail}]' if detail else ''))
    print(LINES[-1])
    if not cond:
        FAILED.append(name)


def last_entry():
    return requests.get(SI + '/__log').json()['entries'][-1]


requests.post(SI + '/__reset')
requests.post(SI + '/__scenario', json={'name': 'selftest'})

# ---- LinkedIn headers and the token
r = requests.get(SI + '/rest/posts', headers={k: v for k, v in OK.items() if k != 'Linkedin-Version'}, params={'q': 'author', 'author': ORG})
check('LinkedIn: a call without the Linkedin-Version header is refused (400)', r.status_code == 400, str(r.status_code))
r = requests.get(SI + '/rest/posts', headers={k: v for k, v in OK.items() if k != 'X-Restli-Protocol-Version'}, params={'q': 'author', 'author': ORG})
check('LinkedIn: a call without X-Restli-Protocol-Version is refused (400)', r.status_code == 400, str(r.status_code))
r = requests.get(SI + '/rest/posts', headers={k: v for k, v in OK.items() if k != 'Authorization'}, params={'q': 'author', 'author': ORG})
check('LinkedIn: a call without a token is refused (401)', r.status_code == 401, str(r.status_code))
r = requests.get(SI + '/rest/posts', headers=OK, params={'q': 'author', 'author': ORG})
check('LinkedIn: the finder without X-RestLi-Method: FINDER is refused (400)', r.status_code == 400, str(r.status_code))

# ---- LinkedIn video: parts, token, lengths, ETags
size = 5_000_000
r = requests.post(SI + '/rest/videos', params={'action': 'initializeUpload'}, headers=OK, json={'initializeUploadRequest': {'owner': ORG, 'fileSizeBytes': size, 'uploadCaptions': False, 'uploadThumbnail': False}})
video = r.json()['value']
parts = video['uploadInstructions']
check('LinkedIn: a 5,000,000 byte video is split into 2 parts of 4 MiB at most (first 0-4194303)', len(parts) == 2 and parts[0]['firstByte'] == 0 and parts[0]['lastByte'] == 4194303 and parts[1]['lastByte'] == size - 1, json.dumps([(p['firstByte'], p['lastByte']) for p in parts]))
data0 = os.urandom(parts[0]['lastByte'] + 1)
data1 = os.urandom(size - len(data0))
r = requests.put(parts[0]['uploadUrl'], data=data0, headers={'Authorization': 'Bearer selftest-token', 'Content-Type': 'application/octet-stream'})
check('LinkedIn: a video part sent WITH a token is refused (401), as LinkedIn documents', r.status_code == 401 and last_entry().get('note') == 'token_sent_on_video_part', f'{r.status_code} note={last_entry().get("note")}')
r = requests.put(parts[0]['uploadUrl'], data=data0[:1000], headers={'Content-Type': 'application/octet-stream'})
check('LinkedIn: a part of the wrong length is refused (400)', r.status_code == 400, str(r.status_code))
r = requests.put(parts[0]['uploadUrl'], data=data0, headers={'Content-Type': 'application/octet-stream'})
etag0 = r.headers.get('ETag')
check('LinkedIn: the right part without a token is accepted and answers an ETag', r.status_code == 200 and bool(etag0), f'{r.status_code} ETag={etag0}')
r = requests.post(SI + '/rest/videos', params={'action': 'finalizeUpload'}, headers=OK, json={'finalizeUploadRequest': {'video': video['video'], 'uploadToken': '', 'uploadedPartIds': [etag0.strip('"')]}})
check('LinkedIn: finalising before every part is uploaded is refused (400)', r.status_code == 400, str(r.status_code))
r = requests.put(parts[1]['uploadUrl'], data=data1, headers={'Content-Type': 'application/octet-stream'})
etag1 = r.headers.get('ETag')
r = requests.post(SI + '/rest/videos', params={'action': 'finalizeUpload'}, headers=OK, json={'finalizeUploadRequest': {'video': video['video'], 'uploadToken': '', 'uploadedPartIds': ['wrong', 'etags']}})
check('LinkedIn: finalising with ETags that are not the parts\' own is refused (400)', r.status_code == 400 and last_entry().get('note') == 'finalize_etag_mismatch', f'{r.status_code} note={last_entry().get("note")}')
r = requests.post(SI + '/rest/videos', params={'action': 'finalizeUpload'}, headers=OK, json={'finalizeUploadRequest': {'video': video['video'], 'uploadToken': '', 'uploadedPartIds': [etag0.strip('"'), etag1.strip('"')]}})
check('LinkedIn: finalising with the right ETags in order is accepted', r.status_code == 200, str(r.status_code))
post = {'author': ORG, 'commentary': 'x', 'visibility': 'PUBLIC', 'distribution': {'feedDistribution': 'MAIN_FEED', 'targetEntities': [], 'thirdPartyDistributionChannels': []}, 'lifecycleState': 'PUBLISHED', 'isReshareDisabledByAuthor': False}
r = requests.post(SI + '/rest/posts', headers=OK, json={**post, 'content': {'media': {'id': 'urn:li:video:DOES-NOT-EXIST'}}})
check('LinkedIn: a post that names a video LinkedIn does not have is refused (400)', r.status_code == 400, str(r.status_code))
r = requests.post(SI + '/rest/posts', headers=OK, json={**post, 'visibility': 'CONNECTIONS'})
check('LinkedIn: a post with another visibility than the one this module sends is refused (400)', r.status_code == 400, str(r.status_code))
r = requests.post(SI + '/rest/posts', headers=OK, json={**post, 'content': {'media': {'id': video['video']}}})
check('LinkedIn: a post that names the finished video is created (201) with the id in the x-restli-id header and an empty body', r.status_code == 201 and r.headers.get('x-restli-id', '').startswith('urn:li:share:') and r.text == '', f'{r.status_code} id={r.headers.get("x-restli-id")}')

# ---- LinkedIn picture: the picture upload NEEDS the token
r = requests.post(SI + '/rest/images', params={'action': 'initializeUpload'}, headers=OK, json={'initializeUploadRequest': {'owner': ORG}})
upload = r.json()['value']['uploadUrl']
r = requests.put(upload, data=b'JPEG', headers={'Content-Type': 'image/jpeg'})
check('LinkedIn: a picture upload WITHOUT a token is refused (401), as LinkedIn documents', r.status_code == 401, str(r.status_code))
r = requests.put(upload, data=b'JPEG', headers={'Content-Type': 'image/jpeg', 'Authorization': 'Bearer selftest-token'})
check('LinkedIn: a picture upload with the token is accepted (201)', r.status_code == 201, str(r.status_code))

# ---- Graph
r = requests.post(SI + '/v26.0/777/feed', data={'message': 'x'})
check('Graph: a call without a token is refused (400, code 2500)', r.status_code == 400 and r.json()['error']['code'] == 2500, str(r.status_code))
r = requests.post(SI + '/v26.0/777/feed', headers={'Authorization': 'Bearer selftest-token'}, data={})
check('Graph: a feed post with neither words nor a link is refused (400)', r.status_code == 400, str(r.status_code))

media_dir = pathlib.Path(r'D:\dev\e2e-social\media\public\q1-selftest')
media_dir.mkdir(parents=True, exist_ok=True)
try:
    (media_dir / 'pic.jpg').write_bytes(b'\xff\xd8\xff\xe0' + b'0' * 200 + b'\xff\xd9')
    (media_dir / 'pic.png').write_bytes(b'\x89PNG' + b'0' * 200)
    h = {'Authorization': 'Bearer selftest-token'}
    r = requests.post(SI + '/v26.0/888/media', headers=h, data={'image_url': 'https://scontent.example.com/x.jpg', 'caption': 'x'})
    bad = r.json()['id']
    entry = last_entry()
    check('Graph: an Instagram container whose picture cannot be fetched (not the local media server) is made in the ERROR state, and the stand-in refused to fetch it',
          entry['media_fetch']['reason'] == 'not_local' and requests.get(SI + f'/v26.0/{bad}', headers=h, params={'fields': 'status_code,status'}).json()['status_code'] == 'ERROR')
    r = requests.post(SI + '/v26.0/888/media_publish', headers=h, data={'creation_id': bad})
    check('Graph: publishing a container that is not FINISHED is refused (400, code 9007 "not ready")', r.status_code == 400 and r.json()['error']['code'] == 9007, f'{r.status_code} {r.json()["error"]["code"]}')
    r = requests.post(SI + '/v26.0/888/media', headers=h, data={'image_url': 'http://127.0.0.1:8300/public/q1-selftest/pic.png', 'caption': 'x'})
    png = r.json()['id']
    check('Graph: Instagram takes JPEG only: a PNG container ends in ERROR (code 2207005)', 'ERROR' == requests.get(SI + f'/v26.0/{png}', headers=h, params={'fields': 'status_code,status'}).json()['status_code'])
    r = requests.post(SI + '/v26.0/888/media', headers=h, data={'image_url': 'http://127.0.0.1:8300/public/q1-selftest/pic.jpg', 'caption': 'hello'})
    good = r.json()['id']
    fetched = last_entry()['media_fetch']
    check('Graph: a JPEG container from the local media server is FINISHED and the stand-in fetched exactly those bytes',
          fetched['ok'] and fetched['ctype'] == 'image/jpeg' and fetched['sha256'] == hashlib.sha256((media_dir / 'pic.jpg').read_bytes()).hexdigest(), json.dumps(fetched)[:140])
    r = requests.post(SI + '/v26.0/888/media_publish', headers=h, data={'creation_id': good})
    check('Graph: a FINISHED container publishes (200, an id)', r.status_code == 200 and 'id' in r.json(), str(r.status_code))
    r = requests.post(SI + '/v26.0/888/media_publish', headers=h, data={'creation_id': good})
    check('Graph: publishing the same container twice is refused and noted as a duplicate', r.status_code == 400 and last_entry().get('note') == 'duplicate_publish', f'{r.status_code} note={last_entry().get("note")}')
    r = requests.post(SI + '/v26.0/999/videos', headers=h, data={'file_url': 'http://127.0.0.1:8300/public/q1-selftest/pic.jpg', 'description': 'x', 'published': 'true'})
    check('Graph: a "video" that is really a picture is refused (400, code 389 "unable to fetch video file")', r.status_code == 400 and r.json()['error']['code'] == 389, f'{r.status_code}')
finally:
    shutil.rmtree(media_dir, ignore_errors=True)

# ---- the failure rules themselves
requests.post(SI + '/__fail', json={'match': r'^POST /v[\d.]+/55/feed$', 'times': 1, 'preset': 'fb_token_expired'})
r = requests.post(SI + '/v26.0/55/feed', headers={'Authorization': 'Bearer selftest-token'}, data={'message': 'x'})
check('rule: fb_token_expired answers HTTP 400 with code 190 / subcode 463 exactly once', r.status_code == 400 and r.json()['error']['code'] == 190 and r.json()['error']['error_subcode'] == 463)
r = requests.post(SI + '/v26.0/55/feed', headers={'Authorization': 'Bearer selftest-token'}, data={'message': 'x'})
check('rule: ... and the next call is answered normally (the rule is used up)', r.status_code == 200, str(r.status_code))
requests.post(SI + '/__fail', json={'match': r'^POST /v[\d.]+/55/feed$', 'times': 1, 'mode': 'status', 'status': 500, 'create': True, 'body_json': {'error': {'code': 2}}})
before = len([e for e in requests.get(SI + '/__log').json()['entries'] if e['method'] == 'POST'])
r = requests.post(SI + '/v26.0/55/feed', headers={'Authorization': 'Bearer selftest-token'}, data={'message': 'lost answer'})
listed = requests.get(SI + '/v26.0/55/feed', headers={'Authorization': 'Bearer selftest-token'}, params={'fields': 'id,message'}).json()['data']
check('rule: create=true loses only the ANSWER: HTTP 500, and the post is on the page', r.status_code == 500 and any(p['message'] == 'lost answer' for p in listed))
requests.post(SI + '/__fail', json={'match': r'^POST /v[\d.]+/55/feed$', 'times': 1, 'mode': 'status', 'status': 500, 'body_json': {'error': {'code': 2}}})
r = requests.post(SI + '/v26.0/55/feed', headers={'Authorization': 'Bearer selftest-token'}, data={'message': 'never created'})
listed = requests.get(SI + '/v26.0/55/feed', headers={'Authorization': 'Bearer selftest-token'}, params={'fields': 'id,message'}).json()['data']
check('rule: without create nothing is made: HTTP 500 and the post is NOT on the page', r.status_code == 500 and not any(p['message'] == 'never created' for p in listed))

# ---- the guards of the stand-in itself
r = requests.get(SI + '/v26.0/unknown/thing/here', headers={'Authorization': 'Bearer selftest-token'})
stats = requests.get(SI + '/__stats').json()
check('an address the stand-in does not know is answered 404 and counted as unhandled', r.status_code == 404 and stats['unhandled'] >= 1, f'{r.status_code} unhandled={stats["unhandled"]}')
r = requests.get(SI + '/v26.0/1/feed', headers={'Host': 'graph.facebook.com', 'Authorization': 'Bearer selftest-token'})
stats = requests.get(SI + '/__stats').json()
check('a request addressed to graph.facebook.com is refused (500) and counted', r.status_code == 500 and stats['host_refusals'] >= 1, f'{r.status_code} refusals={stats["host_refusals"]}')
check('no token value is ever stored: the log holds only fingerprints', 'selftest-token' not in json.dumps(requests.get(SI + '/__log').json()))

requests.post(SI + '/__reset')
(q1env.Q1 / 'stand-in-selftest.txt').write_text('\n'.join(LINES) + f'\n\n{len(LINES) - len(FAILED)} of {len(LINES)} checks passed\n', encoding='utf-8')
print(f'\n{len(LINES) - len(FAILED)} of {len(LINES)} checks passed')
sys.exit(1 if FAILED else 0)
