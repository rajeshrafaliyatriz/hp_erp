#!/usr/bin/env node
/* Promote a guide from draft to published, but only when the latest replay for it PASSED (no missing name, every guide step walked, every step settled) and the replayed text of the guide
 * (steps, notes, example values, expected result; not the pictures) is unchanged. It then writes `status: published`, `verified` (the day of the walk) and `verified_commit` (the two commits at walk time) into the front matter.
 *   node hg_promote.cjs <slug> [<slug> ...]
 * Refuses (and says why) in every other case, so a guide that was not replayed cannot be published by mistake. */
'use strict'
const fs = require('fs')
const { guideHash } = require('./hg_guidehash.cjs')
const path = require('path')

const ROOT = path.resolve(__dirname, '..', '..')
const walk = (d) => fs.readdirSync(d, { withFileTypes: true }).flatMap((e) => (e.isDirectory() ? walk(path.join(d, e.name)) : e.name.endsWith('.md') ? [path.join(d, e.name)] : []))
const replays = fs.readdirSync(__dirname).filter((f) => /^replay-\d{4}-\d{2}-\d{2}\.json$/.test(f)).sort()

let failed = 0
for (const slug of process.argv.slice(2)) {
  const file = walk(path.join(ROOT, 'guides')).find((f) => path.basename(f) === slug + '.md')
  if (!file) { console.error(`${slug}: no such guide`); failed++; continue }
  let rec = null
  let day = null
  for (const r of replays) { const j = JSON.parse(fs.readFileSync(path.join(__dirname, r), 'utf8')); if (j.guides && j.guides[slug]) { rec = j.guides[slug]; day = j.date } }
  const why = []
  if (!rec) why.push('no replay recorded')
  else {
    if (rec.result !== 'pass') why.push(`latest replay result is "${rec.result}"`)
    if ((rec.missing_names || []).length) why.push(`${rec.missing_names.length} bold name(s) missing on the screen`)
    if ((rec.guide_steps_not_walked || []).length) why.push('guide steps not walked: ' + rec.guide_steps_not_walked.join(','))
    if ((rec.not_settled_steps || []).length) why.push('steps that never settled: ' + rec.not_settled_steps.join(','))
    if (rec.guide_hash !== guideHash(file)) why.push('the steps, example values or expected result changed after the replay (or the replay predates the hash); replay it again')
  }
  if (why.length) { console.error(`${slug}: NOT promoted: ${why.join('; ')}`); failed++; continue }
  let text = fs.readFileSync(file, 'utf8').replace(/\r\n/g, '\n')
  const set = (key, value) => {
    const re = new RegExp('^' + key + ':.*$', 'm')
    if (!re.test(text)) throw new Error(`${slug}: front matter has no "${key}" line`)
    text = text.replace(re, `${key}: ${value}`)
  }
  set('status', 'published')
  set('verified', day)
  set('verified_commit', rec.commits)
  fs.writeFileSync(file, text)
  console.log(`${slug}: promoted to published (verified ${day}, ${rec.commits})`)
}
process.exit(failed ? 1 : 0)
