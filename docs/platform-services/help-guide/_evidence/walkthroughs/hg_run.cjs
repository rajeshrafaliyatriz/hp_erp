#!/usr/bin/env node
/* Walkthrough + replay runner for one guide.
 *
 *   node Docs/platform-services/help-guide/_evidence/walkthroughs/hg_run.cjs <slug> [--no-shots] [--headed]
 *
 * It loads wt/<slug>.cjs (the journey, written against the real screens), signs in as the stated demo person, performs the journey sequentially, saves cropped
 * screenshots to shots/<slug>/ (unless --no-shots), and then REPLAYS the guide against what it saw: every bold name in the guide's steps, example values and expected
 * result must be present on the screen of its step (text, label, placeholder, aria-label, title). It also lists the labels the script clicked or typed into that the guide
 * does not name in bold at that step. The result is appended to replay-<date>.json. Tokens are never written anywhere; URLs are stored without their query string.
 *
 * Rules the runner enforces for the traps in the brief: steps run one after another; each step waits for the screen to settle; every browser it opens is closed (finally).
 */
'use strict'
const fs = require('fs')
const path = require('path')
const { execFileSync } = require('child_process')
const lib = require('./hg_browser_lib.cjs')

const ROOT = path.resolve(__dirname, '..', '..')
const HP_ERP = path.resolve(ROOT, '..', '..', '..')
const G2GV0 = process.env.HG_G2GV0 || 'C:/Users/MILAN/Downloads/g2gv0'
const frontmatter = require(path.join(ROOT, 'build', 'lib', 'frontmatter.cjs'))
const md = require(path.join(ROOT, 'build', 'lib', 'markdown.cjs'))
const { guideHash } = require('./hg_guidehash.cjs')

const git = (repo) => { try { return execFileSync('git', ['-C', repo, 'rev-parse', '--short', 'HEAD'], { encoding: 'utf8' }).trim() } catch { return 'unknown' } }
const today = () => new Date().toISOString().slice(0, 10)

function findGuide(slug) {
  const walk = (d) => fs.readdirSync(d, { withFileTypes: true }).flatMap((e) => (e.isDirectory() ? walk(path.join(d, e.name)) : e.name === slug + '.md' ? [path.join(d, e.name)] : []))
  const hits = walk(process.env.HG_GUIDES ? path.resolve(process.env.HG_GUIDES) : path.join(ROOT, 'guides'))
  if (hits.length !== 1) throw new Error(`expected one guide file for ${slug}, found ${hits.length}`)
  return hits[0]
}

const escapeRx = (t) => String(t).replace(/[.*+?^${}()|[\]\\]/g, '\\$&')
const exactRx = (t) => new RegExp('^\\s*' + escapeRx(t) + '\\s*$', 'i')

class Walker {
  constructor({ slug, page, flight, problems, shots, who }) {
    this.slug = slug
    this.page = page
    this.flight = flight
    this.problems = problems
    this.saveShots = shots
    this.who = who
    this.n = 0
    this.steps = new Map() // n -> { actions, snaps:[snapshot], shots:[], settled:true }
    this.shotFiles = []
    this.cleanups = []
    this.notSettled = []
    this.notes = []
    this.shotCount = 0
  }
  rec() { if (!this.steps.has(this.n)) this.steps.set(this.n, { actions: [], snaps: [], shots: [] }); return this.steps.get(this.n) }
  log(type, label, extra = {}) { this.rec().actions.push({ type, label, ...extra }) }

  /** Run one numbered step of the guide. The screen is read when it starts and again when it ends. */
  async step(n, title, fn) {
    this.n = n
    this.rec()
    const t0 = Date.now()
    const sec = () => Math.round((Date.now() - t0) / 1000)
    process.stdout.write(`  step ${n}: ${title}
`)
    const s1 = this.page.url() === 'about:blank' ? true : await lib.settle(this.page, this.flight)
    if (!s1) this.notSettled.push(n)
    await this.snap()
    const t1 = sec()
    await fn(this)
    const t2 = sec()
    const s2 = await lib.settle(this.page, this.flight)
    if (!s2) this.notSettled.push(n)
    await this.snap()
    process.stdout.write(`    (settle before ${t1}s${s1 ? '' : ' NOT SETTLED'}, action ${t2 - t1}s, settle after ${sec() - t2}s${s2 ? '' : ' NOT SETTLED'})
`)
  }
  async snap() { this.rec().snaps.push(await lib.textSnapshot(this.page)) }

