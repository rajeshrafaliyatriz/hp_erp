"""Drag and drop on the month calendar, against the in-memory API: success with Undo, a refusal by the server, a drop in the past, a post that cannot be picked up."""
import json
import sys
from playwright.sync_api import sync_playwright
from harness import FakeSocial, open_harness, sign_in

OUT = r'C:\Users\MILAN\Downloads\hp_erp\Docs\agentic-crm\_evidence\social-2026-12-29\c1'


def center(locator):
    box = locator.bounding_box()
    return box['x'] + box['width'] / 2, box['y'] + box['height'] / 2


def drag(page, chip, cell):
    x1, y1 = center(chip)
    x2, y2 = center(cell)
    page.mouse.move(x1, y1)
    page.mouse.down()
    page.mouse.move(x1 + 8, y1 + 8, steps=3)
    page.mouse.move(x2, y2, steps=12)
    page.mouse.up()


def chip_day(page, post_id):
    return page.evaluate(
        """(id) => { const el = document.querySelector('.fc-daygrid-event-harness [data-social-post-id="' + id + '"]') || document.querySelector('[data-social-post-id="' + id + '"]');
           const cell = el && el.closest('.fc-daygrid-day'); return cell ? cell.getAttribute('data-date') : null }""", post_id)


def toast(page):
    loc = page.locator('[role="status"][aria-live="polite"]')
    return loc.inner_text().strip().replace('\n', ' | ')


def scenario(browser, name, admin=True, setup=None, act=None):
    context = browser.new_context(viewport={'width': 1440, 'height': 900}, timezone_id='Asia/Kolkata', locale='en-IN')
    fake = FakeSocial(admin=admin)
    if setup:
        setup(fake)
    fake.install(context)
    sign_in(context)
    page = context.new_page()
    errors = []
    page.on('pageerror', lambda e: errors.append(str(e)[:300]))
    open_harness(page)
    page.wait_for_selector('.fc-daygrid-event', timeout=60000)
    page.wait_for_timeout(1000)
    act(page, fake)
    print(name, 'page errors:', errors)
    context.close()


def move_ok(page, fake):
    chip = page.locator('[data-social-post-id="28"]').first
    print('before: chip on', chip_day(page, 28))
    fake.hold_moves = True
    drag(page, chip, page.locator('.fc-daygrid-day[data-date="2027-01-02"]'))
    page.wait_for_timeout(500)
    print('while saving: chip on', chip_day(page, 28), '| spinner chip:', page.locator('[data-social-post-id="28"] .animate-spin').count())
    page.screenshot(path=f'{OUT}\\drag-ok-saving.png')
    fake.hold_moves = False
    fake.release_held()
    page.wait_for_timeout(900)
    print('after: chip on', chip_day(page, 28), '| toast:', toast(page))
    plan = [c for c in fake.calls if c[1].endswith('/plan')]
    print('plan calls:', json.dumps(plan))
    page.screenshot(path=f'{OUT}\\drag-ok-done.png')
    page.get_by_role('button', name='Undo').click()
    page.wait_for_timeout(1200)
    print('after undo: chip on', chip_day(page, 28), '| toast:', toast(page))
    print('plan calls now:', len([c for c in fake.calls if c[1].endswith('/plan')]))


def move_refused(page, fake):
    chip = page.locator('[data-social-post-id="28"]').first
    fake.hold_moves = True
    drag(page, chip, page.locator('.fc-daygrid-day[data-date="2027-01-02"]'))
    page.wait_for_timeout(400)
    print('while saving: chip on', chip_day(page, 28))
    fake.hold_moves = False
    fake.release_held()
    page.wait_for_timeout(1200)
    print('after refusal: chip on', chip_day(page, 28), '| toast:', toast(page), '| duplicates:', page.locator('[data-social-post-id="28"]').count())
    page.screenshot(path=f'{OUT}\\drag-refused.png')


def move_past(page, fake):
    chip = page.locator('[data-social-post-id="28"]').first
    before = len(fake.calls)
    drag(page, chip, page.locator('.fc-daygrid-day[data-date="2026-12-22"]'))
    page.wait_for_timeout(700)
    print('past drop: chip on', chip_day(page, 28), '| toast:', toast(page), '| new calls:', len(fake.calls) - before)
    page.screenshot(path=f'{OUT}\\drag-past.png')


def not_movable(page, fake):
    chip = page.locator('[data-social-post-id="2"]').first
    print('published chip title:', chip.get_attribute('title').replace('\n', ' | '))
    before = len(fake.calls)
    drag(page, chip, page.locator('.fc-daygrid-day[data-date="2026-12-30"]'))
    page.wait_for_timeout(500)
    print('published drag: chip on', chip_day(page, 2), '| new calls:', len(fake.calls) - before)


def writer_scheduled(page, fake):
    chip = page.locator('.g2g-social-event--scheduled').first
    pid = chip.get_attribute('data-social-post-id')
    print('scheduled chip (writer) title:', chip.get_attribute('title').replace('\n', ' | '))
    before = len(fake.calls)
    drag(page, chip, page.locator('.fc-daygrid-day[data-date="2027-01-08"]'))
    page.wait_for_timeout(500)
    print('writer drags scheduled: chip on', chip_day(page, pid), '| new calls:', len(fake.calls) - before)


def week_move(page, fake):
    page.get_by_role('button', name='Week', exact=True).click()
    page.wait_for_selector('.fc-timegrid-event', timeout=20000)
    page.wait_for_timeout(900)
    chip = page.locator('[data-social-post-id="28"]').first
    box = chip.bounding_box()
    print('week chip before: top', round(box['y']), 'height', round(box['height']))
    x, y = box['x'] + box['width'] / 2, box['y'] + 20
    page.mouse.move(x, y)
    page.mouse.down()
    page.mouse.move(x + 3, y + 10, steps=3)
    page.mouse.move(x, y + 72, steps=10)   # one hour is 72 px (two 36 px slots)
    page.mouse.up()
    page.wait_for_timeout(1000)
    plan = [c for c in fake.calls if c[1].endswith('/plan')]
    print('plan calls:', json.dumps(plan), '| toast:', toast(page))
    after = page.locator('[data-social-post-id="28"]').first.bounding_box()
    print('week chip after: top', round(after['y']), '(moved by', round(after['y'] - box['y']), 'px)')
    page.screenshot(path=f'{OUT}\\drag-week.png')


with sync_playwright() as p:
    browser = p.chromium.launch(channel='msedge', headless=True)
    which = sys.argv[1].split(',') if len(sys.argv) > 1 else ['ok', 'refused', 'past', 'fixed', 'writer']
    if 'week' in which:
        scenario(browser, 'week-move', act=week_move)
    if 'ok' in which:
        scenario(browser, 'move-ok', act=move_ok)
    if 'refused' in which:
        scenario(browser, 'move-refused', setup=lambda f: f.refuse_moves.add(28), act=move_refused)
    if 'past' in which:
        scenario(browser, 'move-past', act=move_past)
    if 'fixed' in which:
        scenario(browser, 'not-movable', act=not_movable)
    if 'writer' in which:
        scenario(browser, 'writer-scheduled', admin=False, act=writer_scheduled)
    browser.close()
