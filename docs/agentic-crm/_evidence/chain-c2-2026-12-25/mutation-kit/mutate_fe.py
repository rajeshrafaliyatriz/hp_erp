#!/usr/bin/env python
"""
Mutation runner for chain C2 (front end, node --test).

usage: python mutate_fe.py <spec.json> <result.txt>

spec.json = {
  "repo": "C:/Users/MILAN/Downloads/g2gv0",
  "test": "lib/task/time-tracking.test.tsx",
  "env": {"TZ": "Asia/Kolkata"},
  "backup_dir": "...",
  "mutations": [ {"name": "...", "file": "components/...tsx", "find": "...", "replace": "...", "expect": ["part of a failing test title"]} ]  (or "edits": [{find, replace, count}])
}

The baseline (no mutation) must be green first. The mutated file is backed up byte for byte, restored and compared (filecmp, shallow=False) after every run.
A mutation whose anchor is not found exactly `count` times (default 1) is INVALID and nothing is written.
"""
import filecmp
import json
import os
import re
import shutil
import subprocess
import sys

NODE = "node"


def run_test(repo, test, env_extra):
    env = dict(os.environ)
    env.update(env_extra or {})
    proc = subprocess.run(
        [NODE, "--import", "tsx", "--test", test],
        cwd=repo, capture_output=True, text=True, encoding="utf-8", errors="replace", timeout=900, env=env, shell=False,
    )
    return proc.returncode, proc.stdout + proc.stderr


def failing(output):
    names = re.findall(r"^\s*not ok \d+ - (.+)$", output, flags=re.M)
    return [n.strip() for n in names]


def totals(output):
    def grab(key):
        m = re.search(rf"^# {key} (\d+)", output, flags=re.M)
        return int(m.group(1)) if m else -1
    return f"tests {grab('tests')} pass {grab('pass')} fail {grab('fail')}"


def main():
    spec = json.load(open(sys.argv[1], encoding="utf-8"))
    out_path = sys.argv[2]
    repo = spec["repo"]
    test = spec["test"]
    env_extra = spec.get("env", {})
    backup_dir = spec["backup_dir"]
    os.makedirs(backup_dir, exist_ok=True)
    lines = []

    def log(text=""):
        print(text, flush=True)
        lines.append(text)

    code, out = run_test(repo, test, env_extra)
    log(f"BASELINE {test} (env {env_extra}): exit {code}: {totals(out)}")
    if code != 0 or "# fail 0" not in out:
        log(out[-3000:])
        log("BASELINE IS NOT GREEN: aborting, nothing was mutated")
        open(out_path, "w", encoding="utf-8").write("\n".join(lines))
        return 2
    killed = survived = invalid = 0
    for m in spec["mutations"]:
        path = os.path.join(repo, m["file"])
        backup = os.path.join(backup_dir, m["name"] + "." + os.path.basename(m["file"]))
        shutil.copyfile(path, backup)
        raw = open(path, "rb").read()
        crlf = b"\r\n" in raw
        text = raw.decode("utf-8")
        if crlf:
            text = text.replace("\r\n", "\n")
        edits = m.get("edits") or [{"find": m["find"], "replace": m["replace"], "count": m.get("count", 1)}]
        mutated = text
        bad = None
        for e in edits:
            want = e.get("count", 1)
            if mutated.count(e["find"]) != want:
                bad = f"anchor found {mutated.count(e['find'])}x (wanted {want}): {e['find'][:70]!r}"
                break
            mutated = mutated.replace(e["find"], e["replace"])
        if bad:
            log(f"MUTATION {m['name']}: INVALID, {bad}")
            invalid += 1
            continue
        if crlf:
            mutated = mutated.replace("\n", "\r\n")
        try:
            open(path, "wb").write(mutated.encode("utf-8"))
            code, out = run_test(repo, test, env_extra)
        finally:
            shutil.copyfile(backup, path)
        same = filecmp.cmp(path, backup, shallow=False)
        open(os.path.join(backup_dir, m["name"] + ".out.txt"), "w", encoding="utf-8").write(out)
        fails = failing(out)
        expect = m.get("expect", [])
        hit = [t for t in fails if any(e in t for e in expect)] if expect else fails
        verdict = "KILLED" if (code != 0 or fails) else "SURVIVED"
        if verdict == "KILLED":
            killed += 1
        else:
            survived += 1
        log(f"MUTATION {m['name']}: {verdict} | exit {code} | {totals(out)}")
        log(f"    failing tests: {'; '.join(fails) if fails else '(none)'}")
        if expect:
            log(f"    expected one of {expect}: {'YES' if hit else 'NO'}")
        log(f"    file restored byte for byte (cmp): {'YES' if same else 'NO !!!'}")
        open(out_path, "w", encoding="utf-8").write("\n".join(lines))
        if not same:
            open(out_path, "w", encoding="utf-8").write("\n".join(lines))
            raise SystemExit("restore failed: " + path)
    code, out = run_test(repo, test, env_extra)
    log(f"AFTER RESTORE {test}: exit {code}: {totals(out)}")
    log(f"TOTAL killed={killed} survived={survived} invalid={invalid}")
    open(out_path, "w", encoding="utf-8").write("\n".join(lines))
    return 0


if __name__ == "__main__":
    sys.exit(main())
