import glob
import json
import os
import sys

pattern = sys.argv[1] if len(sys.argv) > 1 else r"D:\dev\sp-scratch\B1\mutation-results-*.json"
total = killed = 0
for f in sorted(glob.glob(pattern)):
    d = json.load(open(f, encoding="utf-8"))
    k = sum(1 for r in d if r["result"] == "KILLED")
    s = [r["id"] for r in d if r["result"] == "SURVIVED"]
    i = [r for r in d if r["result"] == "INVALID"]
    hung = [r["id"] for r in d if r.get("why", "").startswith("the run hung")]
    total += len(d)
    killed += k
    print(f"{os.path.basename(f)}: {len(d)} mutations; killed {k} (of which hung {len(hung)}); survived {len(s)}; invalid {len(i)}")
    for x in s:
        print("   survived:", x)
    for x in i:
        print("   invalid:", x["id"], "-", x.get("why", "")[:100])
    for x in hung:
        print("   hung:", x)
print("TOTAL", total, "killed", killed)
