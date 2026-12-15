"""tally.py [folder with mutation-results-*.json]: the FINAL state of every distinct mutant (a later run of the same mutant replaces an earlier one; INVALID runs are ignored)."""
import glob, json, os, sys
from collections import Counter

folder = sys.argv[1] if len(sys.argv) > 1 else os.path.join(os.path.dirname(os.path.abspath(__file__)), "results")
files = sorted(glob.glob(os.path.join(folder, "mutation-results-*.json")), key=os.path.getmtime)
history, first, final = {}, {}, {}
for f in files:
    for r in json.load(open(f, encoding="utf-8")):
        history.setdefault(r["id"], []).append((os.path.basename(f), r["result"]))
        first.setdefault(r["id"], os.path.basename(f))
        if r["result"] in ("KILLED", "SURVIVED"):
            final[r["id"]] = r["result"]
print("distinct mutants:", len(history), "| killed:", sum(1 for v in final.values() if v == "KILLED"), "| survived:", sum(1 for v in final.values() if v == "SURVIVED"))
print("new mutants by the first file that ran them:", dict(Counter(first.values())))
print("survived once, killed by a later run (a test was added):", sum(1 for i, h in history.items() if any(x[1] == "SURVIVED" for x in h) and final.get(i) == "KILLED"))
for i, v in sorted(final.items()):
    if v == "SURVIVED":
        print("  not killed:", i, [x[0] + ":" + x[1] for x in history[i]])
