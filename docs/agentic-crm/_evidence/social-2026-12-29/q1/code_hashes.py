"""Which product code was under test: SHA-256 and modification time of every file the publishing path runs, so a result can be tied to exact files (other tracks edit this working tree).
    python code_hashes.py <label>      writes code-under-test-<label>.txt
"""
import datetime
import hashlib
import pathlib
import sys

import q1env

HP = q1env.HP
FILES = sorted(set(
    [p for p in (HP / 'app' / 'Domain' / 'Social').glob('*.php')]
    + [HP / 'app' / 'Http' / 'Controllers' / 'Api' / 'Social' / 'SocialPostController.php', HP / 'app' / 'Console' / 'Commands' / 'PublishDueSocialPosts.php',
       HP / 'config' / 'social_publishing.php', HP / 'config' / 'signals_connectors.php', HP / 'routes' / 'api.php', HP / 'routes' / 'console.php',
       HP / 'app' / 'Domain' / 'Signals' / 'Ingestion' / 'DataConnector.php']
    + [p for p in (HP / 'database' / 'migrations').glob('2027_02_07_09*.php')]))
label = sys.argv[1] if len(sys.argv) > 1 else 'now'
lines = [f'code under test, {label}, taken {datetime.datetime.now().strftime("%Y-%m-%d %H:%M:%S")} (this laptop\'s clock)']
for f in FILES:
    data = f.read_bytes()
    lines.append(f'{hashlib.sha256(data).hexdigest()}  {datetime.datetime.fromtimestamp(f.stat().st_mtime).strftime("%H:%M:%S")}  {f.relative_to(HP).as_posix()}')
out = q1env.Q1 / f'code-under-test-{label}.txt'
out.write_text('\n'.join(lines) + '\n', encoding='utf-8')
print('\n'.join(lines))
