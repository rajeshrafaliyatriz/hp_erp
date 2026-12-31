"""Runs one read-only PHP tool against ONE shared database host with the credentials passed only to the child process (the same helper the Talent session used: w4db.py).
The scratch tree it expects (D:\\dev\\w1-scratch\\hp_erp) is gone (only a vendor junction is left), so the tool runs from the main tree instead; the main tree has no cached config.
usage: python -I s4_run.py <dev|live> <tool.php> [section ...]
"""
import sys

sys.path.insert(0, r'C:\Users\MILAN\Downloads\hp_erp\docs\talent-management\_evidence\2026-12-26-interviewer\w4-review\live-tools')
import w4db  # noqa: E402

w4db.SCRATCH = r'C:\Users\MILAN\Downloads\hp_erp'
host = sys.argv[1]
code, text = w4db.run(host, ['php', sys.argv[2], host] + sys.argv[3:])
print(text)
sys.exit(code)
