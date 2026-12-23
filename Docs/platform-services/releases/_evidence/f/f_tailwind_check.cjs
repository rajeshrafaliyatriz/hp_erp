// Compiles the classes of the Releases screen with the project's own Tailwind and checks that the unusual ones (container queries, arbitrary variants, colour mixes) really produce CSS.
const fs = require('node:fs')
const path = require('node:path')
const ROOT = 'C:/Users/MILAN/Downloads/g2gv0'
const read = (file) => fs.readFileSync(file, 'utf8')

function walk(dir) {
  return fs.readdirSync(dir, { withFileTypes: true }).flatMap((entry) => {
    const full = path.join(dir, entry.name)
    return entry.isDirectory() ? walk(full) : /\.(tsx|ts)$/.test(entry.name) && !/\.test\./.test(entry.name) ? [full] : []
  })
}

;(async () => {
  const { compile } = await import(`file:///${ROOT}/node_modules/tailwindcss/dist/lib.mjs`)
  const compiler = await compile("@import 'tailwindcss';", {
    base: ROOT,
    loadStylesheet: async (id, base) => {
      const file = id === 'tailwindcss' ? `${ROOT}/node_modules/tailwindcss/index.css` : path.resolve(base, id)
      return { path: file, base: path.dirname(file), content: read(file) }
    },
  })
  const files = [...walk(`${ROOT}/components/domain/releases`), ...walk(`${ROOT}/app/platform-services/releases`)]
  const candidates = new Set()
  for (const file of files) for (const token of read(file).match(/[^\s"'`{}]+/g) ?? []) candidates.add(token)
  const css = compiler.build([...candidates])

  const mustHave = [
    ['container query: two columns', '@container (width >= 48rem)'],
    ['container query: three columns', '@container (width >= 64rem)'],
    ['dark link colour', 'color-mix(in oklab,var(--primary) 80%,white)'],
    ['error text mix', 'color-mix(in oklab,var(--destructive) 55%,var(--foreground))'],
    ['danger fill', 'color-mix(in oklab,var(--destructive) 75%,black)'],
    ['field error override', '& p.text-destructive'],
    ['dialog close button enlarged', 'button:last-child'],
    ['sticky rail', 'position: sticky'],
    ['tabular figures', 'tabular-nums'],
    ['reader measure', 'max-width: 68ch'],
  ]
  let bad = 0
  for (const [name, needle] of mustHave) {
    const ok = css.includes(needle)
    if (!ok) bad += 1
    console.log(`${ok ? 'ok  ' : 'MISS'} ${name}`)
  }
  console.log(`candidates ${candidates.size}, css ${css.length} bytes, missing ${bad}`)
  fs.writeFileSync(`${process.argv[2] ?? 'out'}.css`, css)
})().catch((error) => { console.error(error); process.exit(1) })
