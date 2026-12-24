/* Walkthrough for guides/lms/lms-start-here.md (Track E3; rewritten by Track E4 on 23 Dec 2026). Look-only: runs as the demo administrator of G2G Demo Branch 1 (tenant 19) after LMS was switched on for that
 * organisation through the Modules screen (e3_enable_modules.cjs; listed in tracks/E-content.md "Left behind"). Step 1 opens LMS and every group of its menu and writes down every item; the other steps open the
 * main screens through the sidebar and write down what each screen says. A menu item that is not there is written down, not a failure. It creates, assigns and saves nothing.
 * The shared one-browser queue is long on 23 Dec, so only the six main screens are visited; the other menu items are named from the menu list of step 1. */
const { look, exploreMenu } = require('./e3-common.cjs')
module.exports = {
  slug: 'lms-start-here',
  who: 'demo19_admin',
  viewport: { width: 1280, height: 1100 },
  async run(w) {
    // 23 Dec (Track E4, 13:04): at 95% CPU the click on Team Progress had not changed the address after 90 s and the replay failed. The six routes are opened in a SECOND TAB of the same signed-in window while
    // the walk goes on (the tab only asks for the addresses, it clicks nothing), and a step waits up to 5 minutes for the address to change (look() in e3-common.cjs).
    const warmTab = await w.page.context().newPage()
    ;(async () => {
      const lib = require('../hg_browser_lib.cjs')
      for (const r of ['/module/lms/learning/learning-dashboard', '/module/lms/learning/learning-catalog', '/module/lms/learning/my-learning', '/module/lms/training-and-records/assignments', '/module/lms/administration/course-builder', '/module/lms/team-learning/team-progress']) {
        try { await warmTab.goto(lib.WEB + r, { waitUntil: 'domcontentloaded', timeout: 900000 }) } catch (e) { /* the walk itself decides whether the route works */ }
      }
    })()
    w.onCleanup(async () => { await warmTab.close().catch(() => {}) })
    await w.step(1, 'select LMS in the sidebar', async () => {
      await w.open('/dashboard')
      // what the reader sees first: the sidebar shows only icons
      const nav0 = await w.page.locator('[aria-label="Primary Navigation"]').first().boundingBox()
      if (nav0) await w.shot('sidebar', null, { clip: { x: nav0.x, y: nav0.y, width: Math.max(nav0.width, 64), height: Math.min(nav0.height, 520) } })
      w.notes.push('sidebar first look: ' + (await w.page.locator('[aria-label="Primary Navigation"]').first().innerText().catch(() => '')).replace(/\s+/g, ' ').slice(0, 300) + ' | width ' + (nav0 ? Math.round(nav0.width) : '?'))
      await exploreMenu(w, 'LMS')
      await w.page.getByText('Training Operations').first().waitFor({ state: 'visible', timeout: 60000 }).catch(() => w.notes.push('menu text "Training Operations" not seen'))
      await w.settleNow()
      const box = await w.page.locator('[aria-label="Primary Navigation"]').first().boundingBox()
      await w.shot('menu', null, { clip: { x: box.x, y: box.y, width: box.width, height: Math.min(box.height, 700) } })
    })
    await look(w, 2, 'Learn > Overview', ['LMS', 'Learn', 'Overview'], { shot: 'overview' })
    await look(w, 3, 'Learn > Learning Catalog', ['LMS', 'Learn', 'Learning Catalog'], { shot: 'catalog' })
    await look(w, 4, 'Learn > My Learning', ['LMS', 'Learn', 'My Learning'])
    await look(w, 5, 'Training Operations > Assignments', ['LMS', 'Training Operations', 'Assignments'], { shot: 'assignments' })
    await look(w, 6, 'Administration > Course Builder', ['LMS', 'Administration', 'Course Builder'], { shot: 'course-builder' })
    await look(w, 7, 'Team Learning > Team Progress', ['LMS', 'Team Learning', 'Team Progress'])
  },
}
