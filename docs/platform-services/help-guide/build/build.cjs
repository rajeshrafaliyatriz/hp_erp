#!/usr/bin/env node
/* Help Guide build: guides/<module-folder>/<slug>.md  ->  output/pdf/<slug>.pdf  +  output/manifest.json   (contract 02-CONTRACT.md section 8).
 *
 *   node Docs/platform-services/help-guide/build/build.cjs                       build every guide (skips a PDF whose inputs did not change, so its sha256 stays stable)
 *   node Docs/platform-services/help-guide/build/build.cjs --only org-profile,task-start-here
 *   node Docs/platform-services/help-guide/build/build.cjs --lint                check the sources only, write nothing
 *   node Docs/platform-services/help-guide/build/build.cjs --draft               missing screenshots are drawn as labelled boxes; the PDF goes to output/draft/ and never into the manifest
 *   node Docs/platform-services/help-guide/build/build.cjs --force               rebuild even when nothing changed
 *   node Docs/platform-services/help-guide/build/build.cjs --png                 also write output/preview/<slug>-<page>.png (needs python + PyMuPDF) so a person can look at the page
 *
 * Needs: Node 22, playwright-core and a Chromium (paths below, override with HG_PLAYWRIGHT and HG_CHROME). Nothing is installed into either repository.
 * The page is 794 px wide (an A4 page at 96 dpi) and exactly as tall as its content: one continuous page per guide, so no step, picture or diagram is ever cut
 * by a page break, and the in-app reader (the browser's own PDF viewer inside an iframe, fit to width) shows it as one scroll.
 */
'use strict'
const fs = require('fs')
const path = require('path')
const crypto = require('crypto')
const { execFileSync } = require('child_process')

const ROOT = path.resolve(__dirname, '..')
const HP_ERP = path.resolve(ROOT, '..', '..', '..')
const G2GV0 = process.env.HG_G2GV0 || 'C:/Users/MILAN/Downloads/g2gv0'
const PLAYWRIGHT = process.env.HG_PLAYWRIGHT || 'D:/dev/.cache/npm-cache/_npx/e41f203b7505f1fb/node_modules/playwright-core'
const CHROME = process.env.HG_CHROME || 'D:/dev/.cache/playwright/chromium-1248/chrome-win64/chrome.exe'
const FONT = path.join(__dirname, 'fonts', 'Geist-Variable.ttf')
const GUIDES = process.env.HG_GUIDES ? path.resolve(process.env.HG_GUIDES) : path.join(ROOT, 'guides') // HG_GUIDES: build a different folder (a test fixture) without touching the real guides
const OUT = process.env.HG_OUT ? path.resolve(process.env.HG_OUT) : path.join(ROOT, 'output')
const WALK = process.env.HG_WALK ? path.resolve(process.env.HG_WALK) : path.join(ROOT, '_evidence', 'walkthroughs')
const TMP = path.join(__dirname, '.tmp')

const frontmatter = require('./lib/frontmatter.cjs')
const md = require('./lib/markdown.cjs')
const { renderGuide, PAGE_W } = require('./lib/render-html.cjs')

// The module names shown in the title bar and the footer: what the sidebar calls the module (tblmenumaster_g2g level-1 rows), or the Platform Services pseudo-modules.
const MODULE_NAMES = {
  '/module/organizational-management': 'Organizational Management',
  '/module/task-management': 'Task Management',
  '/module/crm/support': 'Support',
  '/module/talent-management': 'Talent Management',
  '/module/capability-intelligence': 'Capability Intelligence',
  '/module/hrit-solutions': 'HRMS',
  '/module/lms': 'LMS',
  '/module/crm': 'Sales and Marketing',
  '/module/agentic-ai': 'Agentic AI',
  '/platform-services': 'Platform Services',
  '/documents': 'Document Library',
}

const args = process.argv.slice(2)
const flag = (n) => args.includes(n)
const opt = (n) => { const i = args.indexOf(n); return i >= 0 ? args[i + 1] : null }

function walk(dir) {
  if (!fs.existsSync(dir)) return []
  return fs.readdirSync(dir, { withFileTypes: true }).flatMap((e) => (e.isDirectory() ? walk(path.join(dir, e.name)) : e.name.endsWith('.md') ? [path.join(dir, e.name)] : []))
}

const sha = (buf) => crypto.createHash('sha256').update(buf).digest('hex')
const git = (repo) => { try { return execFileSync('git', ['-C', repo, 'rev-parse', '--short', 'HEAD'], { encoding: 'utf8' }).trim() } catch { return 'unknown' } }

function resolveImage(guideFile, src) {
  if (/^(https?:|data:)/.test(src)) return null // a guide never pulls a picture from the network
  const candidates = [path.join(WALK, src), path.resolve(path.dirname(guideFile), src)]
  return candidates.find((c) => fs.existsSync(c)) || null
}

