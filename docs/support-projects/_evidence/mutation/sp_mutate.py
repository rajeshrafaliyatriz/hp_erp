"""
sp_mutate.py - a generic mutation runner for the Support Projects proofs (Track C, C5). Stdlib only. Run it with `python -I`.

    python -I sp_mutate.py mutants.json [--root C:/Users/MILAN/Downloads/hp_erp] [--out result.json] [--check] [--recover]

WHAT IT DOES. For each mutant {id, description, file, find, replace, tests}: apply it (the text `find` must occur EXACTLY once in `file`), run the named tests, REQUIRE at least one failure,
record which tests failed, restore the file; at the end compare every original byte for byte. A mutant whose tests all pass is SURVIVED (a weak test or an equivalent mutant: say which with
`"expect": "survived"` and the run still passes); a mutant that does not compile is INVALID (a stillborn mutant proves nothing: never counted as caught); a test run that executes no test is
NO_TESTS; a hang is TIMEOUT. Only KILLED mutants prove anything.

THE SPEC is either a JSON list of mutants, or an object {"root", "runner", "php", "phpunit", "phpunit_args", "paths", "node_args", "scan_dirs", "lock", "timeout_s", "mutants": [...]}.
A mutant may carry: "expect": "killed" (default) | "survived" (a known-equivalent mutant), "path" (a test file or folder for PHPUnit), "runner" ("phpunit" | "node" | "command"), "cmd" (for the
"command" runner: a list, "{tests}" is replaced), "note". Paths in `file` are relative to the root. Runners:
  phpunit  php <phpunit> --colors=never --no-progress --filter "<tests>" [args] [paths]           (default; `php` and `phpunit` are configurable)
  node     node --import tsx --test --test-reporter=tap <tests (a file or folder)>                  (for TypeScript files; add "node_args" to change)
  command  any command that exits non-zero when a test fails

SAFETY, in the order it happens (modelled on docs/platform-services/process-builder/_evidence/mutation/mutate_track_a.py, with the additions the brief asks for):
  1. The whole spec is validated BEFORE anything is touched (every `find` exactly once, files inside the root, UTF-8, no empty `tests`). One bad mutant stops the run (exit 2).
  2. It REFUSES TO START when `grep -rn MUTANT <scan_dirs>` already finds a marker (another sweep is in the tree, or a crashed one left it): exit 3. It also refuses when its own journal shows a
     file still mutated (a run that was killed): run with --recover to restore it from the backup.
  3. It takes the shared PHPUnit lock (D:/g2g-wpa1-work/phpunit.lock, a directory made with mkdir) ONCE for the whole run; waits for another holder; takes over a lock whose mtime is older than
     20 minutes (the stale rule); TOUCHES the lock before every mutant so nobody takes it over while this run is alive; releases it in a `finally`. The lock directory is kept EMPTY (other
     sessions rmdir it). Nothing is ever written inside it.
  4. The baseline (no mutation) must be green, or nothing is mutated (exit 5).
  5. Each mutant: the original bytes are saved to a backup file and a journal entry is written FIRST; the file is rewritten (and, unless --no-marker, a `MUTANT-C2-<id>` comment is appended so a
     concurrent sweep sees it); the tests run; the original bytes are written back in a `finally` and checked by hash.
  6. At the end every file is compared with its original BYTES (not only the hash); a difference is exit 6 and the original is written back from memory again.
  7. NEVER STOP IT FROM OUTSIDE (a killed process holds the lock and leaves a mutant in the tree). To stop it, create the STOP file named in the first line of output: the run restores the
     current file, releases the lock and exits 7 after the mutant in progress. Ctrl+C is handled the same way. If it is killed anyway, `--recover` puts the file back from the backup.
Exit codes: 0 every mutant ended as expected and every file is restored | 1 a mutant ended otherwise | 2 invalid spec | 3 refused to start | 4 lock not obtained | 5 baseline not green |
            6 a file differs from its original | 7 stopped by the STOP file or Ctrl+C.
"""
import argparse
import hashlib
import json
import os
import re
import signal
import subprocess
import sys
import time

