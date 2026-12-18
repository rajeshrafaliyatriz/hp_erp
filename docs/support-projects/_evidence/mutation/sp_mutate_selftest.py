"""
Self-test of sp_mutate.py (Track C, C5): every promise of the runner is exercised on a throwaway project under D:/dev/sp-scratch/C2/mut-selftest/ with a SCRATCH lock, never the shared one.
Each scenario states what must happen AND what must not (the file untouched, the lock not taken, the exit code), so a runner that merely "works on the happy path" fails here.

    python -I Docs/support-projects/_evidence/mutation/sp_mutate_selftest.py [--only=S05,S11]

Writes Docs/support-projects/_evidence/harness/c5_selftest_results.json. Exit 0 = every scenario passed.
(The real shared lock D:/g2g-wpa1-work/phpunit.lock is used only by the demo run of the runner itself, never here.)
"""
import hashlib
import json
import os
import shutil
import subprocess
import sys
import threading
import time

HERE = os.path.dirname(os.path.abspath(__file__))
RUNNER = os.path.join(HERE, "sp_mutate.py")
WORK = "D:/dev/sp-scratch/C2/mut-selftest"
DEMO = "D:/dev/sp-scratch/C2/mut-demo"
PHP = "C:/xampp/php/php"
PHPUNIT = "C:/Users/MILAN/Downloads/hp_erp/vendor/phpunit/phpunit/phpunit"
OUT = os.path.join(HERE, "..", "harness", "c5_selftest_results.json")
RULE = "src/ScheduleRule.php"
results = []


def sha(path):
    return hashlib.sha256(open(path, "rb").read()).hexdigest()


def fresh(name, crlf=False, bom=False):
    """A copy of the demo project, with its own lock path and state dir."""
    root = os.path.join(WORK, name)
    shutil.rmtree(root, ignore_errors=True)
    os.makedirs(root)
    for sub in ("src", "tests"):
        shutil.copytree(os.path.join(DEMO, sub), os.path.join(root, sub))
    for f in ("bootstrap.php", "phpunit.xml"):
        shutil.copy(os.path.join(DEMO, f), root)
    if crlf or bom:
        p = os.path.join(root, RULE)
        data = open(p, "rb").read().replace(b"\r\n", b"\n")
        if bom:
            data = data.replace(b"declare(strict_types=1);\n\n", b"")   # a BOM in front of <?php would otherwise break strict_types itself: the very trap this scenario is about
        if crlf:
            data = data.replace(b"\n", b"\r\n")
        if bom:
            data = b"\xef\xbb\xbf" + data
        open(p, "wb").write(data)
    return root


def spec(root, mutants, **extra):
    cfg = {"root": root, "runner": "phpunit", "php": PHP, "phpunit": PHPUNIT, "phpunit_args": ["--configuration", "phpunit.xml"], "scan_dirs": ["src"], "lock": root + "/test.lock",
           "state_dir": root + "/.state", "mutants": mutants}
    cfg.update(extra)
    p = os.path.join(root, "mutants.json")
    json.dump(cfg, open(p, "w", encoding="utf-8"), indent=1)
    return p


def mut(mid, find, replace, expect="killed", tests="ScheduleRuleTest", **extra):
    return {"id": mid, "description": mid, "file": RULE, "find": find, "replace": replace, "tests": tests, "expect": expect, **extra}


GOOD = mut("G1", "return new DateTimeImmutable($succStart) >= $earliest;", "return new DateTimeImmutable($succStart) > $earliest;")
EQUIV = mut("E1", "if ($lag > 365) {", "if ($lag >= 366) {", expect="survived")


def run(spec_path, *args, timeout=300):
    p = subprocess.run([sys.executable, "-I", RUNNER, spec_path, *args, "--lock-poll-s", "0.3"], capture_output=True, text=True, encoding="utf-8", errors="replace", timeout=timeout)
    return p.returncode, (p.stdout or "") + (p.stderr or "")


def scenario(sid, title):
    def deco(fn):
        fn._sid, fn._title = sid, title
        return fn
    return deco


@scenario("S01", "a `find` that is not in the file stops the run before anything is touched (exit 2)")
def s01():
    root = fresh("s01")
    before = sha(os.path.join(root, RULE))
    rc, out = run(spec(root, [mut("X", "this text is not in the file", "x")]))
    assert rc == 2, (rc, out)
    assert "occurs 0 times" in out, out
    assert sha(os.path.join(root, RULE)) == before and not os.path.exists(root + "/test.lock")
    return "exit 2, file and lock untouched"


@scenario("S02", "a `find` that occurs twice stops the run (exit 2): an ambiguous mutation is refused, not guessed")
def s02():
    root = fresh("s02")
    rc, out = run(spec(root, [mut("X", "return ", "return /*x*/ ")]))
    assert rc == 2 and "occurs" in out and "not exactly once" in out, (rc, out)
    return "exit 2"


