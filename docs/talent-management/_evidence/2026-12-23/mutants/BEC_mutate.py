"""
BEC mutation runner (track BE-C). One exact-text mutant at a time:
  - sha256 of the target file before;
  - the file is rewritten with `old` replaced by `new` (`old` must occur exactly once; a DELETION is a comment, never an empty string);
  - the given PHPUnit target runs;
  - the file is put back byte for byte (finally-block), and its sha256 is compared with the one taken before.
Usage: python BEC_mutate.py <spec.py> [mutant-id ...]
A spec file defines MUTANTS = [ {id, guard, file, old, new, run:[phpunit args...]} ].
"""
import hashlib
import importlib.util
import re
import subprocess
import sys
import time

REPO = r"C:\Users\MILAN\Downloads\hp_erp"
ANSI = re.compile(r"\x1b\[[0-9;]*m")


def sha(data: bytes) -> str:
    return hashlib.sha256(data).hexdigest()


def load(path):
    spec = importlib.util.spec_from_file_location("bec_spec", path)
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    return module.MUTANTS


def phpunit(args):
    started = time.time()
    done = subprocess.run(
        ["php", "vendor/phpunit/phpunit/phpunit", "-c", "phpunit.xml", *args],
        cwd=REPO, capture_output=True, text=True, encoding="utf-8", errors="replace", timeout=900,
    )
    out = ANSI.sub("", done.stdout + done.stderr)
    failing = re.findall(r"^\d+\) (\S+::\S+(?: with data set \"[^\"]*\")?)", out, flags=re.M)
    summary = re.search(r"^(OK \([^)]*\)|Tests: [^\n]*)", out, flags=re.M)
    return {
        "exit": done.returncode,
        "summary": summary.group(1).strip() if summary else out.strip().splitlines()[-1] if out.strip() else "(no output)",
        "failing": failing,
        "seconds": round(time.time() - started),
        "tail": out[-1500:],
        "full": out,
    }


def main():
    mutants = load(sys.argv[1])
    only = set(sys.argv[2:])
    for m in mutants:
        if only and m["id"] not in only:
            continue
        path = REPO + "\\" + m["file"].replace("/", "\\")
        original = open(path, "rb").read()
        before = sha(original)
        text = original.decode("utf-8")
        # a mutant is one exact replacement (old/new) or an ordered list of them (edits), each of which must match exactly once
        steps = m.get("edits") or [(m["old"], m["new"])]
        mutated = text
        broken = False
        for old, new in steps:
            count = mutated.count(old)
            if count != 1:
                print(f"[{m['id']}] SKIPPED: the text to mutate occurs {count} times (must be exactly 1): {old[:70]!r}")
                broken = True
                break
            mutated = mutated.replace(old, new, 1)
        if broken:
            continue
        if mutated == text:
            print(f"[{m['id']}] SKIPPED: mutant equals original")
            continue
        try:
            open(path, "wb").write(mutated.encode("utf-8"))
            lint = subprocess.run(["php", "-l", path], capture_output=True, text=True)
            if lint.returncode != 0:
                print(f"[{m['id']}] INVALID MUTANT (does not parse): {lint.stdout.strip()} {lint.stderr.strip()}")
                result = None
            else:
                result = phpunit(m["run"])
        finally:
            open(path, "wb").write(original)
        after = sha(open(path, "rb").read())
        restored = "RESTORED byte for byte" if after == before else "!!! NOT RESTORED !!!"
        if result is None:
            print(f"[{m['id']}] {restored} sha {before[:12]} -> {after[:12]}")
            continue
        if m.get("dump"):
            open(m["dump"], "w", encoding="utf-8").write(result["full"])
        killed = "KILLED (a test failed)" if result["exit"] != 0 and result["failing"] else ("NOT KILLED (all tests passed)" if result["exit"] == 0 else "ERROR (no failing test named)")
        print(f"[{m['id']}] guard: {m['guard']}")
        print(f"    result: {killed}; {result['summary']}; {result['seconds']}s; {restored} sha {before[:12]} -> {after[:12]}")
        for name in result["failing"][:12]:
            print(f"    failing: {name}")
        if len(result["failing"]) > 12:
            print(f"    ... and {len(result['failing']) - 12} more failing")
        if killed.startswith(("NOT", "ERROR")):
            print(result["tail"])
        sys.stdout.flush()


main()
