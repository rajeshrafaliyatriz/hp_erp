import sys
for path in sys.argv[1:]:
    data = open(path, 'rb').read()
    crlf = data.count(b'\r\n')
    lf = data.count(b'\n') - crlf
    cr_only = data.count(b'\r') - crlf
    bom = data.startswith(b'\xef\xbb\xbf')
    print(f"{path}: CRLF={crlf} LF-only={lf} CR-only={cr_only} BOM={bom} bytes={len(data)}")