DEFAULT_LOCK = "D:/g2g-wpa1-work/phpunit.lock"
STALE_SECONDS = 20 * 60
DEFAULT_STATE = "D:/dev/sp-scratch/C2/mutate-state"
CODE_EXT = (".php", ".ts", ".tsx", ".js", ".cjs", ".mjs", ".jsx", ".py")
SKIP_DIRS = {"node_modules", "vendor", ".git", ".next", "storage", "bootstrap", "__pycache__"}
MARKER = "MUTANT"
EXIT_OK, EXIT_UNEXPECTED, EXIT_SPEC, EXIT_REFUSED, EXIT_LOCK, EXIT_BASELINE, EXIT_RESTORE, EXIT_STOPPED = 0, 1, 2, 3, 4, 5, 6, 7


class StopRequested(Exception):
    pass


def log(msg):
    print(msg, flush=True)


def sha(data):
    return hashlib.sha256(data).hexdigest()


# ----------------------------------------------------------------------------------------------------------------------- spec
def load_spec(path, args):
    raw = json.load(open(path, encoding="utf-8"))
    cfg = {"mutants": raw} if isinstance(raw, list) else dict(raw)
    cfg.setdefault("mutants", [])
    for key in ("root", "runner", "php", "phpunit", "lock", "state_dir"):
        if getattr(args, key, None):
            cfg[key] = getattr(args, key)
    cfg.setdefault("runner", "phpunit")
    cfg.setdefault("php", "php")
    cfg.setdefault("lock", DEFAULT_LOCK)
    cfg.setdefault("timeout_s", 900)
    cfg["_spec_path"] = os.path.abspath(path)
    return cfg


def validate(cfg):
    """Return (problems, mutants). Reads each file ONCE as bytes and keeps them: these are the originals the run restores and compares."""
    problems = []
    root = cfg.get("root")
    if not root or not os.path.isdir(root):
        problems.append(f"root is not a directory: {root!r}")
        return problems, []
    root = os.path.abspath(root)
    cfg["root"] = root
    seen = set()
    out = []
    for i, m in enumerate(cfg["mutants"], 1):
        mid = str(m.get("id", f"#{i}"))
        where = f"mutant {mid}"
        for key in ("id", "file", "find", "replace", "tests"):
            if key not in m or (key != "replace" and m[key] in (None, "")):
                problems.append(f"{where}: missing '{key}'")
        if problems and any(p.startswith(where) for p in problems):
            continue
        if mid in seen:
            problems.append(f"{where}: duplicate id")
        seen.add(mid)
        full = os.path.abspath(os.path.join(root, m["file"]))
        if not (full == root or full.startswith(root + os.sep)):
            problems.append(f"{where}: file escapes the root: {m['file']}")
            continue
        if not os.path.isfile(full):
            problems.append(f"{where}: file not found: {m['file']}")
            continue
        data = open(full, "rb").read()
        try:
            text = data.decode("utf-8")
        except UnicodeDecodeError:
            problems.append(f"{where}: {m['file']} is not valid UTF-8 (the runner will not risk rewriting it)")
            continue
        nl = "\r\n" if "\r\n" in text else "\n"
        find = m["find"].replace("\r\n", "\n").replace("\n", nl)     # a CRLF file never matches an LF `find`: adapt, do not fail silently
        repl = m["replace"].replace("\r\n", "\n").replace("\n", nl)
        n = text.count(find)
        if n != 1:
            problems.append(f"{where}: the text to replace occurs {n} times in {m['file']}, not exactly once")
            continue
        if find == repl:
            problems.append(f"{where}: replace equals find (not a mutation)")
            continue
        expect = m.get("expect", "killed")
        if expect not in ("killed", "survived"):
            problems.append(f"{where}: expect must be 'killed' or 'survived'")
            continue
        out.append({**m, "id": mid, "_full": full, "_find": find, "_replace": repl, "_expect": expect})
    return problems, out


# ----------------------------------------------------------------------------------------------------------------------- markers and lock
def find_markers(root, scan_dirs, ignore=()):
    hits = []
    for base in scan_dirs:
        top = os.path.join(root, base)
        for d, dirs, files in os.walk(top):
            dirs[:] = [x for x in dirs if x not in SKIP_DIRS]
            for name in files:
                if not name.endswith(CODE_EXT):
                    continue
                p = os.path.join(d, name)
                if os.path.abspath(p) in ignore:
                    continue
                try:
                    with open(p, "r", encoding="utf-8", errors="replace") as fh:
                        if MARKER in fh.read():
                            hits.append(os.path.relpath(p, root).replace("\\", "/"))
                except OSError:
                    pass
    return hits


