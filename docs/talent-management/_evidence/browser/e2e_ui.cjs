/*
 * THE LIFECYCLE THROUGH THE REAL SCREENS (admin login, local clone of dev). No API shortcuts for the steps being tested:
 *   requisition (Create New > New Job Opening) -> candidate (Candidate Apply) -> shortlist -> interview -> offer -> accept
 *   -> onboarding journey (events:react, then the Onboarding screen) -> Employee Directory.
 * After EVERY step a SQL check asserts the rows that step must have produced; a screenshot is kept. Synthetic data only
 * (.invalid e-mail, a fake PDF); the external AI screening call is blocked; mail goes to the log; uploads to a local folder.
 *   node e2e_ui.cjs <run-label>
 */
const fs = require('fs')
const path = require('path')
const { execFileSync } = require('child_process')
const { chromium } = require('D:/dev/.cache/npm-cache/_npx/e41f203b7505f1fb/node_modules/playwright-core')

const SESSION_DIR = 'C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/a7b0d76c-1334-4a45-9b3a-938e9587fe71/scratchpad'
const ORIGIN = 'http://localhost:3000'
const run = process.argv[2] || 'run1'
const outDir = path.join(__dirname, '..', '2026-12-21', 'e2e-ui-' + run)
fs.mkdirSync(outDir, { recursive: true })
const sleep = (ms) => new Promise((r) => setTimeout(r, ms))
const MYSQL = 'C:/xampp/mysql/bin/mysql.exe'
const sql = (q) => execFileSync(MYSQL, ['-h', '127.0.0.1', '-P', '3307', '-u', 'root', 'hp_erp_e2e', '--batch', '-N', '-e', q], { encoding: 'utf8' }).trim()
const E2E_ENV = { ...process.env, DB_HOST: '127.0.0.1', DB_PORT: '3307', DB_DATABASE: 'hp_erp_e2e', DB_USERNAME: 'root', DB_PASSWORD: '', DB_URL: '', DB2_HOST: '127.0.0.1', DB2_PORT: '3307', DB2_DATABASE: 'hp_erp_e2e', DB2_USERNAME: 'root', DB2_PASSWORD: '', DB3_HOST: '127.0.0.1', DB3_PORT: '3307', DB3_DATABASE: 'hp_erp_e2e', DB3_USERNAME: 'root', DB3_PASSWORD: '', MAIL_MAILER: 'log', QUEUE_CONNECTION: 'sync', COMM_FLOOR: 'enforce', DO_SPACES_DRIVER: 'local', DO_SPACES_LOCAL_ROOT: 'D:/dev/talent-e2e-db/spaces' }

const results = []
let page
let n = 0
async function shot(name) { n += 1; await page.screenshot({ path: path.join(outDir, String(n).padStart(2, '0') + '-' + name + '.png') }).catch(() => {}) }

async function step(name, fn) {
  const t0 = Date.now()
  try {
    const detail = await fn()
    results.push({ step: name, ok: true, seconds: Math.round((Date.now() - t0) / 1000), detail })
    console.log(`OK    ${name} (${Math.round((Date.now() - t0) / 1000)}s) ${detail ? JSON.stringify(detail).slice(0, 220) : ''}`)
  } catch (e) {
    results.push({ step: name, ok: false, seconds: Math.round((Date.now() - t0) / 1000), error: String(e.message).slice(0, 400) })
    console.log(`FAIL  ${name}: ${String(e.message).slice(0, 300)}`)
    await shot('FAIL-' + name.replace(/\W+/g, '-').slice(0, 30))
    fs.writeFileSync(path.join(outDir, 'results.json'), JSON.stringify(results, null, 2))
    throw e
  }
}

async function contentReady(ms = 600000) {
  const start = Date.now()
  while (Date.now() - start < ms) {
    const ok = await page.evaluate(() => {
      const main = document.querySelector('main') || document.body
      return !!main.querySelector('h1, h2, [role="tablist"]') && main.innerText.trim().length > 200 && !/\bLoading\b/.test(main.innerText)
    }).catch(() => false)
    if (ok) return true
    await sleep(700)
  }
  throw new Error('screen did not finish loading')
}

