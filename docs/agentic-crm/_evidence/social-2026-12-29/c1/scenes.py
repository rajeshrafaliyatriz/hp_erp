"""
Looks at the Social Media Publishing screen in a real browser (Edge) against the in-memory API of harness.py.

    python scenes.py <scene> [width] [height]

Every scene writes <scene>-<width>.png under the c1 evidence folder and prints the browser's console problems (the app's own unrelated /api/account/me call is ignored).
"""
import sys
from playwright.sync_api import sync_playwright
from harness import FakeSocial, open_harness, sign_in

OUT = r'C:\Users\MILAN\Downloads\hp_erp\Docs\agentic-crm\_evidence\social-2026-12-29\c1'
IGNORED = ('account/me', 'ERR_CONNECTION_REFUSED', 'script tag')


def run(scene, width=1440, height=900, scale=1, browser=None):
    if browser is None:
        with sync_playwright() as p:
            browser = p.chromium.launch(channel='msedge', headless=True)
            run(scene, width, height, scale, browser)
            browser.close()
        return
    if True:
        context = browser.new_context(viewport={'width': width, 'height': height}, timezone_id='Asia/Kolkata', locale='en-IN', device_scale_factor=scale)
        options = SCENES[scene].get('fake', {})
        fake = FakeSocial(**options)
        fake.install(context)
        sign_in(context)
        page = context.new_page()
        problems = []
        page.on('console', lambda m: problems.append(f'console {m.type}: {m.text[:400]}') if m.type in ('error', 'warning') and not any(i in m.text for i in IGNORED) else None)
        page.on('pageerror', lambda e: problems.append(f'pageerror: {str(e)[:400]}'))
        page.on('requestfailed', lambda r: problems.append(f'failed: {r.url.split("?")[0]}') if not any(i in r.url for i in IGNORED) else None)
        query = SCENES[scene].get('query', '')
        open_harness(page, query)
        SCENES[scene]['act'](page, fake, width)
        page.wait_for_timeout(500)
        full = SCENES[scene].get('full', True)
        page.screenshot(path=f'{OUT}\\{scene}-{width}.png', full_page=full)
        for line in problems[:12]:
            print(line)
        print(f'{scene} {width}: ok, calls={len(fake.calls)}')
        context.close()


def ready_calendar(page):
    page.wait_for_selector('.fc, [aria-label^="Days of"]', timeout=60000)
    page.wait_for_timeout(1200)


def click_week(page, width):
    if width >= 640:
        page.get_by_role('button', name='Week', exact=True).click()
        page.wait_for_selector('.fc-timegrid', timeout=20000)
        page.wait_for_timeout(800)


def act_month(page, fake, width):
    ready_calendar(page)


def act_week(page, fake, width):
    ready_calendar(page)
    click_week(page, width)
    page.wait_for_timeout(600)


def act_posts(page, fake, width):
    ready_calendar(page)
    page.get_by_role('button', name='Posts', exact=True).click()
    page.wait_for_selector('ul >> li', timeout=20000)
    page.wait_for_timeout(600)


def act_drawer(post_id):
    def go(page, fake, width):
        ready_calendar(page)
        page.get_by_role('button', name='Posts', exact=True).click()
        page.wait_for_selector('[data-social-post-id]', timeout=20000)
        page.get_by_label('Search posts').fill(fake.posts[post_id]['message'][:28])
        page.wait_for_selector(f'[data-social-post-id="{post_id}"]', timeout=20000)
        page.wait_for_timeout(700)
        page.locator(f'[data-social-post-id="{post_id}"]').first.click()
        page.wait_for_selector('[role="dialog"] h3', timeout=20000)
        page.wait_for_timeout(900)
    return go


def act_loading(page, fake, width):
    page.wait_for_timeout(200)


SCENES = {
    'month': {'act': act_month},
    'week': {'act': act_week},
    'posts': {'act': act_posts},
    'drawer-published': {'act': act_drawer(2), 'full': False},
    'drawer-failed': {'act': act_drawer(9), 'full': False},
    'drawer-needs-check': {'act': act_drawer(10), 'full': False},
    'drawer-publishing': {'act': act_drawer(11), 'full': False},
    'drawer-scheduled': {'act': act_drawer(12), 'full': False},
    'drawer-pending': {'act': act_drawer(26), 'full': False},
    'drawer-approved': {'act': act_drawer(23), 'full': False},
    'drawer-draft': {'act': act_drawer(28), 'full': False},
    'drawer-draft-writer': {'act': act_drawer(28), 'fake': {'admin': False}, 'full': False},
    'drawer-failed-writer': {'act': act_drawer(9), 'fake': {'admin': False}, 'full': False},
    'drawer-video': {'act': act_drawer(17), 'full': False},
}


