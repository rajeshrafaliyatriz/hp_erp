"""Keyboard use: reach a chip with Tab, open it with Enter, close with Escape and land back on the chip; the same for a row of the list; and the status filter and the tray."""
from playwright.sync_api import sync_playwright
from harness import FakeSocial, open_harness, sign_in

OUT = r'C:\Users\MILAN\Downloads\hp_erp\Docs\agentic-crm\_evidence\social-2026-12-29\c1'


def focused(page):
    return page.evaluate("""() => { const a = document.activeElement; if (!a) return null;
      return { tag: a.tagName, id: a.getAttribute('data-social-post-id'), label: (a.getAttribute('aria-label') || a.textContent || '').trim().slice(0, 60), inDialog: !!a.closest('[role="dialog"]') } }""")


def tab_until(page, predicate, limit=80):
    for index in range(limit):
        page.keyboard.press('Tab')
        info = focused(page)
        if info and predicate(info):
            return index + 1, info
    return None, focused(page)


with sync_playwright() as p:
    browser = p.chromium.launch(channel='msedge', headless=True)
    context = browser.new_context(viewport={'width': 1440, 'height': 900}, timezone_id='Asia/Kolkata', locale='en-IN')
    fake = FakeSocial(admin=True)
    fake.install(context)
    sign_in(context)
    page = context.new_page()
    errors = []
    page.on('pageerror', lambda e: errors.append(str(e)[:300]))
    open_harness(page)
    page.wait_for_selector('.fc-daygrid-event', timeout=60000)
    page.wait_for_timeout(1000)

    # 1. a calendar chip by keyboard
    steps, info = tab_until(page, lambda i: i['id'] is not None)
    print('tab stops to the first chip:', steps, info)
    chip_id = info['id']
    page.keyboard.press('Enter')
    page.wait_for_selector('[role="dialog"] h3', timeout=10000)
    page.wait_for_timeout(500)
    print('after Enter: drawer open, focus is', focused(page))
    steps, inside = tab_until(page, lambda i: i['inDialog'] and i['tag'] in ('BUTTON', 'A', 'INPUT'), 10)
    print('Tab inside the drawer reaches:', steps, inside)
    page.screenshot(path=f'{OUT}\\keyboard-drawer-focus.png')
    page.keyboard.press('Escape')
    page.wait_for_timeout(600)
    after = focused(page)
    print('after Escape: focus is', after, '| back on the chip that opened it:', after and after['id'] == chip_id)

    # 2. a list row by keyboard
    page.get_by_role('button', name='Posts', exact=True).click()
    page.wait_for_selector('[data-social-post-id]', timeout=20000)
    page.wait_for_timeout(600)
    steps, info = tab_until(page, lambda i: i['id'] is not None and i['tag'] == 'BUTTON')
    print('tab stops to the first list row:', steps, info)
    row_id = info['id']
    page.keyboard.press('Enter')
    page.wait_for_selector('[role="dialog"] h3', timeout=10000)
    page.keyboard.press('Escape')
    page.wait_for_timeout(600)
    after = focused(page)
    print('after Escape: focus is', after, '| back on the row:', after and after['id'] == row_id)

    # 3. the status filter on the calendar: open with the keyboard, tick with Space, close with Escape
    page.get_by_role('button', name='Calendar', exact=True).click()
    page.wait_for_selector('.fc-daygrid-event', timeout=20000)
    trigger = page.locator('button[aria-label^="Status filter"]')
    trigger.focus()
    page.keyboard.press('Enter')
    page.wait_for_selector('text=Showing every status', timeout=10000)
    steps, info = tab_until(page, lambda i: i['tag'] == 'INPUT', 6)
    page.keyboard.press('Space')
    page.wait_for_timeout(700)
    print('status filter: Space ticked', info['label'] if info else None, '| button now says:', trigger.get_attribute('aria-label'))
    page.keyboard.press('Escape')
    page.wait_for_timeout(400)
    print('after Escape focus is back on the Status button:', focused(page)['label'])
    print('page errors:', errors)
    browser.close()