/** Load and check every guide source. Returns { guides, errors, warnings }. */
function load(onlySlugs) {
  const guides = []
  const errors = []
  const warnings = []
  const files = walk(GUIDES).sort()
  const slugs = new Set()
  for (const file of files) {
    const rel = path.relative(ROOT, file).replace(/\\/g, '/')
    let fm
    let parsed
    try {
      const text = fs.readFileSync(file, 'utf8')
      const f = frontmatter.parse(text, rel)
      fm = f.data
      errors.push(...frontmatter.validate(fm, rel))
      parsed = md.parseBody(f.body, f.bodyStartLine, rel)
      errors.push(...parsed.errors)
      if (fm.slug && path.basename(file, '.md') !== fm.slug) errors.push(`${rel}: the file name must be <slug>.md (slug is "${fm.slug}")`)
      if (fm.slug && slugs.has(fm.slug)) errors.push(`${rel}: slug "${fm.slug}" is used by another guide`)
      slugs.add(fm.slug)
    } catch (e) {
      errors.push(String(e.message || e))
      continue
    }
    const s = parsed.sections
    const label = rel
    if (s.steps.length === 0) errors.push(`${label}: the guide has no numbered steps`)
    s.steps.forEach((st, i) => { if (st.n !== i + 1) errors.push(`${label}: steps must be numbered 1, 2, 3 ... (found ${st.n} at position ${i + 1})`) })
    if (s.steps.length > 9) warnings.push(`${label}: ${s.steps.length} steps; one journey should fit in about 9 or fewer`)
    if (s.result.length === 0) errors.push(`${label}: there is no "Expected result" section`)
    if (s.next.length === 0) errors.push(`${label}: there is no "Next" section`)
    for (const st of s.steps) {
      if (md.boldNames(st.text).length === 0) warnings.push(`${label}: step ${st.n} names no button or field in bold`)
      if (st.text.length > 330) warnings.push(`${label}: step ${st.n} is ${st.text.length} characters; keep one action per step`)
    }
    if (fm.status === 'unfinished-feature' && s.intro.length === 0) errors.push(`${label}: status is unfinished-feature, so the guide must open with a notice that says so`)
    guides.push({ file, rel, fm, parsed, folder: path.basename(path.dirname(file)) })
  }
  // the Next line must point at a guide that exists (a link target is a slug)
  for (const g of guides) {
    for (const p of g.parsed.sections.next) {
      for (const m of p.matchAll(/\]\(([^)]+)\)/g)) if (!slugs.has(m[1])) warnings.push(`${g.rel}: "Next" points at "${m[1]}", which is not a guide yet`)
    }
  }
  const chosen = onlySlugs ? guides.filter((g) => onlySlugs.includes(g.fm.slug)) : guides
  if (onlySlugs) for (const s of onlySlugs) if (!guides.some((g) => g.fm.slug === s)) errors.push(`--only: no guide with slug "${s}"`)
  return { guides: chosen, all: guides, errors, warnings }
}

