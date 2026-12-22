"""assemble.py <name> <defs file>: build mutate_<name>.py from the engine of mutate.py and a list of mutation definitions."""
import os
import sys

HERE = os.path.dirname(os.path.abspath(__file__))
name, defs_file = sys.argv[1], sys.argv[2]
src = open(os.path.join(HERE, "mutate.py"), encoding="utf-8").read()
head = src[: src.index("# ---- dates.ts")]
tail = src[src.index("def run_tests(tests, timeout):"):]
defs = open(os.path.join(HERE, defs_file), encoding="utf-8").read()
out = os.path.join(HERE, f"mutate_{name}.py")
open(out, "w", encoding="utf-8", newline="").write(head + defs + "\n\n" + tail)
print("assembled", out)
