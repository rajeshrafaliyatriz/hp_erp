"""
qav_caret.py: at 1024x768, does the caret of the caption (the field a person edits) end up under the floating result bar?
Types a long caption into the real textarea, as a person would, and measures the caret line against the top of the bar.
"""
import os
import re

from playwright.sync_api import sync_playwright

os.environ.setdefault('QAV_OUT', os.path.join(os.path.dirname(os.path.abspath(__file__)), 'current'))
import qav_driver as d  # noqa: E402
from harness import FakeSocial  # noqa: E402

JS_CARET = r"""
() => {
  const area = document.activeElement;
  if (!area || area.tagName !== 'TEXTAREA') return { error: 'no textarea focused' };
  const cs = getComputedStyle(area);
  const mirror = document.createElement('div');
  for (const p of ['fontFamily','fontSize','fontWeight','lineHeight','letterSpacing','paddingTop','paddingLeft','paddingRight','paddingBottom','borderTopWidth','borderLeftWidth','borderRightWidth','boxSizing','whiteSpace','wordWrap','overflowWrap','width']) mirror.style[p] = cs[p];
  mirror.style.position = 'absolute'; mirror.style.visibility = 'hidden'; mirror.style.whiteSpace = 'pre-wrap'; mirror.style.overflowWrap = 'break-word';
  const before = area.value.slice(0, area.selectionStart);
  mirror.textContent = before;
  const marker = document.createElement('span'); marker.textContent = '​'; mirror.appendChild(marker);
  document.body.appendChild(mirror);
  const rect = area.getBoundingClientRect();
  const top = rect.top + marker.offsetTop - area.scrollTop + parseFloat(cs.borderTopWidth);
  const lh = parseFloat(cs.lineHeight) || 20;
  document.body.removeChild(mirror);
  const bars = Array.from(document.querySelectorAll('div.sticky')).map(b => { const r = b.getBoundingClientRect(); return { top: Math.round(r.top), bottom: Math.round(r.bottom), left: Math.round(r.left), right: Math.round(r.right), text: (b.innerText || '').slice(0, 40) } });
  return { caretTop: Math.round(top), caretBottom: Math.round(top + lh), viewport: innerHeight, textarea: { top: Math.round(rect.top), bottom: Math.round(rect.bottom) }, bars };
}
"""


def main():
    with sync_playwright() as p:
        browser = p.chromium.launch(channel='msedge', headless=True)
        for width in (1024, 1440):
            context = d.new_context(browser, width, None, False)
            social = FakeSocial(admin=True)
            social.install(context)
            agent = d.FakeAgent(social, scenario='ready')
            agent.install(context)
            page = context.new_page()
            d.open_workspace(page, 72, False)
            d._run_flow(page, {'agent': agent})
            box = page.get_by_label('Caption', exact=True)
            box.scroll_into_view_if_needed()
            box.click()
            page.keyboard.press('Control+End')
            page.keyboard.type('\n\nA third paragraph, typed by the person, with a fourth line below it.\nAnd a fifth line, where the caret now stands.')
            page.wait_for_timeout(500)
            info = page.evaluate(JS_CARET)
            print(width, info)
            page.screenshot(path=os.path.join(os.environ['QAV_OUT'], f'caret-{width}-fold.png'))
            context.close()
        browser.close()


if __name__ == '__main__':
    main()