@scenario("S03", "a MUTANT marker already in the tree: refuse to start (exit 3); no lock, no mutation")
def s03():
    root = fresh("s03")
    open(os.path.join(root, "src", "Foreign.php"), "w").write("<?php\n// MUTANT-OTHER-SWEEP in progress\n")
    before = sha(os.path.join(root, RULE))
    rc, out = run(spec(root, [GOOD]))
    assert rc == 3 and "REFUSING TO START" in out and "Foreign.php" in out, (rc, out)
    assert sha(os.path.join(root, RULE)) == before and not os.path.exists(root + "/test.lock")
    return "exit 3, names src/Foreign.php"


@scenario("S04", "a red baseline: nothing is mutated (exit 5), the lock is released")
def s04():
    root = fresh("s04")
    p = os.path.join(root, "tests", "ScheduleRuleTest.php")
    open(p, "w").write(open(p).read().replace("$this->assertFalse(ScheduleRule::fsOk('2026-12-17', '2026-12-17'));", "$this->assertTrue(ScheduleRule::fsOk('2026-12-17', '2026-12-17'));"))
    before = sha(os.path.join(root, RULE))
    rc, out = run(spec(root, [GOOD]))
    assert rc == 5 and "BASELINE IS NOT GREEN" in out, (rc, out)
    assert sha(os.path.join(root, RULE)) == before and not os.path.exists(root + "/test.lock")
    return "exit 5, lock released"


@scenario("S05", "the stale-lock rule: a lock nobody touched for 25 minutes is taken over")
def s05():
    root = fresh("s05")
    os.mkdir(root + "/test.lock")
    old = time.time() - 25 * 60
    os.utime(root + "/test.lock", (old, old))
    rc, out = run(spec(root, [GOOD]))
    assert rc == 0 and "took over a stale lock" in out, (rc, out)
    assert not os.path.exists(root + "/test.lock")
    return "exit 0, took over, released"


@scenario("S06", "a FRESH lock held by someone else is waited for, then given up (exit 4); the other holder's lock is left alone and nothing is mutated")
def s06():
    root = fresh("s06")
    os.mkdir(root + "/test.lock")
    before = sha(os.path.join(root, RULE))
    rc, out = run(spec(root, [GOOD]), "--lock-timeout-min", "0.04")
    assert rc == 4 and "COULD NOT GET THE LOCK" in out and "waiting for the PHPUnit lock" in out, (rc, out)
    assert os.path.isdir(root + "/test.lock"), "the runner removed a lock it did not own"
    assert sha(os.path.join(root, RULE)) == before
    return "exit 4, foreign lock left in place"


@scenario("S07", "a mutant that does not compile is INVALID, not 'caught' (exit 1), and the file is restored")
def s07():
    root = fresh("s07")
    before = sha(os.path.join(root, RULE))
    rc, out = run(spec(root, [mut("BAD", "return new DateTimeImmutable($succStart) >= $earliest;", "return new DateTimeImmutable($succStart) >= $earliest")]), "--out", root + "/r.json")
    assert rc == 1 and "INVALID" in out, (rc, out)
    r = json.load(open(root + "/r.json"))
    assert r["results"][-1]["status"] == "INVALID" and r["summary"]["killed"] == 0
    assert sha(os.path.join(root, RULE)) == before
    return "INVALID, file restored"


@scenario("S08", "a test selection that matches no test is not a pass: baseline NO_TESTS (exit 5)")
def s08():
    root = fresh("s08")
    rc, out = run(spec(root, [mut("N", "if ($lag > 365) {", "if ($lag >= 366) {", tests="NoSuchTestAnywhere")]), "--out", root + "/r.json")
    assert rc == 5 and "NO_TESTS" in out, (rc, out)
    return "exit 5, NO_TESTS"


@scenario("S09", "a mutant that was expected to be killed but survives (an equivalent mutant not declared as such) fails the run (exit 1)")
def s09():
    root = fresh("s09")
    rc, out = run(spec(root, [mut("EQ", "if ($lag > 365) {", "if ($lag >= 366) {", expect="killed")]), "--out", root + "/r.json")
    assert rc == 1 and "NOT as expected" in out, (rc, out)
    return "exit 1"


