/* Reads the audit screen's own endpoint as the throwaway administrator of organisation A and prints what an administrator would see for role and rights changes.
 *   node rp_audit_screen_probe.cjs <session-file.json> [http://127.0.0.1:8000]
 */
const fs = require('fs')
const S = JSON.parse(fs.readFileSync(process.argv[2], 'utf8'))
const BASE = (process.argv[3] || 'http://127.0.0.1:8000').replace(/\/$/, '')

;(async () => {
  const res = await fetch(BASE + '/api/organization/audit?event_type=rights.changed', { headers: { Authorization: 'Bearer ' + S.a_admin.token, Accept: 'application/json' } })
  const json = await res.json()
  console.log('status', res.status)
  const rows = (json.data && json.data.entries) || []
  const list = Array.isArray(rows) ? rows : []
  console.log('rights.changed rows visible to organisation A\'s administrator:', list.length)
  for (const r of list.slice(0, 12)) {
    // the endpoint now describes a rights change in words (RightsChangeText); the stored payload is unchanged
    console.log(' -', r.occurred_at, '|', r.actor_name, '|', r.detail)
  }
  const res2 = await fetch(BASE + '/api/organization/audit?event_type=rights.changed', { headers: { Authorization: 'Bearer ' + S.b_admin.token, Accept: 'application/json' } })
  const json2 = await res2.json()
  const rows2 = (json2.data && json2.data.entries) || []
  console.log('organisation B\'s administrator sees', Array.isArray(rows2) ? rows2.length : '?', 'rows (must be 0: none of them is B\'s)')
})().catch((e) => { console.error(e); process.exit(1) })
