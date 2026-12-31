// S2 / E and D: ONE REAL-BROWSER PASS of the exit screens (Playwright, Chromium), as HR and then as the person who left, at 1440 px and at 390 px.
//
//   node browser_pass.mjs <seed.json> <out-dir> [front-end-url] [stages]
//
// It needs: the back end on dev (php -S, my own port), a copy of the front end running against it, and the seed file made by `browser_seed.php seed` (the case and the two sign-ins; the file is
// deleted afterwards). Nothing is sent anywhere. Every screenshot is named after what it shows; a short log of what the page said goes to <out-dir>/pass-log.md. The person who left is a
// development-database test person; real names are masked in the log.
//
// The stages run in this order, and each one starts from what the one before it left behind (the doors are real rows on dev): hr390 (the exit case on a phone, read only), hr1440 (the case, the
// handover list, the draft final dues, then "Close work access"), handover (the hand over box: opened, a person chosen, the question read, then cancelled), leaver1 (the person behind the
// first door, at both sizes, with the documents card), card (only that card, with its Download pressed), door2 (HR switches the login off), leaver2 (the same person,
// now with the login off), master (Master Setup, the new rules). The Directory's two tabs have their own stages (31 Dec): extab (the whole flow as HR: Employees, Deactivate, Ex-employees, the record's banner,
// Restore), then extabwork (read only, after hr1440) and extablogin (read only, after door2). Pass a comma list as the last argument to run only some.
import { createRequire } from 'node:module'
import fs from 'node:fs'
import path from 'node:path'

const require = createRequire('D:/dev/pg/package.json')
const { chromium } = require('playwright')

const [, , seedFile, outDir, baseArg, stageArg] = process.argv
const BASE = baseArg || 'http://127.0.0.1:3080'
const STAGES = (stageArg || 'extab,hr390,hr1440,extabwork,handover,leaver1,card,door2,leaver2,extablogin,master,payrollday,weekoff').split(',')
const seed = JSON.parse(fs.readFileSync(seedFile, 'utf8'))
fs.mkdirSync(outDir, { recursive: true })

const SIZE = { 1440: { width: 1440, height: 900 }, 390: { width: 390, height: 844 } }
const LONG = 150000

const log = []
const say = (line) => {
  log.push(line)
  console.log(line)
}
// A middle name is not in the seed file: if a person has one, it stays in the log, so read the saved log once before it goes into evidence.
const mask = (text) => {
  let masked = String(text).split(seed.leaver.first_name).join('<first>').split(seed.leaver.last_name).join('<last>')
  if (seed.leaver.user_email) masked = masked.split(seed.leaver.user_email).join('<e-mail>')
  return masked
}
const flat = (text, n) => mask(String(text).replace(/\s+/g, ' ').trim()).slice(0, n)
const nameRe = new RegExp(seed.leaver.first_name, 'i')

function toUser(data) {
  const name = [data.first_name, data.last_name].filter(Boolean).join(' ').trim() || data.user_name
  return {
    id: String(data.user_id), email: data.user_email ?? '', name, role: data.role_key, profileName: data.user_profile_name, profileId: String(data.user_profile_id),
    employeeNo: data.employee_no ?? undefined, subInstituteId: String(data.sub_institute_id), syear: String(data.syear), orgName: data.org_name, orgId: String(data.org_id),
    orgShortCode: data.org_short_code, orgType: undefined, initials: undefined, image: undefined,
  }
}

/** A browser tab already signed in as `who`. The session is put into the tab's storage ONCE (a flag in the tab's own session storage), so a page that clears it on a refusal is not signed back in. */
async function open(browser, who, viewport) {
  const context = await browser.newContext({ viewport })
  const url = new URL(BASE)
  await context.addCookies([{ name: 'gtg-session', value: '1', domain: url.hostname, path: '/' }])
  await context.addInitScript(({ data, user }) => {
    try {
      if (sessionStorage.getItem('s2-injected')) return
      sessionStorage.setItem('s2-injected', '1')
      localStorage.setItem('userData', JSON.stringify(data))
      localStorage.setItem('gtg-session', JSON.stringify({ user, isAuthenticated: true, isLoading: false }))
    } catch {}
  }, { data: seed[who], user: toUser(seed[who]) })
  const page = await context.newPage()
  page.setDefaultTimeout(LONG)
  page.on('console', (m) => {
    if (m.type() === 'error') log.push(`  [${who}] console error: ${mask(m.text()).slice(0, 200)}`)
  })
  page.on('response', (r) => {
    const s = r.status()
    if ((s === 401 || s === 403) && r.url().includes('/api/')) log.push(`  [${who}] ${s} ${new URL(r.url()).pathname}`)
  })

  return { context, page }
}

