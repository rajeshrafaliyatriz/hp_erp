"""Compare the files of this task on disk now with the end-of-day manifest of 15 Dec 2026 (read only)."""
import re
import subprocess

MANIFEST = "C:/Users/MILAN/Downloads/hp_erp/docs/platform-services/process-builder/_evidence/MANIFEST-2026-12-15-end-of-day.txt"
REPOS = {"hp_erp": "C:/Users/MILAN/Downloads/hp_erp", "g2gv0": "C:/Users/MILAN/Downloads/g2gv0"}


def git(repo, *args):
    return subprocess.run(["git", "-C", repo, *args], capture_output=True).stdout.decode("utf-8", "replace")


text = open(MANIFEST, encoding="utf-8").read().split("\n")
current = None
sections = {}
for line in text:
    m = re.match(r"=== (\w+)", line)
    if m:
        current = m.group(1)
        sections[current] = {"A": [], "B": []}
        part = None
        continue
    if current is None:
        continue
    if line.startswith("-- A."):
        part = "A"
        continue
    if line.startswith("-- B."):
        part = "B"
        continue
    if line.startswith("-- C."):
        part = None
        continue
    if part == "A" and line.startswith("   "):
        sections[current]["A"].append(line.strip())
    if part == "B" and line.startswith("   "):
        sections[current]["B"].append(line.strip().split("   [")[0])

for name, repo in REPOS.items():
    A = sections[name]["A"]
    B = sections[name]["B"]
    missing_new, committed_since = [], []
    for f in A:
        path = repo + "/" + f
        exists = False
        import os
        exists = os.path.exists(path) or os.path.exists(repo + "/" + ("Docs" + f[4:] if f.startswith("docs/") else f))
        tracked = bool(git(repo, "ls-files", "--", f).strip())
        if not exists:
            missing_new.append(f)
        elif tracked:
            committed_since.append(f)
    changed_b = [f for f in B if not git(repo, "diff", "--stat", "--", f).strip()]
    print(f"{name}: manifest A={len(A)} new files, B={len(B)} shared files")
    print(f"   A missing on disk now: {len(missing_new)} {missing_new[:5]}")
    print(f"   A now tracked by git (somebody committed them): {len(committed_since)} {committed_since[:5]}")
    print(f"   B with NO diff any more (committed or reverted by somebody): {len(changed_b)} {changed_b}")
    untracked_now = set(l.strip() for l in git(repo, "ls-files", "--others", "--exclude-standard").splitlines())
    print(f"   untracked files now in the repository: {len(untracked_now)}")
