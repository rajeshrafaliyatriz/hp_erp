/* Shared helpers for Track D's Talent Management and Capability Intelligence walkthroughs (not a walkthrough itself).
 * Everything here goes through the real screens of G2G Demo Branch 2 (dev tenant 20), as its demo administrator. */
'use strict'
const ROLE = 'Customer Support Executive'

const escapeRx = (t) => String(t).replace(/[.*+?^${}()|[\]\\]/g, '\\$&')

/** The synthetic sign-in of hg_browser_lib builds `userData` without two fields a real login adds: APP_URL (the backend's own address, authController) and org_type (the organisation's
 *  institute type, LoginContextBuilder). The job posting form reads both: without APP_URL its Job Title list stays empty, without org_type the skills request answers 400 and a red
 *  banner shows. Add them after the library's init script, on every page load, so the form behaves as it does for a person who really signed in. A walk harness detail, not a product defect. */
async function withAppUrl(page, url = 'http://127.0.0.1:8000', orgType = 'Education') {
  await page.addInitScript(([appUrl, type]) => {
    try {
      const u = JSON.parse(window.localStorage.getItem('userData') || 'null')
      if (u && (!u.APP_URL || !u.org_type)) { u.APP_URL = u.APP_URL || appUrl; u.org_type = u.org_type || type; window.localStorage.setItem('userData', JSON.stringify(u)) }
    } catch (e) { /* storage unavailable */ }
  }, [url, orgType])
}

/** Wait until the main area of a lazily loaded screen has real text (the settle() helper cannot see a static skeleton). */
async function mainReady(w, min = 250, seconds = 420) {
  for (let i = 0; i < seconds; i++) {
    const n = await w.page.evaluate(() => ((document.querySelector('main') || document.body).innerText || '').trim().length).catch(() => 0)
    if (n > min) break
    await w.page.waitForTimeout(1000)
  }
  await w.settleNow()
}

/** Pick an option in the product's Select by the id of its trigger (the job posting form gives every Select an id like jp-department). */
async function pickById(w, id, optionRx, { within = null } = {}) {
  const root = within || w.page
  const trigger = root.locator('#' + id).first()
  await trigger.waitFor({ state: 'visible', timeout: 60000 })
  if (await trigger.isDisabled().catch(() => false)) await w.page.waitForTimeout(3000)
  await trigger.click()
  const opt = w.page.getByRole('option', { name: optionRx }).filter({ visible: true }).first()
  await opt.waitFor({ state: 'visible', timeout: 60000 })
  const text = (await opt.innerText()).trim().replace(/\s+/g, ' ')
  await opt.click()
  await w.page.waitForTimeout(400)
  return text
}


const sheetOf = (w) => w.page.locator('[role=dialog]').last()

/** Open the Recruitment screen by its address and wait for it to be usable. */
async function openRecruitment(w, tab = null) {
  await w.open('/module/talent-management/recruitment')
  await w.page.getByRole('button', { name: /Create New/ }).waitFor({ state: 'visible', timeout: 420000 })
  await mainReady(w)
  if (tab) { await w.page.getByRole('tab', { name: tab }).click(); await w.settleNow() }
}

/** Create the example job posting through the real sheet (setup for the later guides; the requisition guide walks the same steps itself). */
async function createPosting(w, positions = '2') {
  await openRecruitment(w)
  await w.page.getByRole('button', { name: /Create New/ }).click()
  await w.page.getByRole('menuitem', { name: 'New Job Opening' }).click()
  const sh = sheetOf(w)
  await sh.waitFor({ state: 'visible', timeout: 60000 })
  await mainReady(w, 50)
  await pickById(w, 'jp-department', /^Sales$/, { within: sh })
  await w.page.waitForTimeout(2500)
  await pickById(w, 'jp-title', new RegExp(ROLE), { within: sh })
  await pickById(w, 'jp-employmentType', /Full.?Time/i, { within: sh })
  await sh.getByLabel(/Number of Positions/).fill(positions)
  await sh.getByRole('button', { name: 'Create Job Posting' }).click()
  await sh.waitFor({ state: 'hidden', timeout: 60000 }).catch(() => {})
  await w.settleNow()
}

/** Delete every posting of the example role (the confirm text of Delete job says it takes its applications, interviews, feedback and offers with it).
 *  On the dev database the delete answers 500 (talent_offers has no deleted_at column there): the posting stays, the walk says so in its notes and stops trying. */
