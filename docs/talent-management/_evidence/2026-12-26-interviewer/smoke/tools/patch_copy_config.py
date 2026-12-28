"""Patch ONLY the private smoke copy's next.config.mjs: the node_modules junction points outside the copy, so both roots must be the parent folder."""
import re

PATH = r'C:\Users\MILAN\Downloads\g2gv0-smoke\next.config.mjs'
data = open(PATH, 'rb').read()
old = b"outputFileTracingRoot: __dirname,"
new = b"outputFileTracingRoot: 'C:/Users/MILAN/Downloads',\n  turbopack: { root: 'C:/Users/MILAN/Downloads' },"
if b"turbopack:" in data:
    print('already patched')
else:
    assert data.count(old) == 1, 'the anchor line must occur exactly once'
    crlf = b"\r\n" in data
    if crlf:
        new = new.replace(b"\n", b"\r\n")
    data = data.replace(old, new)
    open(PATH, 'wb').write(data)
    print('patched; crlf =', crlf)
print('bare LF lines left:', len(re.findall(rb'(?<!\r)\n', data)) if b"\r\n" in data else 'n/a (file is LF)')
