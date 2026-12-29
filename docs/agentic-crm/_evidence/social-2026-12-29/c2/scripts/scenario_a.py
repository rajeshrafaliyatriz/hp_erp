import sys, os
sys.path.insert(0, r'C:\Users\MILAN\AppData\Local\Temp\claude\c--Users-MILAN-Downloads-hp-erp\8d09326b-a769-4256-9619-a4b42a033709\scratchpad\c2')
from playwright.sync_api import sync_playwright
from common import *

MEDIA = os.path.join(SCRATCH, 'media')
TEXT = ("Open day is on Saturday 16 January, 10 am to 1 pm.\n\nCome and meet our teachers, see the labs and the library, and ask us anything about next year.\n\n"
        "Bring your child, bring your questions. Tea and snacks are on us.\n\n#OpenDay #Admissions2027")
width = int(sys.argv[1]) if len(sys.argv) > 1 else 1440
height = int(sys.argv[2]) if len(sys.argv) > 2 else 900
tag = sys.argv[3] if len(sys.argv) > 3 else str(width)

with sync_playwright() as p:
    browser, context, page, api = new_page(p, width, height)
    open_harness(page, 'as=admin&post=none')
    page.locator('label', has_text='Facebook Page').click()
    page.locator('label', has_text='Instagram Professional account').click()
    page.fill('textarea', TEXT)
    page.fill('input[type="url"]', 'https://example.com/open-day-2027')
    page.set_input_files('input[type="file"]', os.path.join(MEDIA, 'photo.jpg'))
    page.wait_for_timeout(800)
    page.get_by_role('button', name='Tomorrow 9:00 am').click()
    page.wait_for_timeout(500)
    print('shot', shot(page, 'a-admin-filled-%s.png' % tag, full=True))
    print('errors:', page.errors[:5])
    browser.close()