async function deletePostings(w) {
  await openRecruitment(w, 'Job Openings')
  for (let n = 0; n < 6; n++) {
    const row = w.page.getByRole('row', { name: new RegExp(ROLE, 'i') }).first()
    if (!(await row.count())) break
    await row.getByRole('button').last().click()
    await w.page.getByRole('menuitem', { name: 'Delete job' }).click()
    await w.page.getByRole('alertdialog').getByRole('button', { name: 'Delete job' }).click()
    await w.page.waitForTimeout(3500)
    await w.settleNow()
    if (await w.page.getByText('The job opening was not deleted').count()) {
      w.notes.push('cleanup: Delete job was refused by the server (500); the posting was left in place')
      await w.page.getByRole('button', { name: 'Close' }).last().click().catch(() => {})
      break
    }
  }
}

/** Make sure one open posting of the example role exists (setup for the later guides). Reuses a left-over one, because Delete job does not work on the dev database. */
async function ensurePosting(w) {
  await openRecruitment(w, 'Job Openings')
  const open = w.page.getByRole('row', { name: new RegExp(ROLE, 'i') }).filter({ hasText: 'Open' })
  if (await open.count()) return false
  await createPosting(w)
  return true
}


/** Of the rows that name the example role, the one with the highest ID in its first cell: the posting THIS walk just made, not a left-over one. */
async function newestRow(w, rx = new RegExp(ROLE, 'i')) {
  const rows = w.page.getByRole('row', { name: rx })
  const n = await rows.count()
  let best = null
  let bestId = -1
  for (let i = 0; i < n; i++) {
    const id = Number((await rows.nth(i).locator('td').first().innerText()).replace(/\D/g, ''))
    if (id > bestId) { bestId = id; best = rows.nth(i) }
  }
  return best
}

/** A picture of the table the way a first-time reader's screen looks: left-over rows of earlier walkthrough runs (the dev database cannot delete them) are hidden for the picture only,
 *  so just the newest posting of the example role is shown, from the top of the tab strip down to the bottom of the table. */
async function shotNewestOnly(w, name, extra = 2) {
  const keep = await newestRow(w)
  const keepId = keep ? (await keep.locator('td').first().innerText()).replace(/\D/g, '') : ''
  await w.page.evaluate((id) => {
    for (const tr of document.querySelectorAll('main tbody tr')) {
      const first = (tr.querySelector('td') || {}).innerText || ''
      if (first.replace(/\D/g, '') !== id) tr.style.display = 'none'
    }
  }, keepId)
  const tabs = w.page.getByRole('tablist').first()
  const table = w.page.locator('main table').first()
  const t = await tabs.boundingBox()
  const b = await table.boundingBox()
  const out = await w.shot(name, null, { clip: { x: Math.max(0, t.x - 8), y: Math.max(0, t.y - 6), width: Math.min(t.width + 16, 1180), height: b.y + b.height - t.y + extra } })
  await w.page.evaluate(() => { for (const tr of document.querySelectorAll('main tbody tr')) tr.style.display = '' })
  return out
}

const PANEL = 'Support Hiring Panel'

/** Create the example interview panel (More Actions > Interview panels > Create Panel). A panel with at least one member is needed before an interview can be scheduled. */
async function createPanel(w, name = PANEL) {
  await openRecruitment(w)
  await w.page.getByRole('button', { name: /More Actions/ }).click()
  await w.page.getByRole('menuitem', { name: 'Interview panels' }).click()
  const sh = sheetOf(w)
  await sh.waitFor({ state: 'visible', timeout: 60000 })
  await w.settleNow()
  await sh.locator('#ip-name').fill(name)
  // the first job position and the first interviewer on the lists
  const positions = sh.locator('xpath=.//p[normalize-space()="Target positions"]/following-sibling::div[1]//button').first()
  if (await positions.count()) await positions.click()
  const members = sh.locator('xpath=.//p[normalize-space()="Panel members"]/following-sibling::div[1]//button').first()
  await members.waitFor({ state: 'visible', timeout: 60000 })
  await members.click()
  await sh.getByRole('button', { name: 'Create panel' }).click()
  await w.page.waitForTimeout(3000)
  await w.settleNow()
  await sh.getByRole('button', { name: 'Close' }).first().click().catch(() => {})
}