/** Every name of the two people the pass signs in as, and their two-letter initials: covered with a grey box in every screenshot (they are development-database people, not for a repository). */
const escapeRe = (word) => word.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')
// The HR sign-in of the development database is the generic "Admin User", which is no person; it stays readable.
const GENERIC = new Set(['admin', 'user', 'administrator'])
const hiddenWords = [seed.leaver.first_name, seed.leaver.last_name, seed.hr.first_name, seed.hr.last_name].filter((word) => word && word.length > 2 && !GENERIC.has(word.toLowerCase()))
const hiddenInitials = [[seed.leaver.first_name, seed.leaver.last_name], [seed.hr.first_name, seed.hr.last_name]]
  .filter(([first, last]) => !GENERIC.has(String(first).toLowerCase()) || !GENERIC.has(String(last).toLowerCase()))
  .map(([first, last]) => `${(first || '')[0] || ''}${(last || '')[0] || ''}`.toUpperCase())
  .filter((letters) => letters.length === 2)

async function shot(page, name, extraMasks = []) {
  const file = path.join(outDir, `${name}.png`)
  const masks = [
    ...hiddenWords.map((word) => page.getByText(new RegExp(escapeRe(word), 'i'))),
    ...hiddenInitials.map((letters) => page.getByText(new RegExp(`^${letters}$`))),
    ...extraMasks,
  ]
  await page.screenshot({ path: file, fullPage: false, mask: masks, maskColor: '#94a3b8' })
  say(`  screenshot ${name}.png`)
}

/** The first VISIBLE element whose text matches (the sidebar holds hidden copies of many words). */
const vis = (page, re) => page.locator(`text=${re.toString()} >> visible=true`).first()

const settle = (page, ms = 1200) => page.waitForTimeout(ms)

/** One step of the pass: a failure is written down and the pass goes on, so one wrong selector never hides what the other screens did. */
async function step(title, fn) {
  try {
    await fn()
    say(`  ok: ${title}`)
    return true
  } catch (error) {
    say(`  FAILED: ${title}: ${flat(String(error?.message ?? error).split('\n')[0], 220)}`)
    return false
  }
}

const cardOf = (p) => p.locator('section').filter({ has: p.getByRole('heading', { name: 'Access after leaving' }) }).first()
const handoverOf = (p) => p.locator('section').filter({ has: p.getByRole('heading', { name: 'Waiting on this person' }) }).first()

async function openCase(p, label) {
  await p.goto(`${BASE}/module/talent-management/offboarding`, { waitUntil: 'domcontentloaded' })
  await vis(p, nameRe).waitFor({ timeout: LONG })
  await settle(p, 2500)
  await shot(p, `e01-offboarding-register-${label}`)
  await vis(p, nameRe).click()
  // The case opens on its Overview tab; the two doors, the handover list and the "Final Dues Calculation" row are on its Clearance tab.
  const tab = p.getByRole('button', { name: /^clearance$/i })
  await tab.waitFor({ timeout: LONG })
  await settle(p, 1500)
  await shot(p, `e01b-case-overview-${label}`)
  await tab.click()
  await p.getByRole('heading', { name: 'Access after leaving' }).waitFor({ timeout: LONG })
  await cardOf(p).getByRole('heading', { name: 'Work access' }).waitFor({ timeout: LONG })
  await settle(p, 2500)
}

/** Press one of the card's buttons, answer its one question, and wait for the fresh card. */
async function pressDoor(p, buttonName, wantWord, shotBefore, shotAfter, noteKey) {
  const button = cardOf(p).getByRole('button', { name: buttonName })
  await button.scrollIntoViewIfNeeded()
  await button.click()
  const dialog = p.getByRole('alertdialog').or(p.getByRole('dialog')).last()
  await dialog.waitFor({ timeout: 30000 })
  await settle(p, 700)
  await shot(p, shotBefore)
  say(`  question (${noteKey}): ` + flat(await dialog.innerText(), 320))
  await dialog.getByRole('button', { name: buttonName }).click()
  await cardOf(p).getByText(wantWord, { exact: true }).first().waitFor({ timeout: LONG })
  await settle(p, 1500)
  await cardOf(p).scrollIntoViewIfNeeded()
  await shot(p, shotAfter)
  say(`  card after (${noteKey}): ` + flat(await cardOf(p).innerText(), 520))
}

