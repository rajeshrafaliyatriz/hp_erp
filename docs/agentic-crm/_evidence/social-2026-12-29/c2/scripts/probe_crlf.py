"""What does Edge put in the multipart body for a line break typed in the text box: LF or CRLF? (decides whether a long LinkedIn post with many line breaks can cross the server's 3,000 limit unseen)"""
import sys, json
sys.path.insert(0, r'C:\Users\MILAN\AppData\Local\Temp\claude\c--Users-MILAN-Downloads-hp-erp\8d09326b-a769-4256-9619-a4b42a033709\scratchpad\c2')
from playwright.sync_api import sync_playwright
from common import *

with sync_playwright() as p:
    browser, context, page, api = new_page(p, 1440, 900)
    open_harness(page, 'as=admin&post=none')
    page.locator('label', has_text='Facebook Page').click()
    page.fill('textarea', 'one\ntwo\n\nthree')
    page.get_by_role('button', name='Save draft').click()
    page.wait_for_timeout(1200)
    for call in api.calls:
        if call['method'] == 'POST' and call['path'] == 'posts':
            print('raw message bytes as seen by the server:', repr(call['raw_message'].encode('utf-8')))
            print('fields:', {k: v for k, v in call['fields'].items() if k != 'message'})
    browser.close()
