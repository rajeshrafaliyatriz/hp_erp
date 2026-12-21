"""run_cases.py - run ms_oracle.py against ms_oracle_cases.json and print PASS/FAIL per case.

Usage:  python -I run_cases.py [path/to/cases.json]
Exit code 0 when every case passes, 1 otherwise. Plain standard library only.
(Isolated mode drops the script folder from sys.path, so the oracle is loaded by file path.)
"""
import importlib.util
import json
import os
import sys

sys.dont_write_bytecode = True  # keep the evidence folder free of __pycache__
HERE = os.path.dirname(os.path.abspath(__file__))


def load_oracle():
    spec = importlib.util.spec_from_file_location("ms_oracle", os.path.join(HERE, "ms_oracle.py"))
    mod = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(mod)
    return mod


def diff(expected, actual, path=""):
    """List the places where actual differs from expected (exact comparison)."""
    out = []
    if isinstance(expected, dict) and isinstance(actual, dict):
        for k in sorted(set(expected) | set(actual)):
            if k not in expected:
                out.append("%s.%s unexpected key" % (path, k))
            elif k not in actual:
                out.append("%s.%s missing" % (path, k))
            else:
                out += diff(expected[k], actual[k], path + "." + k)
    elif isinstance(expected, list) and isinstance(actual, list):
        if len(expected) != len(actual):
            out.append("%s length expected %d got %d: expected %s got %s"
                       % (path, len(expected), len(actual), json.dumps(expected), json.dumps(actual)))
        else:
            for i, (e, a) in enumerate(zip(expected, actual)):
                out += diff(e, a, "%s[%d]" % (path, i))
    elif expected != actual or type(expected) is not type(actual):
        out.append("%s expected %r got %r" % (path, expected, actual))
    return out


def run_case(oracle, case):
    inp = case["inputs"]
    if case["kind"] == "cycle_summary":
        return oracle.cycle_summary(inp["policy"], inp["employee"], inp["usage"], inp["as_of"],
                                    inp.get("fy_start_month", 4))
    if case["kind"] == "apply_request":
        return oracle.apply_request(inp["policy"], inp["state"], inp["request_days"])
    raise ValueError("unknown kind %r" % case["kind"])


def main():
    path = sys.argv[1] if len(sys.argv) > 1 else os.path.join(HERE, "ms_oracle_cases.json")
    with open(path, encoding="utf-8") as fh:
        doc = json.load(fh)
    oracle = load_oracle()
    ids = [c["id"] for c in doc["cases"]]
    if len(ids) != len(set(ids)):
        print("DUPLICATE CASE IDS")
        return 1
    failed = 0
    print("%-8s %-14s %-6s %s" % ("CASE", "KIND", "RESULT", "DESCRIPTION"))
    print("-" * 110)
    for case in doc["cases"]:
        try:
            actual = run_case(oracle, case)
            problems = diff(case["expected"], actual)
        except Exception as exc:  # an oracle exception is a FAIL, not a crash
            actual, problems = None, ["EXCEPTION %s: %s" % (type(exc).__name__, exc)]
        status = "PASS" if not problems else "FAIL"
        print("%-8s %-14s %-6s %s" % (case["id"], case["kind"], status, case["description"][:80]))
        for p in problems:
            print("           -> " + p)
        failed += bool(problems)
    total = len(doc["cases"])
    print("-" * 110)
    print("TOTAL %d   PASS %d   FAIL %d" % (total, total - failed, failed))
    return 1 if failed else 0


if __name__ == "__main__":
    sys.exit(main())
