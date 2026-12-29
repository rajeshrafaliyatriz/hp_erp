"""The three previews, side by side in one image each: Facebook, Instagram (photo and video), LinkedIn (text + link card, and with a video)."""
import sys, os
sys.path.insert(0, r'C:\Users\MILAN\AppData\Local\Temp\claude\c--Users-MILAN-Downloads-hp-erp\8d09326b-a769-4256-9619-a4b42a033709\scratchpad\c2')
from playwright.sync_api import sync_playwright
from common import *

MEDIA = os.path.join(SCRATCH, 'media')
TEXT = ("Open day is on Saturday 16 January, 10 am to 1 pm.\n\nCome and meet our teachers, see the labs and the library, and ask us anything about next year.\n\n"
        "Bring your child, bring your questions. Tea and snacks are on us.\n\n#OpenDay #Admissions2027")

with sync_playwright() as p:
    browser, context, page, api = new_page(p, 1440, 1000)
    # a harness variant with the LinkedIn account usable, so all three networks can be previewed
    open_harness(page, 'as=admin&post=none&accounts=all')
    page.locator('label', has_text='Facebook Page').click()
    page.locator('label', has_text='Instagram Professional account').click()
    page.locator('label', has_text='LinkedIn Company page').click()
    page.fill('textarea', TEXT)
    page.fill('input[type="url"]', 'https://example.com/open-day-2027')
    page.wait_for_timeout(600)
    for tab, name in (('Facebook', 'facebook-text-link'), ('Instagram', 'instagram-empty'), ('LinkedIn', 'linkedin-text-link')):
        page.get_by_role('tab', name=tab).click()
        page.wait_for_timeout(400)
        print(shot_element(page, 'aside[aria-label="Live preview"]', 'preview-%s.png' % name))
    page.set_input_files('input[type="file"]', os.path.join(MEDIA, 'photo.jpg'))
    page.wait_for_timeout(900)
    for tab, name in (('Facebook', 'facebook-photo'), ('Instagram', 'instagram-photo'), ('LinkedIn', 'linkedin-photo')):
        page.get_by_role('tab', name=tab).click()
        page.wait_for_timeout(400)
        print(shot_element(page, 'aside[aria-label="Live preview"]', 'preview-%s.png' % name))
    page.set_input_files('input[type="file"]', os.path.join(MEDIA, 'clip.mp4'))
    page.wait_for_timeout(1500)
    for tab, name in (('Facebook', 'facebook-video'), ('Instagram', 'instagram-video'), ('LinkedIn', 'linkedin-video')):
        page.get_by_role('tab', name=tab).click()
        page.wait_for_timeout(500)
        print(shot_element(page, 'aside[aria-label="Live preview"]', 'preview-%s.png' % name))
    print('errors:', page.errors[:5])
    browser.close()