def act_empty_posts(page, fake, width):
    ready_calendar(page)
    page.get_by_role('button', name='Posts', exact=True).click()
    page.wait_for_selector('text=No posts yet', timeout=20000)


def act_hold(page, fake, width):
    page.wait_for_timeout(600)


def act_error(page, fake, width):
    page.wait_for_selector('text=could not be loaded', timeout=20000)


def act_denied(page, fake, width):
    page.wait_for_selector('text=does not have access', timeout=20000)


def act_no_ready(page, fake, width):
    ready_calendar(page)


def act_tray(page, fake, width):
    ready_calendar(page)
    page.get_by_role('button', name='Unscheduled posts, 3').click()
    page.wait_for_selector('text=Posts with no date yet', timeout=20000)
    page.wait_for_timeout(900)


def act_status(page, fake, width):
    ready_calendar(page)
    page.get_by_role('button', name=lambda n: n.startswith('Status filter')).click() if False else page.locator('button[aria-label^="Status filter"]').click()
    page.wait_for_selector('text=Showing every status', timeout=20000)
    page.get_by_label('Failed', exact=True).check()
    page.get_by_label('Needs checking', exact=True).check()
    page.wait_for_timeout(1200)


def act_more(page, fake, width):
    ready_calendar(page)
    page.locator('.fc-daygrid-more-link').first.click()
    page.wait_for_selector('.fc-popover', timeout=10000)
    page.wait_for_timeout(500)


def act_create(page, fake, width):
    ready_calendar(page)
    cells = page.locator('.fc-daygrid-day:not(.g2g-social-day--past)')
    cells.nth(7).click(position={'x': 60, 'y': 90})
    page.wait_for_selector('[data-testid="composer-planned"]', timeout=20000)


SCENES.update({
    'empty': {'act': act_month, 'fake': {'empty': True}},
    'empty-posts': {'act': act_empty_posts, 'fake': {'empty': True}},
    'loading': {'act': act_hold, 'fake': {'hold_accounts': True}},
    'error': {'act': act_error, 'fake': {'fail_accounts': True}},
    'denied': {'act': act_denied, 'fake': {'forbidden': True}},
    'no-ready': {'act': act_no_ready, 'fake': {'no_ready_account': True}},
    'tray': {'act': act_tray, 'full': False},
    'status': {'act': act_status},
    'more': {'act': act_more, 'full': False},
    'create': {'act': act_create, 'query': '?composer=stand-in'},
})


def act_video_publish(page, fake, width):
    act_drawer(17)(page, fake, width)
    page.get_by_role('button', name='Publish now').click()
    page.get_by_role('alertdialog').get_by_role('button', name='Publish now').click()
    page.wait_for_timeout(1200)
    print('toast:', ' | '.join(page.locator('[role="status"][aria-live="polite"]').inner_text().splitlines()))
    page.screenshot(path=OUT + '\\video-queued-' + str(width) + '.png')
    page.wait_for_timeout(11000)
    print('after the clock ran, track chips:', page.locator('[role="dialog"] ol[aria-label^="Delivery"]').count(), '| live links:', page.locator('[role="dialog"] a:has-text("View post")').count())


SCENES['video-publish'] = {'act': act_video_publish, 'full': False}


def act_calendar_error(page, fake, width):
    page.wait_for_selector('text=could not be loaded', timeout=20000)


def act_scope(page, fake, width):
    ready_calendar(page)
    page.get_by_role('button', name='Acme Learning', exact=False).first.click()
    page.wait_for_timeout(1500)
    print('calendar asked with:', [c[1] for c in fake.calls if c[1] == 'calendar'][-1:], '| connector filter sent:', fake.calls[-1][1][:0])


SCENES['scope'] = {'act': act_scope}
SCENES['calendar-error'] = {'act': act_calendar_error, 'fake': {'fail_calendar': True}}
SCENES['truncated'] = {'act': act_month, 'fake': {'truncated': True}}

if __name__ == '__main__':
    names = sys.argv[1].split(',')
    width = int(sys.argv[2]) if len(sys.argv) > 2 else 1440
    height = int(sys.argv[3]) if len(sys.argv) > 3 else (900 if width >= 700 else 844)
    with sync_playwright() as p:
        browser = p.chromium.launch(channel='msedge', headless=True)
        for name in names:
            try:
                run(name, width, height, 1, browser)
            except Exception as error:
                print(f'{name} {width}: FAILED {str(error)[:300]}')
        browser.close()
