"""Document numbers under a REAL race (23 Dec 2026): two servers (ports 8080 and 8081, the same dev database) create a quote for the SAME organisation at the same moment, many rounds.

    python ms_doc_numbers_race.py <admin of an organisation whose quotes are a numbered series, e.g. c_admin> [rounds, default 12]

A quote is made on each server in every round; a barrier releases both at once. Afterwards: every number is different, none is missing between the first and the last (the series is unbroken),
and no request failed. `artisan serve` / `php -S` is single-threaded, so a race needs TWO servers. Sentinel organisation only; nothing is sent. Never prints a token."""
import re
import sys
import threading

from ms_api import _session, call, short

who = sys.argv[1] if len(sys.argv) > 1 else "c_admin"
rounds = int(sys.argv[2]) if len(sys.argv) > 2 else 12
PORTS = ["http://127.0.0.1:8080", "http://127.0.0.1:8081"]
user = _session()[who]["user_id"]

made, failed = [], []
lock = threading.Lock()


def one(base, barrier):
    barrier.wait()
    status, r = call(who, "POST", "/api/crm/quotes", {"subject": "MS race proof (delete me)", "assignedTo": user, "shippingHandlingAmount": 0, "adjustment": 0}, base=base)
    number = ((r.get("data") if isinstance(r, dict) else None) or {}).get("quoteNo")
    with lock:
        (made if status == 201 and number else failed).append((status, number, short(r, 120)))


for _ in range(rounds):
    barrier = threading.Barrier(2)
    threads = [threading.Thread(target=one, args=(b, barrier)) for b in PORTS]
    for t in threads:
        t.start()
    for t in threads:
        t.join()

numbers = [n for _, n, _ in made]
print("created %d quotes, %d failed" % (len(numbers), len(failed)))
for f in failed[:5]:
    print("   failed:", f)
print("numbers:", numbers[:4], "...", numbers[-4:])
ok = True
if failed:
    ok = False
    print("FAIL some requests failed")
if len(set(numbers)) != len(numbers):
    ok = False
    print("FAIL a number was handed out twice:", sorted(n for n in set(numbers) if numbers.count(n) > 1))
sequence = sorted(int(m.group(1)) for n in numbers if (m := re.search(r"/(\d+)$", n)))
if sequence and sequence != list(range(sequence[0], sequence[0] + len(sequence))):
    ok = False
    print("FAIL the series has a gap or a jump:", sequence)
else:
    print("PASS %d numbers, all different, %d to %d with nothing missing" % (len(sequence), sequence[0], sequence[-1]) if sequence else "no numbers")
print("ALL PASS" if ok and sequence else "FAILED")
sys.exit(0 if ok and sequence else 1)
