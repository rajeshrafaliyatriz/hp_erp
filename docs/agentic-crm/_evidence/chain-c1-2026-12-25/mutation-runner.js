// Mutation runner for track C1. Usage: node c1-mutate.js <spec.json>
// spec: { cwd, file, testCmd: [exe, ...args], mutations: [{ id, note, find, replace }] }
// 1. runs the test once UNMUTATED and refuses to go on unless it is green (a command error would look like a 100% kill);
// 2. for each mutation: copies the file, applies the replacement (exactly ONE occurrence of `find`), runs the test, restores the file and compares it byte for byte.
const fs = require('fs')
const path = require('path')
const crypto = require('crypto')
const { spawnSync } = require('child_process')

const spec = JSON.parse(fs.readFileSync(process.argv[2], 'utf8'))
const target = path.join(spec.cwd, spec.file)
const original = fs.readFileSync(target)
const backup = path.join(path.dirname(process.argv[2]), `c1-mut-backup-${path.basename(spec.file)}`)
fs.writeFileSync(backup, original)
const sha = (buffer) => crypto.createHash('sha256').update(buffer).digest('hex').slice(0, 12)

function runTests() {
  const result = spawnSync(spec.testCmd[0], spec.testCmd.slice(1), { cwd: spec.cwd, encoding: 'utf8', maxBuffer: 64 * 1024 * 1024, shell: false })
  const out = `${result.stdout || ''}\n${result.stderr || ''}`
  const failing = []
  for (const line of out.split(/\r?\n/)) {
    const tap = /^\s*not ok \d+ - (.*)$/.exec(line)
    if (tap) failing.push(tap[1].trim())
    const phpunit = /^\d+\) (.*)$/.exec(line)
    if (phpunit) failing.push(phpunit[1].trim())
  }
  const summary = (/^OK \(.*\)$/m.exec(out) || /^Tests: .*$/m.exec(out) || /^# pass \d+$/m.exec(out) || [''])[0]
  const green = result.status === 0
  return { green, failing, summary, status: result.status, tail: out.split(/\r?\n/).slice(-12).join('\n') }
}

const baseline = runTests()
console.log(`BASELINE ${baseline.green ? 'GREEN' : 'RED'} (${baseline.summary || 'no summary'}) sha256 ${sha(original)} ${spec.file}`)
if (!baseline.green) { console.log(baseline.tail); process.exit(2) }

let survived = 0
for (const mutation of spec.mutations) {
  const text = original.toString('utf8')
  const parts = text.split(mutation.find)
  if (parts.length !== 2) { console.log(`${mutation.id}  NOT APPLIED (found ${parts.length - 1} occurrences of the search text)  ${mutation.note}`); survived += 1; continue }
  fs.writeFileSync(target, Buffer.from(parts.join(mutation.replace), 'utf8'))
  let result
  try { result = runTests() } finally { fs.writeFileSync(target, original) }
  const restored = fs.readFileSync(target)
  const same = Buffer.compare(restored, original) === 0
  const killed = !result.green
  if (!killed) survived += 1
  console.log(`${mutation.id}  ${killed ? 'KILLED  ' : 'SURVIVED'}  ${mutation.note}`)
  if (killed) for (const name of result.failing.slice(0, 4)) console.log(`      caught by: ${name}`)
  console.log(`      restored: ${same ? 'cmp identical' : 'DIFFERENT!'} sha256 ${sha(original)} -> ${sha(restored)}`)
  if (!same) { fs.writeFileSync(target, fs.readFileSync(backup)); console.log('      (restored again from the backup copy)') }
}
console.log(`DONE ${spec.mutations.length} mutations, ${survived} survived or were not applied`)
process.exit(survived === 0 ? 0 : 1)
