/* One guide (front matter + parsed body) to one self-contained HTML page, 794 px wide (the width of an A4 page at 96 dpi), as tall as its content.
 * The house style takes its colours, radii and type from g2gv0/app/globals.css (light theme): foreground hsl(222 47% 11%), muted hsl(215 20% 45%),
 * primary hsl(221 83% 53%), brand navy #071943, Geist. No gradients, glows, emoji or tracked upper-case labels. */

const path = require('path')
const { pathToFileURL } = require('url')
const { inline, esc } = require('./markdown.cjs')
const { flowSvg } = require('./flow-svg.cjs')

const PAGE_W = 794
const SIDE = 36
const CONTENT_W = PAGE_W - 2 * SIDE // 722
const STEP_INDENT = 38
const SHOT_DSF = 2 // the walkthrough takes every screenshot at device scale factor 2: the CSS size of a shot is its pixel width / 2

const TYPE_LABEL = { start_here: 'Start here', task: 'How to', reference: 'Reference' }

const CSS = (fontUrl) => `
@font-face { font-family: 'Geist'; src: url('${fontUrl}') format('truetype'); font-weight: 100 900; font-style: normal; }
:root {
  --foreground: hsl(222 47% 11%);
  --muted: hsl(215 20% 40%);
  --surface: hsl(0 0% 100%);
  --surface-muted: hsl(210 20% 96%);
  --divider: hsl(214 32% 86%);
  --outline: hsl(214 32% 70%);
  --primary: hsl(221 83% 53%);
  --primary-ink: hsl(221 83% 35%);
  --primary-tint: hsl(221 83% 96%);
  --navy: #071943;
  --success-tint: hsl(142 55% 94%);
  --success-ink: hsl(142 64% 20%);
  --success-edge: hsl(142 45% 70%);
  --warning-tint: hsl(38 92% 93%);
  --warning-ink: hsl(30 80% 22%);
  --warning-edge: hsl(38 80% 62%);
  --radius: 8px;
}
* { box-sizing: border-box; margin: 0; padding: 0; }
html { width: ${PAGE_W}px; background: var(--surface); }
body { width: ${PAGE_W}px; font-family: 'Geist', 'Segoe UI', Arial, sans-serif; font-size: 14.5px; line-height: 1.5; color: var(--foreground); background: var(--surface); -webkit-font-smoothing: antialiased; }
.bar { background: var(--navy); color: #fff; padding: 22px ${SIDE}px 20px; }
.bar .crumb { font-size: 12px; color: hsl(214 40% 82%); font-weight: 500; }
.bar h1 { font-size: 26px; line-height: 1.2; font-weight: 650; margin-top: 6px; letter-spacing: -0.01em; }
.bar .sum { font-size: 14.5px; color: hsl(214 40% 90%); margin-top: 6px; max-width: 620px; }
.bar .meta { display: flex; gap: 8px; flex-wrap: wrap; margin-top: 12px; font-size: 12px; }
.bar .chip { border: 1px solid hsl(221 40% 40%); border-radius: 999px; padding: 1px 10px; color: hsl(214 40% 92%); }
.bar .chip.warn { background: var(--warning-tint); color: var(--warning-ink); border-color: var(--warning-edge); font-weight: 600; }
.body { padding: 20px ${SIDE}px 8px; }
h2 { font-size: 16px; line-height: 1.3; font-weight: 650; margin: 0 0 8px; }
.notice { background: var(--warning-tint); border: 1px solid var(--warning-edge); color: var(--warning-ink); border-radius: var(--radius); padding: 10px 14px; margin-bottom: 16px; }
.top { display: grid; gap: 28px; margin-bottom: 18px; }
.top.two { grid-template-columns: 1fr 1fr; }
.top ul { list-style: none; }
.top li { padding: 3px 0 3px 14px; position: relative; }
.top li::before { content: ''; position: absolute; left: 0; top: 12px; width: 5px; height: 5px; border-radius: 50%; background: var(--outline); }
.ex { width: 100%; border-collapse: collapse; }
.ex td { padding: 4px 0; vertical-align: top; border-bottom: 1px solid var(--divider); }
.ex tr:last-child td { border-bottom: 0; }
.ex td.k { width: 52%; padding-right: 10px; white-space: nowrap; }
.req { color: var(--muted); font-size: 11.5px; margin-left: 4px; font-weight: 500; }
.flowwrap { margin: 2px 0 20px; padding: 16px 18px 14px; border: 1px solid var(--divider); border-radius: var(--radius); background: var(--surface-muted); }
.flowwrap h2 { margin-bottom: 10px; }
svg.flow { display: block; width: 100%; height: auto; }
.fl-box { fill: var(--surface); stroke: var(--outline); stroke-width: 1.2; }
.fl-label { font-family: 'Geist', sans-serif; font-size: 13px; font-weight: 520; fill: var(--foreground); }
.fl-badge { fill: var(--primary); }
.fl-num { font-family: 'Geist', sans-serif; font-size: 11px; font-weight: 650; fill: #fff; }
.fl-line { stroke: var(--muted); stroke-width: 1.4; fill: none; }
.fl-head { stroke: var(--muted); stroke-width: 1.4; fill: none; stroke-linecap: round; stroke-linejoin: round; }
.steps { list-style: none; margin: 0 0 6px; }
.step { position: relative; padding: 0 0 14px ${STEP_INDENT}px; min-height: 40px; }
.step .n { position: absolute; left: 0; top: 0; width: 26px; height: 26px; border-radius: 50%; background: var(--primary); color: #fff; font-weight: 650; font-size: 13px; line-height: 26px; text-align: center; }
.step:not(:last-child)::before { content: ''; position: absolute; left: 12px; top: 30px; bottom: 3px; width: 1px; background: var(--divider); }
.step .t { padding-top: 2px; }
.step .note { margin-top: 6px; background: var(--primary-tint); border-left: 3px solid var(--primary); border-radius: 0 6px 6px 0; padding: 6px 10px; font-size: 13.5px; color: var(--foreground); }
figure { margin-top: 8px; }
figure img { display: block; border: 1px solid var(--divider); border-radius: 8px; max-width: ${CONTENT_W - STEP_INDENT}px; height: auto; }
figcaption { margin-top: 4px; font-size: 11.5px; color: var(--muted); }
.missing { display: flex; align-items: center; justify-content: center; height: 120px; border: 1px dashed var(--outline); border-radius: 8px; color: var(--muted); font-size: 12px; }
strong.ui { font-weight: 650; color: var(--foreground); }
.val { background: var(--surface-muted); border: 1px solid var(--divider); border-radius: 4px; padding: 0 5px; font-weight: 500; }
.ref { color: var(--primary-ink); font-weight: 550; }
.see { margin: 4px 0 14px; color: var(--foreground); }
.result { background: var(--success-tint); border: 1px solid var(--success-edge); color: var(--success-ink); border-radius: var(--radius); padding: 10px 14px; margin: 6px 0 12px; }
.result .lab { font-weight: 650; }
.result .val, .result strong.ui { color: inherit; }
.next { border: 1px solid var(--divider); border-radius: var(--radius); padding: 10px 14px; display: flex; gap: 10px; align-items: baseline; }
.next .lab { font-weight: 650; color: var(--primary-ink); }
footer { margin-top: 18px; padding: 10px ${SIDE}px 14px; border-top: 1px solid var(--divider); font-size: 11px; color: var(--muted); display: flex; justify-content: space-between; gap: 12px; }
`

