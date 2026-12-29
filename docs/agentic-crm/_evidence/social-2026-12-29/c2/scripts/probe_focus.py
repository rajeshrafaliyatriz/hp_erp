"""Looks at the keyboard focus ring of each kind of control and stacks the crops into one picture."""
import sys, os, io
sys.path.insert(0, r'C:\Users\MILAN\AppData\Local\Temp\claude\c--Users-MILAN-Downloads-hp-erp\8d09326b-a769-4256-9619-a4b42a033709\scratchpad\c2')
from playwright.sync_api import sync_playwright
from PIL import Image, ImageDraw
from common import *

MEDIA = os.path.join(SCRATCH, 'media')
TARGETS = [
    ('account row (checkbox, ring on the row)', 'input[type="checkbox"]'),
    ('text box', 'textarea'),
    ('link box', 'input[type="url"]'),
    ('drop zone', '[data-section="media"] button'),
    ('schedule choice', 'input[type="radio"]'),
    ('date box', 'input[type="date"]'),
    ('quick choice', '[role="group"][aria-label="Quick choices"] button'),
    ('preview tab', '[role="tab"]'),
    ('Save draft', 'button:has-text("Save draft")'),
    ('big button', 'button:has-text("Schedule post")'),
]

with sync_playwright() as p:
    browser, context, page, api = new_page(p, 1440, 900)
    open_harness(page, 'as=admin&post=none&accounts=all')
    page.locator('label', has_text='Facebook Page').click()
    page.fill('textarea', 'Open day on Saturday')
    page.get_by_role('button', name='Tomorrow 9:00 am').click()
    page.set_input_files('input[type="file"]', os.path.join(MEDIA, 'photo.jpg'))
    page.wait_for_timeout(600)
    shots = []
    for label, selector in TARGETS:
        element = page.locator(selector).first
        element.scroll_into_view_if_needed()
        # focus with the keyboard in mind: click the heading before it, then Tab until the target holds the focus (so :focus-visible applies)
        page.evaluate('window.getSelection().removeAllRanges()')
        element.evaluate('el => { el.blur() }')
        page.keyboard.press('Shift+Tab')            # make the page treat the next focus as keyboard focus
        element.focus()
        page.wait_for_timeout(200)
        box = element.evaluate('''(el) => {
          const holder = el.closest('label') || el
          const r = holder.getBoundingClientRect(); return {x: r.x, y: r.y, width: r.width, height: r.height}
        }''')
        pad = 10
        clip = {'x': max(0, box['x'] - pad), 'y': max(0, box['y'] - pad), 'width': min(900, box['width'] + 2 * pad), 'height': box['height'] + 2 * pad}
        data = page.screenshot(clip=clip)
        shots.append((label, Image.open(io.BytesIO(data)).convert('RGB')))
        print('focused:', label, '| focus-visible matches:', element.evaluate('el => el.matches(":focus-visible")'))
    # a check line with a problem has a fix button: take the account off so one appears
    page.locator('label', has_text='Facebook Page').click()
    page.wait_for_timeout(300)
    target = '[data-section="checks"] li button'
    element = page.locator(target).first
    element.scroll_into_view_if_needed()
    page.keyboard.press('Shift+Tab')
    element.focus()
    page.wait_for_timeout(200)
    box = element.evaluate('(el) => { const r = el.closest("li").getBoundingClientRect(); return {x: r.x, y: r.y, width: r.width, height: r.height} }')
    data = page.screenshot(clip={'x': max(0, box['x'] - 10), 'y': max(0, box['y'] - 10), 'width': min(900, box['width'] + 20), 'height': box['height'] + 20})
    shots.append(('fix button in the checks', Image.open(io.BytesIO(data)).convert('RGB')))
    width = max(image.width for _, image in shots) + 20
    height = sum(image.height + 26 for _, image in shots) + 10
    sheet = Image.new('RGB', (width, height), (255, 255, 255))
    draw = ImageDraw.Draw(sheet)
    y = 6
    for label, image in shots:
        draw.text((10, y), label, fill=(60, 60, 60))
        sheet.paste(image, (10, y + 14))
        y += image.height + 26
    path = os.path.join(EVIDENCE, 'p-focus-rings.png')
    sheet.save(path)
    print(path)
    browser.close()