/** Remove the example interview panel (More Actions > Interview panels > View Panels > bin icon > Delete). */
async function deletePanel(w, name = PANEL) {
  await openRecruitment(w)
  await w.page.getByRole('button', { name: /More Actions/ }).click()
  await w.page.getByRole('menuitem', { name: 'Interview panels' }).click()
  const sh = sheetOf(w)
  await sh.waitFor({ state: 'visible', timeout: 60000 })
  await sh.getByRole('tab', { name: 'View Panels' }).click()
  await sh.getByText(name, { exact: true }).first().waitFor({ state: 'visible', timeout: 30000 }).catch(() => {}) // the list loads after the tab opens
  await w.settleNow()
  for (let n = 0; n < 4; n++) {
    const card = sh.locator('div.rounded-xl', { has: w.page.getByText(name, { exact: true }) }).first()
    if (!(await card.count())) break
    await card.locator('button').filter({ has: w.page.locator('svg') }).nth(1).click() // bin icon: the second icon button (edit, then delete)
    await sh.getByRole('button', { name: 'Delete', exact: true }).click()
    await w.page.waitForTimeout(2500)
    await w.settleNow()
  }
  await sh.getByRole('button', { name: 'Close' }).first().click().catch(() => {})
}


/** Delete every interview panel with this name. In an organisation without interview feedback the Interview panels sheet cannot list panels after it is opened (its three lists load together and GET /api/feedback
 *  answers 404), but it reloads the list when a panel is created: so create one more panel with the name, then delete all of that name from the refreshed list (View Panels > bin icon > Delete). */
async function purgePanelsByName(w, name) {
  await openRecruitment(w)
  await w.page.getByRole('button', { name: /More Actions/ }).click()
  await w.page.getByRole('menuitem', { name: 'Interview panels' }).click()
  const sh = sheetOf(w)
  await sh.waitFor({ state: 'visible', timeout: 60000 })
  await w.settleNow()
  await sh.locator('#ip-name').fill(name)
  await sh.getByRole('button', { name: 'Create panel' }).click()
  await sh.getByText(name, { exact: true }).first().waitFor({ state: 'visible', timeout: 60000 })
  for (let n = 0; n < 8; n++) {
    const cards = sh.locator('div.rounded-xl.border', { hasText: name })
    if (!(await cards.count())) break
    await cards.first().locator('button:has(svg.lucide-trash-2)').click()
    await sh.getByText('Delete this interview panel?').waitFor({ state: 'visible', timeout: 15000 })
    await sh.getByRole('button', { name: 'Delete', exact: true }).click()
    await w.page.waitForTimeout(3500)
    await w.settleNow()
  }
  await sh.getByRole('button', { name: 'Close' }).first().click().catch(() => {})
}

const fs = require('fs')
const CAND = { first: 'Meera', last: 'Sample', email: 'meera.sample@g2g-demo.example' }
const CV = (process.env.HG_SCRATCH || 'C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/ec1fed61-1939-4e7d-9f62-44c3bc2488ac/scratchpad') + '/meera-sample-cv.pdf'

/** The AI screening call a submitted application makes must not run in a walkthrough (it would send the candidate's text to a provider). */
async function blockScreening(page) {
  await page.route('**/api/screenCandidate', (route) => route.fulfill({ status: 503, contentType: 'application/json', body: '{"error":"disabled in the walkthrough"}' }))
}

/** Record the example candidate against the example job through Create New > Candidate Apply (setup for the later guides). */
async function applyCandidate(w, c = CAND) {
  fs.writeFileSync(CV, '%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n')
  await openRecruitment(w, 'Candidates')
  await w.page.getByRole('button', { name: /Create New/ }).click()
  await w.page.getByRole('menuitem', { name: 'Candidate Apply' }).click()
  const sh = sheetOf(w)
  await sh.waitFor({ state: 'visible', timeout: 60000 })
  await mainReady(w, 50)
  await pickById(w, 'ca-job_id', new RegExp(ROLE), { within: sh })
  await sh.locator('#ca-first_name').fill(c.first)
  await sh.locator('#ca-last_name').fill(c.last)
  await sh.locator('#ca-email').fill(c.email)
  await sh.locator('#ca-mobile').fill('9800000001')
  await sh.locator('#ca-current_location').fill('Ahmedabad')
  await pickById(w, 'ca-employment_type', /Full.?Time/i, { within: sh })
  await pickById(w, 'ca-experience', /Entry Level/, { within: sh })
  await pickById(w, 'ca-education', /Bachelor/, { within: sh })
  await sh.locator('#ca-expected_salary').fill('600000')
  await sh.locator('#ca-skills').fill('Customer service, Ticketing')
  await sh.locator('#ca-resume').setInputFiles(CV)
  await sh.getByRole('button', { name: 'Submit' }).click()
  await sh.waitFor({ state: 'hidden', timeout: 90000 }).catch(() => {})
  await w.settleNow()
  await w.page.getByText(`${c.first} ${c.last}`).first().waitFor({ state: 'visible', timeout: 90000 })
}