  async open(route, readySelector) {
    this.log('open', route.split('?')[0])
    const ok = await lib.open(this.page, this.flight, route, readySelector)
    if (!ok) this.notSettled.push(this.n)
  }

  /** Find a control by its visible name. Tries button, link, tab, menu item, option, radio, checkbox, then plain text. */
  locate(name, within) {
    const root = within || this.page
    const rx = new RegExp('^\\s*' + name.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + '\\s*$', 'i')
    const kinds = ['button', 'link', 'tab', 'menuitem', 'option', 'radio', 'checkbox', 'switch']
    return { root, rx, kinds }
  }
  async click(name, { within = null, nth = 0, exact = true, timeout = 20000, wait = 45000 } = {}) {
    const { root, rx, kinds } = this.locate(name, within)
    const sub = new RegExp(escapeRx(name), 'i')
    // The screen can re-render under us (the shared dev server hot-reloads), so look for the control for up to `wait` ms before giving up.
    const until = Date.now() + wait
    for (;;) {
      for (const kind of kinds) {
        const loc = root.getByRole(kind, { name: exact ? rx : sub }).filter({ visible: true })
        if ((await loc.count()) > nth) { this.log('click', name, { as: kind }); await loc.nth(nth).click({ timeout }); return }
      }
      const t = root.getByText(exact ? rx : sub).filter({ visible: true })
      if ((await t.count()) > nth) { this.log('click', name, { as: 'text' }); await t.nth(nth).click({ timeout }); return }
      if (Date.now() > until) break
      await new Promise((r) => setTimeout(r, 700))
    }
    throw new Error(`step ${this.n}: no control named "${name}" is visible`)
  }
  async fill(label, value, { within = null, timeout = 20000 } = {}) {
    const root = within || this.page
    const rx = new RegExp(label.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'), 'i')
    const candidates = [root.getByLabel(rx), root.getByPlaceholder(rx), root.getByRole('textbox', { name: rx })]
    for (const c of candidates) {
      const loc = c.filter({ visible: true })
      if ((await loc.count()) > 0) { this.log('fill', label, { value }); await loc.first().fill(String(value), { timeout }); return }
    }
    // a field whose label is not tied to it: the first input or textarea after the label text
    const lab = root.locator('label').filter({ hasText: rx }).filter({ visible: true }).first()
    if ((await lab.count()) > 0) {
      const near = lab.locator('xpath=following::*[self::input or self::textarea][1]')
      if ((await near.count()) > 0) { this.log('fill', label, { value }); await near.fill(String(value), { timeout }); return }
    }
    throw new Error(`step ${this.n}: no field named "${label}" is visible`)
  }
  /** Click through the sidebar like a person: each label in turn (a group that is already open is not clicked again). Logs the labels, so the replay can match them to the guide. */
  async sidebar(labels) {
    // The rail is icon-only until a module is opened; a module button is named "<Module>. Click to open <Module>.", a group or screen by its own text.
    const nav = this.page.locator('[aria-label="Primary Navigation"]').first()
    const rxFor = (t) => new RegExp('^\\s*' + escapeRx(t) + '(\\.\\s*Click to open.*|\\s*)$', 'i')
    for (let i = 0; i < labels.length; i++) {
      const rx = rxFor(labels[i])
      const item = nav.getByRole('link', { name: rx }).or(nav.getByRole('button', { name: rx })).or(nav.getByText(exactRx(labels[i]))).filter({ visible: true }).first()
      await item.waitFor({ state: 'visible', timeout: 60000 })
      this.log('sidebar', labels[i])
      if (i === labels.length - 1) { await item.click(); break }
      // open a group only when what follows it is not on screen yet
      const nextRx = rxFor(labels[i + 1])
      const already = await nav.getByRole('link', { name: nextRx }).or(nav.getByRole('button', { name: nextRx })).or(nav.getByText(exactRx(labels[i + 1]))).filter({ visible: true }).count()
      if (!already) { await item.click(); await this.settleNow() }
    }
  }
  /** Pick an option in the product's own Select (a trigger button, then a list in a portal). The trigger is found by its label, aria-label or placeholder text. */
  async choose(label, option, { within = null, timeout = 20000 } = {}) {
    const root = within || this.page
    const rx = new RegExp(escapeRx(label), 'i')
    const candidates = [root.getByRole('combobox', { name: rx }), root.getByLabel(rx), root.getByRole('button', { name: rx })]
    let trigger = null
    for (const c of candidates) { const loc = c.filter({ visible: true }); if ((await loc.count()) > 0) { trigger = loc.first(); break } }
    if (!trigger) {
      // a custom list whose trigger shows the current value: find it from its visible label text, then the first button after it
      const lab = root.locator('label').filter({ hasText: rx }).filter({ visible: true }).first()
      if ((await lab.count()) > 0) trigger = lab.locator('xpath=following::button[1]')
    }
    if (!trigger) throw new Error(`step ${this.n}: no list named "${label}" is visible`)
    this.log('choose', label, { option })
    await trigger.click({ timeout })
    const all = this.page.getByRole('option').filter({ visible: true })
    await all.first().waitFor({ state: 'visible', timeout })
    let opt = this.page.getByRole('option', { name: exactRx(option) }).or(this.page.getByRole('option', { name: new RegExp(escapeRx(option), 'i') })).filter({ visible: true }).first()
    if (option === '*' || (await opt.count()) === 0) {
      // not on the list: take the first real option and write down what the list held, so the guide's example value can be matched to the screen
      const names = (await all.allInnerTexts()).map((t) => t.trim()).filter(Boolean)
      this.notes.push(`step ${this.n}: list "${label}" ${option === '*' ? 'any option wanted' : `has no "${option}"`}; options: ${names.slice(0, 12).join(' | ')}`)
      opt = all.filter({ hasNotText: /^\s*(Select|None|No )/i }).first()
    }
    this.log('choose-picked', label, { option: (await opt.innerText()).trim() })
    await opt.click({ timeout })
  }
  /** Pick a day in the product's DatePicker: open it by its placeholder, step to the right month, click the day. `offsetDays` counts from today. */
  async pickDate(placeholder, offsetDays = 0, { within = null, labelText = '' } = {}) {
    const root = within || this.page
    const d = new Date(); d.setDate(d.getDate() + offsetDays)
    const iso = `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`
    this.log('pickDate', placeholder, { value: iso })
    // the trigger shows its placeholder only while empty; once it holds a date it shows that date, so fall back to the field's visible label and take the first button after it
    let trigger = root.getByRole('button', { name: new RegExp(escapeRx(placeholder), 'i') }).filter({ visible: true }).first()
    if (!(await trigger.count())) trigger = root.getByText(new RegExp(escapeRx(labelText || placeholder), 'i')).filter({ visible: true }).first().locator('xpath=following::button[1]')
    await trigger.click()
    const day = this.page.locator(`[data-day="${iso}"] button, button[data-day="${iso}"]`).first()
    for (let i = 0; i < 6 && !(await day.isVisible().catch(() => false)); i++) {
      await this.page.getByRole('button', { name: /next month/i }).first().click()
    }
    await day.click()
  }
  /** The bordered card that holds a heading, as a locator, so a picture can be cropped to one card. */
  card(heading) {
    return this.page.getByRole('heading', { name: heading, exact: true }).first().locator('xpath=ancestor::*[contains(@class,"border") and contains(@class,"rounded")][1]')
  }
  /** The top strip of the content area (breadcrumb, tabs, page buttons, notices). */
  async shotTop(name, height = 340) {
    const box = await this.page.locator('main').first().boundingBox()
    return this.shot(name, null, { clip: { x: box.x, y: box.y, width: box.width, height: Math.min(height, box.height) } })
  }
  /** The top part of the open dialog or side sheet (a sheet fills the window's height, so its lower half is only empty space). */
  async sheetTop(name, height = 640) {
    const box = await this.page.getByRole('dialog').first().boundingBox()
    return this.shot(name, null, { clip: { x: box.x, y: box.y, width: box.width, height: Math.min(height, box.height) } })
  }
  shotMain(name, opts) { return this.shot(name, 'main', opts) }
  shotDialog(name, opts) { return this.shot(name, '[role=dialog]', opts) }
  async settleNow() { return lib.settle(this.page, this.flight) }
  async press(key) { this.log('press', key); await this.page.keyboard.press(key) }
  async waitText(text, timeout = 30000) { await this.page.getByText(text, { exact: false }).first().waitFor({ state: 'visible', timeout }) }

  /** Save a screenshot of one element (or a clip of the page), at device scale factor 2, with any real e-mail or phone number blurred first. */
  async shot(name, target = null, { pad = 0, clip = null } = {}) {
    await lib.settle(this.page, this.flight)
    const sel = target && typeof target === 'string' ? target : null
    await this.page.addStyleTag({ content: 'nextjs-portal, [data-nextjs-toast], [data-nextjs-dev-tools-button] { display: none !important }' }).catch(() => {}) // the dev-server badge is not part of the product
    await lib.maskReal(this.page, sel || 'body')
    this.shotCount++
    const file = `${String(this.n).padStart(2, '0')}-${name}.png`
    const dir = path.join(lib.SHOTS, this.slug)
    this.rec().shots.push(`shots/${this.slug}/${file}`)
    if (!this.saveShots) return null
    fs.mkdirSync(dir, { recursive: true })
    const out = path.join(dir, file)
    if (clip) await this.page.screenshot({ path: out, clip })
    else if (target) {
      const loc = typeof target === 'string' ? this.page.locator(target).first() : target
      await loc.scrollIntoViewIfNeeded().catch(() => {})
      const box = await loc.boundingBox()
      if (!box) throw new Error(`shot ${name}: nothing to crop to`)
      await this.page.screenshot({ path: out, clip: { x: Math.max(0, box.x - pad), y: Math.max(0, box.y - pad), width: box.width + 2 * pad, height: box.height + 2 * pad } })
    } else await this.page.screenshot({ path: out })
    this.shotFiles.push(out)
    return out
  }
  onCleanup(fn) { this.cleanups.push(fn) }
}

/** Compare the guide to what the walk saw. */
function replay(guideFile, walker) {
  const text = fs.readFileSync(guideFile, 'utf8')
  const f = frontmatter.parse(text, guideFile)
  const parsed = md.parseBody(f.body, f.bodyStartLine, guideFile)
  const s = parsed.sections
  const missing = []
  const uncovered = []
  const unnamedClicks = []
  let checked = 0
  const allSnaps = [...walker.steps.values()].flatMap((x) => x.snaps)
  const lastN = Math.max(...walker.steps.keys())
  for (const st of s.steps) {
    const rec = walker.steps.get(st.n)
    if (!rec) { uncovered.push(st.n); continue }
    const names = [...md.boldNames(st.text), ...st.notes.flatMap(md.boldNames)]
    for (const name of names) {
      checked++
      if (!rec.snaps.some((snap) => lib.hasName(snap, name))) missing.push({ where: `step ${st.n}`, name })
    }
    const bold = new Set(names.map((x) => x.toLowerCase()))
    for (const a of rec.actions) {
      if ((a.type === 'click' || a.type === 'fill') && ![...bold].some((b) => b.includes(a.label.toLowerCase()) || a.label.toLowerCase().includes(b))) unnamedClicks.push({ step: st.n, label: a.label })
    }
  }
  for (const e of s.example) {
    if (!e.label) continue
    checked++
    if (!allSnaps.some((snap) => lib.hasName(snap, e.label))) missing.push({ where: 'example values', name: e.label })
  }
  const lastSnaps = walker.steps.get(lastN).snaps
  for (const name of [...s.result.flatMap(md.boldNames), ...s.see.flatMap(md.boldNames)]) {
    checked++
    if (!lastSnaps.some((snap) => lib.hasName(snap, name)) && !allSnaps.some((snap) => lib.hasName(snap, name))) missing.push({ where: 'expected result', name })
  }
  const extra = [...walker.steps.keys()].filter((n) => !s.steps.some((st) => st.n === n))
  return { checked, missing, uncovered, unnamedClicks, extraWalkSteps: extra, fm: f.data }
}

async function main() {
  const args = process.argv.slice(2)
  const slug = args.find((a) => !a.startsWith('--'))
  if (!slug) { console.error('usage: hg_run.cjs <slug> [--no-shots]'); process.exit(2) }
  const shots = !args.includes('--no-shots')
  const spec = require(path.join(process.env.HG_WT ? path.resolve(process.env.HG_WT) : path.join(__dirname, 'wt'), slug + '.cjs'))
  const guideFile = findGuide(slug)
  console.log(`walkthrough ${slug} as ${spec.who} (shots ${shots ? 'on' : 'off'})`)
  const browser = await lib.launch()
  let walker = null
  let error = null
  const startedAt = new Date().toISOString()
  try {
    const { context, page, problems, flight, person } = await lib.signedIn(browser, spec.who, spec.viewport || {})
    walker = new Walker({ slug, page, flight, problems, shots, who: spec.who })
    walker.role = person.role_key
    walker.tenant = person.tenant
    try {
      await spec.run(walker)
    } catch (e) {
      error = e
      if (process.env.HG_DEBUG_DIR) await walker.page.screenshot({ path: path.join(process.env.HG_DEBUG_DIR, `fail-${slug}.png`) }).catch(() => {})
    }
    for (const fn of walker.cleanups.reverse()) { try { await fn(walker) } catch (e) { console.error('  cleanup failed: ' + String(e.message).slice(0, 200)) } }
    await context.close()
  } finally {
    await browser.close()
  }

  const out = { slug, guide_hash: guideHash(guideFile), who_role: walker && walker.role, tenant: walker && walker.tenant, started: startedAt, commits: `hp_erp@${git(HP_ERP)} g2gv0@${git(G2GV0)}` }
  if (error) {
    out.result = 'walk-failed'
    out.error = String(error.message || error).slice(0, 400)
    console.error('  WALK FAILED: ' + out.error)
  } else {
    const r = replay(guideFile, walker)
    out.result = r.missing.length === 0 && r.uncovered.length === 0 && walker.notSettled.length === 0 ? 'pass' : 'fail'
    out.checked_names = r.checked
    out.missing_names = r.missing
    out.guide_steps_not_walked = r.uncovered
    out.walk_steps_not_in_guide = r.extraWalkSteps
    out.labels_clicked_but_not_named_in_guide = r.unnamedClicks
    out.not_settled_steps = [...new Set(walker.notSettled)]
    out.walk_notes = walker.notes
    if (r.fm.verified_commit !== out.commits) out.verified_commit_differs = { guide: r.fm.verified_commit, now: out.commits }
  }
  out.steps = [...(walker ? walker.steps.entries() : [])].map(([n, v]) => ({ n, actions: v.actions, shots: v.shots }))
  out.problems = walker ? { console: [...new Set(walker.problems.console)].slice(0, 20), page: [...new Set(walker.problems.page)].slice(0, 20), requests: [...new Set(walker.problems.requests)].slice(0, 30) } : null

  // A navigation that timed out because the shared dev server was down says nothing about the guide: keep the earlier record instead of overwriting it with a failure.
  if (error && /page\.goto|ERR_CONNECTION|ERR_EMPTY|Timeout \d+ms exceeded/.test(String(error.message)) && /goto|navigat/i.test(String(error.message))) {
    console.log('  server problem, not a guide failure: the replay record was NOT changed')
    process.exit(3)
  }
  const file = path.join(process.env.HG_REPLAY_DIR ? path.resolve(process.env.HG_REPLAY_DIR) : __dirname, `replay-${today()}.json`)
  const all = fs.existsSync(file) ? JSON.parse(fs.readFileSync(file, 'utf8')) : { date: today(), guides: {} }
  all.guides[slug] = out
  fs.writeFileSync(file, JSON.stringify(all, null, 1))
  console.log(`  result: ${out.result}  (checked ${out.checked_names ?? 0} names, missing ${(out.missing_names || []).length}, console errors ${out.problems ? out.problems.console.length : '-'}, failed requests ${out.problems ? out.problems.requests.length : '-'})`)
  if (out.missing_names && out.missing_names.length) for (const m of out.missing_names) console.log(`    missing (${m.where}): "${m.name}"`)
  if (out.guide_steps_not_walked && out.guide_steps_not_walked.length) console.log(`    guide steps with no walk: ${out.guide_steps_not_walked.join(', ')}`)
  process.exit(out.result === 'pass' ? 0 : 1)
}

main().catch((e) => { console.error(e.stack || e); process.exit(1) })