@scenario("S10", "the STOP file ends the run cleanly after the current mutant (exit 7): file restored, lock released")
def s10():
    root = fresh("s10")
    slow = [sys.executable, "-c", "import time; time.sleep(3)"]
    ms = [mut(f"C{i}", "return new DateTimeImmutable($succStart) >= $earliest;", f"return new DateTimeImmutable($succStart) >= $earliest; /* {i} */", expect="survived", runner="command", cmd=slow, tests="x") for i in range(1, 5)]
    sp = spec(root, ms)
    p = subprocess.Popen([sys.executable, "-I", RUNNER, sp, "--lock-poll-s", "0.3", "--out", root + "/r.json"], stdout=subprocess.PIPE, stderr=subprocess.STDOUT, text=True)
    time.sleep(5.5)
    open(root + "/.state/STOP", "w").write("stop")
    out, _ = p.communicate(timeout=120)
    assert p.returncode == 7 and "STOP file found" in out, (p.returncode, out)
    r = json.load(open(root + "/r.json"))
    done = [x for x in r["results"] if "id" in x]
    assert 1 <= len(done) < 4 and r["summary"]["files_restored_byte_for_byte"] and not os.path.exists(root + "/test.lock")
    return f"exit 7 after {len(done)} of 4 mutants, restored, released"


@scenario("S11", "a run killed mid-mutant: the file stays mutated, the journal refuses a new start, --recover restores the exact bytes")
def s11():
    root = fresh("s11")
    path = os.path.join(root, RULE)
    before = open(path, "rb").read()
    # the baseline (file not yet mutated) answers at once; the run with the mutant in place hangs, so the kill lands in the middle of a mutant
    slow = [sys.executable, "-c", "import time; time.sleep(60 if 'MUTANT-C2-K' in open('src/ScheduleRule.php').read() else 0)"]
    sp = spec(root, [mut("K", "return new DateTimeImmutable($succStart) >= $earliest;", "return new DateTimeImmutable($succStart) > $earliest;", runner="command", cmd=slow, tests="x")])
    p = subprocess.Popen([sys.executable, "-I", RUNNER, sp, "--lock-poll-s", "0.3"], stdout=subprocess.PIPE, stderr=subprocess.STDOUT, text=True)
    t0 = time.time()
    while time.time() - t0 < 60 and open(path, "rb").read() == before:
        time.sleep(0.2)
    assert open(path, "rb").read() != before, "the mutant was never applied"
    p.kill()                                    # a hard kill: exactly what must never be done to a real sweep, and what --recover exists for
    p.communicate()
    assert b"MUTANT-C2-K" in open(path, "rb").read(), "the marker is missing from the left-over mutant"
    rc, out = run(sp)
    assert rc == 3 and "journal says" in out, (rc, out)
    rc, out = run(sp, "--recover")
    assert rc == 0 and open(path, "rb").read() == before, (rc, out)
    rc, out = run(sp, "--check")
    assert rc == 0, out
    shutil.rmtree(root + "/test.lock", ignore_errors=True)
    return "left mutated, refused, recovered byte for byte"


@scenario("S12", "the lock is TOUCHED before every mutant: a rival that takes over any lock older than 3 s never gets it during the run; the same rival DOES take an untouched lock")
def s12():
    root = fresh("s12")
    # control first: the rival can take an untouched lock
    os.mkdir(root + "/ctl.lock")
    t0 = time.time()
    took = False
    while time.time() - t0 < 8 and not took:
        if time.time() - os.path.getmtime(root + "/ctl.lock") > 3:
            try:
                os.rmdir(root + "/ctl.lock")
                took = True
            except OSError:
                pass
        time.sleep(0.2)
    assert took, "the control rival could not take an untouched lock: the rival does not work, the next result would mean nothing"
    slow = [sys.executable, "-c", "import time; time.sleep(2)"]
    ms = [mut(f"T{i}", "return new DateTimeImmutable($succStart) >= $earliest;", f"return new DateTimeImmutable($succStart) >= $earliest; /* {i} */", expect="survived", runner="command", cmd=slow, tests="x") for i in range(1, 6)]
    sp = spec(root, ms)
    stolen = {"yes": False}
    stop = threading.Event()

    def rival():
        while not stop.is_set():
            lock = root + "/test.lock"
            if os.path.isdir(lock) and time.time() - os.path.getmtime(lock) > 3:
                try:
                    os.rmdir(lock)
                    stolen["yes"] = True
                except OSError:
                    pass
            time.sleep(0.2)
    th = threading.Thread(target=rival, daemon=True)
    th.start()
    rc, out = run(sp)
    stop.set()
    th.join(2)
    assert rc == 0 and not stolen["yes"], (rc, stolen, out)
    return "5 mutants x 2 s (about 12 s in total) and the rival never got the lock; the control rival got an untouched one"


@scenario("S13", "a CRLF file and a multi-line `find` written with LF: the match is adapted and the file comes back byte for byte (CRLF kept)")
def s13():
    root = fresh("s13", crlf=True)
    p = os.path.join(root, RULE)
    before = open(p, "rb").read()
    assert b"\r\n" in before
    m = mut("CR", "        if ($lag < -365) {\n            return -365;\n        }", "        if ($lag < -365) {\n            return -364;\n        }")
    rc, out = run(spec(root, [m]))
    assert rc == 0 and "KILLED" in out, (rc, out)
    assert open(p, "rb").read() == before
    return "killed, CRLF restored"


