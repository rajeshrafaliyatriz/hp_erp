// Mutation runner of track FE-C.
//   node FEC_mutate.cjs check            every `find` occurs exactly once, every file matches its sha (nothing is run)
//   node FEC_mutate.cjs run [id,id,...]  runs the mutants (all when no ids are given), one after the other, and restores every file byte for byte
// A file is ALWAYS put back (finally) and its sha256 is compared with the one taken before the first mutant; a mismatch is reported loudly and the file is rewritten from memory.
const fs = require('node:fs')
const path = require('node:path')
const crypto = require('node:crypto')
const { spawnSync } = require('node:child_process')

const REPO = 'C:/Users/MILAN/Downloads/g2gv0'
const SCRATCH = 'C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/a7b0d76c-1334-4a45-9b3a-938e9587fe71/scratchpad/fec'
const TEST_FILES = ['lib/talent/my-self-review.test.tsx']
const mutants = require('./FEC_mutants.cjs')

const sha = (buffer) => crypto.createHash('sha256').update(buffer).digest('hex')
const abs = (relative) => path.join(REPO, relative)
const log = (line) => {
  const text = `[${new Date().toISOString()}] ${line}`
  console.log(text)
  fs.appendFileSync(path.join(SCRATCH, 'FEC_mutation_log.txt'), text + '\n')
}

// The original bytes of every file that any mutant touches, and their sha256.
const originals = new Map()
for (const file of new Set(mutants.map((mutant) => mutant.file))) {
  const bytes = fs.readFileSync(abs(file))
  originals.set(file, { bytes, sha: sha(bytes) })
}

function applyEdits(file, edits) {
  const { bytes } = originals.get(file)
  const crlf = bytes.includes(Buffer.from('\r\n'))
  let text = bytes.toString('utf8')
  for (const edit of edits) {
    const find = crlf ? edit.find.replace(/\r?\n/g, '\r\n') : edit.find
    const replace = crlf ? edit.replace.replace(/\r?\n/g, '\r\n') : edit.replace
    const first = text.indexOf(find)
    if (first === -1) throw new Error(`find-miss: ${JSON.stringify(edit.find.slice(0, 80))}`)
    if (text.indexOf(find, first + 1) !== -1) throw new Error(`find-twice: ${JSON.stringify(edit.find.slice(0, 80))}`)
    text = text.slice(0, first) + replace + text.slice(first + find.length)
  }
  return Buffer.from(text, 'utf8')
}

function mutatedBytes(mutant) {
  if (mutant.wholeFromFile) return fs.readFileSync(path.join(SCRATCH, mutant.wholeFromFile))
  if (mutant.whole === 'HEAD') {
    const shown = spawnSync('git', ['show', `HEAD:${mutant.file}`], { cwd: REPO, maxBuffer: 64 * 1024 * 1024 })
    if (shown.status !== 0) throw new Error(`git show failed: ${String(shown.stderr)}`)
    return shown.stdout
  }
  return applyEdits(mutant.file, mutant.edits)
}

function parseTap(output) {
  const lines = output.split(/\r?\n/)
  const counts = {}
  for (const line of lines) {
    const found = /^# (tests|pass|fail|skipped) (\d+)/.exec(line)
    if (found) counts[found[1]] = Number(found[2])
  }
  const failed = []
  lines.forEach((line, index) => {
    const found = /^\s*not ok \d+ - (.*)$/.exec(line)
    if (!found) return
    const near = lines.slice(index + 1, index + 14).join('\n')
    const type = /failureType: '(\w+)'/.exec(near)?.[1] ?? 'unknown'
    if (type !== 'subtestsFailed') failed.push(found[1])
  })
  return { counts, failed }
}

function runTests() {
  const started = Date.now()
  const run = spawnSync(process.execPath, ['--import', 'tsx', '--test', ...TEST_FILES], {
    cwd: REPO,
    env: { ...process.env, NODE_OPTIONS: '--max-old-space-size=4096' },
    encoding: 'utf8',
    timeout: 280000,
    maxBuffer: 256 * 1024 * 1024,
  })
  const output = `${run.stdout ?? ''}\n${run.stderr ?? ''}`
  return { status: run.status, signal: run.signal, seconds: Math.round((Date.now() - started) / 1000), output, ...parseTap(output) }
}

