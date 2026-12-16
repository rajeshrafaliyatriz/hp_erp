// The rule B1 had BEFORE it was compared with the producer's final DependencyScheduleRules (kept here only to show the differential harness can fail).
import { writeFileSync } from 'node:fs'
import { impliedDay, targetFieldOf } from 'file:///C:/Users/MILAN/Downloads/g2gv0/lib/gantt/deps.ts'
import { addDaysToText, formatDay, parseDay } from 'file:///C:/Users/MILAN/Downloads/g2gv0/lib/gantt/dates.ts'
import type { DependencyType } from '@/types/task-management'

const dayOf = (value: string | null) => (value === null ? null : parseDay(value))
function oldEdgeState(type: DependencyType, lag: number, p: { start: string | null; due: string | null }, s: { start: string | null; due: string | null }) {
  const implied = impliedDay(type, lag, p)
  const target = dayOf(targetFieldOf(type) === 'start' ? s.start : s.due)
  if (implied !== null && target !== null) return { state: target < implied ? 'violated' : 'ok', implied }
  if (type === 'FS') {
    const pd = dayOf(p.due)
    const sd = dayOf(s.due)
    if (pd !== null && sd !== null && sd < pd) return { state: 'violated', implied }
  }
  return { state: 'incomplete', implied }
}

const out = process.argv[2]
const base = '2026-12-10'
const offsets: Array<number | null> = [null, -2, -1, 0, 1, 2, 3, 4]
const at = (o: number | null): string | null => (o === null ? null : (addDaysToText(base, o) as string))
const rows: unknown[] = []
for (const type of ['FS', 'SS', 'FF', 'SF'] as DependencyType[]) {
  for (let lag = -3; lag <= 3; lag++) {
    for (const ps of offsets) for (const pd of offsets) for (const ss of offsets) for (const sd of offsets) {
      const r = oldEdgeState(type, lag, { start: at(ps), due: at(pd) }, { start: at(ss), due: at(sd) })
      rows.push([type, lag, at(ps), at(pd), at(ss), at(sd), r.state, r.implied === null ? null : formatDay(r.implied)])
    }
  }
}
writeFileSync(out, JSON.stringify(rows))
console.log(`wrote ${rows.length} cases (OLD rule) to ${out}`)
