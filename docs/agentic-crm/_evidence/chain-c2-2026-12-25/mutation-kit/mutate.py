#!/usr/bin/env python
"""
Mutation runner for chain C2 (backend, PHPUnit).

usage: python mutate.py <spec.json> <result.txt>

spec.json = {
  "repo": "C:/Users/MILAN/Downloads/hp_erp",
  "test": "tests/Feature/TaskManagement/TaskTimeTrackingRulesTest.php",
  "backup_dir": ".../scratchpad/c2/mut",
  "mutations": [ {"name": "...", "file": "app/...php", "find": "...", "replace": "...", "expect": ["test_name_fragment", ...]} ]
}

Every run happens while this script holds the SAME lock directory the shared phpunit-lock.sh uses, so no other track's PHPUnit run can see a mutated
file. The mutated file is backed up byte for byte first, restored afterwards and compared with cmp semantics (filecmp, shallow=False).
A baseline run (no mutation) must be green first, or the whole run is aborted: a command error would otherwise look like a 100% kill.
"""
import filecmp
import json
import os
import re
import shutil
import subprocess
import sys
import time

LOCK = "D:/g2g-wpa1-work/phpunit.lock"
PHP = "C:/xampp/php/php"


def acquire():
    for _ in range(720):
        try:
            os.mkdir(LOCK)
            return
        except FileExistsError:
            try:
                if time.time() - os.path.getmtime(LOCK) > 20 * 60:
                    os.rmdir(LOCK)
            except OSError:
                pass
            time.sleep(5)
    raise SystemExit("could not get the phpunit lock")


def release():
    try:
        os.rmdir(LOCK)
    except OSError:
        pass


def run_phpunit(repo, test):
    proc = subprocess.run(
        [PHP, "vendor/phpunit/phpunit/phpunit", "--colors=never", "--no-progress", test],
        cwd=repo, capture_output=True, text=True, encoding="utf-8", errors="replace", timeout=900,
    )
    return proc.returncode, proc.stdout + proc.stderr


def failed_tests(output):
    return sorted(set(re.findall(r"^\d+\) \S+::(\w+)", output, flags=re.M)))


def summary(output):
    for line in output.splitlines()[::-1]:
        if line.startswith("OK (") or line.startswith("Tests:") or line.startswith("FAILURES!") or line.startswith("ERRORS!"):
            return line.strip()
    return "(no summary line)"


def main():
    spec = json.load(open(sys.argv[1], encoding="utf-8"))
    out_path = sys.argv[2]
    repo = spec["repo"]
    test = spec["test"]
    backup_dir = spec["backup_dir"]
    os.makedirs(backup_dir, exist_ok=True)
    lines = []

    def log(text=""):
        print(text, flush=True)
        lines.append(text)

    acquire()
    try:
        code, out = run_phpunit(repo, test)
        log(f"BASELINE {test}: exit {code}: {summary(out)}")
        if code != 0 or "OK (" not in out:
            log(out[-3000:])
            log("BASELINE IS NOT GREEN: aborting, nothing was mutated")
            open(out_path, "w", encoding="utf-8").write("\n".join(lines))
            return 2
        killed = survived = invalid = 0
        for m in spec["mutations"]:
            # One mutation may edit several files: every edit may name its own "file" (default: the mutation's).
            edits = m.get("edits") or [{"find": m["find"], "replace": m["replace"], "count": m.get("count", 1)}]
            targets = {}
            bad = None
            for e in edits:
                rel = e.get("file", m["file"])
                path = os.path.join(repo, rel)
                if path not in targets:
                    targets[path] = open(path, "rb").read().decode("utf-8")
                want = e.get("count", 1)
                if targets[path].count(e["find"]) != want:
                    bad = f"anchor found {targets[path].count(e['find'])}x (wanted {want}) in {rel}: {e['find'][:70]!r}"
                    break
                targets[path] = targets[path].replace(e["find"], e["replace"])
            if bad:
                log(f"MUTATION {m['name']}: INVALID, {bad}")
                invalid += 1
                continue
            backups = {}
            for path in targets:
                backups[path] = os.path.join(backup_dir, m["name"] + "." + os.path.basename(path))
                shutil.copyfile(path, backups[path])
            lint_failed = None
            try:
                for path, mutated in targets.items():
                    open(path, "wb").write(mutated.encode("utf-8"))
                for path in targets:
                    if path.endswith(".php"):
                        lint = subprocess.run([PHP, "-l", path], capture_output=True, text=True)
                        if lint.returncode != 0:
                            lint_failed = f"{lint.stdout.strip()} {lint.stderr.strip()}"
                            break
                if lint_failed is None:
                    code, out = run_phpunit(repo, test)
            finally:
                for path, backup in backups.items():
                    shutil.copyfile(backup, path)
            same = all(filecmp.cmp(path, backup, shallow=False) for path, backup in backups.items())
            if lint_failed is not None:
                log(f"MUTATION {m['name']}: INVALID, php -l fails: {lint_failed}")
                invalid += 1
                if not same:
                    raise SystemExit("restore failed")
                continue
            fails = failed_tests(out)
            expect = m.get("expect", [])
            hit = [t for t in fails if any(e in t for e in expect)] if expect else fails
            verdict = "KILLED" if fails else "SURVIVED"
            if fails:
                killed += 1
            else:
                survived += 1
            log(f"MUTATION {m['name']}: {verdict} | exit {code} | {summary(out)}")
            log(f"    failing tests: {', '.join(fails) if fails else '(none)'}")
            if expect:
                log(f"    expected one of {expect}: {'YES' if hit else 'NO'}")
            log(f"    file(s) restored byte for byte (cmp): {'YES' if same else 'NO !!!'}")
            if not same:
                raise SystemExit("restore failed")
        # after the last restore the baseline must be green again
        code, out = run_phpunit(repo, test)
        log(f"AFTER RESTORE {test}: exit {code}: {summary(out)}")
        log(f"TOTAL killed={killed} survived={survived} invalid={invalid}")
    finally:
        release()
        open(out_path, "w", encoding="utf-8").write("\n".join(lines))
    return 0


if __name__ == "__main__":
    sys.exit(main())
