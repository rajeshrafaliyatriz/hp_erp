// Pass 11b: the checks of pass 11 that were looser than their names, redone with assertions and scoped to the My approvals section itself (not the application shell around it).
//   - the controls of the page (inside the section) are all at least 40 px, at 390 px;
//   - axe-core run on the section only; the whole-page violations are listed apart so a person can tell the shell's from the page's;
//   - what a department head, an employee with no door, and another organisation's administrator WITH the door really read on the page.
// Same set-up as pass 11 (servers, sentinel people, fixture, a question still waiting from pass 11's second run).
const L = require('./wf_browser_lib.cjs')
const { execFileSync } = require('child_process')
const results = []
const E2E = 'C:/Users/MILAN/Downloads/hp_erp/docs/platform-services/workflows-schedules/_evidence/e2e'
async function step(name, fn) {
  try { const out = await fn(); results.push(['PASS', name]); console.log('PASS', name, out === undefined ? '' : '| ' + (typeof out === 'string' ? out : JSON.stringify(out)).slice(0, 700)) }
  catch (e) { results.push(['FAIL', name]); console.log('FAIL', name, '|', e.message.split('\n')[0].slice(0, 500)) }
}
const SECTION = 'section[aria-label="My approvals"]'
const settle = async (page) => {
  await page.waitForFunction(() => { const s = document.querySelector('section[aria-label="My approvals"]'); return !!s && s.getAttribute('aria-busy') !== 'true' && !/Loading/.test(s.innerText) }, null, { timeout: 90000 })
  await L.sleep(600)
}
const sectionText = (page) => page.locator(SECTION).innerText().then((t) => t.replace(/\s+/g, ' ').trim())

;(async () => {
  console.log(execFileSync('C:/xampp/php/php.exe', [E2E + '/e2e_approval_db.php', 'grant_door', 'b_admin'], { cwd: 'C:/Users/MILAN/Downloads/hp_erp', encoding: 'utf-8' }).trim())
  const browser = await L.launch()

  const phone = await L.signedIn(browser, 'a_hr', 390, 844)
  await L.open(phone.page, '/platform-services/my-approvals', SECTION); await settle(phone.page)
  await step('390 px: every control INSIDE the page\'s section is at least 40 px, and the section does not overflow', async () => {
    const m = await phone.page.evaluate((sel) => {
      const root = document.querySelector(sel); const small = []
      for (const el of root.querySelectorAll('button, a[href], input:not([type=hidden]), select, textarea')) {
        const r = el.getBoundingClientRect(); if (r.width === 0 || r.height === 0) continue
        if (r.height < 40 || r.width < 40) small.push(`${Math.round(r.width)}x${Math.round(r.height)} ${el.tagName.toLowerCase()} "${(el.getAttribute('aria-label') || el.textContent || '').trim().slice(0, 40)}"`)
      }
      return { controls: root.querySelectorAll('button, a[href], textarea').length, small, overflow: root.scrollWidth > root.clientWidth + 1 }
    }, SECTION)
    if (m.small.length || m.overflow || m.controls < 4) throw new Error(JSON.stringify(m))
    return m
  })
  await step('axe on the section alone finds nothing; the page-level findings are named so they can be placed', async () => {
    await phone.page.addScriptTag({ path: 'C:/Users/MILAN/Downloads/g2gv0/node_modules/axe-core/axe.min.js' })
    const out = await phone.page.evaluate(async (sel) => {
      const scoped = await window.axe.run(document.querySelector(sel), { resultTypes: ['violations'] })
      const whole = await window.axe.run(document, { resultTypes: ['violations'] })
      return {
        scoped: scoped.violations.map((v) => ({ id: v.id, nodes: v.nodes.map((n) => n.target.join(' ')).slice(0, 3) })),
        whole: whole.violations.map((v) => ({ id: v.id, impact: v.impact, insideSection: v.nodes.some((n) => !!document.querySelector(n.target.join(' ')) && document.querySelector(sel).contains(document.querySelector(n.target.join(' ')))), targets: v.nodes.map((n) => n.target.join(' ')).slice(0, 2) })),
      }
    }, SECTION)
    if (out.scoped.length) throw new Error('violations inside the section: ' + JSON.stringify(out.scoped))
    return out
  })

  const head = await L.signedIn(browser, 'a_head', 1440)
  await L.open(head.page, '/platform-services/my-approvals', SECTION); await settle(head.page)
  await step('a department head with the door, not asked: the page says "Nothing is waiting for you."', async () => {
    const t = await sectionText(head.page)
    if (!/Nothing is waiting for you\./.test(t) || await head.page.locator('li[data-approval]').count() !== 0) throw new Error(t.slice(0, 300))
    return t.slice(0, 160)
  })

  const emp = await L.signedIn(browser, 'a_emp1', 1440)
  await L.open(emp.page, '/platform-services/my-approvals', 'h1'); await L.sleep(6000)
  await step('an employee with no door reads a sentence that says why, and nothing is listed', async () => {
    const alerts = await emp.page.locator('[role="alert"]').allInnerTexts()
    const body = (await emp.page.locator('body').innerText()).replace(/\s+/g, ' ')
    if (!alerts.length) throw new Error('no alert on the page; body: ' + body.slice(0, 300))
    if (await emp.page.locator('li[data-approval]').count() !== 0) throw new Error('a card is listed')
    return { alerts: alerts.map((a) => a.replace(/\s+/g, ' ').slice(0, 200)) }
  })
  await L.shot(emp.page, 'p11b-employee-no-door', 1440)

  const other = await L.signedIn(browser, 'b_admin', 1440)
  await L.open(other.page, '/platform-services/my-approvals', SECTION); await settle(other.page)
  await step('another organisation\'s administrator WITH the door sees none of A\'s items (the page is empty, not refused)', async () => {
    const t = await sectionText(other.page)
    const cards = await other.page.locator('li[data-approval]').count()
    if (cards !== 0 || !/Nothing is waiting for you\./.test(t)) throw new Error(cards + ' cards; ' + t.slice(0, 300))
    if (/Emp1A|Offer approval|Approve the purchase/.test(t)) throw new Error('A\'s text leaked: ' + t.slice(0, 300))
    return { cards, text: t.slice(0, 120), requestProblems: other.problems.requests }
  })
  await L.shot(other.page, 'p11b-other-org-empty', 1440)

  console.log('RESULTS', results.filter((r) => r[0] === 'PASS').length, 'pass,', results.filter((r) => r[0] === 'FAIL').length, 'fail')
  console.log('PROBLEMS', JSON.stringify({ phone: phone.problems, head: head.problems, emp: emp.problems, other: other.problems }).slice(0, 1200))
  await browser.close()
})().catch((e) => { console.error('FAILED', e.message.split('\n')[0]); process.exit(1) })
