"""
BET_mutate.py <id> [<id> ...]   apply each mutant of BET_mutants.py in turn, run its tests, restore the file byte for byte, check the sha256.
Appends one line per mutant to BET_mutation_results.txt:  id | guard | KILLED/SURVIVED | tests / failures | sha256 restored
"""
import hashlib
import importlib.util
import os
import re
import subprocess
import sys

REPO = "C:/Users/MILAN/Downloads/hp_erp"
SCRATCH = "C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/a7b0d76c-1334-4a45-9b3a-938e9587fe71/scratchpad/bet"

spec = importlib.util.spec_from_file_location("mutants", SCRATCH + "/BET_mutants.py")
mutants = importlib.util.module_from_spec(spec)
spec.loader.exec_module(mutants)


def sha(data):
    return hashlib.sha256(data).hexdigest()


ids = sys.argv[1:] or list(mutants.M)
for mutant_id in ids:
    spec_ = mutants.M[mutant_id]
    path = REPO + "/" + spec_["file"]
    original = open(path, "rb").read()
    before = sha(original)
    text = original.decode("utf-8")
    old = spec_["old"]
    count = text.count(old)
    if count != 1:
        line = "%s | %s | NOT RUN: the text to mutate occurs %d times | - | %s" % (mutant_id, spec_["guard"], count, "untouched")
        print(line)
        open(SCRATCH + "/BET_mutation_results.txt", "a").write(line + "\n")
        continue
    mutated = text.replace(old, spec_["new"]).encode("utf-8")
    try:
        with open(path, "wb") as handle:
            handle.write(mutated)
        lint = subprocess.run(["php", "-l", path], capture_output=True, text=True)
        if "No syntax errors" not in lint.stdout:
            summary = "NOT VALID: the mutant does not parse: " + lint.stdout.strip()[:120]
            verdict = "INVALID"
        else:
            run = subprocess.run(
                ["php", "vendor/phpunit/phpunit/phpunit", "-c", "phpunit.xml"] + spec_["args"],
                cwd=REPO, capture_output=True, text=True, timeout=1500,
            )
            out = re.sub(r"\x1b\[[0-9;]*m", "", run.stdout + run.stderr)
            ok = re.search(r"OK \((\d+) tests?, (\d+) assertions?\)", out)
            bad = re.search(r"Tests: (\d+), Assertions: (\d+)(?:, Errors: (\d+))?(?:, Failures: (\d+))?", out)
            if ok:
                verdict = "SURVIVED"
                summary = "all %s tests passed" % ok.group(1)
            elif bad:
                verdict = "KILLED"
                summary = "%s tests, %s errors, %s failures" % (bad.group(1), bad.group(3) or 0, bad.group(4) or 0)
            else:
                verdict = "UNKNOWN"
                summary = out.strip()[-200:].replace("\n", " ")
    finally:
        with open(path, "wb") as handle:
            handle.write(original)
    restored = "yes" if sha(open(path, "rb").read()) == before else "NO !!!"
    line = "%s | %s | %s | %s | restored byte for byte: %s" % (mutant_id, spec_["guard"], verdict, summary, restored)
    print(line, flush=True)
    open(SCRATCH + "/BET_mutation_results.txt", "a").write(line + "\n")
