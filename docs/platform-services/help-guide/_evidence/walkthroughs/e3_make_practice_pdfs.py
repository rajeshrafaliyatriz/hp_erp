"""Track E3: make the three practice PDFs the walks upload (docs-add-help-guide, docs-upload-organise). Writes to D:/dev/hg-scratch/e3_/ (outside the repo). Run: python -I e3_make_practice_pdfs.py"""
import os
import fitz
OUT = 'D:/dev/hg-scratch/e3_'
os.makedirs(OUT, exist_ok=True)
def mk(name, title, lines):
    d = fitz.open()
    p = d.new_page(width=595, height=842)
    p.insert_text((56, 90), title, fontsize=22)
    y = 140
    for l in lines:
        p.insert_text((56, y), l, fontsize=12); y += 22
    d.save(os.path.join(OUT, name)); d.close()
mk('Demo how-to guide.pdf', 'Demo how-to guide', ['A practice guide made while writing the guide "Add a Help guide".', 'Version 1. It is safe to delete.'])
mk('Demo how-to guide v2.pdf', 'Demo how-to guide', ['A practice guide made while writing the guide "Add a Help guide".', 'Version 2: the text was updated. It is safe to delete.'])
mk('Travel allowance practice note.pdf', 'Travel allowance practice note', ['A practice document made while writing a Help guide.', 'Staff who travel for work may claim a quarterly travel allowance.', 'It is safe to delete this file.'])
print('ok')
