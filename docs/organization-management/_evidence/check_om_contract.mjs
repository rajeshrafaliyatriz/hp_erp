// check_om_contract.mjs: does every API call in the front-end files exist as a back-end route?
//
// usage (from anywhere):
//   node docs/organization-management/_evidence/check_om_contract.mjs <routes.json> <g2gv0-dir> [--changed] [file ...]
//
//   routes.json  output of `php artisan route:list --json` (the integrator makes it with throwaway env variables)
//   g2gv0-dir    the front-end repository
//   --changed    also scan every file git reports as modified or new in <g2gv0-dir>
//   file ...     more files, relative to <g2gv0-dir>
//
// It reads source text only. It finds `apiClient.<verb><Generic>(<literal path>` calls, turns `${...}` into a placeholder,
// drops the query string, prefixes `api`, and looks for a route with the same verb and shape.
// A call whose path is not a literal (a variable, a concatenation) is listed as "dynamic": check those by hand.
// Exit code 0 only when nothing is missing.
import { readFileSync, existsSync } from 'node:fs'
import { execFileSync } from 'node:child_process'
import { join, relative } from 'node:path'

const [routesFile, repo, ...rest] = process.argv.slice(2)
if (!routesFile || !repo) {
  console.error('usage: node check_om_contract.mjs <routes.json> <g2gv0-dir> [--changed] [file ...]')
  process.exit(2)
}
const useChanged = rest.includes('--changed')
const extra = rest.filter((a) => !a.startsWith('--'))

const routes = JSON.parse(readFileSync(routesFile, 'utf8')).map((r) => ({
  methods: String(r.method).split('|').filter((m) => m !== 'HEAD'),
  uri: String(r.uri).replace(/^\/+/, ''),
  middleware: r.middleware ?? [],
  action: r.action ?? '',
}))

const toRegex = (uri) => {
  const parts = uri.split('/').map((seg) => {
    const m = /^\{[^}?]+\?\}$/.exec(seg)
    if (m) return '(?:/[^/]+)?'
    if (/^\{[^}]+\}$/.test(seg)) return '/[^/]+'
    return '/' + seg.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')
  })
  return new RegExp('^' + parts.join('').replace(/^\//, '') + '$')
}
for (const r of routes) r.re = toRegex(r.uri)

const VERB = { get: 'GET', post: 'POST', postForm: 'POST', put: 'PUT', putForm: 'PUT', patch: 'PATCH', delete: 'DELETE', getBlob: 'GET', getFile: 'GET' }

function files() {
  const set = new Set(extra)
  if (useChanged) {
    const out = execFileSync('git', ['-C', repo, 'status', '--porcelain', '-uall'], { encoding: 'utf8' })
    for (const line of out.split(/\r?\n/)) {
      const f = line.slice(3).trim().replace(/^"|"$/g, '')
      if (/\.(ts|tsx)$/.test(f) && !/\.test\.(ts|tsx)$/.test(f)) set.add(f)
    }
  }
  return [...set].filter((f) => existsSync(join(repo, f)))
}

// find the end of a balanced <...> starting at src[i] === '<' ('=>' does not close it)
function skipGeneric(src, i) {
  let depth = 0
  for (let j = i; j < src.length; j++) {
    const c = src[j]
    if (c === '<') depth++
    else if (c === '>' && src[j - 1] !== '=') {
      depth--
      if (depth === 0) return j + 1
    }
  }
  return -1
}

// read a string literal (', " or `) at src[i]; returns {text, end} with ${...} replaced by {}
function readLiteral(src, i) {
  const q = src[i]
  if (q !== '`' && q !== "'" && q !== '"') return null
  let out = ''
  let j = i + 1
  while (j < src.length) {
    const c = src[j]
    if (c === '\\') { out += src[j + 1]; j += 2; continue }
    if (c === q) return { text: out, end: j + 1 }
    if (q === '`' && c === '$' && src[j + 1] === '{') {
      let depth = 0
      let k = j + 1
      for (; k < src.length; k++) {
        if (src[k] === '{') depth++
        else if (src[k] === '}') { depth--; if (depth === 0) break }
      }
      out += '{}'
      j = k + 1
      continue
    }
    out += c
    j++
  }
  return null
}

const callRe = /\bapiClient\s*\.\s*(getBlob|getFile|postForm|putForm|get|post|put|patch|delete)\b/g
const found = []
for (const f of files()) {
  const src = readFileSync(join(repo, f), 'utf8')
  let m
  callRe.lastIndex = 0
  while ((m = callRe.exec(src))) {
    let i = m.index + m[0].length
    while (/\s/.test(src[i])) i++
    if (src[i] === '<') {
      const e = skipGeneric(src, i)
      if (e < 0) continue
      i = e
      while (/\s/.test(src[i])) i++
    }
    if (src[i] !== '(') continue
    i++
    while (/\s/.test(src[i])) i++
    const line = src.slice(0, m.index).split('\n').length
    const lit = readLiteral(src, i)
    if (!lit) { found.push({ f, line, verb: VERB[m[1]], dynamic: true }); continue }
    // a literal followed by `+` is a concatenation: dynamic
    let k = lit.end
    while (/\s/.test(src[k])) k++
    if (src[k] === '+') { found.push({ f, line, verb: VERB[m[1]], dynamic: true }); continue }
    found.push({ f, line, verb: VERB[m[1]], path: lit.text })
  }
}

let missing = 0
const seen = new Set()
const rows = []
for (const c of found) {
  const where = `${relative('.', join(repo, c.f)).replace(/\\/g, '/')}:${c.line}`
  if (c.dynamic) { rows.push(['DYNAMIC', c.verb, '(path is not a literal)', where, '']); continue }
  const key = `${c.verb} ${c.path}`
  const clean = c.path.split('?')[0]
  const uri = ('api' + (clean.startsWith('/') ? '' : '/') + clean).replace(/\/+$/, '')
  const hit = routes.find((r) => r.methods.includes(c.verb) && r.re.test(uri))
  if (hit) {
    if (!seen.has(key)) rows.push(['ok', c.verb, c.path, where, hit.middleware.filter((x) => /RequireProfile|RequireApiToken|profile|api\.token|auth|throttle/.test(x)).map((x) => x.replace(/^App\\Http\\Middleware\\/, '')).join(',')])
  } else {
    missing++
    rows.push(['MISSING', c.verb, c.path, where, ''])
  }
  seen.add(key)
}
for (const r of rows) console.log(r[0].padEnd(8), r[1].padEnd(6), r[2], '  <-', r[3], r[4] ? `  [${r[4]}]` : '')
console.log(`\n${found.length} call(s) in ${files().length} file(s): ${rows.filter((r) => r[0] === 'ok').length} matched, ${missing} missing, ${rows.filter((r) => r[0] === 'DYNAMIC').length} dynamic (check by hand)`)
process.exit(missing ? 1 : 0)
