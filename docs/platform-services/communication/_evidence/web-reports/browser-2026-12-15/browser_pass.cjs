/**
 * LOOK-ONLY browser pass of Platform Services > Communication (15 Dec 2026).
 *
 * Uses the front end that is already running on http://localhost:3000 (another session's dev server) and redirects its API calls from 127.0.0.1:8000 to MY back end on
 * 127.0.0.1:8040 inside the browser (Playwright route), so the other session's server is not loaded. Sentinel people only (organisations 99351/99352).
 * It never presses Send, Test, Retry, Save, Disable, Remove, Live or Add. It opens drawers and reads.
 *
 *   node browser_pass.cjs <session.json> <outDir>
 */
const { chromium } = require('D:/dev/.cache/npm-cache/_npx/e41f203b7505f1fb/node_modules/playwright-core');
const fs = require('fs');
const path = require('path');

const [SESSION_FILE, OUT, ONLY_ARG, REPORT_NAME] = process.argv.slice(2);
const ONLY = ONLY_ARG && ONLY_ARG !== '-' ? ONLY_ARG.split(',') : null;
const REPORT_FILE = REPORT_NAME || 'browser-report.json';
const SESSION = JSON.parse(fs.readFileSync(SESSION_FILE, 'utf8'));
fs.mkdirSync(OUT, { recursive: true });

const ORIGIN = 'http://localhost:3000';
const API_FROM = 'http://127.0.0.1:8000';
const API_TO = 'http://127.0.0.1:8040';
const AXE = fs.readFileSync('C:/Users/MILAN/Downloads/g2gv0/node_modules/axe-core/axe.min.js', 'utf8');
const DENY = /\b(send|test|try again|retry|save|disable|enable|remove|delete|live|add|connect|reset|apply|discard)\b/i;