def acquire_lock(lock, timeout_min, poll_s=5.0):
    deadline = time.time() + timeout_min * 60
    announced = False
    while True:
        try:
            os.mkdir(lock)
            return True
        except FileExistsError:
            try:
                if time.time() - os.path.getmtime(lock) > STALE_SECONDS:
                    os.rmdir(lock)   # the stale rule: nobody touched it for 20 minutes. rmdir only removes an EMPTY directory, which is how this lock is always kept
                    log(f"took over a stale lock: {lock}")
                    continue
            except OSError:
                pass
            if time.time() > deadline:
                return False
            if not announced:
                log(f"waiting for the PHPUnit lock {lock} (held by another run)...")
                announced = True
            time.sleep(poll_s)


def refresh_lock(lock):
    try:
        os.utime(lock, None)
    except OSError:
        pass


# ----------------------------------------------------------------------------------------------------------------------- running tests
def build_command(cfg, m):
    runner = m.get("runner", cfg["runner"])
    root = cfg["root"]
    if runner == "phpunit":
        phpunit = cfg.get("phpunit") or os.path.join(root, "vendor", "phpunit", "phpunit", "phpunit")
        cmd = [cfg["php"], phpunit, "--colors=never", "--no-progress"]
        tests = m.get("tests")
        if tests and not tests.endswith(".php"):
            cmd += ["--filter", tests]
        cmd += list(cfg.get("phpunit_args", []))
        if tests and tests.endswith(".php"):
            cmd.append(tests)
        path = m.get("path")
        for p in ([path] if path else cfg.get("paths", [])):
            cmd.append(p)
        return cmd, runner
    if runner == "node":
        cmd = [cfg.get("node", "node")] + list(cfg.get("node_args", ["--import", "tsx", "--test", "--test-reporter=tap"]))
        cmd += [m["tests"]]
        return cmd, runner
    if runner == "command":
        template = m.get("cmd") or cfg.get("cmd")
        if not template:
            raise ValueError("runner 'command' needs 'cmd'")
        return [c.replace("{tests}", m["tests"]) for c in template], runner
    raise ValueError(f"unknown runner {runner!r}")


def run_tests(cfg, m, timeout_s):
    cmd, runner = build_command(cfg, m)
    t0 = time.time()
    try:
        p = subprocess.run(cmd, cwd=cfg["root"], capture_output=True, text=True, encoding="utf-8", errors="replace", timeout=timeout_s)
        return {"rc": p.returncode, "output": (p.stdout or "") + (p.stderr or ""), "seconds": round(time.time() - t0, 1), "timed_out": False, "runner": runner}
    except subprocess.TimeoutExpired as e:
        out = ((e.stdout or b"") if isinstance(e.stdout, bytes) else (e.stdout or "")) if e else ""
        return {"rc": None, "output": out if isinstance(out, str) else out.decode("utf-8", "replace"), "seconds": round(time.time() - t0, 1), "timed_out": True, "runner": runner}


def classify(r):
    """One of KILLED / SURVIVED / INVALID / NO_TESTS / TIMEOUT, with the names of the failing tests."""
    out, rc = r["output"], r["rc"]
    failing = []
    if r["runner"] == "node":
        failing = [x.strip() for x in re.findall(r"^\s*not ok \d+ - (.+)$", out, re.M)][:8]
        total = re.search(r"^# tests (\d+)", out, re.M)
        fails = re.search(r"^# fail (\d+)", out, re.M)
        summary = f"tests {total.group(1) if total else '?'}, fail {fails.group(1) if fails else '?'}"
        ran = (int(total.group(1)) if total else 1) > 0
    else:
        failing = [x.strip() for x in re.findall(r"^\d+\) (\S+)", out, re.M)][:8]
        m_ok = re.search(r"OK \((\d+) tests?, (\d+) assertions?\)", out)
        m_tests = re.search(r"Tests: \d+, Assertions: \d+[^\n]*", out)
        ran = not re.search(r"No tests executed", out)
        summary = m_tests.group(0) if m_tests else (m_ok.group(0) if m_ok else "")
    if r["timed_out"]:
        return {"status": "TIMEOUT", "failing": [], "summary": "timed out after " + str(r["seconds"]) + " s", "kill_kind": None}
    if re.search(r"(PHP )?Parse error|syntax error, unexpected|SyntaxError|Unexpected token|TransformError|Transform failed|error TS\d+:", out) and not failing:
        why = re.search(r"(Parse error[^\n]*|syntax error[^\n]*|SyntaxError[^\n]*|Transform failed[^\n]*|error TS\d+[^\n]*)", out)
        return {"status": "INVALID", "failing": [], "summary": "the mutant does not compile: " + (why.group(0)[:160] if why else ""), "kill_kind": None}
    if not ran:
        return {"status": "NO_TESTS", "failing": [], "summary": "no test was executed", "kill_kind": None}
    if rc == 0:
        return {"status": "SURVIVED", "failing": [], "summary": summary, "kill_kind": None}
    kind = "assertion" if failing else "fatal"
    return {"status": "KILLED", "failing": failing, "summary": summary or f"exit code {rc}", "kill_kind": kind}


