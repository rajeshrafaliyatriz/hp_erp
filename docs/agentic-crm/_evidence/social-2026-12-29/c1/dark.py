"""The same screen in the dark theme (class "dark" on <html>, as the app does), month and the failed-post drawer."""
from playwright.sync_api import sync_playwright
from harness import FakeSocial, open_harness, sign_in

OUT = r'C:\Users\MILAN\Downloads\hp_erp\Docs\agentic-crm\_evidence\social-2026-12-29\c1'

with sync_playwright() as p:
    browser = p.chromium.launch(channel='msedge', headless=True)
    context = browser.new_context(viewport={'width': 1440, 'height': 900}, timezone_id='Asia/Kolkata', locale='en-IN')
    fake = FakeSocial(admin=True)
    fake.install(context)
    sign_in(context)
    context.add_init_script('window.localStorage.setItem("gtg-theme", "dark");')
    page = context.new_page()
    open_harness(page)
    page.wait_for_selector('.fc-daygrid-event', timeout=60000)
    page.wait_for_timeout(900)
    page.screenshot(path=f'{OUT}\\dark-month-1440.png')
    page.locator('[data-social-post-id="9"]').first.click()
    page.wait_for_selector('[role="dialog"] h3', timeout=20000)
    page.wait_for_timeout(900)
    page.screenshot(path=f'{OUT}\\dark-drawer-failed-1440.png')
    browser.close()
