/* Walkthrough for guides/hrms/hrms-attendance.md. Runs as the demo administrator of G2G Demo Branch 1 (tenant 19). Punches in and out ONCE for today.
 * The server keeps ONE row per person per day and REFUSES a second Punch In once a day has both times (AttendanceTrackingApiController::closedDayRefusal, 409), so this walk can only run once a day
 * and the day's row of the demo administrator stays behind (listed in tracks/C-content.md). It waits just over a minute between the two punches so the day shows a real duration (the times are kept to the minute).
 * Extra step 6 (not in the guide) presses Punch In once more on the closed day: the server refuses, nothing is written, and the notice is recorded word for word.
 * Because the walk cannot be repeated on the same day, everything that is not a click or a wait for the next state (notes, pictures) is wrapped so that it can never fail the walk after the punches were made.
 * The cleanup punches out if the walk fails between the two punches. 23 Dec 2026 (Track C3): rewritten after reading the page source and probing the screen (before any punch). */
const btn = (name) => new RegExp('^\\s*' + name + '\\s*$', 'i')
module.exports = {
  slug: 'hrms-attendance',
  who: 'demo19_admin',
  viewport: { width: 1100, height: 1200 },
  async run(w) {
    const page = w.page
    const punchBtn = (name) => page.getByRole('button', { name: btn(name) })
    const mainText = async (n = 700) => { try { return (await page.locator('main').first().innerText()).replace(/\s+/g, ' ').slice(0, n) } catch (e) { return '(unreadable: ' + String(e.message).slice(0, 80) + ')' } }
    const note = async (label, n) => { w.notes.push(label + ': ' + (await mainText(n))) }
    const recentCard = () => page.getByRole('heading', { name: 'Recent Attendance' }).first().locator('xpath=ancestor::div[contains(@class,"rounded-2xl")][1]')
    const todayCard = () => page.getByRole('heading', { name: /Today.s Attendance/i }).first().locator('xpath=ancestor::div[contains(@class,"rounded-xl")][1]')
    // a picture can never fail the walk: try the card, then the top of the page
    const picture = async (name, card, topHeight) => {
      try { await w.shot(name, card(), { pad: 2 }) } catch (e) {
        w.notes.push(`picture ${name}: the card could not be cropped (${String(e.message).slice(0, 80)}); took the top of the page instead`)
        try { await w.shotTop(name, topHeight) } catch (e2) { w.notes.push(`picture ${name}: failed too (${String(e2.message).slice(0, 80)})`) }
      }
    }

    w.onCleanup(async () => {
      if (await punchBtn('Punch Out').count()) { await punchBtn('Punch Out').first().click(); await w.settleNow(); w.notes.push('cleanup: the day was left open, so Punch Out was pressed') }
    })

    await w.step(1, 'open Attendance Tracking from the sidebar', async () => {
      await w.open('/dashboard')
      await w.sidebar(['HRIT Management', 'Attendance Management'])
      await w.snap()
      await w.sidebar(['Attendance Management', 'Attendance Tracking'])
      await page.getByRole('heading', { name: /Today.s Attendance/i }).first().waitFor({ state: 'visible', timeout: 420000 })
      await w.settleNow()
      await note('VERIFIED step 1 first view', 900)
      try { await w.shotTop('first-view', 700) } catch (e) { w.notes.push('picture first-view failed: ' + String(e.message).slice(0, 80)) }
    })
    await w.step(2, 'choose where you are working from', async () => {
      try { w.notes.push('VERIFIED step 2 work-mode buttons: ' + (await page.getByRole('group', { name: /Where are you working from/i }).getByRole('button').allInnerTexts()).join(' | ')) } catch (e) { w.notes.push('step 2 notes failed') }
      await w.click('Office', { exact: true })
      await w.settleNow()
    })
    await w.step(3, 'select Punch In', async () => {
      await w.click('Punch In', { exact: true })
      await punchBtn('Punch Out').first().waitFor({ state: 'visible', timeout: 90000 })
      await w.settleNow()
      await w.snap() // the running state, seen as soon as the button turned
      await note('VERIFIED step 3 right after Punch In', 520)
      await page.waitForTimeout(66000) // the running count ticks once a minute, and the two punches must fall in different minutes
      await w.settleNow()
      await note('VERIFIED step 3 a minute later', 520)
      await picture('punched-in', todayCard, 640)
    })
    await w.step(4, 'select Punch Out', async () => {
      await w.click('Punch Out', { exact: true })
      await punchBtn('Punch In').first().waitFor({ state: 'visible', timeout: 90000 })
      await w.settleNow()
      await note('VERIFIED step 4 after Punch Out', 520)
      await picture('punched-out', todayCard, 640)
    })
    await w.step(5, 'read Recent Attendance after a reload', async () => {
      await page.reload({ waitUntil: 'domcontentloaded', timeout: 420000 })
      await page.getByRole('heading', { name: /Today.s Attendance/i }).first().waitFor({ state: 'visible', timeout: 240000 })
      await page.getByRole('heading', { name: 'Recent Attendance' }).first().waitFor({ state: 'visible', timeout: 120000 })
      await w.settleNow()
      await note('VERIFIED step 5 Today after a reload', 520)
      try {
        const rows = await recentCard().locator('tbody tr').allInnerTexts()
        w.notes.push('VERIFIED step 5 Recent Attendance rows after a reload: ' + rows.map((t) => t.replace(/\s+/g, ' ').trim()).join(' || '))
        await recentCard().scrollIntoViewIfNeeded().catch(() => {})
      } catch (e) { w.notes.push('step 5 rows could not be read: ' + String(e.message).slice(0, 80)) }
      await picture('recent', recentCard, 700)
    })
    // proof for "Before you start" (not a step of the guide): a second Punch In on the closed day
    await w.step(6, 'press Punch In once more on the closed day', async () => {
      try {
        await page.getByRole('heading', { name: /Today.s Attendance/i }).first().scrollIntoViewIfNeeded().catch(() => {})
        await punchBtn('Punch In').first().click()
        await page.waitForTimeout(4000)
        await w.settleNow()
        await note('VERIFIED step 6 after pressing Punch In on a closed day', 700)
        w.notes.push('VERIFIED step 6 the button now reads: ' + ((await punchBtn('Punch Out').count()) ? 'Punch Out (the day was re-opened!)' : 'Punch In (refused)'))
        await w.shotTop('refused', 420)
      } catch (e) { w.notes.push('step 6 proof failed: ' + String(e.message).slice(0, 120)) }
    })
  },
}
