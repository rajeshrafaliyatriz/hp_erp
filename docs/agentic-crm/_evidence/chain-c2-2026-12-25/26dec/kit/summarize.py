"""Turn the frontend mutation result files into one markdown table (26 Dec 2026, Track C2).

usage (from D:\\dev\\chain-merge\\c2-scratch): python summarize.py > summary.md

Reads res-<spec>.txt written by mutate_fe.py. A line "failing tests:" lists every `not ok` title, leaf tests and the suite (describe) that holds them; the suite titles are
taken out here by reading the describe(...) names of the test file, so the table names the leaf tests only.
"""
import json
import re

SPECS = [
    ("w9-fe", "lib/task/task-templates.test.tsx"),
    ("w9-pin-sla", "lib/task/sla-default-screen.test.tsx"),
    ("w7-pin-priority", "lib/task/priority-screens.test.tsx"),
    ("w7-fe", "lib/task/create-task-repeat.test.tsx"),
    ("w9-pin-guards", "lib/task/edit-form-guards.test.ts"),
    ("w8-fe", "lib/task/time-tracking.test.tsx"),
]
REPO = "D:/dev/chain-merge/g2gv0"
# the priority pin was strengthened after its first run (one survivor); the table shows the run after the fix
OVERRIDE = {"w7-pin-priority": "res-w7-pin-priority-rerun.txt"}


def describes(path):
    text = open(f"{REPO}/{path}", encoding="utf-8").read()
    names = set()
    for quote in ("'", '"', "`"):
        for m in re.finditer(r"describe\(" + quote + r"(.*?)" + quote + r"\s*,", text):
            names.add(m.group(1).replace("\\'", "'"))
    return names


total_killed = total_survived = total_invalid = 0
print("| Spec (test file) | Mutation | Killed by (leaf tests that failed) |")
print("|---|---|---|")
for spec, test in SPECS:
    try:
        lines = open(OVERRIDE.get(spec, f"res-{spec}.txt"), encoding="utf-8").read().splitlines()
    except FileNotFoundError:
        print(f"| {spec} | (no result file) | |")
        continue
    suites = describes(test)
    mutations = {m["name"]: m for m in json.load(open(f"spec-{spec}.json", encoding="utf-8"))["mutations"]}
    current = None
    for line in lines:
        m = re.match(r"MUTATION (\S+): (KILLED|SURVIVED|INVALID)", line)
        if m:
            current = (m.group(1), m.group(2))
            if m.group(2) == "SURVIVED":
                total_survived += 1
                print(f"| {spec} (`{test}`) | {current[0]} | **SURVIVED** |")
            elif m.group(2) == "INVALID":
                total_invalid += 1
                print(f"| {spec} (`{test}`) | {current[0]} | INVALID |")
            continue
        m = re.match(r"\s+failing tests: (.*)$", line)
        if m and current and current[1] == "KILLED":
            titles = [t.strip() for t in m.group(1).split("; ")]
            leaves = [t for t in titles if t not in suites]
            total_killed += 1
            print(f"| {spec} (`{test}`) | {current[0]} | {'; '.join(leaves)} |")
print()
print(f"killed {total_killed}, survived {total_survived}, invalid {total_invalid}")
