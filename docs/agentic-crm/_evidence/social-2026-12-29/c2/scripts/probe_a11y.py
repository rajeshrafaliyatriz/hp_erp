"""Keyboard order, focus rings, reduced motion and the accessible names of the composer, in a real browser."""
import sys, os, json
sys.path.insert(0, r'C:\Users\MILAN\AppData\Local\Temp\claude\c--Users-MILAN-Downloads-hp-erp\8d09326b-a769-4256-9619-a4b42a033709\scratchpad\c2')
from playwright.sync_api import sync_playwright
from common import *

MEDIA = os.path.join(SCRATCH, 'media')
DESCRIBE = '''() => {
  const el = document.activeElement
  if (!el || el === document.body) return {tag: 'BODY'}
  const style = getComputedStyle(el)
  const label = el.getAttribute('aria-label') || (el.labels && el.labels[0] && el.labels[0].textContent.trim()) || el.textContent.trim().slice(0, 40)
  // the ring may be on the element or on a wrapping label (focus-within)
  const wrap = el.closest('label')
  const wrapStyle = wrap ? getComputedStyle(wrap) : null
  return {tag: el.tagName, type: el.getAttribute('type'), role: el.getAttribute('role'), label: label.slice(0, 50),
          outline: style.outlineStyle + ' ' + style.outlineWidth, shadow: style.boxShadow.slice(0, 60), wrapShadow: wrapStyle ? wrapStyle.boxShadow.slice(0, 60) : null}
}'''

with sync_playwright() as p:
    # 1. reduced motion
    for reduce in (False, True):
        browser = p.chromium.launch(channel='msedge', headless=True)
        context = browser.new_context(viewport={'width': 1440, 'height': 900}, timezone_id='Asia/Kolkata', locale='en-IN', reduced_motion='reduce' if reduce else 'no-preference')
        page = context.new_page()
        api = Api(); page.route('**/api/social/**', api.handle)
        page.goto(BASE + '?as=admin&post=none', wait_until='domcontentloaded', timeout=90000)
        page.wait_for_selector('h2:has-text("New post")', timeout=90000)
        name = page.evaluate("getComputedStyle(document.querySelector('h2').closest('.\\\\@container')).animationName")
        print('reduced_motion=%s -> entrance animation-name: %s' % (reduce, name))
        browser.close()

    # 2. keyboard order
    browser, context, page, api = new_page(p, 1440, 900)
    open_harness(page, 'as=admin&post=none&accounts=all')
    page.locator('h2:has-text("New post")').click()   # start from the page, not from a control
    page.keyboard.press('Shift+Tab')
    seq = []
    for i in range(34):
        page.keyboard.press('Tab')
        d = page.evaluate(DESCRIBE)
        seq.append(d)
        print('%2d %-8s %-10s %-34s ring: outline=%s shadow=%s wrap=%s' % (i + 1, d['tag'], d.get('type') or d.get('role') or '', d.get('label', ''), d.get('outline'), (d.get('shadow') or '')[:28], (d.get('wrapShadow') or '')[:28]))
        if i == 3:
            shot(page, 'o-focus-ring-account-row.png', full=False)
    # 3. accessible tree of the form area
    page.goto(BASE + '?as=admin&post=none&accounts=all', wait_until='domcontentloaded')
    page.wait_for_selector('h2:has-text("New post")')
    page.locator('label', has_text='Facebook Page').click()
    page.fill('textarea', 'Hello')
    snap = page.locator('div.\\@container').first.aria_snapshot()
    with open(os.path.join(SCRATCH, 'aria-snapshot.txt'), 'w', encoding='utf-8') as f:
        f.write(snap)
    print(snap[:3500])
    browser.close()