@scenario("S14", "a file with a byte-order mark comes back with its mark")
def s14():
    root = fresh("s14", bom=True)
    p = os.path.join(root, RULE)
    before = open(p, "rb").read()
    assert before.startswith(b"\xef\xbb\xbf")
    rc, out = run(spec(root, [GOOD]))
    assert rc == 0, (rc, out)
    assert open(p, "rb").read() == before
    return "BOM kept"


@scenario("S15", "--check validates and prints the plan: no lock, no change")
def s15():
    root = fresh("s15")
    before = sha(os.path.join(root, RULE))
    rc, out = run(spec(root, [GOOD, EQUIV]), "--check")
    assert rc == 0 and "2 mutants validated" in out, (rc, out)
    assert sha(os.path.join(root, RULE)) == before and not os.path.exists(root + "/test.lock")
    return "ok"


@scenario("S16", "TypeScript through the node runner: a mutant is KILLED by `node --import tsx --test` and restored")
def s16():
    root = os.path.join(WORK, "s16")
    shutil.rmtree(root, ignore_errors=True)
    os.makedirs(root + "/lib")
    open(root + "/lib/dates.ts", "w", newline="\n").write("export function dueAfter(start: string, due: string): boolean {\n  return due >= start\n}\n")
    open(root + "/lib/dates.test.ts", "w", newline="\n").write("import { test } from 'node:test'\nimport assert from 'node:assert/strict'\nimport { dueAfter } from './dates.ts'\n"
                                                              "test('the same day is allowed', () => { assert.equal(dueAfter('2026-12-18', '2026-12-18'), true) })\n"
                                                              "test('an earlier due date is not', () => { assert.equal(dueAfter('2026-12-18', '2026-12-17'), false) })\n")
    sp = os.path.join(root, "mutants.json")
    # g2gv0's own tests run `node --import tsx --test` from the g2gv0 root; on this throwaway copy Node's built-in type stripping stands in for tsx (the runner passes node_args through untouched)
    json.dump({"root": root, "runner": "node", "node_args": ["--experimental-strip-types", "--no-warnings", "--test", "--test-reporter=tap"], "scan_dirs": ["lib"], "lock": root + "/test.lock", "state_dir": root + "/.state",
               "mutants": [{"id": "TS1", "description": ">= to >", "file": "lib/dates.ts", "find": "return due >= start", "replace": "return due > start", "tests": "lib/dates.test.ts"}]}, open(sp, "w"))
    before = sha(root + "/lib/dates.ts")
    rc, out = run(sp, "--out", root + "/r.json")
    if rc != 0:
        raise AssertionError(f"node runner scenario failed (exit {rc}): {out[-700:]}")
    r = json.load(open(root + "/r.json"))
    assert r["results"][-1]["status"] == "KILLED" and r["results"][-1]["failing"], r
    assert sha(root + "/lib/dates.ts") == before
    return "KILLED: " + "; ".join(r["results"][-1]["failing"][:2])


def main():
    only = [a[7:] for a in sys.argv[1:] if a.startswith("--only=")]
    wanted = set(only[0].split(",")) if only else None
    os.makedirs(WORK, exist_ok=True)
    fns = [v for k, v in sorted(globals().items()) if k.startswith("s") and k[1:].isdigit() and hasattr(v, "_sid")]
    failed = 0
    for fn in fns:
        if wanted and fn._sid not in wanted:
            continue
        t0 = time.time()
        try:
            detail = fn()
            results.append({"id": fn._sid, "title": fn._title, "ok": True, "seconds": round(time.time() - t0, 1), "detail": detail})
            print(f"PASS {fn._sid}  {fn._title}  -> {detail}", flush=True)
        except Exception as e:           # a failing assertion carries the runner's own output
            failed += 1
            results.append({"id": fn._sid, "title": fn._title, "ok": False, "seconds": round(time.time() - t0, 1), "error": str(e)[:1500]})
            print(f"FAIL {fn._sid}  {fn._title}\n      {str(e)[:700]}", flush=True)
    os.makedirs(os.path.dirname(os.path.abspath(OUT)), exist_ok=True)
    json.dump({"ran_at": time.strftime("%Y-%m-%dT%H:%M:%S"), "scenarios": len(results), "failed": failed, "results": results}, open(OUT, "w", encoding="utf-8"), indent=2)
    print(f"{len(results) - failed} of {len(results)} scenarios pass; written to {os.path.abspath(OUT)}")
    return 1 if failed else 0


if __name__ == "__main__":
    sys.exit(main())
