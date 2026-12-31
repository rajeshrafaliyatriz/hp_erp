// Real HTTP as the person behind Door 1: the routes the server keeps open and one it closes. Prints status, code and counts only (never a token).
import fs from 'node:fs'

const seed = JSON.parse(fs.readFileSync(process.argv[2], 'utf8'))
const token = seed.leaver.token
const base = 'http://127.0.0.1:8012'

async function call(path) {
  const r = await fetch(base + path, { headers: { Authorization: `Bearer ${token}`, Accept: 'application/json' } })
  let body = null
  try {
    body = await r.json()
  } catch {}
  return { status: r.status, code: body?.code ?? '-', message: String(body?.message ?? '').slice(0, 70), body }
}

const list = await call('/api/account/documents')
const rows = Array.isArray(list.body?.data) ? list.body.data : Array.isArray(list.body?.data?.documents) ? list.body.data.documents : null
console.log('GET /api/account/documents ->', list.status, 'code', list.code, 'rows', rows ? rows.length : 'unknown shape', rows && rows[0] ? 'keys: ' + Object.keys(rows[0]).join(',') : '')
const first = rows && rows[0] ? rows[0].id : null
if (first) {
  const r = await fetch(`${base}/api/account/documents/${first}/download`, { headers: { Authorization: `Bearer ${token}` } })
  console.log(`GET /api/account/documents/{id}/download ->`, r.status, r.headers.get('content-type'), 'bytes', (await r.arrayBuffer()).byteLength)
}
for (const path of ['/api/documents', '/api/my-hr/summary', '/api/account/me']) {
  const r = await call(path)
  console.log(`GET ${path} ->`, r.status, 'code', r.code)
}