/** The card of the documents filed on their record, on My HR, for a person behind Door 1 (read only, one Download button each). */
async function filedCardStep(p, label) {
  await p.goto(`${BASE}/module/hrit-solutions/my-hr`, { waitUntil: 'domcontentloaded' })
  const card = vis(p, /Documents filed for you/)
  await card.waitFor({ timeout: LONG })
  await p.waitForLoadState('networkidle', { timeout: 60000 }).catch(() => {})
  await settle(p, 3500)
  // the card in the middle of the screen, so its rows are in the picture on a phone too
  await card.evaluate((el) => el.scrollIntoView({ block: 'center' }))
  await settle(p, 800)
  const downloads = await p.getByRole('button', { name: /^Download/ }).count()
  const attendance = await p.getByRole('button', { name: /My attendance/ }).count()
  const apply = await p.getByRole('button', { name: /Apply for leave/ }).count()
  say(`  the card shows ${downloads} Download button(s); "My attendance" drawn: ${attendance}; "Apply for leave" drawn: ${apply} (both must be 0 for a person who has left)`)
  // the titles of the documents are covered, the buttons stay readable
  await shot(p, `e18-leaver-my-hr-filed-documents-${label}`, [p.locator('ul li p.font-semibold')])
  // Pressing the first Download: a real file arrives through the one route the server keeps open for it (only the extension and the size are written down).
  const [saved] = await Promise.all([p.waitForEvent('download', { timeout: 90000 }), p.getByRole('button', { name: /^Download/ }).first().click()])
  const file = await saved.path()
  say(`  pressing the first Download: a file arrived (${path.extname(saved.suggestedFilename())}, ${file ? fs.statSync(file).size : 0} bytes)`)
}

const browser = await chromium.launch({ headless: true, channel: 'chrome' })

// ── HR on a phone: the case as it stands before anything is pressed
if (STAGES.includes('hr390')) {
  say('\n## HR at 390 px (read only)')
  const { context, page: p } = await open(browser, 'hr', SIZE[390])
  if (await step('open the exit case', () => openCase(p, '390'))) {
    await cardOf(p).scrollIntoViewIfNeeded()
    await settle(p, 800)
    await shot(p, 'e02-case-two-doors-390')
    say('  card: ' + flat(await cardOf(p).innerText(), 520))
    await step('the handover list', async () => {
      await handoverOf(p).scrollIntoViewIfNeeded()
      await settle(p, 1500)
      await shot(p, 'e03-handover-390')
      say('  handover: ' + flat(await handoverOf(p).innerText(), 520))
    })
    await step('the draft final dues', async () => {
      const draft = p.getByRole('button', { name: 'Open draft' }).first()
      await draft.scrollIntoViewIfNeeded()
      await draft.click()
      const dialog = p.getByRole('dialog').last()
      await dialog.getByText('Draft, to be checked by HR').first().waitFor({ timeout: LONG })
      await settle(p, 1500)
      await shot(p, 'e04-final-dues-draft-390')
      say('  draft: ' + flat(await dialog.innerText(), 900))
      await p.keyboard.press('Escape')
    })
  }
  await context.close()
}

// ── HR on a desktop: the same, and then "Close work access"
if (STAGES.includes('hr1440')) {
  say('\n## HR at 1440 px')
  const { context, page: p } = await open(browser, 'hr', SIZE[1440])
  if (await step('open the exit case', () => openCase(p, '1440'))) {
    await cardOf(p).scrollIntoViewIfNeeded()
    await settle(p, 800)
    await shot(p, 'e02-case-two-doors-1440')
    say('  card: ' + flat(await cardOf(p).innerText(), 520))
    await step('the handover list', async () => {
      await handoverOf(p).scrollIntoViewIfNeeded()
      await settle(p, 1500)
      await shot(p, 'e03-handover-1440')
      say('  handover: ' + flat(await handoverOf(p).innerText(), 520))
    })
    await step('the draft final dues', async () => {
      const draft = p.getByRole('button', { name: 'Open draft' }).first()
      await draft.scrollIntoViewIfNeeded()
      await draft.click()
      const dialog = p.getByRole('dialog').last()
      await dialog.getByText('Draft, to be checked by HR').first().waitFor({ timeout: LONG })
      await settle(p, 1500)
      await shot(p, 'e04-final-dues-draft-1440')
      say('  draft: ' + flat(await dialog.innerText(), 900))
      await p.keyboard.press('Escape')
      await settle(p, 800)
    })
    await step('Close work access (the question, then the card)', () => pressDoor(p, 'Close work access', 'Closed', 'e05-close-work-question-1440', 'e06-after-close-work-1440', 'door 1'))
  }
  await context.close()
}

