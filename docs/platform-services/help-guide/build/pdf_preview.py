"""Render a built guide PDF to PNG so a person can look at the page (PyMuPDF). Usage: python pdf_preview.py <file.pdf> <output prefix>
Also checks the page count: a guide is one continuous page; a second page means the height measurement was off."""
import sys

import fitz  # PyMuPDF

pdf, prefix = sys.argv[1], sys.argv[2]
doc = fitz.open(pdf)
print(f"{pdf}: {doc.page_count} page(s), first page {doc[0].rect.width:.0f} x {doc[0].rect.height:.0f} pt, text {sum(len(p.get_text()) for p in doc)} chars")
if doc.page_count != 1:
    print("WARNING: more than one page", file=sys.stderr)
for i, page in enumerate(doc, start=1):
    page.get_pixmap(matrix=fitz.Matrix(1.5, 1.5), alpha=False).save(f"{prefix}-{i}.png")
