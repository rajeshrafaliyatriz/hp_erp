"""qav_newlayout.py: the new minimal-input layout, ready state: which accounts are preselected, what the result bar says, where the caret goes at 1024x768."""
import os, re
from playwright.sync_api import sync_playwright
os.environ.setdefault('QAV_OUT', os.path.join(os.path.dirname(os.path.abspath(__file__)), 'current2'))
import qav_driver as d
from harness import FakeSocial
JS = r"""() => ({ bars: Array.from(document.querySelectorAll('div.sticky')).map(b => { const r = b.getBoundingClientRect(); return { top: Math.round(r.top), bottom: Math.round(r.bottom), h: Math.round(r.height), text: (b.innerText||'').replace(/\s+/g,' ').slice(0,170) } }), chosen: Array.from(document.querySelectorAll('[data-agent-section="accounts"] [role="checkbox"][aria-checked="true"]')).map(c => (c.closest('label')||c).innerText.replace(/\s+/g,' ').slice(0,40)) })"""
def run(browser, width, preselect_default=True):
    ctx = d.new_context(browser, width, None, False)
    social = FakeSocial(admin=True); social.install(ctx)
    agent = d.FakeAgent(social, scenario='ready'); agent.install(ctx)
    page = ctx.new_page()
    d.open_workspace(page, 72, False)
    d.open_panel(page)
    page.get_by_role('textbox', name='Anything to include?', exact=True).fill(d.EXAMPLES[0])
    page.get_by_role('button', name=re.compile('^Write the post$')).click()
    d.wait_ready(page)
    page.wait_for_timeout(600)
    info = page.evaluate(JS)
    print(width, info)
    d.shot(page, 'newlayout-ready-default-accounts', width, False, True)
    ctx.close()
with sync_playwright() as p:
    b = p.chromium.launch(channel='msedge', headless=True)
    for w in (1440, 1024):
        run(b, w)
    b.close()
