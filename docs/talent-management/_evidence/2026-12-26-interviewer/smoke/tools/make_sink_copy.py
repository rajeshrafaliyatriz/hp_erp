"""Make smtp_sink_full.py: the rig's loopback sink, but it keeps the WHOLE message (a link can be past the first 300 characters and may be wrapped by quoted-printable)."""
SRC = r'C:\Users\MILAN\Downloads\hp_erp\docs\talent-management\_evidence\e2e\smtp_sink.py'
DST = r'C:\Users\MILAN\AppData\Local\Temp\claude\c--Users-MILAN-Downloads-hp-erp\a7b0d76c-1334-4a45-9b3a-938e9587fe71\scratchpad\smoke\smtp_sink_full.py'
src = open(SRC, encoding='utf-8').read()
old = "'body_start': body[:300]"
new = "'raw': chr(10).join(lines)"
assert src.count(old) == 1, 'the anchor must occur exactly once'
out = src.replace(old, new)
compile(out, DST, 'exec')
open(DST, 'w', encoding='utf-8', newline='\n').write(out)
print('written', DST, len(out), 'bytes; control characters:', sum(1 for c in out if ord(c) < 32 and c not in '\n\r\t'))
