"""The parallel-process proof of "one journey per offer" on the REAL MariaDB (Stage B, step S2): many operating-system processes ask the journey factory to start the onboarding
of the SAME accepted offer at the SAME instant, the way the older reactor and a workflow step can, because both are run by the clock (`events:react` every ten minutes and
`automations:tick` every minute meet at every tenth minute). The database's own final counts are the verdict; nothing here reads the code.

    python e2e_onboarding_race.py <offers> <workers per offer>          (after:  php e2e_onboarding_db.php seed ; php e2e_onboarding_db.php seed_offers <offers>)

For each offer R1..Rn: start `workers` PHP processes, each boots the application and waits for a start time a few seconds ahead, then calls the factory. Afterwards the script
counts, per offer, the journeys that exist and what each worker was told. Exit code 0 only when EVERY offer has exactly one journey, nobody was told "created" twice, and no
worker failed. Sentinel organisation 99201 only.
"""
import json
import os
import subprocess
import sys
import time

ROOT = r'C:\Users\MILAN\Downloads\hp_erp'
HERE = os.path.dirname(os.path.abspath(__file__))
PHP = r'C:\xampp\php\php.exe'

offers_wanted = int(sys.argv[1]) if len(sys.argv) > 1 else 8
workers = int(sys.argv[2]) if len(sys.argv) > 2 else 6
manifest = json.load(open(os.path.join(HERE, 'e2e_onboarding_manifest.json'), encoding='utf-8'))
offers = [(k, v['offer']) for k, v in manifest['offers'].items() if k.startswith('R')][:offers_wanted]


def state():
    done = subprocess.run([PHP, os.path.join(HERE, 'e2e_onboarding_db.php'), 'state'], cwd=ROOT, capture_output=True, text=True, timeout=300)
    return json.loads(done.stdout.strip().splitlines()[-1])


rows = []
for key, offer in offers:
    start_at = time.time() + 6.0            # long enough for every worker to boot on a busy machine, short enough to stay one burst
    procs = [subprocess.Popen([PHP, os.path.join(HERE, 'e2e_onboarding_race_worker.php'), '99201', str(offer), '%.4f' % start_at], cwd=ROOT, stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True)
             for _ in range(workers)]
    told = []
    for p in procs:
        out, err = p.communicate(timeout=180)
        line = (out.strip().splitlines() or ['{"error": "no output: ' + (err or '').strip()[:100].replace('"', "'") + '"}'])[-1]
        told.append(json.loads(line))
    made = sum(1 for j in state()['journeys'] if j['offer'] == offer)
    created = sum(1 for t in told if t.get('outcome') == 'created')
    exists = sum(1 for t in told if t.get('outcome') == 'exists')
    failed = [t for t in told if 'error' in t]
    made_ms = [t['ms'] for t in told if t.get('outcome') == 'created']
    waited_ms = [t['ms'] for t in told if t.get('outcome') == 'exists']
    rows.append({'offer': key, 'journeys': made, 'told_created': created, 'told_exists': exists, 'failed': len(failed), 'failures': sorted({t['error'] + ': ' + t.get('message', '') for t in failed})[:2],
                 'created_took_ms': made_ms, 'others_waited_ms': sorted(waited_ms), 'failed_after_ms': sorted(t['ms'] for t in failed)})
    print('%-4s workers=%d  journeys made=%d  told "created"=%d  told "exists"=%d  failed=%d | making it took %s ms; the others waited %s ms; failures gave up after %s ms %s' % (
        key, workers, made, created, exists, len(failed), made_ms, sorted(waited_ms), sorted(t['ms'] for t in failed), rows[-1]['failures'] or ''), flush=True)

dupes = [r for r in rows if r['journeys'] != 1]
double_told = [r for r in rows if r['told_created'] > 1]
failed_any = [r for r in rows if r['failed']]
print('\n%d offers x %d simultaneous workers: offers with MORE THAN ONE journey: %d; offers where "created" was told twice: %d; offers where a worker failed: %d' % (len(rows), workers, len(dupes), len(double_told), len(failed_any)))
with open(os.path.join(HERE, 'e2e_onboarding_race_results.json'), 'w', encoding='utf-8') as f:
    json.dump({'workers_per_offer': workers, 'rows': rows}, f, indent=1)
sys.exit(0 if not dupes and not double_told and not failed_any else 1)
