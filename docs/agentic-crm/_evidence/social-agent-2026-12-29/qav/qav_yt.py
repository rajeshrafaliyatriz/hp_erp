import os, re
from playwright.sync_api import sync_playwright
os.environ.setdefault('QAV_OUT', os.path.join(os.path.dirname(os.path.abspath(__file__)), 'current2'))
import qav_driver as d
from harness import FakeSocial
with sync_playwright() as p:
    b = p.chromium.launch(channel='msedge', headless=True)
    ctx = d.new_context(b, 1440, None, False)
    social = FakeSocial(admin=True); social.install(ctx)
    agent = d.FakeAgent(social, scenario='ready'); agent.install(ctx)
    page = ctx.new_page()
    d.open_workspace(page, 72, False)
    d.open_panel(page)
    page.get_by_role('textbox', name='Anything to include?', exact=True).fill(d.EXAMPLES[0])
    page.get_by_role('button', name=re.compile('^Write the post$')).click()
    page.get_by_role('heading', name='What the agent did').wait_for(timeout=30000)
    page.wait_for_timeout(800)
    page.get_by_role('button', name=re.compile('Send for approval')).scroll_into_view_if_needed()
    page.wait_for_timeout(300)
    bar = page.locator('div.sticky').last
    print('bar disabled primary:', page.get_by_role('button', name=re.compile('Send for approval')).is_disabled())
    print('text above bar:', page.locator('section[aria-label="What the agent wrote"]').inner_text()[-260:].replace('\n', ' | '))
    page.screenshot(path=os.path.join(os.environ['QAV_OUT'], 'newlayout-ready-youtube-preselected-1440-fold.png'))
    ctx.close(); b.close()