const VIEWPORTS = { d1440: { width: 1440, height: 900 }, t1024: { width: 1024, height: 800 }, m390: { width: 390, height: 844 } };
const report = { started: new Date().toISOString(), pages: [], problems: [] };
const scrub = (s) => String(s).replace(/token=[^&\s"']+/gi, 'token=<removed>').replace(/Bearer\s+[A-Za-z0-9|._-]+/g, 'Bearer <removed>');
const clean = (u) => scrub(String(u).split('?')[0]);

function userData(p, orgName) {
  return {
    user_id: p.user_id, user_name: p.user_name, first_name: p.first_name, last_name: 'CommTest', user_email: p.user_name + '@comm-test.invalid', user_image: null,
    user_profile_name: p.role_key === 'administrator' ? 'Admin' : 'Employee', user_profile_id: p.profile_id, role_key: p.role_key,
    sub_institute_id: p.tenant, birthdate: null, employee_no: null, org_name: orgName, org_id: p.tenant, org_short_code: 'CT', org_logo: null, org_type: 'school',
    year_title: '2026', syear: '2026', start_date: '2026-04-01', end_date: '2027-03-31', org_user: 'CT', token: p.token,
  };
}

async function newContext(browser, who, viewport) {
  const p = SESSION[who];
  const orgName = p.tenant === 99351 ? 'COMM TEST ORG A (delete me)' : 'COMM TEST ORG B (delete me)';
  const ud = userData(p, orgName);
  const role = p.role_key;
  const mirror = {
    user: { id: String(p.user_id), email: ud.user_email, name: p.first_name + ' CommTest', role, profileName: ud.user_profile_name, profileId: String(p.profile_id), employeeNo: '', subInstituteId: String(p.tenant), syear: '2026', orgName, orgId: String(p.tenant), orgShortCode: 'CT', orgType: 'school', initials: 'CT', image: '' },
    isAuthenticated: true, isLoading: false,
  };
  const ctx = await browser.newContext({ viewport, deviceScaleFactor: 1 });
  await ctx.addCookies([{ name: 'gtg-session', value: '1', url: ORIGIN }]);
  await ctx.addInitScript(([u, m]) => {
    try { localStorage.setItem('userData', JSON.stringify(u)); localStorage.setItem('gtg-session', JSON.stringify(m)); } catch (e) { /* ignore */ }
  }, [ud, mirror]);

  // API calls of the front end go to MY back end
  await ctx.route((url) => url.href.startsWith(API_FROM), async (route) => {
    const req = route.request();
    const h = req.headers();
    const cors = {
      'access-control-allow-origin': h['origin'] || ORIGIN, 'access-control-allow-credentials': 'true',
      'access-control-allow-headers': h['access-control-request-headers'] || '*', 'access-control-allow-methods': 'GET,POST,PUT,PATCH,DELETE,OPTIONS', vary: 'Origin',
    };
    if (req.method() === 'OPTIONS') return route.fulfill({ status: 204, headers: cors });
    try {
      const resp = await route.fetch({ url: req.url().replace(API_FROM, API_TO), timeout: 120000 });
      const headers = { ...resp.headers(), ...cors };
      delete headers['content-encoding']; delete headers['content-length']; delete headers['transfer-encoding'];
      return route.fulfill({ status: resp.status(), headers, body: await resp.body() });
    } catch (e) {
      return route.fulfill({ status: 599, headers: cors, body: JSON.stringify({ message: 'test harness: ' + String(e.message).slice(0, 120) }) });
    }
  });
  return ctx;
}

async function settle(page, inflight, cap = 100000) {
  const t0 = Date.now(); let calm = 0;
  while (Date.now() - t0 < cap) {
    const ui = await page.evaluate(() => {
      const pulse = [...document.querySelectorAll('[class*="animate-pulse"]')].filter((e) => !e.closest('aside, nav, header')).length;
      return { pulse, loading: /\bLoading\b/.test(document.body.innerText || ''), empty: (document.body.innerText || '').trim().length < 20 };
    }).catch(() => ({ pulse: 1, loading: true, empty: true }));
    if (inflight.n === 0 && ui.pulse === 0 && !ui.loading && !ui.empty) { calm += 500; if (calm >= 2000) return { settled: true, ms: Date.now() - t0 }; } else calm = 0;
    await page.waitForTimeout(500);
  }
  return { settled: false, ms: Date.now() - t0 };
}

async function hideTestRecipients(page) {
  // The product shows the owner's test recipients partly masked. Nothing of them may reach a screenshot or the report, so those lines are hidden before any capture.
  await page.evaluate(() => {
    for (const e of document.querySelectorAll('li, p, span, div, dd, td')) {
      if (e.children.length === 0 && /\*\*\*@|••/.test(e.textContent || '')) e.style.visibility = 'hidden';
    }
  }).catch(() => {});
}

async function shot(page, file, vp) {
  await hideTestRecipients(page);
  const full = await page.evaluate(() => {
    let max = document.documentElement.scrollHeight;
    for (const e of document.querySelectorAll('*')) {
      const cs = getComputedStyle(e);
      if ((cs.overflowY === 'auto' || cs.overflowY === 'scroll') && e.clientHeight > 200) max = Math.max(max, e.scrollHeight + (e.getBoundingClientRect().top || 0));
    }
    return max;
  }).catch(() => vp.height);
  const h = Math.min(Math.max(full + 40, vp.height), 3200);
  if (h > vp.height) await page.setViewportSize({ width: vp.width, height: h });
  await page.waitForTimeout(300);
  await page.screenshot({ path: path.join(OUT, file) });
  if (h > vp.height) await page.setViewportSize(vp);
}

async function inspect(page, name) {
  await page.addScriptTag({ content: AXE }).catch(() => {});
  const axe = await page.evaluate(async () => {
    if (!window.axe) return { error: 'axe not injected' };
    const r = await window.axe.run(document, { runOnly: { type: 'tag', values: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'] } });
    return { violations: r.violations.map((v) => ({ id: v.id, impact: v.impact, count: v.nodes.length, first: (v.nodes[0] && v.nodes[0].target.join(' ')).slice(0, 140) })), passes: r.passes.length };
  }).catch((e) => ({ error: String(e.message).slice(0, 100) }));
  const layout = await page.evaluate(() => {
    const vw = window.innerWidth;
    const small = [];
    for (const e of document.querySelectorAll('button, a[href], [role="button"], input, select')) {
      const r = e.getBoundingClientRect();
      if (r.width === 0 || r.height === 0) continue;
      const cs = getComputedStyle(e); if (cs.visibility === 'hidden' || cs.display === 'none') continue;
      if (r.width < 24 || r.height < 24) small.push(((e.getAttribute('aria-label') || e.textContent || e.tagName).trim().slice(0, 40)) + ' ' + Math.round(r.width) + 'x' + Math.round(r.height));
    }
    return { docWidth: document.documentElement.scrollWidth, viewport: vw, overflowsX: document.documentElement.scrollWidth > vw + 1, smallTargets: small.slice(0, 10), smallCount: small.length };
  }).catch(() => ({}));
  const text = await page.evaluate(() => (document.querySelector('main') || document.body).innerText.replace(/\n{2,}/g, '\n').slice(0, 2200)).catch(() => '');
  return { axe, layout, text: scrub(text).replace(/\S*\*\*\*@\S+/g, '<masked address>').replace(/\+\d{1,3}[\s•]+\d*/g, '<masked number>') };
}

async function visit(ctx, vpName, who, url, name, after) {
  if (ONLY && !ONLY.includes(name + '.' + vpName) && !ONLY.includes(name)) return;
  const vp = VIEWPORTS[vpName];
  const page = await ctx.newPage();
  const inflight = { n: 0 };
  const calls = []; const errors = []; const failed = [];
  page.on('request', (r) => { if (r.url().startsWith(API_FROM)) inflight.n++; });
  page.on('requestfinished', (r) => { if (r.url().startsWith(API_FROM)) inflight.n = Math.max(0, inflight.n - 1); });
  page.on('requestfailed', (r) => { if (r.url().startsWith(API_FROM)) { inflight.n = Math.max(0, inflight.n - 1); failed.push(clean(r.url()) + ' ' + (r.failure() && r.failure().errorText)); } });
  page.on('response', (r) => { if (r.url().startsWith(API_FROM)) calls.push(r.request().method() + ' ' + clean(r.url()).replace(API_FROM, '') + ' ' + r.status()); });
  page.on('console', (m) => { if (m.type() === 'error') errors.push(scrub(m.text()).slice(0, 220)); });
  page.on('pageerror', (e) => errors.push('PAGEERROR ' + scrub(e.message).slice(0, 220)));

  const entry = { name, who, viewport: vpName, url: url.replace(ORIGIN, '') };
  try {
    await page.goto(url, { waitUntil: 'domcontentloaded', timeout: 120000 });
    entry.settle = await settle(page, inflight);
    entry.finalPath = new URL(page.url()).pathname + (new URL(page.url()).search ? '?' + new URL(page.url()).search.replace(/token=[^&]+/g, 'token=<removed>').slice(1) : '');
    if (after) { entry.interaction = await after(page, inflight, vp); entry.settleAfter = await settle(page, inflight); }
    Object.assign(entry, await inspect(page, name));
    await shot(page, `${name}.${vpName}.png`, vp);
  } catch (e) {
    entry.error = scrub(e.message).slice(0, 300);
    report.problems.push(`${name} ${vpName}: ${entry.error}`);
  }
  entry.calls = calls.filter((c, i) => calls.indexOf(c) === i).slice(0, 40);
  entry.failedRequests = failed; entry.consoleErrors = errors.slice(0, 12);
  report.pages.push(entry);
  await page.close();
  fs.writeFileSync(path.join(OUT, REPORT_FILE), JSON.stringify(report, null, 2));
  console.log(`done ${name} ${vpName} settled=${entry.settle && entry.settle.settled} axe=${entry.axe && entry.axe.violations ? entry.axe.violations.length : '?'} overflowX=${entry.layout && entry.layout.overflowsX}`);
}

async function safeClick(page, locator, label) {
  const n = await locator.count();
  if (!n) return label + ': not found';
  const el = locator.first();
  const txt = ((await el.getAttribute('aria-label').catch(() => null)) || (await el.innerText().catch(() => '')) || '').trim();
  if (DENY.test(txt.replace(/^Open the .* message to .*/, ''))) return label + ': REFUSED to click "' + txt.slice(0, 40) + '" (look-only)';
  await el.click({ timeout: 8000 });
  await page.waitForTimeout(1200);
  return label + ': clicked "' + txt.slice(0, 50) + '"';
}

(async () => {
  const browser = await chromium.launch({ executablePath: 'D:/dev/.cache/playwright/chromium-1248/chrome-win64/chrome.exe', headless: true });
  const COMM = ORIGIN + '/platform-services/communication';
  try {
    // 1) organisation A administrator
    for (const vpName of ['d1440', 't1024', 'm390']) {
      const ctx = await newContext(browser, 'a_admin', VIEWPORTS[vpName]);
      for (const tab of ['accounts', 'messages', 'activity', 'rules']) {
        await visit(ctx, vpName, 'a_admin', `${COMM}?tab=${tab}`, `a_admin-${tab}`);
      }
      if (vpName === 'd1440') {
        await visit(ctx, vpName, 'a_admin', `${COMM}?tab=activity`, 'a_admin-activity-open-row', async (page) => {
          const notes = [];
          notes.push(await safeClick(page, page.locator('button[aria-label^="Open the"]:visible'), 'first activity row'));
          return notes;
        });
        await visit(ctx, vpName, 'a_admin', `${COMM}?tab=messages`, 'a_admin-messages-open-template', async (page) => {
          const notes = [];
          notes.push(await safeClick(page, page.locator('main button:has(span), main li button').filter({ hasNotText: DENY }), 'first template row'));
          return notes;
        });
        await visit(ctx, vpName, 'a_admin', `${COMM}?tab=accounts`, 'a_admin-accounts-open-edit', async (page) => {
          const notes = [];
          notes.push(await safeClick(page, page.getByRole('button', { name: /^Edit/ }), 'first account Edit (opens a drawer, nothing is saved)'));
          return notes;
        });
        await visit(ctx, vpName, 'a_admin', `${COMM}?module=hrms&tab=activity`, 'a_admin-module-hrms-activity');
        await visit(ctx, vpName, 'a_admin', `${ORIGIN}/settings?s=notifications`, 'a_admin-profile-notifications');
      }
      await ctx.close();
    }
    // 2) organisation A employee (no right on the Communication rows)
    for (const vpName of ['d1440', 'm390']) {
      const ctx = await newContext(browser, 'a_employee', VIEWPORTS[vpName]);
      await visit(ctx, vpName, 'a_employee', `${COMM}?tab=activity`, 'a_employee-activity');
      await visit(ctx, vpName, 'a_employee', `${ORIGIN}/settings?s=notifications`, 'a_employee-profile-notifications');
      await ctx.close();
    }
    // 3) organisation B administrator (must see none of organisation A)
    {
      const ctx = await newContext(browser, 'b_admin', VIEWPORTS.d1440);
      for (const tab of ['accounts', 'activity']) await visit(ctx, 'd1440', 'b_admin', `${COMM}?tab=${tab}`, `b_admin-${tab}`);
      await ctx.close();
    }
  } catch (e) {
    report.problems.push('FATAL ' + scrub(e.stack || e.message).slice(0, 400));
  }
  report.finished = new Date().toISOString();
  fs.writeFileSync(path.join(OUT, REPORT_FILE), JSON.stringify(report, null, 2));
  await browser.close();
  console.log('finished; problems=' + report.problems.length);
})();
