/* Admin (HR) in a real browser: the new guest's Access details, "Make new details" (the OLD passcode must stop at once, the new one must work) and "Switch off" (nothing works). The public door is asked
 * directly with the old and the new details. Secrets are never printed. */
const fs = require('fs')
const L = require('./ui_lib.cjs')

const mask = (s) => String(s).replace(/IV-[A-Z2-9]{8}/g, 'IV-********').replace(/\b[A-Z2-9]{4}-[A-Z2-9]{4}\b/g, '****-****').replace(/(token|session|id)=[^&\s]+/g, '$1=***')
const sess = JSON.parse(fs.readFileSync(L.SMOKE + '/session_admin.json', 'utf8')).userData

async function adminAccess(interviewId, pid) {
  const q = new URLSearchParams({ token: sess.token, sub_institute_id: sess.sub_institute_id, syear: sess.syear, user_id: sess.user_id, user_profile_id: sess.user_profile_id, type: 'API' })
  const res = await fetch(`http://127.0.0.1:8000/api/interview-schedules/${interviewId}/participants/${pid}/access?${q}`, { method: 'POST', headers: { Authorization: 'Bearer ' + sess.token, Accept: 'application/json', 'Content-Type': 'application/json' }, body: '{}' })
  const body = await res.json().catch(() => ({}))
  return { status: res.status, access: (body.data || {}).access || {} }
}
async function door(accessId, passcode) {
  const res = await fetch('http://127.0.0.1:8000/api/interview-guest/open', { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json' }, body: JSON.stringify({ access_id: accessId, passcode }) })
  return res.status
}

;(async () => {
  const st = L.state()
  const delta = st.interviews.next
  // the guest the previous script added through the screen
  const row = require('child_process').execFileSync('C:/xampp/mysql/bin/mysql.exe', ['-h', '127.0.0.1', '-P', '3307', '-u', 'root', 'hp_erp_e2e', '--batch', '-N', '-e', `select id from talent_interview_interviewers where interview_id=${delta} and guest_name='Guest Panel Two' order by id desc limit 1`]).toString().trim()
  const pid = Number(row)
  console.log('guest participant id:', pid)
  const before = await adminAccess(delta, pid)
  const oldId = before.access.access_id
  const oldPass = before.access.passcode
  console.log('old details present:', Boolean(oldId && oldPass), '| door accepts them now:', await door(oldId, oldPass), '(200 expected)')

  const { browser, page, inflight, log } = await L.open('admin', { width: 1440, height: 900 })
  try {
    await page.goto(L.ORIGIN + '/module/talent-management/recruitment', { waitUntil: 'domcontentloaded', timeout: 90000 })
    await L.settle(page, inflight, 150000)
    await page.getByRole('tab', { name: 'Interviews', exact: true }).click()
    await L.settle(page, inflight, 120000)
    const drow = page.locator('tr', { hasText: 'Smoke Delta' }).first()
    await drow.getByRole('button', { name: /Access details of Guest Panel Two/ }).click()
    await L.sleep(2000)
    const dlg = page.getByRole('dialog').first()
    await dlg.getByRole('button', { name: 'Make new details' }).click()
    await L.sleep(1200)
    const warn = (await page.getByRole('dialog').last().innerText()).split('\n').map((x) => x.trim()).filter(Boolean)
    console.log('warning before new details:', mask(warn.filter((x) => /old|stop|new details|sure/i.test(x)).slice(0, 3).join(' | ')))
    await L.shot(page, 'adm-8-confirm-new-details')
    await page.getByRole('dialog').last().getByRole('button', { name: /Make new details|Yes|Confirm/ }).last().click()
    await L.sleep(3000)
    const after = await adminAccess(delta, pid)
    console.log('new details differ from the old:', after.access.passcode !== oldPass, '(passcode) /', after.access.access_id !== oldId, '(id: may stay)')
    console.log('door with the OLD passcode:', await door(oldId, oldPass), '(403 expected) | with the NEW passcode:', await door(after.access.access_id, after.access.passcode), '(200 expected)')

    // switch off
    const dlg2 = page.getByRole('dialog').first()
    await dlg2.getByRole('button', { name: 'Switch off' }).click()
    await L.sleep(1200)
    const confirm = page.getByRole('dialog').last()
    const btns = await confirm.getByRole('button').allInnerTexts()
    console.log('switch-off confirm buttons:', btns.map((x) => x.trim()).join(' | '))
    await confirm.getByRole('button', { name: /Switch off|Yes|Confirm/ }).last().click()
    await L.sleep(3000)
    console.log('door with the NEW passcode after "Switch off":', await door(after.access.access_id, after.access.passcode), '(403 expected)')
    await L.shot(page, 'adm-8-switched-off')
    console.log('screen words:', mask((await L.text(page)).split('\n').filter((x) => /switched off|access is off|The access/i.test(x)).slice(0, 3).join(' | ')))
  } catch (e) {
    console.log('ERROR', mask(String(e)).slice(0, 700))
    await L.shot(page, 'adm-8-error', true).catch(() => {})
  } finally {
    L.report('admin new details and switch off', log)
    await browser.close()
  }
})()
