"""Does the drawer's entrance respect prefers-reduced-motion? Reads the computed animation of the sheet right after it opens, with and without the preference."""
from playwright.sync_api import sync_playwright
from harness import FakeSocial, open_harness, sign_in

JS = """() => { const el = document.querySelector('[data-slot="sheet-content"]'); if (!el) return null; const cs = getComputedStyle(el);
  return { animationName: cs.animationName, duration: cs.animationDuration, timing: cs.animationTimingFunction } }"""

with sync_playwright() as p:
    browser = p.chromium.launch(channel='msedge', headless=True)
    for reduced in ('no-preference', 'reduce'):
        context = browser.new_context(viewport={'width': 1440, 'height': 900}, timezone_id='Asia/Kolkata', locale='en-IN', reduced_motion=reduced)
        fake = FakeSocial(admin=True)
        fake.install(context)
        sign_in(context)
        page = context.new_page()
        open_harness(page)
        page.wait_for_selector('.fc-daygrid-event', timeout=60000)
        page.wait_for_timeout(800)
        page.locator('[data-social-post-id="2"]').first.click()
        page.wait_for_selector('[data-slot="sheet-content"]', timeout=10000)
        print(reduced, 'sheet:', page.evaluate(JS))
        context.close()
    browser.close()
