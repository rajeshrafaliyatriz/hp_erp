"""Three posts at the same time on one day, in the week view (side by side, narrow), and a very long unbroken word in a post (no overflow)."""
import json
import sys
from playwright.sync_api import sync_playwright
from harness import FakeSocial, open_harness, sign_in

OUT = r'C:\Users\MILAN\Downloads\hp_erp\Docs\agentic-crm\_evidence\social-2026-12-29\c1'
width = int(sys.argv[1]) if len(sys.argv) > 1 else 1440

with sync_playwright() as p:
    browser = p.chromium.launch(channel='msedge', headless=True)
    context = browser.new_context(viewport={'width': width, 'height': 900}, timezone_id='Asia/Kolkata', locale='en-IN')
    fake = FakeSocial(admin=True)
    for new_id in (100, 101):
        copy = json.loads(json.dumps(fake.posts[14]))
        copy['id'] = new_id
        copy['message'] = ('Averyveryverylongunbrokenwordthatcouldoverflowachip-' * 3 if new_id == 101 else 'Second post at the very same time, written by someone else.')
        for target in copy['targets']:
            target['id'] += new_id * 10
        fake.posts[new_id] = copy
        fake.events[new_id] = fake._seed_events(copy)
    fake.install(context)
    sign_in(context)
    page = context.new_page()
    errors = []
    page.on('pageerror', lambda e: errors.append(str(e)[:300]))
    open_harness(page)
    page.wait_for_selector('.fc-daygrid-event', timeout=60000)
    page.get_by_role('button', name='Week', exact=True).click()
    page.wait_for_selector('.fc-timegrid-event', timeout=20000)
    page.wait_for_timeout(1200)
    boxes = page.evaluate("""() => [...document.querySelectorAll('.fc-timegrid-event')].filter(e => ['14','100','101'].includes(e.getAttribute('data-social-post-id'))).map(e => { const r = e.getBoundingClientRect(); const c = e.closest('.fc-timegrid-col').getBoundingClientRect(); return { id: e.getAttribute('data-social-post-id'), x: Math.round(r.x), w: Math.round(r.width), insideColumn: r.left >= c.left - 1 && r.right <= c.right + 1, scrollW: e.scrollWidth, clientW: e.clientWidth } })""")
    print(json.dumps(boxes))
    page.screenshot(path=f'{OUT}\\overlap-week-{width}.png')
    print('page errors:', errors)
    browser.close()