/** Table view > the candidate's row menu > Shortlist > confirm. */
async function shortlistCandidate(w, c = CAND) {
  await w.page.getByRole('button', { name: 'Table' }).click()
  await w.page.getByPlaceholder(/Search candidates/).fill(c.last)
  const row = w.page.getByRole('row', { name: new RegExp(c.last) })
  await row.waitFor({ state: 'visible', timeout: 90000 })
  await row.getByRole('button').last().click()
  await w.page.getByRole('menuitem', { name: 'Shortlist' }).click()
  await w.page.getByRole('alertdialog').getByRole('button', { name: /Shortlist/ }).click()
  await w.page.waitForTimeout(3500)
  await w.settleNow()
}


/** A picture of the top of the open sheet (title, then the first `height` pixels of the form), so a tall form does not become a tall picture. */
async function shotSheet(w, name, height = 900) {
  const box = await sheetOf(w).boundingBox()
  return w.shot(name, null, { clip: { x: box.x, y: Math.max(0, box.y), width: box.width, height: Math.min(height, box.height) } })
}

/** Make sure the example job role exists (the job title list of a requisition is built from the Capability Library). Returns true when this call created it. */
async function ensureRole(w, name = ROLE) {
  await w.open('/module/capability-intelligence/capability-library')
  await mainReady(w)
  await w.page.getByRole('button', { name: 'Add Job Role' }).first().waitFor({ state: 'visible', timeout: 120000 })
  const there = await w.page.getByRole('button', { name: new RegExp('^Edit ' + escapeRx(name) + '$') }).count()
  if (there) return false
  await w.page.getByRole('button', { name: 'Add Job Role' }).first().click()
  const dlg = w.page.locator('[role=dialog]').last()
  await dlg.waitFor({ state: 'visible' })
  await dlg.getByLabel(/Job Role/).fill(name)
  await dlg.getByRole('combobox').first().click()
  await w.page.getByRole('option', { name: /^Sales$/ }).first().click()
  await dlg.getByRole('combobox').filter({ hasText: /Select status/ }).click()
  await w.page.getByRole('option', { name: /^Active$/ }).first().click()
  await dlg.getByRole('button', { name: 'Add Job Role' }).click()
  await w.page.getByText('Job role created successfully').first().waitFor({ state: 'visible', timeout: 60000 })
  return true
}

/** Delete a library entry (default: the example job role) through its Delete icon. On the card view the icons show only while the pointer is over the tile, so hover first. */
async function deleteRole(w, name = ROLE) {
  await w.open('/module/capability-intelligence/capability-library')
  await mainReady(w)
  const tile = w.page.getByText(name, { exact: true }).first()
  if (!(await tile.count())) return false
  const delBtn = w.page.getByRole('button', { name: new RegExp('^Delete ' + escapeRx(name) + '$') }).first()
  for (let attempt = 1; ; attempt++) {
    await tile.hover()
    await w.page.waitForTimeout(1500)
    try { await delBtn.click({ timeout: 8000 }); break } catch (e) { if (attempt >= 4) throw e }
  }
  const dlg = w.page.locator('[role=dialog],[role=alertdialog]').last()
  await w.page.waitForTimeout(2500) // "Checking what depends on it..." runs first
  await dlg.getByRole('button', { name: 'Delete', exact: true }).click()
  await w.page.waitForTimeout(3000)
  await w.settleNow()
  return true
}

module.exports = { purgePanelsByName, shotNewestOnly, newestRow, shotSheet, ROLE, escapeRx, withAppUrl, mainReady, pickById, ensureRole, deleteRole, sheetOf, openRecruitment, createPosting, ensurePosting, deletePostings, PANEL, createPanel, deletePanel, CAND, CV, blockScreening, applyCandidate, shortlistCandidate }
