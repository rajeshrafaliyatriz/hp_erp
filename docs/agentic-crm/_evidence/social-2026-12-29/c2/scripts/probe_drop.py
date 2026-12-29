"""Drag and drop of a photo onto the drop zone, and a LinkedIn MOV, in a real browser."""
import sys, os, base64
sys.path.insert(0, r'C:\Users\MILAN\AppData\Local\Temp\claude\c--Users-MILAN-Downloads-hp-erp\8d09326b-a769-4256-9619-a4b42a033709\scratchpad\c2')
from playwright.sync_api import sync_playwright
from common import *

MEDIA = os.path.join(SCRATCH, 'media')

def drop(page, path, mime, name, target_selector, steps=('dragenter', 'dragover', 'drop')):
    data = base64.b64encode(open(path, 'rb').read()).decode()
    handle = page.evaluate_handle('''([b64, mime, name]) => {
      const bytes = Uint8Array.from(atob(b64), (c) => c.charCodeAt(0))
      const dt = new DataTransfer()
      dt.items.add(new File([bytes], name, { type: mime }))
      return dt
    }''', [data, mime, name])
    zone = page.locator(target_selector).first
    for step in steps:
        zone.dispatch_event(step, {'dataTransfer': handle})
        if step == 'dragover':
            page.wait_for_timeout(200)
            shot(page, 'q-drop-zone-dragging.png', full=False) if not os.path.exists(os.path.join(EVIDENCE, 'q-drop-zone-dragging.png')) else None

with sync_playwright() as p:
    browser, context, page, api = new_page(p, 1440, 900)
    open_harness(page, 'as=admin&post=none&accounts=all')
    page.locator('label', has_text='Facebook Page').click()
    page.fill('textarea', 'Open day on Saturday')
    zone = '[data-section="media"] button'
    page.locator('[data-section="media"]').scroll_into_view_if_needed()
    drop(page, os.path.join(MEDIA, 'photo.jpg'), 'image/jpeg', 'dropped.jpg', zone)
    page.wait_for_timeout(800)
    print('after drop, file row says:', page.locator('[data-section="media"]').inner_text()[:120].replace('\n', ' | '))

    # a second file dropped on the file row replaces it
    drop(page, os.path.join(MEDIA, 'photo.png'), 'image/png', 'second.png', '[data-section="media"] img')
    page.wait_for_timeout(800)
    print('after a second drop:', page.locator('[data-section="media"]').inner_text()[:120].replace('\n', ' | '))

    # a wrong kind of file dropped
    drop(page, os.path.join(SCRATCH, 'make_media.py'), 'text/x-python', 'script.py', '[data-section="media"] img')
    page.wait_for_timeout(500)
    print('after a wrong file:', page.locator('[data-section="media"] [role="alert"]').inner_text())

    # LinkedIn with a MOV: the server's sentence, pointing at the file
    page.locator('label', has_text='LinkedIn Company page').click()
    page.get_by_role('button', name='Remove').click()
    drop(page, os.path.join(MEDIA, 'clip.mp4'), 'video/quicktime', 'holiday.mov', '[data-section="media"] button')
    page.wait_for_timeout(1500)
    page.get_by_role('button', name='Tomorrow 9:00 am').click()
    print('checks:', [t.strip() for t in page.locator('[data-section="checks"] li').all_inner_texts()])
    print(shot(page, 'q2-linkedin-mov-1440.png'))
    browser.close()
