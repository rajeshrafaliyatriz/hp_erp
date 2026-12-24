/* A hash of what a replay actually checks in a guide: the text of its steps and notes, example values, "What you will see", expected result and the roles/slug. Pictures and captions are left out on purpose:
 * changing which screenshot sits under a step does not change what the replay verified, so it must not force a new replay. */
const crypto = require('crypto')
const fs = require('fs')
const path = require('path')
const ROOT = path.resolve(__dirname, '..', '..')
const frontmatter = require(path.join(ROOT, 'build', 'lib', 'frontmatter.cjs'))
const md = require(path.join(ROOT, 'build', 'lib', 'markdown.cjs'))

function guideHash(file) {
  const f = frontmatter.parse(fs.readFileSync(file, 'utf8'), file)
  const p = md.parseBody(f.body, f.bodyStartLine, file).sections
  const body = JSON.stringify({
    slug: f.data.slug, roles: f.data.roles, flow: f.data.flow, intro: p.intro, before: p.before, example: p.example,
    steps: p.steps.map((s) => ({ n: s.n, text: s.text, notes: s.notes })), see: p.see, result: p.result, next: p.next,
  })
  return crypto.createHash('sha256').update(body).digest('hex').slice(0, 16)
}
module.exports = { guideHash }