# ----------------------------------------------------------------------------------------------------------------------- main
def append_marker(path, mutated_text, mid):
    """A comment at the end of the file so a concurrent sweep (and this runner's own start check) can see a mutant is in the tree. Skipped when the file ends in HTML mode or is not code."""
    if not path.endswith(CODE_EXT):
        return mutated_text, False
    if path.endswith(".php") and mutated_text.rfind("?>") > mutated_text.rfind("<?php"):
        return mutated_text, False
    nl = "\r\n" if "\r\n" in mutated_text else "\n"
    comment = "#" if path.endswith(".py") else "//"
    return mutated_text.rstrip("\r\n") + nl + f"{comment} {MARKER}-C2-{mid}" + nl, True


def main():
    ap = argparse.ArgumentParser(description="generic mutation runner (see the module docstring)")
    ap.add_argument("spec")
    ap.add_argument("--root")
    ap.add_argument("--runner", choices=["phpunit", "node", "command"])
    ap.add_argument("--php")
    ap.add_argument("--phpunit")
    ap.add_argument("--lock")
    ap.add_argument("--state-dir", dest="state_dir")
    ap.add_argument("--out")
    ap.add_argument("--scan-dir", action="append", dest="scan_dirs")
    ap.add_argument("--lock-timeout-min", type=float, default=60.0)
    ap.add_argument("--lock-poll-s", type=float, default=5.0)
    ap.add_argument("--timeout-s", type=int)
    ap.add_argument("--no-marker", action="store_true")
    ap.add_argument("--check", action="store_true", help="validate the spec and print the plan; touch nothing, take no lock")
    ap.add_argument("--recover", action="store_true", help="restore a file left mutated by a killed run (from its backup) and exit")
    args = ap.parse_args()

    cfg = load_spec(args.spec, args)
    if args.timeout_s:
        cfg["timeout_s"] = args.timeout_s
    stem = os.path.splitext(os.path.basename(cfg["_spec_path"]))[0]
    state = os.path.abspath(cfg.get("state_dir") or os.path.join(DEFAULT_STATE, stem))
    journal_path = os.path.join(state, "journal.json")
    stop_file = os.path.join(state, "STOP")
    out_path = args.out or (os.path.splitext(cfg["_spec_path"])[0] + "-result.json")
    scan_dirs = args.scan_dirs or cfg.get("scan_dirs") or (["app", "routes", "config"] if cfg["runner"] == "phpunit" else ["lib", "components", "services", "app"])

    # ---- --recover: put back what a killed run left
    if args.recover:
        if not os.path.isfile(journal_path):
            log("nothing to recover (no journal).")
            return EXIT_OK
        j = json.load(open(journal_path, encoding="utf-8"))
        bad = 0
        for e in j.get("mutated", []):
            data = open(e["backup"], "rb").read()
            if sha(data) != e["sha256"]:
                log(f"BACKUP DAMAGED for {e['file']}: not restoring")
                bad += 1
                continue
            open(e["file"], "wb").write(data)
            log(f"restored {e['file']} from {e['backup']}")
        if not bad:
            os.remove(journal_path)
        return EXIT_RESTORE if bad else EXIT_OK

    # ---- refuse to start. These two checks come BEFORE the spec is validated: after a crash the target file is mutated, so validation would answer "text not found" (exit 2) and hide the real cause.
    if os.path.isfile(journal_path):
        j = json.load(open(journal_path, encoding="utf-8"))
        if j.get("mutated"):
            log("REFUSING TO START: the journal says a previous run left these files mutated: " + ", ".join(e["file"] for e in j["mutated"]) + ". Run with --recover first.")
            return EXIT_REFUSED
    if not args.check and cfg.get("root") and os.path.isdir(cfg["root"]):
        markers = find_markers(os.path.abspath(cfg["root"]), scan_dirs)
        if markers:
            log("REFUSING TO START: a MUTANT marker is already in the tree (another sweep, or a crashed one): " + ", ".join(markers[:12]))
            return EXIT_REFUSED

    problems, mutants = validate(cfg)
    if problems:
        log("SPEC PROBLEMS (nothing was touched):")
        for p in problems:
            log("  - " + p)
        return EXIT_SPEC
    if not mutants:
        log("the spec holds no mutants (nothing was touched).")
        return EXIT_SPEC
    if args.check:
        for m in mutants:
            cmd, _ = build_command(cfg, m)
            log(f"OK {m['id']:<8} {m['file']}  expect {m['_expect']}  tests: {m['tests']}")
        log("command: " + " ".join(build_command(cfg, mutants[0])[0]))
        log(f"{len(mutants)} mutants validated; scan dirs {scan_dirs}; lock {cfg['lock']}; state {state}")
        return EXIT_OK

    root = cfg["root"]
    os.makedirs(state, exist_ok=True)
    log(f"STOP FILE (create it to stop cleanly): {stop_file}")
    if os.path.exists(stop_file):
        os.remove(stop_file)

    originals = {m["_full"]: open(m["_full"], "rb").read() for m in mutants}
    original_hash = {f: sha(d) for f, d in originals.items()}
    results = []
    got_lock = False
    stopped = False
    started = time.strftime("%Y-%m-%dT%H:%M:%S")

    def on_signal(signum, frame):
        raise StopRequested(f"signal {signum}")
    for name in ("SIGINT", "SIGTERM", "SIGBREAK"):
        if hasattr(signal, name):
            try:
                signal.signal(getattr(signal, name), on_signal)
            except (ValueError, OSError):
                pass

    def write_journal(mutated):
        tmp = journal_path + ".tmp"
        with open(tmp, "w", encoding="utf-8") as fh:
            json.dump({"mutated": mutated, "at": time.strftime("%Y-%m-%dT%H:%M:%S"), "pid": os.getpid()}, fh)
            fh.flush()
            os.fsync(fh.fileno())
        os.replace(tmp, journal_path)

    rc_exit = EXIT_OK
    try:
        got_lock = acquire_lock(cfg["lock"], args.lock_timeout_min, args.lock_poll_s)
        if not got_lock:
            log(f"COULD NOT GET THE LOCK {cfg['lock']} within {args.lock_timeout_min} minutes; nothing was touched.")
            return EXIT_LOCK
        log(f"holding the lock {cfg['lock']}")
        markers = find_markers(root, scan_dirs)
        if markers:
            log("REFUSING TO START (marker appeared while waiting for the lock): " + ", ".join(markers[:12]))
            return EXIT_REFUSED

        selections = []
        for m in mutants:
            sel = (m["tests"], m.get("path"), m.get("runner"), json.dumps(m.get("cmd")))
            if sel not in selections:
                selections.append(sel)
        for tests, path, runner, cmd_json in selections:     # every distinct test selection must be green BEFORE anything is mutated
            refresh_lock(cfg["lock"])
            probe = {"tests": tests, "path": path}
            if runner:
                probe["runner"] = runner
            if json.loads(cmd_json):
                probe["cmd"] = json.loads(cmd_json)
            base = run_tests(cfg, probe, cfg["timeout_s"])
            verdict = classify(base)
            green = verdict["status"] == "SURVIVED"
            results.append({"mutant": f"BASELINE ({tests}), no mutation", "status": "GREEN" if green else verdict["status"], "summary": verdict["summary"], "seconds": base["seconds"]})
            log(f"baseline {tests}: {'green' if green else verdict['status']}  {verdict['summary']}")
            if not green:
                log("BASELINE IS NOT GREEN: nothing was mutated. Output tail:\n" + base["output"][-600:])
                rc_exit = EXIT_BASELINE
                return rc_exit

        for number, m in enumerate(mutants, 1):
            if os.path.exists(stop_file):
                stopped = True
                log("STOP file found: finishing here.")
                break
            refresh_lock(cfg["lock"])
            full = m["_full"]
            data = originals[full]
            text = data.decode("utf-8")
            mutated = text.replace(m["_find"], m["_replace"], 1)
            mutated, marked = (mutated, False) if args.no_marker else append_marker(full, mutated, m["id"])
            backup = os.path.join(state, f"{m['id']}-{os.path.basename(full)}.orig")
            with open(backup, "wb") as fh:
                fh.write(data)
                fh.flush()
                os.fsync(fh.fileno())
            write_journal([{"id": m["id"], "file": full, "backup": backup, "sha256": original_hash[full]}])
            entry = {"number": number, "id": m["id"], "description": m.get("description", ""), "file": m["file"], "expect": m["_expect"], "tests": m["tests"], "marker_added": marked}
            try:
                open(full, "wb").write(mutated.encode("utf-8"))
                r = run_tests(cfg, m, cfg["timeout_s"])
                v = classify(r)
                after = find_markers(root, scan_dirs, ignore={os.path.abspath(full)})
                entry.update({"status": v["status"], "failing": v["failing"], "summary": v["summary"], "kill_kind": v["kill_kind"], "seconds": r["seconds"], "other_markers_during_run": after})
                if v["status"] in ("SURVIVED", "INVALID", "NO_TESTS", "TIMEOUT"):
                    entry["output_tail"] = r["output"][-500:]
            finally:
                open(full, "wb").write(data)                       # the original bytes, always
                restored = sha(open(full, "rb").read()) == original_hash[full]
                entry["restored"] = restored
                if restored:
                    write_journal([])
                    try:
                        os.remove(backup)
                    except OSError:
                        pass
            ok = entry["status"] == "KILLED" if m["_expect"] == "killed" else entry["status"] == "SURVIVED"
            entry["as_expected"] = bool(ok and entry.get("restored") and not entry["other_markers_during_run"])
            results.append(entry)
            tag = {"KILLED": "KILLED ", "SURVIVED": "SURVIVED", "INVALID": "INVALID ", "NO_TESTS": "NO_TESTS", "TIMEOUT": "TIMEOUT "}[entry["status"]]
            log(f"{tag} {m['id']:<8} {'(as expected)' if entry['as_expected'] else '(NOT as expected: wanted ' + m['_expect'] + ')'}  {', '.join(entry['failing'][:3]) or entry['summary']}  [{entry['seconds']}s]")
            if entry.get("other_markers_during_run"):
                log("   CONTAMINATED: another MUTANT marker appeared in the tree during this run: " + ", ".join(entry["other_markers_during_run"][:5]))
    except StopRequested as e:
        stopped = True
        log(f"stopped ({e}): restoring and releasing.")
    finally:
        for f, data in originals.items():                           # whatever happened, put every original back
            try:
                if sha(open(f, "rb").read()) != original_hash[f]:
                    open(f, "wb").write(data)
            except OSError:
                open(f, "wb").write(data)
        try:
            write_journal([])
        except OSError:
            pass
        if got_lock:
            try:
                os.rmdir(cfg["lock"])
            except OSError:
                pass
    identical = all(open(f, "rb").read() == d for f, d in originals.items())
    mutant_rows = [r for r in results if "id" in r]
    summary = {
        "mutants": len(mutant_rows), "killed": sum(1 for r in mutant_rows if r["status"] == "KILLED"), "survived": sum(1 for r in mutant_rows if r["status"] == "SURVIVED"),
        "invalid": sum(1 for r in mutant_rows if r["status"] == "INVALID"), "no_tests": sum(1 for r in mutant_rows if r["status"] == "NO_TESTS"), "timeout": sum(1 for r in mutant_rows if r["status"] == "TIMEOUT"),
        "as_expected": sum(1 for r in mutant_rows if r.get("as_expected")), "files_restored_byte_for_byte": identical, "stopped": stopped, "started": started, "finished": time.strftime("%Y-%m-%dT%H:%M:%S"),
    }
    json.dump({"spec": cfg["_spec_path"], "root": root, "runner": cfg["runner"], "summary": summary, "results": results}, open(out_path, "w", encoding="utf-8"), indent=2)
    log(json.dumps(summary))
    log(f"result written to {out_path}")
    if not identical:
        log("A FILE DIFFERS FROM ITS ORIGINAL AFTER THE RUN (the originals were written back from memory; check git diff).")
        return EXIT_RESTORE
    if stopped:
        return EXIT_STOPPED
    if rc_exit != EXIT_OK:
        return rc_exit
    return EXIT_OK if summary["as_expected"] == summary["mutants"] else EXIT_UNEXPECTED


if __name__ == "__main__":
    sys.exit(main())