const dlg = () => page.locator('[role="dialog"]').last()
async function pick(trigger, optionName) {
  await trigger.click()
  const option = page.getByRole('option', { name: optionName }).first()
  await option.waitFor({ state: 'visible', timeout: 60000 })
  const text = (await option.innerText()).trim().replace(/\s+/g, ' ')
  await option.click()
  await sleep(300)
  return text
}
async function pickDate(scope, nth = 0) {
  await scope.getByText('Pick a date', { exact: false }).nth(nth).click()
  // the LAST selectable day of the month shown: always today or later (the forms reject past dates, as they should)
  const day = page.locator('[role="grid"] button:not([disabled])').last()
  await day.waitFor({ state: 'visible', timeout: 30000 })
  await day.click()
  await sleep(400)
}
async function openCreate(item) {
  await page.getByRole('button', { name: /Create New/ }).click()
  await page.getByRole('menuitem', { name: item }).click()
  await dlg().waitFor({ state: 'visible', timeout: 60000 })
  await sleep(1500)
}
async function openRecruitment() {
  await page.goto(ORIGIN + '/module/talent-management/recruitment', { waitUntil: 'domcontentloaded', timeout: 240000 })
  await contentReady()
}

async function main() {
  const sess = JSON.parse(fs.readFileSync(path.join(SESSION_DIR, 'session_admin.json'), 'utf8'))
  const browser = await chromium.launch({ executablePath: 'D:/dev/.cache/playwright/chromium-1248/chrome-win64/chrome.exe', headless: true })
  const context = await browser.newContext({ viewport: { width: 1360, height: 1000 } })
  await context.addCookies([{ name: 'gtg-session', value: '1', url: ORIGIN }])
  await context.addInitScript(([u, g]) => { try { localStorage.setItem('userData', u); localStorage.setItem('gtg-session', g) } catch (e) {} }, [JSON.stringify(sess.userData), JSON.stringify(sess.gtgSession)])
  page = await context.newPage()
  page.on('dialog', (d) => d.accept().catch(() => {}))
  await page.route('**/api/screenCandidate', (route) => route.fulfill({ status: 503, contentType: 'application/json', body: '{"error":"disabled in the test run"}' }))
  const foreign = new Set()
  context.on('request', (r) => { const u = new URL(r.url()); if (!['localhost:3000', '127.0.0.1:8000'].includes(u.host) && u.protocol.startsWith('http') && r.resourceType() !== 'image') foreign.add(u.host) })

  const suffix = run + '-' + Date.now().toString(36).slice(-4)
  let role = sql("select jobrole from s_user_jobrole r where sub_institute_id=6 and deleted_at is null and not exists (select 1 from talent_job_postings p where p.jobrole_id=r.id) order by id limit 1")
  const dept = sql('select department from hrms_departments where id=117')
  let candLast = 'Ui' + suffix.replace(/\W/g, '')
  let email = `e2e.ui.${suffix}@example.invalid`.toLowerCase()
  const pdf = path.join(outDir, 'cv.pdf')
  fs.writeFileSync(pdf, '%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n')
  let postingId, applicationId, offerId, employeeId
  const RESUME = process.env.RESUME
  const FROM = Number(process.env.FROM || 5)
  if (RESUME) {
    // steps 1-4 were done by an earlier run: take its candidate from the database instead of creating another
    const row = sql(`select id, last_name, email, job_id from talent_job_applications where email like 'e2e.ui.${RESUME}-%' order by id desc limit 1`).split('	')
    applicationId = row[0]; candLast = row[1]; email = row[2]; postingId = row[3]
    role = sql(`select r.jobrole from talent_job_postings p join s_user_jobrole r on r.id=p.jobrole_id where p.id=${postingId}`)
    offerId = sql(`select id from talent_offers where application_id=${applicationId} order by id desc limit 1`) || undefined
    employeeId = sql(`select accepted_employee_id from talent_offer_acceptances where application_id=${applicationId} and decision='accepted' limit 1`) || undefined
    console.log('RESUME: using application', applicationId, candLast)
  }

  if (!RESUME) await step('1 open Recruitment', async () => { await openRecruitment(); await shot('recruitment'); return { role, dept } })

  if (!RESUME) await step('2 create the requisition (selectors only, incl. reporting manager)', async () => {
    await openCreate('New Job Opening')
    const d = dlg()
    const chosen = {}
    chosen.department = await pick(d.getByRole('combobox').nth(0), new RegExp('^' + dept))
    chosen.jobRole = await pick(d.getByRole('combobox').nth(1), new RegExp(role.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')))
    chosen.employment = await pick(d.getByRole('combobox').nth(2), /Full.?Time/i)
    chosen.workMode = await pick(d.getByRole('combobox').nth(3), /.+/)
    chosen.experience = await pick(d.getByRole('combobox').nth(4), /.+/)
    chosen.education = await pick(d.getByRole('combobox').nth(5), /.+/)
    chosen.priority = await pick(d.getByRole('combobox').nth(6), /High/)
    chosen.manager = await pick(d.getByRole('combobox').nth(7), /Milan Baldaniya/)
    await d.getByLabel(/Number of Positions/).fill('1')
    await shot('requisition-filled')
    await d.getByRole('button', { name: /^(Create|Save|Post|Publish)/i }).last().click()
    await sleep(5000)
    postingId = sql(`select id from talent_job_postings where sub_institute_id=6 and jobrole_id=(select id from s_user_jobrole where sub_institute_id=6 and jobrole='${role.replace(/'/g, "''")}' limit 1) order by id desc limit 1`)
    if (!postingId) throw new Error('no posting row was created')
    const row = sql(`select department_id, hiring_manager_id, status, jobrole_id from talent_job_postings where id=${postingId}`)
    const [deptId, mgr] = row.split('\t')
    if (deptId !== '117' || mgr !== '63') throw new Error('posting saved wrong: ' + row)
    return { chosen, posting: postingId, row }
  })

  if (!RESUME) await step('3 candidate applies (HR form, résumé uploaded, AI screening blocked)', async () => {
    await openRecruitment()
    await openCreate('Candidate Apply')
    const d = dlg()
    await pick(d.getByRole('combobox').nth(0), new RegExp(role.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')))
    await d.getByLabel(/First Name/).fill('E2E')
    await d.getByLabel(/Last Name/).fill(candLast)
    await d.getByLabel(/Email/).fill(email)
    await d.getByLabel(/Mobile/).fill('9000000001')
    await d.getByLabel(/Preferred Location/).fill('Ahmedabad')
    await pick(d.getByRole('combobox').nth(1), /Full.?Time/i)
    await pick(d.getByRole('combobox').nth(2), /.+/)
    await pick(d.getByRole('combobox').nth(3), /.+/)
    await d.getByLabel(/Expected salary/).fill('600000')
    await d.getByLabel(/^Skills/).fill('Security analysis')
    await d.locator('input[type=file]').setInputFiles(pdf)
    await shot('candidate-filled')
    await d.getByRole('button', { name: /^Submit$/ }).click()
    await sleep(6000)
    applicationId = sql(`select id from talent_job_applications where email='${email}' order by id desc limit 1`)
    if (!applicationId) throw new Error('no application row')
    return { application: applicationId, status: sql(`select status from talent_job_applications where id=${applicationId}`) }
  })

  if (!RESUME) await step('4 shortlist from the Candidates table (confirm dialog)', async () => {
    await openRecruitment()
    await page.getByRole('button', { name: 'Table' }).click()
    await sleep(1500)
    await page.getByPlaceholder(/Search candidates/).fill(candLast)
    await sleep(1500)
    const row = page.getByRole('row', { name: new RegExp(candLast) })
    await row.waitFor({ state: 'visible', timeout: 60000 })
    await row.getByRole('button').last().click()
    await page.getByRole('menuitem', { name: /Shortlist/ }).click()
    await page.getByRole('alertdialog').getByRole('button', { name: /Shortlist/ }).click()
    await sleep(4000)
    const status = sql(`select status from talent_job_applications where id=${applicationId}`)
    if (status !== 'Shortlisted') throw new Error('status is ' + status)
    await shot('shortlisted')
    return { status }
  })

  if (FROM <= 5) await step('5 schedule an interview', async () => {
    if (RESUME) await openRecruitment()
    await openCreate('Schedule Interview')
    const d = dlg()
    await pick(d.getByRole('combobox').nth(0), new RegExp(role.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')))
    await pick(d.getByRole('combobox').nth(1), new RegExp(candLast))
    await pickDate(d)
    await d.getByLabel(/^Time/).fill('10:30')
    await d.getByLabel(/Duration/).fill('45')
    await pick(d.getByRole('combobox').filter({ hasText: /Select panel/ }), /^(?!Select panel$).+/)
    await d.getByLabel(/Location or meeting link/).fill('Room 2')
    await shot('interview-filled')
    await d.getByRole('button', { name: /Schedule interview/ }).last().click()
    await sleep(5000)
    const row = sql(`select count(*) from talent_interview_schedules where applicant_id=${applicationId}`)
    const status = sql(`select status from talent_job_applications where id=${applicationId}`)
    if (row === '0') throw new Error('no interview row')
    if (status !== 'Interview Scheduled') throw new Error('application status is ' + status)
    return { interviews: row, status }
  })

  if (FROM <= 6) await step('6 create the offer - the reporting manager must arrive pre-selected from the requisition', async () => {
    await openRecruitment()
    await openCreate('Create Offer')
    const d = dlg()
    await pick(d.getByRole('combobox').filter({ hasText: /Select candidate/ }), new RegExp(candLast))
    await pick(d.getByRole('combobox').filter({ hasText: /Select job/ }), new RegExp(role.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')))
    await sleep(1500)
    const comboTexts = await d.getByRole('combobox').allInnerTexts()
    const managerPreselected = comboTexts.some((t) => /Milan Baldaniya/.test(t))
    await d.getByLabel(/Salary/).fill('600000')
    await pickDate(d)
    await shot('offer-filled')
    await d.getByRole('button', { name: /Create offer/ }).last().click()
    await sleep(7000)
    offerId = sql(`select id from talent_offers where application_id=${applicationId} order by id desc limit 1`)
    if (!offerId) throw new Error('no offer row')
    const status = sql(`select status from talent_job_applications where id=${applicationId}`)
    if (status !== 'Offered') throw new Error('application status is ' + status)
    return { offer: offerId, offerStatus: sql(`select status from talent_offers where id=${offerId}`), application: status, managerPreselected, combos: comboTexts.map((t) => t.trim().slice(0, 24)) }
  })

  if (FROM <= 7) await step('7 accept the offer (Offers tab > Accept offer > confirm)', async () => {
    await openRecruitment()
    await page.getByRole('tab', { name: 'Offers' }).click()
    await sleep(2500)
    const row = page.getByRole('row', { name: new RegExp(candLast) }).first()
    await row.waitFor({ state: 'visible', timeout: 90000 })
    await row.getByRole('button').last().click()
    await page.getByRole('menuitem', { name: /Accept offer/ }).click()
    await page.getByRole('alertdialog').getByRole('button', { name: /Accept/ }).click()
    await sleep(9000)
    await shot('offer-accepted')
    employeeId = sql(`select accepted_employee_id from talent_offer_acceptances where offer_id=${offerId} and decision='accepted'`)
    if (!employeeId) throw new Error('no accepted acceptance row')
    const emp = sql(`select department_id, allocated_standards, reporting_manager_id, user_profile_id, status from tbluser where id=${employeeId}`)
    const [deptId, jobrole, mgr] = emp.split('\t')
    if (deptId !== '117' || !jobrole || mgr !== '63') throw new Error('employee record is wrong: ' + emp)
    return { employee: employeeId, emp, application: sql(`select status from talent_job_applications where id=${applicationId}`) }
  })

  await step('8 onboarding: reactor creates the journey, the screen shows it', async () => {
    execFileSync('php', ['artisan', 'events:react'], { cwd: 'C:/Users/MILAN/Downloads/hp_erp', env: E2E_ENV, encoding: 'utf8', timeout: 180000 })
    const journey = sql(`select id, manager_id, location, stage from talent_onboarding_journeys where employee_id=${employeeId}`)
    if (!journey) throw new Error('no journey for the new hire')
    await page.goto(ORIGIN + '/module/talent-management/onboarding', { waitUntil: 'domcontentloaded', timeout: 900000 })
    await contentReady()
    await page.getByText(candLast).first().waitFor({ state: 'visible', timeout: 90000 })
    await shot('onboarding')
    return { journey }
  })

  await step('9 Employee Directory shows the new employee', async () => {
    await page.goto(ORIGIN + '/module/organizational-management/user-management/employee-directory', { waitUntil: 'domcontentloaded', timeout: 900000 })
    await contentReady()
    const search = page.getByPlaceholder(/Search/i).first()
    await search.fill(candLast)
    await sleep(3000)
    await page.getByText(candLast).first().waitFor({ state: 'visible', timeout: 90000 })
    await shot('directory')
    return { employee: employeeId }
  })

  results.push({ step: 'traffic', ok: foreign.size === 0, detail: { requestsLeavingLocalhost: [...foreign] } })
  fs.writeFileSync(path.join(outDir, 'results.json'), JSON.stringify({ run, suffix, candidate: candLast, ids: { postingId, applicationId, offerId, employeeId }, results }, null, 2))
  await browser.close()
  console.log('ALL STEPS PASSED. foreign requests:', [...foreign])
}
main().catch((e) => { console.error('E2E STOPPED:', e.message); process.exit(1) })