// ── the hand over box: opened, a person chosen, the question read, then CANCELLED. Nothing is moved: the reassign endpoint writes an event that can feed notices, and nothing is sent from this pass.
if (STAGES.includes('handover')) {
  say('\n## HR at 1440 px: the hand over box (opened and cancelled, never confirmed)')
  const { context, page: p } = await open(browser, 'hr', SIZE[1440])
  if (await step('open the exit case', () => openCase(p, '1440-handover'))) {
    await step('Hand over open tasks: the box, a person, the question, Cancel', async () => {
      const button = p.getByRole('button', { name: 'Hand over open tasks' })
      await button.scrollIntoViewIfNeeded()
      await button.click()
      const box = p.getByRole('dialog').last()
      const picker = box.getByRole('combobox').first()
      await picker.waitFor({ timeout: LONG })
      await settle(p, 800)
      await shot(p, 'e16-handover-box-1440')
      say('  box: ' + flat(await box.innerText(), 300))
      await picker.click()
      await p.getByPlaceholder('Type a name').fill('Admin')
      await p.getByRole('option').first().click()
      await box.getByRole('button', { name: 'Hand over', exact: true }).click()
      const question = p.getByRole('alertdialog').or(p.getByRole('dialog')).last()
      await question.getByRole('button', { name: 'Cancel' }).waitFor({ timeout: 30000 })
      await settle(p, 600)
      await shot(p, 'e17-handover-question-1440')
      say('  question: ' + flat(await question.innerText(), 360))
      await question.getByRole('button', { name: 'Cancel' }).click()
      await settle(p, 500)
      await p.getByRole('dialog').last().getByRole('button', { name: 'Cancel' }).click()
    })
  }
  await context.close()
}

// ── the person who left, behind the first door
if (STAGES.includes('leaver1')) {
  for (const label of ['1440', '390']) {
    say(`\n## the person who left, behind Door 1 (${label} px)`)
    const { context, page: p } = await open(browser, 'leaver', SIZE[label])
    await step('My HR (their payslips and documents)', async () => {
      await p.goto(`${BASE}/module/hrit-solutions/my-hr`, { waitUntil: 'domcontentloaded' })
      await p.waitForLoadState('networkidle', { timeout: 90000 }).catch(() => {})
      await settle(p, 4500)
      await shot(p, `e07-leaver-my-hr-${label}`)
      say(`  My HR (${label}) path: ${new URL(p.url()).pathname}`)
      say(`  My HR (${label}) text: ` + flat(await p.locator('body').innerText(), 520))
    })
    // The documents filed on their record (a relieving letter...): a read-only card on My HR, one Download button each; the two buttons that lead to closed pages are not drawn.
    await step('the documents filed for them (a card on My HR)', () => filedCardStep(p, label))
    await step('the Directory (closed to them)', async () => {
      await p.goto(`${BASE}/organization/employees`, { waitUntil: 'domcontentloaded' })
      await p.waitForLoadState('networkidle', { timeout: 90000 }).catch(() => {})
      await settle(p, 4500)
      await shot(p, `e08-leaver-opens-the-directory-${label}`)
      say(`  where the Directory left them (${label}): ${new URL(p.url()).pathname}`)
      say(`  Directory (${label}) text: ` + flat(await p.locator('body').innerText(), 360))
    })
    // "My documents" is the other page the server keeps open to them; some of its calls (sharing, trash) are closed, and the screen must not send them round in circles.
    await step('the document library (their own documents)', async () => {
      await p.goto(`${BASE}/documents`, { waitUntil: 'domcontentloaded' })
      await p.waitForLoadState('networkidle', { timeout: 90000 }).catch(() => {})
      await settle(p, 6000)
      await shot(p, `e08b-leaver-documents-${label}`)
      say(`  documents (${label}) path after 6 s: ${new URL(p.url()).pathname}`)
      await settle(p, 6000)
      say(`  documents (${label}) path after 12 s: ${new URL(p.url()).pathname} (the same path twice means no loop)`)
      say(`  documents (${label}) text: ` + flat(await p.locator('body').innerText(), 360))
    })
    await context.close()
  }
}

// ── only the documents card: a quick re-run for the pictures when Door 1 is already closed
if (STAGES.includes('card')) {
  for (const label of ['1440', '390']) {
    say(`\n## the documents card, behind Door 1 (${label} px)`)
    const { context, page: p } = await open(browser, 'leaver', SIZE[label])
    await step('the documents filed for them (a card on My HR)', () => filedCardStep(p, label))
    await context.close()
  }
}

