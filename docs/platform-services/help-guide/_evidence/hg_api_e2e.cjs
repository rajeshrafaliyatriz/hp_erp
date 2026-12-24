// Lead's API-level end-to-end run of the Help Guide on dev, as SYNTHETIC demo people (21 Dec 2026).
// Test master = organisation 19: the backend on :8010 is started with HELP_GUIDES_MASTER_SUB_INSTITUTE_ID=19, so organisation 20 is "another organisation".
// Tokens come from D:/dev/hg-sessions/session.json (minted by hg_mint_sessions.php) and are never printed.
//   node Docs/platform-services/help-guide/_evidence/hg_api_e2e.cjs <a-pdf-file>
const fs = require('fs')
const S = JSON.parse(fs.readFileSync('D:/dev/hg-sessions/session.json', 'utf-8'))
const BASE = process.env.HG_API_BASE || 'http://127.0.0.1:8010' // a second backend started with HELP_GUIDES_MASTER_SUB_INSTITUTE_ID=19 can run on another port, e.g. HG_API_BASE=http://127.0.0.1:8011
const H = (who) => ({ Authorization: 'Bearer ' + S[who].token, Accept: 'application/json' })
const out = []
const rec = (name, ok, extra = '') => { out.push({ name, ok, extra }); console.log((ok ? 'PASS ' : 'FAIL ') + name + (extra ? '  ' + extra : '')) }
async function J(who, method, path, body) {
  const r = await fetch(BASE + path, { method, headers: { ...H(who), ...(body ? { 'Content-Type': 'application/json' } : {}) }, body: body ? JSON.stringify(body) : undefined })
  let j = null; try { j = await r.json() } catch {}
  return { status: r.status, json: j }
}
async function upload(who, file, fields) {
  const fd = new FormData()
  fd.append('document', new Blob([fs.readFileSync(file)], { type: 'application/pdf' }), 'E2E Probe Guide.pdf')
  for (const [k, v] of Object.entries(fields)) fd.append(k, v)
  const r = await fetch(BASE + '/api/account/documents', { method: 'POST', headers: H(who), body: fd })
  let j = null; try { j = await r.json() } catch {}
  return { status: r.status, json: j }
}
;(async () => {
  const pdf = process.argv[2]
  if (!pdf || !fs.existsSync(pdf)) throw new Error('usage: node hg_api_e2e.cjs <pdf>')
  const fields = { help_module_link: '/module/task-management', help_content_type: 'task', help_summary: 'E2E probe: how to do a thing', help_status: 'published', visibility: 'organization' }

  let r = await upload('demo19_emp1', pdf, fields)
  rec('employee upload with a Help placement is refused', r.status === 403, `status=${r.status}`)

  r = await upload('demo19_admin', pdf, fields)
  rec('master admin uploads a guide with a placement', r.status === 200 || r.status === 201, `status=${r.status} entry=${r.json && r.json.data && r.json.data.help_entry_id}`)
  const entryId = r.json && r.json.data && r.json.data.help_entry_id
  const docId = r.json && r.json.data && r.json.data.id
  if (!entryId) { console.log('no entry id; body=', JSON.stringify(r.json).slice(0, 300)); process.exit(1) }

  await new Promise((res) => setTimeout(res, 8000)) // the pipeline job runs after an upload; rule 3 hides the guide while it runs
  for (const who of ['demo19_admin', 'demo19_emp1', 'demo20_admin', 'demo20_emp1']) {
    const l = await J(who, 'GET', '/api/platform/help-guides?path=/module/task-management/my-tasks')
    const d = l.json && l.json.data
    const mine = d && (d.entries || []).filter((e) => e.id === entryId)
    rec(`${who} sees the platform guide`, !!(mine && mine.length === 1), `entries=${d ? d.entries.length : 'n/a'} match=${mine && mine[0] ? mine[0].match : '-'} title=${mine && mine[0] ? mine[0].title : '-'}`)
    const mod = d && (d.modules || []).find((m) => m.link === '/module/task-management')
    rec(`${who} sees count 1 on Task Management`, !!(mod && mod.count === 1), `count=${mod ? mod.count : 'n/a'}`)
  }

  for (const who of ['demo19_emp1', 'demo20_emp1']) {
    const f = await fetch(BASE + `/api/platform/help-guides/${entryId}/file`, { headers: H(who) })
    const buf = Buffer.from(await f.arrayBuffer())
    rec(`${who} opens the PDF through the entry`, f.status === 200 && buf.slice(0, 4).toString() === '%PDF', `status=${f.status} bytes=${buf.length} type=${f.headers.get('content-type')}`)
  }

  const leak = await fetch(BASE + `/api/account/documents/${docId}/download`, { headers: H('demo20_emp1') })
  rec('org 20 cannot download the master document through the Document Library', leak.status === 404 || leak.status === 403, `status=${leak.status}`)
  const leak2 = await J('demo20_admin', 'GET', `/api/documents/${docId}`)
  rec('org 20 admin cannot read the document record', leak2.status === 404 || leak2.status === 403, `status=${leak2.status}`)
  const leak3 = await J('demo20_admin', 'GET', '/api/documents?q=E2E')
  const rows = (leak3.json && (leak3.json.data || leak3.json.documents)) || []
  rec('org 20 Document Library search does not list it', leak3.status === 200 && Array.isArray(rows) ? !rows.some((x) => x.id === docId) : leak3.status !== 200 ? false : true, `status=${leak3.status} rows=${Array.isArray(rows) ? rows.length : 'n/a'}`)

  let u = await J('demo19_admin', 'PUT', `/api/platform/help-guides/entries/${entryId}`, { status: 'draft' })
  rec('admin sets the entry to draft', u.status === 200, `status=${u.status}`)
  let l = await J('demo20_emp1', 'GET', '/api/platform/help-guides')
  rec('a draft is hidden from another organisation', !(l.json.data.entries || []).some((e) => e.id === entryId))
  const f2 = await fetch(BASE + `/api/platform/help-guides/${entryId}/file`, { headers: H('demo20_emp1') })
  rec('a draft file is a 404 for another organisation', f2.status === 404, `status=${f2.status}`)
  u = await J('demo19_admin', 'PUT', `/api/platform/help-guides/entries/${entryId}`, { status: 'published' })
  rec('admin publishes again', u.status === 200, `status=${u.status}`)

  for (const q of ['profile', 'organisation', 'is']) {
    l = await J('demo20_emp1', 'GET', '/api/platform/help-guides?q=' + encodeURIComponent(q))
    rec(`search "${q}" runs on MariaDB without error`, l.status === 200, `status=${l.status} entries=${l.json && l.json.data ? l.json.data.entries.length : 'n/a'}`)
  }
  l = await J('demo20_emp1', 'GET', '/api/platform/help-guides?q=zzzqqqnothing')
  rec('a search with no hit returns zero entries', l.status === 200 && l.json.data.entries.length === 0)

  const w = await J('demo20_emp1', 'POST', '/api/platform/help-guides/entries', { document_id: docId, module_link: '/module/lms', content_type: 'task' })
  rec('an employee cannot create an entry', w.status === 403, `status=${w.status}`)
  const w2 = await J('demo20_admin', 'POST', '/api/platform/help-guides/entries', { document_id: docId, module_link: '/module/lms', content_type: 'task' })
  rec("another organisation's admin cannot place the master organisation's document", w2.status >= 400 && w2.status < 500, `status=${w2.status}`)

  const ev = await J('demo20_emp1', 'POST', '/api/platform/help-guides/events', { kind: 'helpful_yes', entry_id: entryId })
  rec('a "was this useful" vote is recorded', ev.status === 200 || ev.status === 201, `status=${ev.status}`)
  const ins = await J('demo19_admin', 'GET', '/api/platform/help-guides/insights')
  rec('insights for the author', ins.status === 200, `status=${ins.status}`)
  const ins2 = await J('demo20_emp1', 'GET', '/api/platform/help-guides/insights')
  rec('insights refused for an employee', ins2.status === 403, `status=${ins2.status}`)

  console.log(`\n${out.filter((x) => x.ok).length}/${out.length} passed; entry=${entryId} doc=${docId}`)
  fs.writeFileSync('D:/dev/hg-sessions/api_e2e_state.json', JSON.stringify({ entryId, docId }))
  if (process.argv.includes('--cleanup')) {
    // remove what this run created, through the product's own endpoints: the placement first, then the document (it goes to the Bin for 30 days)
    const d1 = await J('demo19_admin', 'DELETE', `/api/platform/help-guides/entries/${entryId}`)
    const d2 = await J('demo19_admin', 'DELETE', `/api/account/documents/${docId}`)
    rec('cleanup: the entry and the document of this run are removed', d1.status < 300 && d2.status < 300, `entry=${d1.status} document=${d2.status}`)
  }
})().catch((e) => { console.error('RUN ERROR', e.message); process.exit(1) })
