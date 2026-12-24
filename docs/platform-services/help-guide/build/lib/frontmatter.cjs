/* Front matter reader for a guide source file. A deliberately small subset of YAML (no dependency is installed):
 *   key: value            (a plain or "quoted" string; an empty value is the empty string)
 *   key:                  followed by "  - item" lines, or  key: [a, b, c]   (a list of strings)
 * Anything else is an error, so a typo cannot silently drop a field. */

const REQUIRED = ['slug', 'title', 'module_link', 'content_type', 'summary', 'status', 'roles', 'flow', 'verified', 'verified_commit']
const CONTENT_TYPES = ['start_here', 'task', 'reference']
const STATUSES = ['published', 'draft', 'unfinished-feature']
const KNOWN = [...REQUIRED, 'place_link', 'required_link', 'module_name', 'order']

function unquote(v) {
  const t = v.trim()
  if ((t.startsWith('"') && t.endsWith('"') && t.length >= 2) || (t.startsWith("'") && t.endsWith("'") && t.length >= 2)) return t.slice(1, -1)
  return t
}

/** Split "---\n...\n---\nbody" into { data, body, bodyStartLine }. */
function parse(text, file = '') {
  const src = text.replace(/^﻿/, '').replace(/\r\n/g, '\n')
  if (!src.startsWith('---\n')) throw new Error(`${file}: the file must start with a front matter block (---)`)
  const end = src.indexOf('\n---', 4)
  if (end < 0) throw new Error(`${file}: the front matter block is not closed (---)`)
  const head = src.slice(4, end)
  let body = src.slice(end + 4)
  if (body.startsWith('\n')) body = body.slice(1)
  const bodyStartLine = src.slice(0, end + 4).split('\n').length + 1
  const data = {}
  const lines = head.split('\n')
  let listKey = null
  for (let i = 0; i < lines.length; i++) {
    const raw = lines[i]
    if (!raw.trim() || raw.trim().startsWith('#')) continue
    const item = raw.match(/^\s+-\s+(.*)$/)
    if (item) {
      if (!listKey) throw new Error(`${file}: front matter line ${i + 1}: a list item with no key above it`)
      data[listKey].push(unquote(item[1]))
      continue
    }
    const kv = raw.match(/^([a-z_]+):\s*(.*)$/)
    if (!kv) throw new Error(`${file}: front matter line ${i + 1} is not "key: value": ${raw}`)
    const [, key, rest] = kv
    if (!KNOWN.includes(key)) throw new Error(`${file}: unknown front matter key "${key}"`)
    if (key in data) throw new Error(`${file}: front matter key "${key}" appears twice`)
    listKey = null
    if (rest.trim() === '') {
      if (key === 'flow' || key === 'roles') { data[key] = []; listKey = key } else data[key] = ''
    } else if (rest.trim().startsWith('[') && rest.trim().endsWith(']')) {
      data[key] = rest.trim().slice(1, -1).split(',').map((s) => unquote(s)).filter(Boolean)
    } else {
      data[key] = unquote(rest)
    }
  }
  return { data, body, bodyStartLine }
}

/** Return a list of problems with a guide's front matter (empty = fine). */
function validate(data, file = '') {
  const errs = []
  // A draft has not been walked yet, so it carries no verification; every other status must.
  const needsVerification = data.status !== 'draft'
  for (const k of REQUIRED) {
    if (!needsVerification && (k === 'verified' || k === 'verified_commit')) continue
    const v = data[k]
    if (v === undefined || (Array.isArray(v) ? v.length === 0 : String(v).trim() === '')) errs.push(`${file}: front matter "${k}" is missing or empty`)
  }
  if (data.slug && !/^[a-z0-9]+(-[a-z0-9]+)*$/.test(data.slug)) errs.push(`${file}: slug "${data.slug}" must be lower-case words joined by hyphens`)
  if (data.content_type && !CONTENT_TYPES.includes(data.content_type)) errs.push(`${file}: content_type "${data.content_type}" is not one of ${CONTENT_TYPES.join('|')}`)
  if (data.status && !STATUSES.includes(data.status)) errs.push(`${file}: status "${data.status}" is not one of ${STATUSES.join('|')}`)
  if (data.summary && data.summary.length > 140) errs.push(`${file}: summary is ${data.summary.length} characters; the limit is 140`)
  if (Array.isArray(data.flow)) {
    if (data.flow.length < 3 || data.flow.length > 8) errs.push(`${file}: flow has ${data.flow.length} items; it needs 3 to 8`)
    for (const f of data.flow) if (f.length > 30) errs.push(`${file}: flow item "${f}" is ${f.length} characters; keep each under 30 so it fits its box`)
  }
  if (data.module_link && !data.module_link.startsWith('/')) errs.push(`${file}: module_link must be a path starting with /`)
  if (data.place_link && !data.place_link.startsWith('/')) errs.push(`${file}: place_link must be empty or a path starting with /`)
  if (data.verified && !/^\d{4}-\d{2}-\d{2}$/.test(data.verified)) errs.push(`${file}: verified must be YYYY-MM-DD`)
  if (data.verified_commit && !/^hp_erp@[0-9a-f]{7,12} g2gv0@[0-9a-f]{7,12}$/.test(data.verified_commit)) errs.push(`${file}: verified_commit must look like "hp_erp@abcdef0 g2gv0@1234567"`)
  return errs
}

module.exports = { parse, validate, REQUIRED, CONTENT_TYPES, STATUSES }