function pngSize(file) {
  const fs = require('fs')
  const b = fs.readFileSync(file)
  if (b.length < 24 || b.toString('ascii', 1, 4) !== 'PNG') throw new Error(`${file} is not a PNG`)
  return { w: b.readUInt32BE(16), h: b.readUInt32BE(20) }
}

function fmtDate(iso) {
  const [y, m, d] = iso.split('-').map(Number)
  const months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec']
  return `${d} ${months[m - 1]} ${y}`
}

/** Returns { html, problems }. `resolveImage(src)` returns an absolute file path or null; `opts.draft` draws a labelled box for a missing screenshot instead of failing. */
function renderGuide(fm, parsed, { resolveImage, fontFile, moduleName, draft = false }) {
  const problems = []
  const s = parsed.sections
  const status = fm.status
  const roles = Array.isArray(fm.roles) ? fm.roles.join(', ') : fm.roles

  const chips = [`<span class="chip">${esc(TYPE_LABEL[fm.content_type] || fm.content_type)}</span>`, `<span class="chip">For: ${esc(roles)}</span>`]
  if (status === 'unfinished-feature') chips.push('<span class="chip warn">Unfinished feature</span>')
  if (status === 'draft') chips.push('<span class="chip warn">Draft</span>')

  const intro = s.intro.length ? `<div class="notice">${s.intro.map((p) => inline(p)).join('<br>')}</div>` : ''
  if (status === 'unfinished-feature' && !s.intro.length) problems.push('status is unfinished-feature but the guide has no opening notice that says so')

  const before = s.before.length ? `<div><h2>Before you start</h2><ul>${s.before.map((b) => `<li>${inline(b)}</li>`).join('')}</ul></div>` : ''
  const example = s.example.length
    ? `<div><h2>Example values</h2><table class="ex">${s.example
        .map((e) =>
          e.label
            ? `<tr><td class="k"><strong class="ui">${esc(e.label)}</strong>${e.required ? '<span class="req">required</span>' : ''}</td><td>${inline(e.text)}</td></tr>`
            : `<tr><td colspan="2">${inline(e.text)}</td></tr>`,
        )
        .join('')}</table></div>`
    : ''
  const topCols = [before, example].filter(Boolean)
  const top = topCols.length ? `<section class="top ${topCols.length === 2 ? 'two' : ''}">${topCols.join('')}</section>` : ''

  const flow = `<section class="flowwrap"><h2>The process at a glance</h2>${flowSvg(fm.flow, CONTENT_W - 38)}</section>`

  const steps = s.steps
    .map((st) => {
      const imgs = st.images
        .map((im) => {
          const file = resolveImage(im.src)
          if (!file) {
            if (!draft) problems.push(`step ${st.n}: screenshot not found: ${im.src}`)
            return `<figure><div class="missing">screenshot not taken yet: ${esc(im.src)}</div></figure>`
          }
          const { w } = pngSize(file)
          const cssW = Math.min(Math.round(w / SHOT_DSF), CONTENT_W - STEP_INDENT)
          return `<figure><img src="${pathToFileURL(file).href}" width="${cssW}" alt="${esc(im.alt)}">${im.alt ? `<figcaption>${esc(im.alt)}</figcaption>` : ''}</figure>`
        })
        .join('')
      const notes = st.notes.map((n) => `<div class="note">${inline(n)}</div>`).join('')
      return `<li class="step"><span class="n">${st.n}</span><div class="t">${inline(st.text)}</div>${imgs}${notes}</li>`
    })
    .join('')

  const see = s.see.length ? `<p class="see"><strong>What you will see.</strong> ${s.see.map(inline).join(' ')}</p>` : ''
  const result = s.result.length ? `<div class="result"><span class="lab">Expected result.</span> ${s.result.map(inline).join(' ')}</div>` : ''
  const nextHtml = s.next.length ? `<div class="next"><span class="lab">Next</span><span>${inline(s.next.join(' '))}</span></div>` : ''

  const checked = fm.verified && fm.verified_commit ? `Checked on ${esc(fmtDate(fm.verified))} against ${esc(fm.verified_commit)}` : 'Draft: not yet checked against the application'
  const footer = `<footer><span>${checked}</span><span>${esc(moduleName)} &middot; ${esc(fm.slug)}</span></footer>`

  const html = `<!doctype html><html lang="en"><head><meta charset="utf-8"><title>${esc(fm.title)}</title><meta name="description" content="${esc(fm.summary)}"><style>${CSS(pathToFileURL(fontFile).href)}</style></head><body>
<header class="bar"><div class="crumb">${esc(moduleName)}</div><h1>${esc(fm.title)}</h1><p class="sum">${esc(fm.summary)}</p><div class="meta">${chips.join('')}</div></header>
<main class="body">${intro}${top}${flow}<h2>Steps</h2><ol class="steps">${steps}</ol>${see}${result}${nextHtml}</main>${footer}
</body></html>`
  return { html, problems }
}

module.exports = { renderGuide, PAGE_W, CONTENT_W, TYPE_LABEL }
