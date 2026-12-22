// Differential check: B1's edgeState (TypeScript) against the producer's DependencyScheduleRules::state() / schedule() (PHP), over a full grid of cases.
// Run from the g2gv0 folder:  node --import tsx <this file> <out.json>
// Then run diff-edgestate.php <out.json>, which recomputes every case in PHP and compares.
import { writeFileSync } from 'node:fs'
// file:/// form: a bare `C:/...` specifier fails on this Windows machine with ERR_UNSUPPORTED_ESM_URL_SCHEME (found by the lead, 15 Dec 2026 evening).
import { edgeState } from 'file:///C:/Users/MILAN/Downloads/g2gv0/lib/gantt/deps.ts'
import { addDaysToText, formatDay } from 'file:///C:/Users/MILAN/Downloads/g2gv0/lib/gantt/dates.ts'
import type { DependencyType } from '@/types/task-management'

const out = process.argv[2]
const base = '2026-12-10'
const offsets: Array<number | null> = [null, -2, -1, 0, 1, 2, 3, 4]
const at = (o: number | null): string | null => (o === null ? null : (addDaysToText(base, o) as string))
const types: DependencyType[] = ['FS', 'SS', 'FF', 'SF']
const rows: Array<[string, number, string | null, string | null, string | null, string | null, string, string | null]> = []
for (const type of types) {
  for (let lag = -3; lag <= 3; lag++) {
    for (const ps of offsets) for (const pd of offsets) for (const ss of offsets) for (const sd of offsets) {
      const result = edgeState(type, lag, { start: at(ps), due: at(pd) }, { start: at(ss), due: at(sd) })
      rows.push([type, lag, at(ps), at(pd), at(ss), at(sd), result.state, result.implied === null ? null : formatDay(result.implied)])
    }
  }
}
writeFileSync(out, JSON.stringify(rows))
console.log(`wrote ${rows.length} cases to ${out}`)
