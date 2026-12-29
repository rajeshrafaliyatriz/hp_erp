"""
YouTube in the Social Media Publishing screens (track M2, C1's half), looked at in Edge against the in-memory API of harness.py, on the merge clone's dev server.

    SOCIAL_BASE=http://localhost:3120 python m2scenes.py <scene[,scene...]> [width]      widths: 1440, 1280, 1024 (laptop screens only)

Scenes write <scene>-<width>.png under the m2 evidence folder.
"""
import json
import os
import sys
from playwright.sync_api import sync_playwright
import harness
from harness import FakeSocial, open_harness, sign_in

harness.BASE = os.environ.get('SOCIAL_BASE', 'http://localhost:3120')
harness.CORS['Access-Control-Allow-Origin'] = harness.BASE
OUT = r'C:\Users\MILAN\Downloads\hp_erp\Docs\agentic-crm\_evidence\social-2026-12-29\m2'
IGNORED = ('account/me', 'ERR_CONNECTION_REFUSED', 'script tag')


def ready(page):
    page.wait_for_selector('.fc-daygrid-event', timeout=240000)
    page.wait_for_timeout(1200)


def open_drawer_by_search(page, fake, post_id):
    page.get_by_role('button', name='Posts', exact=True).click()
    page.wait_for_selector('[data-social-post-id]', timeout=60000)
    page.get_by_label('Search posts').fill(fake.posts[post_id]['message'][:28])
    page.wait_for_selector(f'[data-social-post-id="{post_id}"]', timeout=30000)
    page.wait_for_timeout(700)
    page.locator(f'[data-social-post-id="{post_id}"]').first.click()
    page.wait_for_selector('[role="dialog"] h3', timeout=30000)
    page.wait_for_timeout(900)


def month(page, fake):
    ready(page)


def week(page, fake):
    ready(page)
    page.get_by_role('button', name='Week', exact=True).click()
    page.wait_for_selector('.fc-timegrid-event', timeout=30000)
    page.wait_for_timeout(900)
    # open the week that holds the YouTube posts of the next days
    page.get_by_role('button', name='Next week').click()
    page.wait_for_timeout(1500)


def posts_youtube(page, fake):
    ready(page)
    page.get_by_role('button', name='Posts', exact=True).click()
    page.wait_for_selector('[data-social-post-id]', timeout=60000)
    page.locator('button[title="Show only YouTube"]').click()
    page.wait_for_timeout(1500)


def calendar_youtube(page, fake):
    ready(page)
    page.locator('button[title="Show only YouTube"]').click()
    page.wait_for_timeout(1500)


def drawer(post_id):
    def go(page, fake):
        ready(page)
        open_drawer_by_search(page, fake, post_id)
    return go


def one_step(page, fake):
    """An administrator approves and schedules a WAITING YouTube post in one step: the call carries the hash that was read."""
    ready(page)
    open_drawer_by_search(page, fake, 42)
    page.fill('#social-send-at', '2099-01-12T10:30')
    page.get_by_role('button', name='Schedule', exact=True).click()
    page.wait_for_timeout(1500)
    release = [c for c in fake.calls if c[1].endswith('/release')]
    print('release calls:', json.dumps(release))
    page.screenshot(path=OUT + '\\yt-one-step-done-' + str(WIDTH) + '.png')


def tray(page, fake):
    ready(page)
    page.get_by_role('button', name=lambda n: n.startswith('Unscheduled posts')).click() if False else page.locator('button[aria-label^="Unscheduled posts"]').click()
    page.wait_for_selector('text=Posts with no date yet', timeout=20000)
    page.wait_for_timeout(900)


def strip(page, fake):
    ready(page)


SCENES = {
    'yt-month': {'act': month},
    'yt-week': {'act': week},
    'yt-calendar-filtered': {'act': calendar_youtube},
    'yt-posts': {'act': posts_youtube},
    'yt-drawer-published': {'act': drawer(41), 'full': False},
    'yt-drawer-pending': {'act': drawer(42), 'full': False},
    'yt-drawer-failed': {'act': drawer(43), 'full': False},
    'yt-drawer-scheduled': {'act': drawer(40), 'full': False},
    'yt-drawer-all-networks': {'act': drawer(44), 'full': False},
    'yt-one-step': {'act': one_step, 'full': False},
    'yt-tray': {'act': tray, 'full': False},
    'yt-renew': {'act': strip, 'youtube_expired': True},
}
WIDTH = 1440


def main():
    global WIDTH
    names = sys.argv[1].split(',')
    WIDTH = int(sys.argv[2]) if len(sys.argv) > 2 else 1440
    with sync_playwright() as p:
        browser = p.chromium.launch(channel='msedge', headless=True)
        for name in names:
            spec = SCENES[name]
            context = browser.new_context(viewport={'width': WIDTH, 'height': 900}, timezone_id='Asia/Kolkata', locale='en-IN')
            fake = FakeSocial(admin=True)
            if spec.get('youtube_expired'):
                for account in fake.accounts:
                    if account['platform'] == 'youtube':
                        account.update(ready=False, publish_status='expired', publish_error='The permission to publish ended.', needs_reconnect=True)
            fake.install(context)
            sign_in(context)
            page = context.new_page()
            problems = []
            page.on('console', lambda m: problems.append(f'console {m.type}: {m.text[:300]}') if m.type in ('error', 'warning') and not any(i in m.text for i in IGNORED) else None)
            page.on('pageerror', lambda e: problems.append(f'pageerror: {str(e)[:300]}'))
            try:
                open_harness(page)
                spec['act'](page, fake)
                page.wait_for_timeout(500)
                page.screenshot(path=f'{OUT}\\{name}-{WIDTH}.png', full_page=spec.get('full', True))
                print(f'{name} {WIDTH}: ok', problems[:4])
            except Exception as error:
                print(f'{name} {WIDTH}: FAILED {str(error)[:300]}')
            context.close()
        browser.close()


main()