// ── HR: "Switch off login"
if (STAGES.includes('door2')) {
  say('\n## HR at 1440 px: the second door')
  const { context, page: p } = await open(browser, 'hr', SIZE[1440])
  if (await step('open the exit case', () => openCase(p, '1440-door2'))) {
    await step('Switch off login (the question, then the card)', () => pressDoor(p, 'Switch off login', 'Off', 'e09-switch-off-question-1440', 'e10-after-switch-off-1440', 'door 2'))
  }
  await context.close()
}

// ── the same person, login now off
if (STAGES.includes('leaver2')) {
  for (const label of ['1440', '390']) {
    say(`\n## the person who left, login off (${label} px)`)
    const { context, page: p } = await open(browser, 'leaver', SIZE[label])
    await step('My HR sends them to the login page with a plain sentence', async () => {
      await p.goto(`${BASE}/module/hrit-solutions/my-hr`, { waitUntil: 'domcontentloaded' })
      await p.waitForURL(/\/login/, { timeout: 120000 })
      await p.waitForLoadState('networkidle', { timeout: 60000 }).catch(() => {})
      await settle(p, 2500)
      await shot(p, `e11-leaver-login-off-${label}`)
      say(`  landed on (${label}): ${new URL(p.url()).pathname}`)
      say(`  login page text (${label}): ` + flat(await p.locator('body').innerText(), 480))
    })
    await context.close()
  }
}

// ── HR: the Directory's two tabs. The old "Show" select is gone: Employees and Ex-employees are tabs, with a number each.
//    extab        the whole flow, as HR, at 1440 and at 390: the Employees tab, the row menu, the question (Keep first, then Deactivate), the notice and the moved numbers, the Ex-employees
//                 tab, the record's banner, the Restore question and the person back in Employees. It leaves the person restored.
//    extabwork    read only: the Ex-employees tab while the person is behind the first door (payslips only) - run after hr1440
//    extablogin   read only: the Ex-employees tab once the login is off - run after door2
async function directoryLoaded(p) {
  await p.waitForLoadState('networkidle', { timeout: 60000 }).catch(() => {})
  await p.locator('text=/^Loading/').first().waitFor({ state: 'hidden', timeout: LONG }).catch(() => {})
  await settle(p, 2500)
}
const tabsLine = async (p) => (await p.getByRole('tab').allInnerTexts()).map((t) => t.replace(/\s+/g, ' ').trim()).join(' | ')
// the name cells of the table (and the cards of the grid) are covered: they are development-database people
const nameCells = (p) => [
  p.locator('tbody td:has(span.font-semibold)'),
  p.locator('div.min-w-0.max-w-full > p'),
  p.locator('div.cursor-pointer.flex-col img'),
  p.locator('div.shrink-0.items-center.justify-center'),
]
const leaverRow = (p) => p.locator('tbody tr').filter({ hasText: nameRe }).first()
const rowMenu = (p) => p.locator(`[data-row-actions="${seed.leaver.user_id}"]`).first()
const pageFits = async (p) => p.evaluate(() => `${document.documentElement.scrollWidth} wide in a ${window.innerWidth} px window: ${document.documentElement.scrollWidth <= window.innerWidth ? 'no sideways scroll on the page' : 'THE PAGE SCROLLS SIDEWAYS'}`)

async function shotClip(page, name, clip, extraMasks = []) {
  const file = path.join(outDir, `${name}.png`)
  const masks = [
    ...hiddenWords.map((word) => page.getByText(new RegExp(escapeRe(word), 'i'))),
    ...hiddenInitials.map((letters) => page.getByText(new RegExp(`^${letters}$`))),
    page.locator('img'),
    page.getByText(/^\+?\d[\d\s-]{6,}$/),
    ...extraMasks,
  ]
  await page.screenshot({ path: file, clip, mask: masks, maskColor: '#94a3b8' })
  say(`  screenshot ${name}.png`)
}

/** What the Ex-employees tab says about the person, as the cells read it (names masked). */
async function exRowSays(p) {
  const row = leaverRow(p)
  await row.waitFor({ timeout: LONG })
  const headers = (await p.locator('thead th').allInnerTexts()).map((h) => h.replace(/\s+/g, ' ').trim())
  const cells = (await row.locator('td').allInnerTexts()).map((c) => flat(c, 80))
  say(`  columns: ${headers.join(' | ')}`)
  say(`  the person's row: ${cells.join(' | ')}`)
}

