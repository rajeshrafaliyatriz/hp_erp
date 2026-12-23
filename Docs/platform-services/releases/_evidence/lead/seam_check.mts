// The SEAM check: the REAL answers of the Releases API (dumped by seam_dump.php from the dev back end, through the real router and middleware)
// are read through the front end's OWN normalisers, and what comes out is compared with what went in. The normalisers are forgiving on purpose
// (a missing key becomes null or 0, a line of an unknown kind is dropped), so a name that differs between the two sides would not throw: it would make
// the screen quietly show less. This script is what notices that.
//   cd g2gv0 && node --import tsx <this file> <dump dir> <ownerId> <readerId> [<readerId> ...]
import fs from 'node:fs'
import { pathToFileURL } from 'node:url'

const G = 'C:/Users/MILAN/Downloads/g2gv0'
const N: any = await import(pathToFileURL(`${G}/lib/releases/normalise.ts`).href)
const GR: any = await import(pathToFileURL(`${G}/lib/releases/group.ts`).href)

const [root, ownerId, ...readerIds] = process.argv.slice(2)
if (!root || !ownerId) {
  console.error('usage: node --import tsx seam_check.mts <dir> <ownerId> <readerId>...')
  process.exit(2)
}

let fails = 0
let passes = 0
const ok = (cond: boolean, label: string, extra = '') => {
  console.log((cond ? 'PASS ' : 'FAIL ') + label + (cond ? '' : '   -> ' + extra))
  cond ? passes++ : fails++
}
const load = (id: string, name: string) => JSON.parse(fs.readFileSync(`${root}/${id}/${name}.json`, 'utf8'))
const data = (id: string, name: string) => load(id, name).body?.data
const keysOf = (rows: any[]) => new Set(rows.flatMap((r) => Object.keys(r ?? {})))

// What each normaliser reads, by name (copied from lib/releases/normalise.ts, so a key added there and not here is a decision for a human).
const READ = {
  release: ['id', 'version', 'title', 'summary', 'status', 'release_date', 'published_at', 'revised_at', 'is_current', 'counts', 'admin_actions', 'docs'],
  detail: ['rev', 'withdrawn_at', 'withdraw_reason', 'items'],
  line: ['id', 'kind', 'module_link', 'module_label', 'title', 'detail', 'admin_action', 'refs', 'sort_order'],
  docIndex: ['id', 'slug', 'title', 'module_link', 'module_label', 'sort_order'],
  doc: ['body', 'version', 'prev', 'next'],
  search: ['type', 'version', 'title', 'excerpt', 'module_label', 'kind', 'slug'],
}
const KINDS = ['new', 'improved', 'fixed', 'security', 'deprecated', 'removed']

function readsOnlyWhatIsSent(who: string, label: string, rows: any[], names: string[], allowAbsent: string[] = []) {
  const sent = keysOf(rows)
  const missing = names.filter((n) => !sent.has(n) && !allowAbsent.includes(n))
  ok(missing.length === 0, `${who}: every key the front end reads from ${label} is sent`, 'never sent: ' + missing.join(', '))
  const extra = [...sent].filter((k) => !names.includes(k))
  console.log(`INFO ${who}: ${label} keys the back end sends and the front end does not read: ${extra.length ? extra.join(', ') : '(none)'}`)
}

