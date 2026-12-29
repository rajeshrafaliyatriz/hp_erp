"""Scenario 1: the sidebar and the first look (administrator, then the writer), 1440 px.
The dashboard is NOT used as the way in: on this single-threaded back end it fires ~20 calls that queue for 30-40 s each (measured in the first attempt, see report)."""
import time
from playwright.sync_api import sync_playwright

import q2lib
from q2lib import Browser, Checks, step

RAIL = 'button[aria-label^="Sales & Marketing Intelligence."]'
c = Checks('1', 'The sidebar and the first look')


def columns_fit(p):
    """Do all seven weekday headers lie inside the calendar's own box?"""
    return p.evaluate("""() => {
      const fc = document.querySelector('.fc'); if (!fc) return null;
      const box = fc.getBoundingClientRect();
      const heads = [...document.querySelectorAll('.fc-col-header-cell')].map(h => { const r = h.getBoundingClientRect(); return [Math.round(r.left), Math.round(r.right)]; });
      const parent = fc.parentElement.getBoundingClientRect();
      return {fc: [Math.round(box.left), Math.round(box.right)], parent: [Math.round(parent.left), Math.round(parent.right)], heads, viewport: window.innerWidth, scrollW: fc.scrollWidth, clientW: fc.clientWidth};
    }""")


with sync_playwright() as pw:
    b = Browser(pw, 'admin', 1440, 900)
    p = b.page
    step('1.1 admin opens the Social Media Publishing address')
    t0 = time.time()
    p.goto(q2lib.SOCIAL, wait_until='domcontentloaded', timeout=240000)
    p.wait_for_selector('h1:has-text("Social Media Publishing")', timeout=240000)
    p.wait_for_selector('button:has-text("New post")', timeout=120000)
    b.settle()
    c.note(f'workspace ready {time.time() - t0:.1f}s after goto (dev server, single-threaded back end)')
    c.ck('/login' not in p.url, 'the injected session is accepted (no bounce to /login)', p.url)
    c.ck(p.url.endswith('/module/crm/marketing/social-posts'), 'the page opens at /module/crm/marketing/social-posts', p.url)
    b.shot('01-first-look-admin')

    step('1.2 account strip, calendar, legend')
    body = p.evaluate("() => document.body.innerText")
    open(q2lib.SCRATCH / 'first-look-admin.txt', 'w', encoding='utf-8').write(body)
    for name in ('E2E Facebook Page', 'E2E Instagram', 'E2E LinkedIn', 'E2E Facebook (not enabled)'):
        c.ck(name in body, f'the account strip shows "{name}"')
    for word in ('Ready', 'Not enabled', 'Expires in 5 days'):
        c.ck(word in body, f'health word "{word}" is shown')
    c.ck(time.strftime('%B') in body, 'the calendar shows the current month name', time.strftime('%B'))
    c.ck(p.locator('.fc').count() >= 1, 'a FullCalendar grid is on the page')
    c.ck(p.locator('.fc-day-today').count() >= 1, 'today is marked in the calendar')
    c.ck('Nothing is planned for' in body, 'empty state sentence ("Nothing is planned for ... yet. Click a day to start a post.")')
    legend = p.locator('text=/Key|Legend|Status key/i').count()
    c.note(f'legend-like text matches: {legend}')
    fit_closed = columns_fit(p)
    c.ck(fit_closed and len(fit_closed['heads']) == 7 and fit_closed['heads'][-1][1] <= fit_closed['fc'][1] + 1, 'with the rail closed all 7 weekday columns fit', fit_closed)
    b.shot_tall('01-first-look-admin-tall')

    step('1.3 the sidebar entry (comes from the menu table): open the module panel like a person')
    p.locator(RAIL).first.click()
    p.wait_for_timeout(1200)
    side = p.evaluate("() => (document.querySelector('aside') || document.body).innerText")
    open(q2lib.SCRATCH / 'sidebar-text-admin.txt', 'w', encoding='utf-8').write(side)
    c.ck('Marketing' in side and 'Social Media Publishing' in side, 'the panel shows Marketing > Social Media Publishing', side[:120].replace('\n', ' | '))
    entry = p.locator('aside button:has-text("Social Media Publishing")').first
    c.ck(entry.get_attribute('aria-current') == 'page', 'the entry is marked as the current page', entry.get_attribute('aria-current'))
    b.shot('01-sidebar-open-admin')
    fit_open = columns_fit(p)
    c.ck(fit_open and len(fit_open['heads']) == 7 and fit_open['heads'][-1][1] <= fit_open['fc'][1] + 1, 'with the sidebar panel OPEN all 7 weekday columns fit (no cut-off Sunday)', fit_open)
    p.wait_for_timeout(2500)
    fit_open2 = columns_fit(p)
    c.note(f'columns after 2.5 s more: {fit_open2}')
    p.evaluate("() => window.dispatchEvent(new Event('resize'))")
    p.wait_for_timeout(800)
    fit_open3 = columns_fit(p)
    c.note(f'columns after a window resize event: {fit_open3}')
    b.shot('01-sidebar-open-admin-after-resize')
    b.close()

    # ---------------------------------------------------------------- writer
    w = Browser(pw, 'writer', 1440, 900)
    p = w.page
    step('1.4 writer opens the screen')
    t0 = time.time()
    w.open_social(timeout=240000)
    c.note(f'writer workspace ready {time.time() - t0:.1f}s')
    body = p.evaluate("() => document.body.innerText")
    open(q2lib.SCRATCH / 'first-look-writer.txt', 'w', encoding='utf-8').write(body)
    w.shot('01-first-look-writer')
    c.ck('Social Media Publishing' in body, 'writer sees the screen')
    c.ck(p.locator('button:has-text("New post")').count() >= 1, 'writer can start a post')
    p.locator(RAIL).first.click()
    p.wait_for_timeout(1200)
    side = p.evaluate("() => (document.querySelector('aside') || document.body).innerText")
    c.ck('Social Media Publishing' in side, 'writer sees the sidebar entry Marketing > Social Media Publishing')
    w.shot('01-sidebar-open-writer')
    for word in ('Approve', 'Schedule', 'Release', 'Publish now'):
        c.ck(word not in body, f'writer: no "{word}" control on the first screen')
    w.close()
c.done()
