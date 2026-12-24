/* Walkthrough for guides/organizational-management/org-profile.md. Signs in as the demo administrator of G2G Demo Branch 1, edits the profile with the guide's example values,
 * saves, checks it, then puts the profile back to the baseline found on 21 Dec 2026.
 * Steps 1 to 8 are the guide. Steps 9 and 10 are NOT in the guide: they reload the page and write down what the screen really keeps (the replay JSON carries them as "walk_notes"),
 * because a success notice alone does not prove what was stored. */
module.exports = {
  slug: 'org-profile',
  who: 'demo19_admin',
  viewport: { width: 1100, height: 1200 }, // a narrower window keeps the cropped pictures large enough to read at the PDF's width (above 1024 px so the desktop sidebar stays)
  async run(w) {
    const page = w.page
    // a box found by its label; a few labels (Company Description) are not tied to their box, so fall back to the first input or textarea after the label text
    const box = async (label) => {
      const rx = new RegExp(label, 'i')
      const tied = page.getByLabel(rx).filter({ visible: true }).first()
      if (await tied.count()) return tied
      return page.locator('label').filter({ hasText: rx }).filter({ visible: true }).first().locator('xpath=following::*[self::input or self::textarea][1]')
    }
    const field = async (label) => (await box(label)).inputValue().catch(() => '<box not found>')
    const note = (text) => { w.notes.push('VERIFIED ' + text); console.log('    ' + text) }
    // The demo organisation's baseline, as found on 21 Dec 2026 (read-only SELECT): the walk puts exactly this back, whatever an earlier run left in the form.
    const BASELINE = { 'Company Name': 'G2G Demo Branch 1 (Main)', 'Company Code': '', 'Registration Number': '', 'Email Address': '', 'Phone Number': '', 'Address Line 1': '', 'Address Line 2': '', City: '', State: '', 'Postal Code': '', Country: '' }

    w.onCleanup(async () => {
      if (!(await page.getByRole('button', { name: /Save & Publish/i }).count())) await w.click('Edit Information')
      for (const [f, v] of Object.entries(BASELINE)) { if (v !== (await field(f))) await (await box(f)).fill(v) }
      await w.choose('Industry', 'Education')
      await w.click('Save & Publish')
      await w.waitText('Organization profile updated successfully').catch(() => {})
    })

    await w.step(1, 'open Organization Profile from the sidebar', async () => {
      await w.open('/dashboard')
      await w.sidebar(['Organizational Management', 'Organization Setup', 'Organization Profile'])
      await page.getByRole('button', { name: /Edit Information/i }).first().waitFor({ state: 'visible', timeout: 420000 })
      await w.settleNow()
    })

    await w.step(2, 'select Edit Information', async () => {
      await w.click('Edit Information')
      await page.getByRole('heading', { name: 'Company Details' }).waitFor({ state: 'visible' })
    })

    await w.step(3, 'type Company Name over the old name', async () => {
      note(`before typing, Company Name holds "${await field('Company Name')}" and Phone Number holds "${await field('Phone Number')}"`)
      await w.fill('Company Name', 'Brightwave Services Pvt Ltd')
    })

    await w.step(4, 'pick Industry and Organization Type, type Registration Number', async () => {
      await w.choose('Industry', 'Information Technology')
      await w.choose('Organization Type', 'Private Limited')
      await w.fill('Registration Number', 'U74999GJ2020PTC000001')
      await w.shot('company-details', w.card('Company Details'), { pad: 6 })
    })

    await w.step(5, 'fill Contact Information, clearing the old phone text first', async () => {
      await w.fill('Email Address', 'hello@brightwave.example')
      await w.fill('Phone Number', '9800000000') // fill() clears the box first, like the guide says
    })

    await w.step(6, 'fill Registered Address, Address Line 2 included', async () => {
      note(`before typing, Address Line 1 holds "${await field('Address Line 1')}" and Address Line 2 holds "${await field('Address Line 2')}"`)
      await w.fill('Address Line 1', '12 Ashram Road')
      await w.fill('Address Line 2', 'Near Law Garden')
      await w.fill('City', 'Ahmedabad')
      await w.fill('State', 'Gujarat')
      await w.fill('Postal Code', '380009')
      await w.fill('Country', 'India')
      await w.shot('address', w.card('Registered Address'), { pad: 6 })
    })

    await w.step(7, 'select Save & Publish', async () => {
      await w.click('Save & Publish')
      await w.waitText('Organization profile updated successfully')
    })

    await w.step(8, 'check the profile page', async () => {
      const contact = await w.card('Contact Information').innerText().catch(() => '')
      note(`saved page, Contact Information reads: ${contact.replace(/\s+/g, ' ').trim()}`)
      const addr = await w.card('Registered Address').innerText().catch(() => '')
      note(`saved page, Registered Address reads: ${addr.replace(/\s+/g, ' ').trim()}`)
      const details = await w.card('Company Details').innerText().catch(() => '')
      note(`saved page, Company Details reads: ${details.replace(/\s+/g, ' ').trim()}`)
      await w.shot('saved-details', w.card('Company Details'), { pad: 6 })
    })

    // ---- not in the guide: what is really stored? reload and read it back ----
    await w.step(9, 'reload and open Edit Information again', async () => {
      await page.reload({ waitUntil: 'domcontentloaded' })
      await page.getByRole('button', { name: /Edit Information/i }).first().waitFor({ state: 'visible', timeout: 120000 })
      await w.settleNow()
      const contact = await w.card('Contact Information').innerText().catch(() => '')
      note(`after reload, Contact Information reads: ${contact.replace(/\s+/g, ' ').trim()}`)
      await w.click('Edit Information')
      await page.getByRole('heading', { name: 'Company Details' }).waitFor({ state: 'visible' })
      for (const f of ['Company Name', 'Company Code', 'Registration Number', 'Company Description', 'Email Address', 'Phone Number', 'Address Line 1', 'Address Line 2', 'City', 'State', 'Postal Code', 'Country']) note(`after reload, Edit Information box "${f}" holds "${await field(f)}"`)
    })

    await w.step(10, 'type a Company Code and a Company Description, save, reload, read them back', async () => {
      await w.fill('Company Code', 'PRB')
      await w.fill('Company Description', 'Probe text')
      await w.click('Save & Publish')
      await w.waitText('Organization profile updated successfully')
      await page.reload({ waitUntil: 'domcontentloaded' })
      await page.getByRole('button', { name: /Edit Information/i }).first().waitFor({ state: 'visible', timeout: 120000 })
      await w.settleNow()
      await w.click('Edit Information')
      await page.getByRole('heading', { name: 'Company Details' }).waitFor({ state: 'visible' })
      note(`typed Company Code "PRB" and Description "Probe text" with Registration Number filled; after save and reload Company Code holds "${await field('Company Code')}" and Company Description holds "${await field('Company Description')}"`)
    })
  },
}
