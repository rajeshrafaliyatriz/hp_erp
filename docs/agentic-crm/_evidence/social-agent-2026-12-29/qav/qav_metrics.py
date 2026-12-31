"""
qav_metrics.py: measured facts for the critique (contrast ratios, font sizes, hit sizes, overflow) on the agent screens, light and dark.
    python qav_metrics.py > qav-metrics.txt
"""
import json
import re
import sys

from playwright.sync_api import sync_playwright

import qav_driver as d
from harness import FakeSocial

JS = r"""
(specs) => {
  const canvas = document.createElement('canvas'); canvas.width = 1; canvas.height = 1;
  const ctx = canvas.getContext('2d', { willReadFrequently: true });
  const rgba = (css) => { ctx.clearRect(0,0,1,1); ctx.fillStyle = '#000'; ctx.fillStyle = css; ctx.fillRect(0,0,1,1); const p = ctx.getImageData(0,0,1,1).data; return [p[0],p[1],p[2],p[3]/255]; };
  const lum = ([r,g,b]) => { const f = (v) => { v/=255; return v <= 0.03928 ? v/12.92 : Math.pow((v+0.055)/1.055, 2.4) }; return 0.2126*f(r)+0.7152*f(g)+0.0722*f(b) };
  const over = (top, bottom) => { const a = top[3]; return [0,1,2].map(i => top[i]*a + bottom[i]*(1-a)).concat([1]) };
  const bgOf = (el) => { const chain = []; for (let n = el; n; n = n.parentElement) { const c = rgba(getComputedStyle(n).backgroundColor); if (c[3] > 0) chain.push(c); if (c[3] >= 1) break } let base = [255,255,255,1]; if (!chain.length || chain[chain.length-1][3] < 1) { base = rgba(getComputedStyle(document.body).backgroundColor); if (base[3] < 1) base = rgba(getComputedStyle(document.documentElement).backgroundColor); if (base[3] < 1) base = [255,255,255,1] } let acc = base; for (let i = chain.length-1; i >= 0; i--) acc = over(chain[i], acc); return acc };
  const out = [];
  for (const [name, selector, text] of specs) {
    let els = Array.from(document.querySelectorAll(selector));
    if (text) els = els.filter(e => (e.textContent || '').trim().startsWith(text));
    const el = els[0];
    if (!el) { out.push({ name, found: false }); continue }
    const cs = getComputedStyle(el);
    const fg = over(rgba(cs.color), bgOf(el));
    const bg = bgOf(el);
    const L1 = lum(fg), L2 = lum(bg); const ratio = (Math.max(L1,L2)+0.05)/(Math.min(L1,L2)+0.05);
    const box = el.getBoundingClientRect();
    out.push({ name, found: true, size: cs.fontSize, weight: cs.fontWeight, ratio: Math.round(ratio*100)/100, w: Math.round(box.width), h: Math.round(box.height), disabled: el.disabled || el.getAttribute('aria-disabled') === 'true', opacity: cs.opacity });
  }
  return out;
}
"""

PANEL_SPECS = [
    ('hint (section sentence)', 'section[data-agent-section="brief"] > p', 'The agent also'),
    ('example link', 'section[data-agent-section="brief"] li button', None),
    ('"Or start from an example"', 'section[data-agent-section="brief"] p.text-xs', 'Or start'),
    ('picture sources line', 'section[data-agent-section="picture"] p.text-xs', None),
    ('character count', 'section[data-agent-section="brief"] span.tabular-nums', None),
    ('review option body', 'section[data-agent-section="review"] label span.text-xs', None),
    ('track step note', 'section[aria-label="Progress of the post"] li p.text-muted-foreground', None),
    ('track waiting step', 'section[aria-label="Progress of the post"] li p.text-muted-foreground.font-medium', None),
    ('headline hint', 'p[id$="headline-note"]', None),
    ('caption count', 'p[id$="caption-count"]', None),
    ('picture caption', 'section[aria-label="Picture and video"] p.text-sm', None),
    ('What will happen (label)', 'div.sticky span.font-medium', None),
    ('What will happen (sentence)', 'div.sticky span.text-muted-foreground', None),
    ('primary button', 'div.sticky button', 'Send for approval'),
    ('primary button (form)', 'div.sticky button', 'Write'),
    ('Save as draft', 'div.sticky button', 'Save as draft'),
    ('Open in composer', 'div.sticky button', 'Open in composer'),
    ('preview disclaimer', 'section[aria-label="How it will look"] p', 'This is a preview'),
]
DAILY_SPECS = [
    ('row label (Products)', '[data-agent-id] dt', 'Products'),
    ('row value', '[data-agent-id] dd', 'G2G'),
    ('schedule next line', '[data-agent-id] dd span.text-xs', 'Next'),
    ('auto caution line', '[data-agent-id] dd p.text-xs', 'Posts without'),
    ('accounts caution', '[data-agent-id] dd p.text-xs', 'Publishing needs'),
    ('last run meta', '[data-agent-id] dd div.text-xs span', None),
    ('error line (history)', 'section[aria-label^="History"] p.text-xs', 'No picture'),
    ('history meta', 'section[aria-label^="History"] div.text-xs span', None),
    ('Delete button', '[data-agent-id] button', 'Delete'),
    ('drawer description', '[role="dialog"] p', 'Each agent'),
]


def measure(browser, dark):
    ctx = d.new_context(browser, 1440, 900, dark)
    social = FakeSocial(admin=True)
    social.install(ctx)
    agent = d.FakeAgent(social, scenario='ready')
    agent.install(ctx)
    page = ctx.new_page()
    d.open_workspace(page, 72, dark)
    d._run_flow(page, {'agent': agent})
    rows = page.evaluate(JS, [list(s) for s in PANEL_SPECS])
    ctx.close()
    ctx = d.new_context(browser, 1440, 900, dark)
    social = FakeSocial(admin=True)
    social.install(ctx)
    agent = d.FakeAgent(social, scenario='ready')
    agent.install(ctx)
    page = ctx.new_page()
    d.open_workspace(page, 72, dark)
    d.scene_daily_history(page, {'agent': agent})
    rows += page.evaluate(JS, [list(s) for s in DAILY_SPECS])
    # amber and red text in the drawer, measured the way the page paints it
    ctx.close()
    return rows


def main():
    with sync_playwright() as p:
        browser = p.chromium.launch(channel='msedge', headless=True)
        for dark in (False, True):
            print('== ' + ('dark' if dark else 'light'))
            for row in measure(browser, dark):
                if not row['found']:
                    print(f"  {row['name']}: NOT FOUND")
                    continue
                flag = '' if row['ratio'] >= 4.5 or (row['disabled'] and False) else '   <-- below 4.5:1'
                print(f"  {row['name']}: {row['size']} / w{row['weight']}  contrast {row['ratio']}:1  box {row['w']}x{row['h']}{' (disabled)' if row['disabled'] else ''}{flag}")
        browser.close()


if __name__ == '__main__':
    main()
