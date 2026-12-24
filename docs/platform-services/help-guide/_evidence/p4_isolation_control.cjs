const fs = require('fs')
const S = JSON.parse(fs.readFileSync('D:/dev/hg-sessions/session.json', 'utf-8'))
const BASE = 'http://127.0.0.1:8010'
const H = (who) => ({ Authorization: 'Bearer ' + S[who].token, Accept: 'application/json' })
;(async () => {
  // CONTROL: document 283 belongs to organisation 19 (the lead's test document). demo19_admin may read it; organisation 20 may not.
  for (const [who, id, label] of [['demo19_admin', 283, 'own organisation (control)'], ['demo20_admin', 283, 'another organisation'], ['demo19_admin', 290, 'master organisation 6 guide'], ['demo20_emp1', 290, 'master organisation 6 guide']]) {
    const out = []
    for (const path of [`/api/documents/${id}`, `/api/account/documents/${id}/download`]) {
      const r = await fetch(BASE + path, { headers: H(who) })
      await r.arrayBuffer()
      out.push(`${path.replace(String(id), '<id>')} -> ${r.status}`)
    }
    const q = await fetch(BASE + '/api/documents?q=departments', { headers: H(who) })
    const j = await q.json().catch(() => ({}))
    const rows = Array.isArray(j.data) ? j.data : (j.data && (j.data.data || j.data.hits || j.data.documents)) || j.documents || j.hits || []
    console.log(`${who} reads document ${id} (${label}): ${out.join(' ; ')} | search "departments": ${q.status}, ${Array.isArray(rows) ? rows.length : '?'} rows, ids ${Array.isArray(rows) ? rows.slice(0, 6).map((x) => x.id).join(',') : ''}`)
  }
})()