async function openExTab(p, label, tag) {
  await p.goto(`${BASE}/organization/employees?tab=ex`, { waitUntil: 'domcontentloaded' })
  await directoryLoaded(p)
  say(`  tabs: ${await tabsLine(p)}`)
  say(`  address: ${new URL(p.url()).search}`)
  await exRowSays(p)
  await shot(p, `${tag}-ex-employees-tab-${label}`, nameCells(p))
  say(`  ${await pageFits(p)}`)
}

if (STAGES.includes('extab')) {
  for (const label of ['1440', '390']) {
    say(`\n## HR, the Directory's two tabs: deactivate, Ex-employees, restore (${label} px)`)
    const { context, page: p } = await open(browser, 'hr', SIZE[label])
    let deactivated = false

    await step('the Employees tab: the two tabs with their numbers, the cards, the list', async () => {
      await p.goto(`${BASE}/organization/employees`, { waitUntil: 'domcontentloaded' })
      await directoryLoaded(p)
      say(`  tabs: ${await tabsLine(p)}`)
      say(`  address: "${new URL(p.url()).search}" (the Employees tab is the default and is left out)`)
      const headers = (await p.locator('thead th').allInnerTexts()).map((h) => h.replace(/\s+/g, ' ').trim())
      say(`  columns: ${headers.join(' | ')}`)
      say(`  the person is in the list: ${await rowMenu(p).count() > 0}`)
      say(`  "Status" filter still on the screen: ${await p.getByText(/^Status$/).count() > 0 ? 'yes (the table column)' : 'no'}`)
      await shot(p, `e30-directory-employees-tab-${label}`, nameCells(p))
      say(`  ${await pageFits(p)}`)
    })

    await step('the row menu says Deactivate (not Suspend Access)', async () => {
      await rowMenu(p).scrollIntoViewIfNeeded()
      await rowMenu(p).click()
      await p.getByRole('menuitem', { name: /deactivate/i }).waitFor({ timeout: LONG })
      say(`  menu: ${(await p.getByRole('menuitem').allInnerTexts()).map((t) => t.trim()).join(' | ')}`)
      await shot(p, `e31-row-menu-${label}`, nameCells(p))
    })

    await step('the question, and "Keep" changes nothing', async () => {
      await p.getByRole('menuitem', { name: /deactivate/i }).click()
      const dialog = p.getByRole('alertdialog')
      await dialog.waitFor({ timeout: LONG })
      await settle(p, 600)
      say(`  question: ${flat(await dialog.innerText(), 300)}`)
      say(`  the focused button: "${await p.evaluate(() => document.activeElement?.textContent?.trim())}" (Keep, so Enter changes nothing)`)
      await shot(p, `e32-deactivate-question-${label}`, nameCells(p))
      await dialog.getByRole('button', { name: 'Keep' }).click()
      await dialog.waitFor({ state: 'hidden', timeout: LONG })
      await settle(p, 800)
      say(`  after Keep the person is still in Employees: ${await rowMenu(p).count() > 0}; tabs: ${await tabsLine(p)}`)
      say(`  focus went back to the row's menu button: ${await p.evaluate((id) => document.activeElement?.getAttribute('data-row-actions') === id, String(seed.leaver.user_id))}`)
    })

    await step('Deactivate: the notice, the moved numbers, the person leaves the list', async () => {
      await rowMenu(p).click()
      await p.getByRole('menuitem', { name: /deactivate/i }).click()
      const dialog = p.getByRole('alertdialog')
      await dialog.waitFor({ timeout: LONG })
      const before = await tabsLine(p)
      const answered = p.waitForResponse((r) => /employees-management\/\d+\/status|status/.test(r.url()) && r.request().method() !== 'GET', { timeout: 60000 }).catch(() => null)
      await dialog.getByRole('button', { name: 'Deactivate', exact: true }).click()
      const response = await answered
      deactivated = true
      say(`  the server answered the write: ${response ? response.status() : 'no write seen'}`)
      await dialog.waitFor({ state: 'hidden', timeout: LONG })
      await settle(p, 2500)
      say(`  tabs before: ${before}`)
      say(`  tabs after: ${await tabsLine(p)}`)
      say(`  notice: ${flat(await p.getByRole('status').innerText(), 200)}`)
      say(`  the person has left the Employees list: ${await rowMenu(p).count() === 0}`)
      await shot(p, `e33-deactivated-notice-${label}`, nameCells(p))
    })

    await step('"View" opens Ex-employees: the person is there, with Left on, Exit and Access', async () => {
      await p.getByRole('link', { name: 'View', exact: true }).click()
      await p.waitForURL(/tab=ex/, { timeout: LONG })
      await directoryLoaded(p)
      say(`  address: ${new URL(p.url()).search}`)
      say(`  tabs: ${await tabsLine(p)}`)
      await exRowSays(p)
      await shot(p, `e34-ex-employees-tab-${label}`, nameCells(p))
      say(`  ${await pageFits(p)}`)
    })

    await step('the record of an ex-employee opens with its banner and a Restore access button', async () => {
      await leaverRow(p).locator('td:has(span.font-semibold)').click()
      const banner = p.getByText(/^(Ex-employee: left on|Deactivated\.)/).first()
      await banner.waitFor({ timeout: LONG })
      await settle(p, 1500)
      say(`  banner: ${flat(await banner.innerText(), 160)}`)
      const sheet = p.getByRole('dialog').first()
      const box = await sheet.boundingBox()
      if (box) await shotClip(p, `e35-record-banner-${label}`, { x: box.x, y: box.y, width: box.width, height: Math.min(360, box.height) })
    })

    await step('Restore access from the banner: the question, then the person is back in Employees', async () => {
      await p.getByRole('dialog').first().getByRole('button', { name: 'Restore access' }).click()
      const dialog = p.getByRole('alertdialog')
      await dialog.waitFor({ timeout: LONG })
      await settle(p, 600)
      say(`  question: ${flat(await dialog.innerText(), 300)}`)
      await shot(p, `e36-restore-question-${label}`, nameCells(p))
      await dialog.getByRole('button', { name: 'Restore access' }).click()
      await dialog.waitFor({ state: 'hidden', timeout: LONG })
      await settle(p, 2500)
      deactivated = false
      say(`  notice: ${flat(await p.getByRole('status').innerText(), 200)}`)
      say(`  tabs: ${await tabsLine(p)}`)
      say(`  the person has left the Ex-employees list: ${await leaverRow(p).count() === 0}`)
    })

    await step('the Employees tab again: the person is back', async () => {
      await p.getByRole('tab', { name: /^Employees/ }).click()
      await directoryLoaded(p)
      say(`  address: "${new URL(p.url()).search}"; the person is in the list: ${await rowMenu(p).count() > 0}; tabs: ${await tabsLine(p)}`)
    })

    if (deactivated) say('  NOTE: the flow stopped while the person was deactivated; `browser_seed.php clean` puts the person back')
    await context.close()
  }
}

