"""Re-point the front-end mutation specs at the scratch worktree (26 Dec 2026, Track C2).

Run from D:\\dev\\chain-merge\\c2-scratch: first gen_specs_fe.py (it writes the five specs into the current folder), then this script, which sets
repo = D:/dev/chain-merge/g2gv0 and backup_dir = D:/dev/chain-merge/c2-scratch/mut-fe in every spec (spec-w8-fe.json included).
"""
import glob
import json

REPO = "D:/dev/chain-merge/g2gv0"
BACKUPS = "D:/dev/chain-merge/c2-scratch/mut-fe"

for path in sorted(glob.glob("spec-w*-fe.json") + glob.glob("spec-w*-pin-*.json")):
    spec = json.load(open(path, encoding="utf-8"))
    spec["repo"] = REPO
    spec["backup_dir"] = BACKUPS
    json.dump(spec, open(path, "w", encoding="utf-8"), indent=1)
    print(path, len(spec["mutations"]), "mutations ->", spec["test"])