function one(who: string, id: string, isOwner: boolean) {
  console.log(`\n=== ${who} (user ${id})`)
  for (const name of ['summary', 'list', 'detail', 'detail-edit', 'doc', 'search', 'search-version']) {
    const f = load(id, name)
    ok(f.status === 200 && f.body?.success === true, `${who}: ${name} answers 200 with success true`, `status ${f.status}`)
  }
  const mods = load(id, 'modules')
  ok(isOwner ? mods.status === 200 : mods.status === 404, `${who}: modules is ${isOwner ? '200' : '404 (owners only)'}`, `status ${mods.status}`)

  // summary
  const rawSummary = data(id, 'summary')
  const summary = N.normaliseSummary(rawSummary)
  ok(summary.viewer.can_manage === isOwner, `${who}: can_manage is ${isOwner}`, String(summary.viewer.can_manage))
  ok(!!summary.current && summary.current.version === '1.0.0' && summary.current.status === 'published' && summary.current.is_current === true, `${who}: summary.current is 1.0.0, published, is_current`, JSON.stringify(summary.current))
  ok(summary.total_published >= 1, `${who}: total_published is read (${summary.total_published})`, '')
  ok(summary.modules.length === (rawSummary.modules ?? []).length && summary.modules.length > 0, `${who}: every module of the filter survives (${summary.modules.length} of ${(rawSummary.modules ?? []).length})`, '')
  ok(summary.current.release_date === '2026-12-23', `${who}: release_date is read as 2026-12-23`, String(summary.current.release_date))
  readsOnlyWhatIsSent(who, 'summary.current', [rawSummary.current], READ.release)

  // list
  const rawList = data(id, 'list')
  const page = N.normalisePage(rawList)
  ok(page.rows.length === rawList.rows.length && page.rows[0].version === '1.0.0' && page.total === rawList.total, `${who}: list rows survive (${page.rows.length}) and total is ${page.total}`, '')
  readsOnlyWhatIsSent(who, 'list row', rawList.rows, READ.release)

  // detail (what the reader screen uses) and detail with docs (what the editor uses)
  const rawDetail = data(id, 'detail')
  const detail = N.normaliseDetail(rawDetail)
  ok(detail.items.length === rawDetail.items.length, `${who}: NO line is dropped by the normaliser (${detail.items.length} of ${rawDetail.items.length})`, `raw ${rawDetail.items.length}, kept ${detail.items.length}`)
  ok(detail.items.every((l: any) => l.title && KINDS.includes(l.kind)), `${who}: every line has a title and a known kind`, '')
  const rawKinds = Object.fromEntries(KINDS.map((k) => [k, rawDetail.items.filter((l: any) => l.kind === k).length]))
  const keptKinds = Object.fromEntries(KINDS.map((k) => [k, detail.items.filter((l: any) => l.kind === k).length]))
  ok(JSON.stringify(rawKinds) === JSON.stringify(keptKinds), `${who}: the lines per kind are the same before and after`, JSON.stringify(rawKinds) + ' vs ' + JSON.stringify(keptKinds))
  ok(KINDS.every((k) => detail.counts[k] === rawDetail.counts[k]), `${who}: counts per kind are read as sent (${JSON.stringify(detail.counts)})`, '')
  ok(detail.admin_actions === rawDetail.admin_actions, `${who}: admin_actions read (${detail.admin_actions})`, '')
  ok(detail.admin_actions === detail.items.filter((l: any) => l.admin_action).length, `${who}: admin_actions equals the lines that carry an action`, `${detail.admin_actions} vs ${detail.items.filter((l: any) => l.admin_action).length}`)
  ok(detail.docs.length === rawDetail.docs.length && detail.docs.every((d: any) => d.slug && d.title), `${who}: the doc index survives (${detail.docs.length})`, '')
  ok(isOwner ? typeof detail.rev === 'number' : detail.rev === null, `${who}: rev is ${isOwner ? 'a number for the owner' : 'null for a reader (CONTRACT: owners only)'} (${detail.rev})`, String(detail.rev))
  ok(page.rows[0].docs === detail.docs.length, `${who}: the list's doc count (${page.rows[0].docs}) equals the detail's doc index (${detail.docs.length})`, `list ${page.rows[0].docs}, detail ${detail.docs.length}`)
  readsOnlyWhatIsSent(who, 'release detail', [rawDetail], [...READ.release, ...READ.detail])
  readsOnlyWhatIsSent(who, 'line', rawDetail.items, READ.line, isOwner ? [] : ['refs'])
  readsOnlyWhatIsSent(who, 'doc index row', rawDetail.docs, READ.docIndex)
  ok(isOwner ? rawDetail.items.every((l: any) => 'refs' in l) : rawDetail.items.every((l: any) => !('refs' in l) || l.refs == null), `${who}: refs ${isOwner ? 'are sent to the owner' : 'are NOT sent to a reader'}`, '')

  // grouping by the screen's own helper must keep every line too, and the strip says what the real numbers say
  const grouped = GR.groupByKind(detail.items)
  const kept = grouped.reduce((sum: number, g: any) => sum + g.lines.length, 0)
  ok(kept === detail.items.length, `${who}: groupByKind keeps every line (${kept} of ${detail.items.length}) in ${grouped.length} groups: ${grouped.map((g: any) => g.heading + ' ' + g.lines.length).join(', ')}`, String(kept))
  console.log(`INFO ${who}: the strip reads: "${GR.tallyText(detail.counts)}" | ${GR.actionsText(detail.admin_actions) ?? '(no actions line)'} | ${GR.dateLine(detail)} | ${GR.shownText(detail.items.length, detail.items.length)}`)

  const edit = N.normaliseDetailWithDocs(data(id, 'detail-edit'))
  ok(edit.docs.every((d: any) => typeof d.body === 'string') && (isOwner ? edit.docs.every((d: any) => d.body.length > 100) : true), `${who}: the editor read keeps the body of every doc ${isOwner ? '(owner: each over 100 characters)' : ''}`, '')
  ok(edit.items.length === detail.items.length, `${who}: the editor read has the same ${edit.items.length} lines`, '')

  // one doc
  const rawDoc = data(id, 'doc')
  const doc = N.normaliseDoc(rawDoc)
  ok(doc.slug === 'how-releases-work' && doc.version === '1.0.0' && doc.body.length > 500 && doc.title === 'How releases work', `${who}: the doc is read (slug, version, title, ${doc.body.length} characters)`, JSON.stringify({ slug: doc.slug, version: doc.version, title: doc.title, len: doc.body.length }))
  ok(doc.prev === null && doc.next === null, `${who}: a single doc has no previous or next`, JSON.stringify([doc.prev, doc.next]))
  readsOnlyWhatIsSent(who, 'doc page', [rawDoc], [...READ.docIndex, ...READ.doc])

  // search
  for (const name of ['search', 'search-version']) {
    const raw = data(id, name)
    const s = N.normaliseSearch(raw)
    ok(s.results.length === raw.results.length, `${who}: ${name}: no hit is dropped (${s.results.length} of ${raw.results.length})`, `raw ${raw.results.length}, kept ${s.results.length}`)
    ok(s.query === raw.query && s.truncated === (raw.truncated === true), `${who}: ${name}: query "${s.query}" and truncated=${s.truncated} are read`, '')
    ok(s.results.every((r: any) => r.title && r.version && (r.type === 'doc' ? !!r.slug : KINDS.includes(r.kind))), `${who}: ${name}: every hit has a title and version, a doc has a slug, a line a kind`, '')
    if (raw.results.length) readsOnlyWhatIsSent(who, name + ' hit', raw.results, READ.search, ['slug', 'kind', 'module_label'])
  }

  // modules (owners)
  if (isOwner) {
    const rawModules = data(id, 'modules')
    const modules = N.normaliseModules(rawModules)
    ok(modules.length === rawModules.modules.length && modules.length > 5, `${who}: the editor's module list survives (${modules.length} of ${rawModules.modules.length})`, '')
    ok(modules.every((m: any) => m.link && m.label && m.label !== m.link), `${who}: each module has a link and its own label`, '')
  }
}

one('owner', ownerId, true)
for (const id of readerIds) one(`reader ${id}`, id, false)

// the visibility of lines between people must be monotone with their rights: an owner sees at least as many as anyone
const total = (id: string) => data(id, 'detail').items.length
console.log('\nINFO lines each person is shown of 1.0.0:', [ownerId, ...readerIds].map((id) => `${id}=${total(id)}`).join('  '))
ok(readerIds.every((id) => total(id) <= total(ownerId)), 'no reader is shown more lines than the owner', '')
console.log(`\n${passes} passed, ${fails} failed`)
process.exit(fails ? 1 : 0)