async function main() {
  const only = opt('--only') ? opt('--only').split(',').map((s) => s.trim()).filter(Boolean) : null
  const draft = flag('--draft')
  const force = flag('--force')
  const { guides, all, errors, warnings } = load(only)
  for (const w of warnings) console.log('warn  ' + w)
  if (errors.length) { for (const e of errors) console.error('ERROR ' + e); console.error(`\n${errors.length} problem(s) in the sources; nothing was built.`); process.exit(1) }
  if (flag('--lint')) { console.log(`lint ok: ${all.length} guide(s), ${warnings.length} warning(s)`); return }
  // A draft has not been walked against the application, so it never reaches output/pdf or the manifest; --draft previews it into output/draft.
  const skipped = draft ? [] : guides.filter((g) => g.fm.status === 'draft')
  for (const g of skipped) console.log(`skip   ${g.fm.slug} (status: draft; preview it with --draft)`)
  guides.splice(0, guides.length, ...guides.filter((g) => draft || g.fm.status !== 'draft'))
  if (guides.length === 0 && draft) { console.log('no guides to build'); return }

  const outPdfDir = path.join(OUT, draft ? 'draft' : 'pdf')
  fs.mkdirSync(outPdfDir, { recursive: true })
  fs.mkdirSync(TMP, { recursive: true })
  const cachePath = path.join(OUT, '.build-cache.json')
  const cache = fs.existsSync(cachePath) ? JSON.parse(fs.readFileSync(cachePath, 'utf8')) : {}
  const codeHash = sha(Buffer.concat(['build.cjs', 'lib/render-html.cjs', 'lib/flow-svg.cjs', 'lib/markdown.cjs'].map((f) => fs.readFileSync(path.join(__dirname, f))).concat(fs.readFileSync(FONT))))

  const { chromium } = require(PLAYWRIGHT)
  let browser = null
  const results = []
  try {
    for (const g of guides) {
      const { fm, parsed } = g
      const moduleName = fm.module_name || MODULE_NAMES[fm.module_link] || fm.module_link
      const imgFiles = parsed.sections.steps.flatMap((s) => s.images.map((i) => resolveImage(g.file, i.src))).filter(Boolean)
      const inputHash = sha(Buffer.concat([fs.readFileSync(g.file), Buffer.from(codeHash), ...imgFiles.map((f) => fs.readFileSync(f))]))
      const pdfPath = path.join(outPdfDir, `${fm.slug}.pdf`)
      const key = (draft ? 'draft:' : '') + fm.slug
      if (!force && fs.existsSync(pdfPath) && cache[key] && cache[key].inputHash === inputHash) {
        results.push({ g, pdfPath, height: cache[key].height, built: false })
        console.log(`same   ${fm.slug} (inputs unchanged, PDF kept)`)
        continue
      }
      const { html, problems } = renderGuide(fm, parsed, { resolveImage: (src) => resolveImage(g.file, src), fontFile: FONT, moduleName, draft })
      if (problems.length) { for (const p of problems) console.error(`ERROR ${g.rel}: ${p}`); throw new Error(`${g.rel}: cannot build (${problems.length} problem(s))`) }
      const htmlPath = path.join(TMP, `${fm.slug}.html`)
      fs.writeFileSync(htmlPath, html)
      if (!browser) browser = await chromium.launch({ executablePath: CHROME, headless: true })
      const ctx = await browser.newContext({ viewport: { width: PAGE_W, height: 1000 }, deviceScaleFactor: 1 })
      const page = await ctx.newPage()
      await page.goto('file:///' + htmlPath.replace(/\\/g, '/'), { waitUntil: 'load' })
      await page.evaluate(() => document.fonts.ready)
      await page.evaluate(() => Promise.all(Array.from(document.images).map((i) => (i.complete ? null : new Promise((r) => { i.onload = i.onerror = r })))))
      await page.emulateMedia({ media: 'print' })
      const height = await page.evaluate(() => Math.ceil(document.documentElement.getBoundingClientRect().height))
      await page.pdf({ path: pdfPath, width: `${PAGE_W}px`, height: `${height + 2}px`, printBackground: true, margin: { top: 0, right: 0, bottom: 0, left: 0 }, tagged: true, outline: false })
      await ctx.close()
      cache[key] = { inputHash, height }
      results.push({ g, pdfPath, height, built: true })
      const warn = height > 2800 ? '  (long: more than about three screens; consider splitting)' : ''
      console.log(`built  ${fm.slug}  ${PAGE_W}x${height}px${warn}`)
    }
  } finally {
    if (browser) await browser.close()
  }
  fs.writeFileSync(cachePath, JSON.stringify(cache, null, 1))

  if (!draft) {
    const sorted = [...all].filter((g) => g.fm.status !== 'draft').sort((a, b) => a.fm.module_link.localeCompare(b.fm.module_link) || a.fm.slug.localeCompare(b.fm.slug))
    const orderIndex = new Map()
    const manifestGuides = []
    for (const g of sorted) {
      const pdfPath = path.join(OUT, 'pdf', `${g.fm.slug}.pdf`)
      if (!fs.existsSync(pdfPath)) continue // a guide not built yet is not in the manifest
      const k = g.fm.module_link
      const idx = (orderIndex.get(k) || 0) + 1
      orderIndex.set(k, idx)
      const sort_order = g.fm.order !== undefined && g.fm.order !== '' ? Number(g.fm.order) : g.fm.content_type === 'start_here' ? 0 : idx * 10
      manifestGuides.push({
        slug: g.fm.slug,
        title: g.fm.title,
        file: `pdf/${g.fm.slug}.pdf`,
        sha256: sha(fs.readFileSync(pdfPath)),
        module_link: g.fm.module_link,
        place_link: g.fm.place_link || null,
        content_type: g.fm.content_type,
        required_link: g.fm.required_link || null,
        summary: g.fm.summary,
        sort_order,
        status: g.fm.status,
        verified_commit: g.fm.verified_commit || null,
      })
    }
    const manifest = { generated: new Date().toISOString(), commit: `hp_erp@${git(HP_ERP)} g2gv0@${git(G2GV0)}`, guides: manifestGuides }
    fs.writeFileSync(path.join(OUT, 'manifest.json'), JSON.stringify(manifest, null, 2) + '\n')
    console.log(`manifest: ${manifestGuides.length} guide(s) -> output/manifest.json`)
  }

  if (flag('--png')) {
    const prev = path.join(OUT, 'preview')
    fs.mkdirSync(prev, { recursive: true })
    for (const r of results) {
      const outPrefix = path.join(prev, r.g.fm.slug)
      execFileSync('python', [path.join(__dirname, 'pdf_preview.py'), r.pdfPath, outPrefix], { stdio: 'inherit' })
    }
  }
}

main().catch((e) => { console.error(e.stack || e); process.exit(1) })
