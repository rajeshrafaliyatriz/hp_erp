/* The restricted markdown a guide may use. Anything outside it is reported, not guessed at.
 *
 *   intro paragraph(s) before the first heading   (use it for the "not built yet" notice)
 *   ## Before you start        bullets
 *   ## Example values          bullets:  - **Field name** (required): `value to type`
 *   ## Steps                   numbered list, one action each; a step may carry indented  ![caption](shots/<slug>/01-name.png)  and  > note
 *   ## What you will see       one short paragraph (optional)
 *   ## Expected result         one short paragraph
 *   ## Next                    one line:  [Guide title](slug)  or plain text
 *
 * Inline:  **bold** = a name exactly as written on the screen (the replay checks it)   `code` = a value to type or pick   *italic*   [text](target)
 */

const SECTION_ALIASES = {
  'before you start': 'before',
  'example values': 'example',
  steps: 'steps',
  'what you will see': 'see',
  'expected result': 'result',
  next: 'next',
}

const esc = (s) => s.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;')

/** Inline markdown to HTML. Bold gets class "ui" (a screen name), backticks get class "val" (a typed value). */
function inline(text) {
  let h = esc(text)
  h = h.replace(/`([^`]+)`/g, '<span class="val">$1</span>')
  h = h.replace(/\*\*([^*]+)\*\*/g, '<strong class="ui">$1</strong>')
  h = h.replace(/(^|[^*])\*([^*\s][^*]*)\*/g, '$1<em>$2</em>')
  h = h.replace(/\[([^\]]+)\]\(([^)]+)\)/g, '<span class="ref">$1</span>')
  return h
}

/** The bold names in a text (unescaped), in order. */
function boldNames(text) {
  const out = []
  const re = /\*\*([^*]+)\*\*/g
  let m
  while ((m = re.exec(text))) out.push(m[1].trim())
  return out
}

/** Plain text of an inline string (for the manifest and for the lint). */
function plain(text) {
  return text.replace(/`([^`]+)`/g, '$1').replace(/\*\*([^*]+)\*\*/g, '$1').replace(/\*([^*]+)\*/g, '$1').replace(/\[([^\]]+)\]\(([^)]+)\)/g, '$1')
}

function parseBody(body, bodyStartLine = 1, file = '') {
  const errors = []
  const sections = { intro: [], before: [], example: [], steps: [], see: [], result: [], next: [] }
  const seen = new Set()
  const lines = body.replace(/\r\n/g, '\n').split('\n')
  let current = 'intro'
  let step = null
  const here = (i) => `${file}:${bodyStartLine + i}`

  for (let i = 0; i < lines.length; i++) {
    const raw = lines[i]
    const line = raw.replace(/\s+$/, '')
    if (!line.trim()) continue

    const h = line.match(/^(#{1,6})\s+(.*)$/)
    if (h) {
      if (h[1] !== '##') { errors.push(`${here(i)}: only "##" headings are allowed (found "${h[1]}")`); continue }
      const key = SECTION_ALIASES[h[2].trim().toLowerCase()]
      if (!key) { errors.push(`${here(i)}: unknown section "${h[2].trim()}". Allowed: ${Object.keys(SECTION_ALIASES).join(', ')}`); current = null; continue }
      if (seen.has(key)) errors.push(`${here(i)}: section "${h[2].trim()}" appears twice`)
      seen.add(key)
      current = key
      step = null
      continue
    }
    if (current === null) continue

    if (current === 'steps') {
      const n = line.match(/^(\d+)\.\s+(.*)$/)
      if (n) {
        step = { n: Number(n[1]), text: n[2].trim(), images: [], notes: [], line: bodyStartLine + i }
        sections.steps.push(step)
        continue
      }
      if (!step) { errors.push(`${here(i)}: text before the first numbered step: "${line.trim().slice(0, 50)}"`); continue }
      const t = line.trim()
      const img = t.match(/^!\[([^\]]*)\]\(([^)]+)\)$/)
      if (img) { step.images.push({ alt: img[1].trim(), src: img[2].trim() }); continue }
      const note = t.match(/^>\s*(.*)$/)
      if (note) { step.notes.push(note[1].trim()); continue }
      if (/^[-*]\s/.test(t)) { errors.push(`${here(i)}: a bullet inside a step; split it into its own step`); continue }
      step.text += ' ' + t
      continue
    }

    const t = line.trim()
    if (current === 'before') {
      const b = t.match(/^[-*]\s+(.*)$/)
      if (!b) { errors.push(`${here(i)}: "Before you start" holds bullets only`); continue }
      sections.before.push(b[1].trim())
      continue
    }
    if (current === 'example') {
      const b = t.match(/^[-*]\s+(.*)$/)
      if (!b) { errors.push(`${here(i)}: "Example values" holds bullets only`); continue }
      const f = b[1].match(/^\*\*([^*]+)\*\*(\s*\(required\))?\s*:\s*(.*)$/)
      if (f) sections.example.push({ label: f[1].trim(), required: Boolean(f[2]), text: f[3].trim() })
      else sections.example.push({ label: null, required: false, text: b[1].trim() })
      continue
    }
    // intro, see, result, next: paragraphs (a "> " line in the intro is a notice)
    sections[current].push(t.replace(/^>\s*/, ''))
  }
  return { sections, errors }
}

module.exports = { parseBody, inline, boldNames, plain, esc }
