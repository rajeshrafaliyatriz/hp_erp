// The first proof of B1's core against a REAL answer of the back end (B1's tests use hand-written fixtures; B1 report s.9 asked for this).
// Reads the JSON answer of GET /api/task-management/gantt saved by a script (sp_real_feed_fetch.py) and runs B1's normalizeFeed over it. PASS = the answer is a feed (no throw) and
// `feed.problems` is empty: no bad date, unknown kind, orphan, loop or duplicate. Prints what the feed holds so the lead can see it is the data asked for.
//
//   cd C:\Users\MILAN\Downloads\g2gv0 ; node --import tsx C:/Users/MILAN/Downloads/hp_erp/Docs/support-projects/_evidence/frontend/sp_real_feed_check.ts <answer.json> [more.json ...]
//
// (file:/// specifiers: a bare C:/ import fails in Node's ESM loader on this Windows machine, found 15 Dec 2026.)
import { readFileSync } from 'node:fs'
import { normalizeFeed } from 'file:///C:/Users/MILAN/Downloads/g2gv0/lib/gantt/model.ts'

let failed = 0
for (const path of process.argv.slice(2)) {
  const answer = JSON.parse(readFileSync(path, 'utf8'))
  const data = answer?.data ?? answer
  try {
    const feed = normalizeFeed(data, {})
    const rows = feed.rows
    const byKind: Record<string, number> = {}
    for (const row of rows) byKind[row.kind] = (byKind[row.kind] ?? 0) + 1
    const edgeStates: Record<string, number> = {}
    for (const edge of feed.edges) edgeStates[edge.state] = (edgeStates[edge.state] ?? 0) + 1
    const problems = feed.problems
    console.log(
      `${problems.length === 0 ? 'PASS' : 'FAIL'}  ${path.split(/[\\/]/).pop()}  rows=${rows.length} ${JSON.stringify(byKind)}  edges=${feed.edges.length} ${JSON.stringify(edgeStates)}  tray=${feed.unscheduled.length}  problems=${problems.length}`,
    )
    for (const problem of problems.slice(0, 8)) console.log('   problem:', JSON.stringify(problem).slice(0, 240))
    if (problems.length > 0) failed++
  } catch (error) {
    failed++
    console.log(`FAIL  ${path}  threw: ${(error as Error).name}: ${(error as Error).message}`)
  }
}
process.exit(failed === 0 ? 0 : 1)