// ── read only: the Ex-employees tab for the person who left (behind the first door, then with the login off)
for (const [stage, tag, what] of [['extabwork', 'e37', 'work access closed: payslips only'], ['extablogin', 'e38', 'login off']]) {
  if (!STAGES.includes(stage)) continue
  for (const label of ['1440', '390']) {
    say(`\n## HR, the Ex-employees tab, ${what} (${label} px)`)
    const { context, page: p } = await open(browser, 'hr', SIZE[label])
    await step('open the Ex-employees tab by its address (?tab=ex)', async () => {
      await openExTab(p, label, tag)
    })
    if (label === '390') {
      await step('the grid view on a phone: three muted lines on the card', async () => {
        await p.getByRole('button', { name: 'Grid view' }).click()
        await settle(p, 2000)
        say(`  card lines: ${(await p.getByText(/^(Left on|Exit|Access):/).allInnerTexts()).map((t) => flat(t, 70)).join(' | ')}`)
        await shot(p, `${tag}b-ex-employees-grid-${label}`, nameCells(p))
        await p.getByRole('button', { name: 'List view' }).click()
      })
    }
    await context.close()
  }
}

// ── Master Setup: the new rules
if (STAGES.includes('master')) {
  for (const label of ['1440', '390']) {
    say(`\n## HR, Master Setup: leaving the company (${label} px)`)
    const { context, page: p } = await open(browser, 'hr', SIZE[label])
    await step('open the area (by its address, ?area=people.leaving_rules)', async () => {
      await p.goto(`${BASE}/platform-services/master-setup?area=people.leaving_rules`, { waitUntil: 'domcontentloaded' })
      await p.getByText(/^After the last working day$/).first().waitFor({ timeout: LONG })
      await p.waitForLoadState('networkidle', { timeout: 60000 }).catch(() => {})
      await settle(p, 2500)
      await shot(p, `e15-master-setup-leaving-${label}`)
      const payrollBox = p.getByLabel(/Payroll for a month is generated by day/i)
      say(`  the payroll day box is drawn: ${await payrollBox.count()} box(es), value ${await payrollBox.first().inputValue().catch(() => '?')}`)
      const form = p.locator('main').first()
      say(`  Master Setup text (${label}): ` + flat(await form.innerText().catch(() => p.locator('body').innerText()), 900))
    })
    await context.close()
  }
}

