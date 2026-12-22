/* F2 browser scenarios, part 2 (run through F2_run.cjs: `node F2_run.cjs stub|employee|roles`). */
const fs = require('fs')
const { open, auditCallSummary, waitText } = require('./F2_lib.cjs')

const AXE = fs.readFileSync('C:/Users/MILAN/Downloads/g2gv0/node_modules/axe-core/axe.min.js', 'utf8')
const say = (...a) => console.log(...a)

async function axeRun(page, context, label) {
  await page.evaluate(AXE)
  const result = await page.evaluate(async (ctx) => {
    // eslint-disable-next-line no-undef
    const r = await axe.run(ctx ? document.querySelector(ctx) : document, { runOnly: { type: 'tag', values: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa', 'best-practice'] } })
    return r.violations.map((v) => ({ id: v.id, impact: v.impact, help: v.help, nodes: v.nodes.slice(0, 4).map((n) => n.target.join(' ').slice(0, 140)), count: v.nodes.length }))
  }, context)
  say(`--- axe: ${label} (${context || 'whole page'}) : ${result.length} rule(s) violated`)
  for (const v of result) say(`  [${v.impact}] ${v.id} x${v.count}: ${v.help}\n      ${v.nodes.join('\n      ')}`)
  return result
}

async function waitRows(page) {
  return page.waitForFunction(() => document.querySelectorAll('[data-audit-opener]').length > 0, null, { timeout: 170000 }).then(() => true).catch(() => false)
}

module.exports = {
  // Three SYNTHETIC rows added to the list by the browser (nothing is written anywhere): an old-log row, a "details not recorded" row, names looked up today.
  async stub() {
    const s = await open(process.env.F2_WHO || 'a_admin', 1440)
    const { page } = s
    const base = (id, over) => ({
      id, occurred_at: '2026-12-15T05:40:00.000Z', module: { key: 'hr', name: 'HR' }, sub_module: null, tier: 'activity', outcome: 'success', data_quality: 'full',
      action: { type: 'x.y', label: 'Something' }, actor: { id: 1, name: 'Test Person', kind: 'user', name_is_current: false, acting_for: null }, subject: null, summary: 'x', change_count: 0, ...over,
    })
    const ROWS = {
      1000000000001: base(1000000000001, {
        module: { key: 'competency', name: 'Competency' }, data_quality: 'legacy', action: { type: 'competency.rated', label: 'Competency rated' },
        summary: 'A competency rating was recorded for Test Subject', actor: { id: 2, name: 'Old Actor', kind: 'user', name_is_current: true, acting_for: null },
        subject: { type: 'employee', id: 3, name: 'Test Subject', name_is_current: true },
      }),
      1000000000002: base(1000000000002, { data_quality: 'partial', action: { type: 'http.change', label: 'Change made' }, summary: 'Test Person made a change in Organisation: Update settings', module: { key: 'org', name: 'Organisation' } }),
    }
    const DETAIL = {
      1000000000001: {
        ...ROWS[1000000000001], changes: [], note: { label: 'Old log entry', text: 'This entry was copied from the competency log. That log kept who and when, but not what the values were.' },
        technical: { event_uuid: null, type: 'competency.rated', entity_type: 'employee', entity_id: 3, correlation_id: null, ip: null, user_agent: null, route: null, method: null, request_id: null, source_table: 'competency_audit_log', source_id: 42, batch_id: 'import-2026-12-15', imported_at: '2026-12-15T05:30:00.000Z' },
      },
      1000000000002: {
        ...ROWS[1000000000002], changes: [], note: null,
        technical: { event_uuid: 'u', type: 'http.change', entity_type: null, entity_id: null, correlation_id: 'c', ip: null, user_agent: null, route: '/api/x', method: 'PUT', request_id: 'r' },
      },
    }
    await page.route(/\/api\/audit\/events\/10000000000\d\d(\?|$)/, (route) =>
      route.fulfill({ status: 200, contentType: 'application/json', headers: { 'access-control-allow-origin': '*' }, body: JSON.stringify({ status: 1, data: DETAIL[route.request().url().match(/events\/(\d+)/)[1]] }) }))
    await page.route(/\/api\/audit\/events(\?|$)/, async (route) => {
      const res = await route.fetch({ url: route.request().url().replace(/:\/\/(127\.0\.0\.1|localhost):8000\//, '://127.0.0.1:8020/') })
      const json = await res.json()
      json.data.entries.unshift(ROWS[1000000000001], ROWS[1000000000002])
      await route.fulfill({ response: res, json })
    })
    await page.goto('http://localhost:3000/platform-services/audit-log', { waitUntil: 'domcontentloaded', timeout: 170000 })
    say('rows appeared:', await waitRows(page))
    await page.waitForTimeout(1500)
    say('list: "Old log" markers:', await page.getByText('Old log', { exact: true }).count(), '| "(current name)" marks:', await page.getByText('(current name)').count())
    await s.shot('19-stub-list-oldlog-1440.png')
    for (const [id, text, shot] of [[1000000000001, 'A competency rating was recorded', '20-stub-oldlog-drawer-1440.png'], [1000000000002, 'made a change in Organisation', '21-stub-partial-drawer-1440.png']]) {
      await page.getByRole('button', { name: new RegExp(text) }).first().click()
      await waitText(page, 'Details not recorded', 60000)
      await page.waitForTimeout(1500)
      const t = await page.locator('[role=dialog]').innerText()
      say(`\n--- drawer ${id}:`)
      say(t.replace(/\n{2,}/g, '\n').slice(0, 900))
      say('  has a before/after table:', (await page.locator('[role=dialog] table').count()) > 0)
      if (id === 1000000000001) {
        await page.getByText('Technical details', { exact: true }).click()
        await page.waitForTimeout(400)
        say('  technical (old log):', (await page.locator('[role=dialog] details').innerText()).replace(/\n+/g, ' | ').slice(0, 400))
      }
      await s.shot(shot)
      await axeRun(page, '[role=dialog]', `drawer ${id}`)
      await page.keyboard.press('Escape')
      await page.waitForTimeout(700)
    }
    say('errors', s.log.errors.length, s.log.errors.slice(0, 4)); say('failed', s.log.failed)
    await s.browser.close()
  },

  // Employee Directory: the History tab of one person, as the administrator
  async employee() {
    const s = await open(process.env.F2_WHO || 'a_admin', 1440)
    const { page } = s
    await page.goto('http://localhost:3000/organization/employees', { waitUntil: 'domcontentloaded', timeout: 170000 })
    say('directory shows Esha:', await waitText(page, 'Esha', 170000))
    await page.waitForTimeout(2000)
    await s.shot('22-employee-directory-1440.png')
    await page.getByText('Esha AUTest', { exact: false }).first().click()
    say('drawer opened:', await waitText(page, 'Personal Information', 120000))
    const tab = page.getByRole('button', { name: 'History', exact: true })
    say('History tab present:', await tab.count())
    await tab.click()
    say('timeline rows appeared:', await waitRows(page))
    await page.waitForTimeout(1500)
    say((await page.locator('[role=dialog]').first().innerText()).replace(/\n{2,}/g, '\n').slice(0, 700))
    await s.shot('23-employee-history-tab-1440.png')
    // open an entry: the entry drawer sits on top of the employee drawer
    const opener = page.locator('[data-audit-opener]').first()
    const openerId = await opener.getAttribute('data-audit-opener')
    await opener.click()
    await waitText(page, 'Done by', 60000)
    await page.waitForTimeout(2500)
    say('dialogs open:', await page.locator('[role=dialog]').count(), '| focus inside the top one:', await page.evaluate(() => { const d = [...document.querySelectorAll('[role=dialog]')]; return d.length > 0 && d[d.length - 1].contains(document.activeElement) }))
    await s.shot('24-employee-history-entry-1440.png')
    await page.keyboard.press('Escape')
    await page.waitForTimeout(900)
    say('after ONE Escape: dialogs open:', await page.locator('[role=dialog]').count(), '| focus back on the row:', await page.evaluate((id) => !!document.activeElement && document.activeElement.getAttribute('data-audit-opener') === id, openerId))
    await axeRun(page, '[role=dialog]', 'employee drawer with History tab')
    await page.keyboard.press('Escape')
    await page.waitForTimeout(900)
    say('after the second Escape: dialogs open:', await page.locator('[role=dialog]').count())
    say('errors', s.log.errors.length, s.log.errors.slice(0, 4)); say('failed', s.log.failed)
    await s.browser.close()
  },

  // Roles and Permissions: History button for the administrator, none for HR and the role-less viewer
  async roles() {
    for (const [who, shot] of [['a_admin', '25-roles-admin-1440.png'], ['a_hr', '26-roles-hr-1440.png'], ['a_viewer', '27-roles-viewer-1440.png']].filter(([w]) => !process.env.F2_ONLY || process.env.F2_ONLY === w)) {
      const s = await open(who, 1440)
      const { page } = s
      await page.goto('http://localhost:3000/module/organizational-management/user-management/role-and-permissions', { waitUntil: 'domcontentloaded', timeout: 170000 })
      say(`\n=== ${who}: roles screen loaded:`, await waitText(page, 'AU Audit Viewer', 170000))
      await page.getByText('AU Audit Viewer', { exact: true }).first().click().catch(() => {})
      await waitText(page, 'Permissions', 60000)
      await page.waitForTimeout(6000)
      const button = page.getByRole('button', { name: 'History', exact: true })
      say('History button count:', await button.count())
      await s.shot(shot)
      if (who === 'a_admin' && (await button.count()) > 0) {
        await button.click()
        say('history rows appeared:', await waitRows(page))
        await page.waitForTimeout(1500)
        say((await page.locator('[role=dialog]').first().innerText()).replace(/\n{2,}/g, '\n').slice(0, 500))
        await s.shot('28-roles-history-drawer-1440.png')
        await axeRun(page, '[role=dialog]', 'role history drawer')
        await page.keyboard.press('Escape')
        await page.waitForTimeout(800)
        say('closed; focus back on the History button:', await page.evaluate(() => !!document.activeElement && document.activeElement.innerText.trim() === 'History'))
      }
      say('audit calls:', auditCallSummary(s.log).join(' ; '))
      say('errors', s.log.errors.length, s.log.errors.slice(0, 4)); say('failed', s.log.failed)
      await s.browser.close()
    }
  },
}
