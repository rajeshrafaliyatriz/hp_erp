// Lead's API check that "an update in the Document Library shows up in Help" (21 Dec 2026), as SYNTHETIC demo people on dev.
//   node Docs/platform-services/help-guide/_evidence/hg_api_version.cjs <entry-id> <pdf-with-different-content> <file-name-to-send>
// Uploads a NEW VERSION of the entry's document through the Document Library endpoint (as its owner, an administrator of the master test organisation),
// then reads the Help list and the file as another organisation's employee and compares version, title and bytes. Tokens are never printed.
const fs = require('fs')
const crypto = require('crypto')
const S = JSON.parse(fs.readFileSync('D:/dev/hg-sessions/session.json', 'utf-8'))
const BASE = 'http://127.0.0.1:8010'
const H = (who) => ({ Authorization: 'Bearer ' + S[who].token, Accept: 'application/json' })
const sha = (b) => crypto.createHash('sha256').update(b).digest('hex').slice(0, 12)
async function list(who) {
  const r = await fetch(BASE + '/api/platform/help-guides', { headers: H(who) })
  return (await r.json()).data.entries
}
async function file(who, id) {
  const r = await fetch(BASE + `/api/platform/help-guides/${id}/file`, { headers: H(who) })
  return { status: r.status, bytes: Buffer.from(await r.arrayBuffer()) }
}
;(async () => {
  const [entryId, pdf, sendName] = [Number(process.argv[2]), process.argv[3], process.argv[4]]
  const before = (await list('demo20_emp1')).find((e) => e.id === entryId)
  const f0 = await file('demo20_emp1', entryId)
  console.log('before: version', before.version, 'title', JSON.stringify(before.title), 'bytes', f0.bytes.length, 'sha', sha(f0.bytes), 'document_id', before.document_id)

  const fd = new FormData()
  fd.append('document', new Blob([fs.readFileSync(pdf)], { type: 'application/pdf' }), sendName)
  fd.append('change_note', 'lead test: new version')
  const r = await fetch(BASE + `/api/account/documents/${before.document_id}/versions`, { method: 'POST', headers: H('demo19_admin'), body: fd })
  console.log('new version upload status:', r.status)

  await new Promise((res) => setTimeout(res, 8000))
  const after = (await list('demo20_emp1')).find((e) => e.id === entryId)
  const f1 = await file('demo20_emp1', entryId)
  console.log('after : version', after && after.version, 'title', after && JSON.stringify(after.title), 'bytes', f1.bytes.length, 'sha', sha(f1.bytes))
  console.log('RESULT: new version visible to another organisation:', !!after && after.version === before.version + 1 && sha(f1.bytes) !== sha(f0.bytes))
  console.log('RESULT: title unchanged:', !!after && after.title === before.title)
})().catch((e) => { console.error('RUN ERROR', e.message); process.exit(1) })