// ── the payroll day box: a wrong value is refused under its own box (nothing is saved: the box is only typed in)
if (STAGES.includes('payrollday')) {
  for (const label of ['1440', '390']) {
    say(`\n## HR, the payroll day box of Leaving the company (${label} px)`)
    const { context, page: p } = await open(browser, 'hr', SIZE[label])
    await step('type a day that does not exist (31) and read what the screen says', async () => {
      await p.goto(`${BASE}/platform-services/master-setup?area=people.leaving_rules`, { waitUntil: 'domcontentloaded' })
      await p.getByText(/^After the last working day$/).first().waitFor({ timeout: LONG })
      await p.waitForLoadState('networkidle', { timeout: 60000 }).catch(() => {})
      p.on('response', async (response) => {
        if (!response.url().includes('/preview') || response.request().method() !== 'POST') return
        const text = await response.text().catch(() => '')
        say(`  the server answered the check: ${response.status()} ${flat(text.replace(/"/g, ''), 420)}`)
      })
      const box = p.getByLabel(/Payroll for a month is generated by day/i).first()
      await box.waitFor({ timeout: LONG })
      await box.scrollIntoViewIfNeeded()
      const refused = p.waitForResponse((r) => r.url().includes('/preview') && r.request().method() === 'POST', { timeout: 60000 }).catch(() => null)
      await box.fill('31')
      await box.press('Tab')
      await refused
      await settle(p, 1200)
      await shot(p, `e19-payroll-day-wrong-value-${label}`)
      say(`  the box says: ` + flat(await box.evaluate((el) => (el.closest('div')?.parentElement?.innerText ?? '')), 360))
      const accepted = p.waitForResponse((r) => r.url().includes('/preview') && r.request().method() === 'POST', { timeout: 60000 }).catch(() => null)
      await box.fill('12')
      await box.press('Tab')
      await accepted
      await settle(p, 1200)
      await shot(p, `e20-payroll-day-12-the-examples-follow-${label}`)
      say(`  with 12 the examples say: ` + flat(await p.locator('main').first().innerText(), 700))
    })
    await context.close()
  }
}

// ── the Directory: a "Weekly off" column, the grid line, from the one working-days service
if (STAGES.includes('weekoff')) {
  for (const label of ['1440', '390']) {
    say(`\n## HR, the Directory shows each person's weekly off (${label} px)`)
    const { context, page: p } = await open(browser, 'hr', SIZE[label])
    await step('the Directory, with the Employee column covered', async () => {
      await p.goto(`${BASE}/organization/employees`, { waitUntil: 'domcontentloaded' })
      await p.waitForLoadState('networkidle', { timeout: 90000 }).catch(() => {})
      await p.locator('text=/^Loading/').first().waitFor({ state: 'hidden', timeout: LONG }).catch(() => {})
      await settle(p, 3500)
      const headers = await p.locator('thead th').allInnerTexts()
      say(`  column headers: ${headers.map((h) => h.trim()).join(' | ')}`)
      const at = headers.findIndex((h) => /weekly off/i.test(h)) + 1
      const cells = at > 0 ? await p.locator(`tbody tr td:nth-child(${at})`).allInnerTexts() : []
      say(`  the Weekly off column (number ${at}) of the rows: ${cells.map((c) => c.replace(/\s+/g, ' ').trim()).join(' | ')}`)
      await shot(p, `e21-directory-weekly-off-${label}`, [p.locator('tbody tr td:nth-child(2)')])
    })
    await step('the grid view: one muted line on each card', async () => {
      await p.getByRole('button', { name: 'Grid view' }).click()
      await settle(p, 2500)
      const lines = await p.getByText(/^Weekly off:/).allInnerTexts()
      say(`  the grid has ${lines.length} weekly off line(s): ${lines.map((l) => l.trim()).join(' | ')}`)
      await p.getByText(/^Weekly off:/).first().scrollIntoViewIfNeeded()
      await shot(p, `e22-directory-grid-weekly-off-${label}`, [p.locator('div.min-w-0.max-w-full > p'), p.locator('div.shrink-0.items-center.justify-center'), p.locator('div.cursor-pointer.flex-col img')])
    })
    await context.close()
  }
}

fs.writeFileSync(path.join(outDir, 'pass-log.md'), '# Browser pass log\n\n' + log.join('\n') + '\n')
await browser.close()
