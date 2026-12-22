/* F2: what /api/audit/facets answers for each test person (status and can_export only; tokens are read from the session file and never printed). */
const fs = require('fs')
const session = JSON.parse(fs.readFileSync(process.env.F2_SESSION || 'C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/c7689b02-6bcc-4fb8-9952-8a1e780073e0/scratchpad/au_session.json', 'utf8'))
;(async () => {
  for (const who of ['a_admin', 'a_auditor', 'a_hr', 'a_employee', 'a_viewer']) {
    const r = await fetch('http://127.0.0.1:8020/api/audit/facets', { headers: { Accept: 'application/json', Authorization: 'Bearer ' + session[who].token } })
    const j = await r.json().catch(() => ({}))
    console.log(who.padEnd(10), 'HTTP', r.status, 'can_export =', j && j.data ? j.data.can_export : '(no data)')
  }
})()