function verifyAll(label) {
  let clean = true
  for (const [file, { sha: before }] of originals) {
    const now = sha(fs.readFileSync(abs(file)))
    if (now !== before) {
      clean = false
      log(`!!! ${label}: ${file} differs from the original (${now} vs ${before}) - rewriting it from memory`)
      fs.writeFileSync(abs(file), originals.get(file).bytes)
      const again = sha(fs.readFileSync(abs(file)))
      log(`    after the rewrite: ${again === before ? 'identical' : 'STILL DIFFERENT'}`)
    }
  }
  return clean
}

const [mode, only] = process.argv.slice(2)

if (mode === 'check') {
  for (const [file, { sha: hash }] of originals) log(`sha256 ${hash}  ${file}`)
  for (const mutant of mutants) {
    try {
      const bytes = mutatedBytes(mutant)
      log(`ok ${mutant.id}: ${mutant.file} -> ${bytes.length} bytes (was ${originals.get(mutant.file).bytes.length})`)
    } catch (error) {
      log(`BAD ${mutant.id}: ${error.message}`)
    }
  }
  process.exit(0)
}

if (mode === 'run') {
  const wanted = only ? new Set(only.split(',')) : null
  const results = []
  const resultsFile = path.join(SCRATCH, 'FEC_mutation_results.json')
  for (const [file, { sha: hash }] of originals) log(`start: sha256 ${hash}  ${file}`)
  if (!verifyAll('before the first mutant')) log('the files were not as read at the start of this run')

  for (const mutant of mutants) {
    if (wanted && !wanted.has(mutant.id)) continue
    const record = { id: mutant.id, guard: mutant.guard, file: mutant.file }
    try {
      const bytes = mutatedBytes(mutant)
      fs.writeFileSync(abs(mutant.file), bytes)
      try {
        const result = runTests()
        if (process.env.FEC_SAVE_OUT) fs.writeFileSync(path.join(SCRATCH, `FEC_out_${mutant.id}.txt`), result.output)
        Object.assign(record, { exit: result.status, signal: result.signal, seconds: result.seconds, counts: result.counts, failed: result.failed })
        const loaded = (result.counts.tests ?? 0) > 5
        // A failing entry named after the file itself is the process dying (a crash, an out-of-memory), not a test failing on an assertion.
        const assertions = result.failed.filter((name) => !/\.test\.tsx$/.test(name))
        record.assertionFailures = assertions.length
        record.crashed = /heap out of memory|FATAL ERROR|Maximum call stack/.test(result.output)
        record.partial = (result.counts.tests ?? 0) < 73
        record.verdict = mutant.id === 'B0' ? (result.status === 0 && (result.counts.fail ?? 0) === 0 ? 'baseline-green' : 'BASELINE-NOT-GREEN') : !loaded ? 'INVALID-did-not-load' : assertions.length > 0 ? 'killed' : result.failed.length > 0 ? 'killed-by-crash-only' : 'SURVIVED'
        if (result.signal) record.verdict = 'TIMEOUT'
      } finally {
        fs.writeFileSync(abs(mutant.file), originals.get(mutant.file).bytes)
      }
      const same = sha(fs.readFileSync(abs(mutant.file))) === originals.get(mutant.file).sha
      record.restored = same ? 'byte-identical (sha256 equal)' : 'DIFFERENT'
      if (!same) log(`!!! ${mutant.id}: ${mutant.file} was not restored byte for byte`)
    } catch (error) {
      record.verdict = `ERROR ${error.message}`
      verifyAll(`after ${mutant.id}`)
    }
    results.push(record)
    fs.writeFileSync(resultsFile, JSON.stringify(results, null, 2))
    log(`${mutant.id} [${record.verdict}] ${record.counts ? `tests ${record.counts.tests}, fail ${record.counts.fail ?? 0}, ${record.seconds}s` : ''} :: ${(record.failed ?? []).slice(0, 4).join(' | ')}${(record.failed ?? []).length > 4 ? ` | (+${record.failed.length - 4} more)` : ''}`)
  }
  const clean = verifyAll('at the end')
  log(`finished: every file ${clean ? 'is byte-identical to the original (sha256 equal)' : 'HAD TO BE REWRITTEN, see above'}`)
  process.exit(0)
}

console.log('usage: node FEC_mutate.cjs check | run [ids]')
