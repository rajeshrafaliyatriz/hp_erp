#!/usr/bin/env node
/**
 * E2 census, part 2: the SCREENS of the front end (g2gv0).
 *
 * Re-run (from anywhere):
 *   node Docs/platform-services/field-settings/_evidence/census/census_ui.mjs [--g2g C:/path/to/g2gv0]
 *
 * It only READS g2gv0 and writes, next to this script:
 *   ui-forms-tables.csv   one row per .tsx file (not a test) under components/domain/** and app/**
 *   ui-summary.csv        module folder -> counts
 *   ui-scope.csv          how many .tsx files exist in each folder, scanned or not (the size of the blind spot)
 *   ui-screens.csv        one row per SCREEN: every entry of hooks/content-map-*.ts (menu access_link -> component) and every app/**\/page.tsx (URL -> file),
 *                         with the union of the kinds found in the import closure of its root file (4 hops, barrels passed through, same module folder, 80 files at most)
 *   ui-screens-files.csv  screen -> every file of its closure (so a menu row can be matched to the files that make it up)
 *   ui-api-calls.csv      UI file -> (verb, path) of every apiClient call it makes itself or through a services/lib/hooks function it uses (path as `api/...`,
 *                         parameters as `{}`), so a write route can be matched to the screens that call it
 *
 * KINDS (a file can have several; all are heuristics on the file TEXT, comments removed):
 *   form          contains `<form` or `<FormLayout` (the shared scaffold; it renders a <form>, read in components/shared/scaffolds/form-layout.tsx:16)
 *   modal-form    an input control sits INSIDE a Dialog / DialogContent / AlertDialog / Sheet / SheetContent / Drawer / RecordDrawer / Modal
 *                 element, or inside any element carrying role="dialog" / aria-modal (found by matching the open tag to its close tag)
 *   table         `<DataTable`, `<DataList`, `<ListPage`, `<Table`, `<TableRow` (and header, body, head, cell, footer), or a lower-case `<table`
 *   detail        the file name contains "detail" or "profile", or the path has an `[id]` folder
 *   import        a name (identifier, file name or string) that contains "Import" / "import" other than the keyword and a short stop list
 *                 (imported, imports, importing, important...), OR a file input whose accept= names csv / xls, OR parse...Csv
 *   export        a name that contains "export" other than the keyword `export`, OR a CSV helper (downloadCsv, createCsv, toCsv, csvEscape...),
 *                 OR text/csv together with createObjectURL / new Blob
 *   custom-fields the file IMPORTS `custom-fields-section` (the one shared custom-field component)
 * Extra kinds (the brief's goal names "a filter"; the checklist has a search surface): `filter` = FilterBar, a name ending in Filter, a `filters`
 *   token or the Filter icon (not the Array.filter( method); `search` = SearchInput / ListSearch / type=search / a Search placeholder / a search state.
 * Extra columns (not in the brief): `custom_field_table` = the table literal(s) the file passes as `recordTable=` to the shared section (exact: the record the fields belong to);
 *   `custom_field_allow_new` = 1 when the file passes `allowNew` (read in components/domain/organization/edit-employee/custom-fields-section.tsx:51-66: without it the section
 *   renders nothing for an unsaved record, so only a file with allowNew can show custom fields on a CREATE screen);
 *   `inputs` = the file has at least one input control anywhere; `cf_mention` = the text mentions custom fields at all;
 *   `git_state` = clean | modified | untracked, from READ-ONLY git (other sessions' unfinished files can then be left out of the denominator).
 *
 * BLIND SPOTS are listed in README.md. In short: per FILE not per form; a form body in a different file from its dialog is only seen as
 * `inputs`; a table built from a wrapper component named *Table is not seen; screens in components/ui, shared, profile, settings, shell
 * and auth are outside the brief's scope (see ui-scope.csv); a mention is not a proof the screen really imports or exports.
 */
import fs from 'node:fs';
import path from 'node:path';
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const argIdx = process.argv.indexOf('--g2g');
const G2G = path.resolve(argIdx > 0 ? process.argv[argIdx + 1] : path.join(HERE, '..', '..', '..', '..', '..', '..', 'g2gv0'));
if (!fs.existsSync(path.join(G2G, 'package.json'))) {
  console.error('g2gv0 not found at ' + G2G + ' (use --g2g)');
  process.exit(2);
}

const SCAN_ROOTS = ['components/domain', 'app'];
const SKIP_DIRS = new Set(['node_modules', '.next', '.git', 'dist', 'build', 'coverage']);
const IS_TEST = /(\.(test|spec|stories)\.tsx$)|(\/__tests__\/)|(\/__mocks__\/)/;

function walk(dir, out) {
  for (const e of fs.readdirSync(dir, { withFileTypes: true })) {
    if (SKIP_DIRS.has(e.name) || e.name.startsWith('.')) continue;
    const p = path.join(dir, e.name);
    if (e.isDirectory()) walk(p, out);
    else if (e.isFile()) out.push(p);
  }
}
const rel = (p) => path.relative(G2G, p).split(path.sep).join('/');

// ---- text helpers -------------------------------------------------------------------------------------------------
function stripComments(src) {
  // block comments only where a comment can start (line start, after whitespace, `{`, `(`, `,` or `;`), so a glob like "a/**/*.tsx" survives
  let s = src.replace(/(^|[\s{(;,])\/\*[\s\S]*?\*\//g, '$1');
  // whole-line // comments only (a `//` inside a URL string is left alone)
  s = s.replace(/^[ \t]*\/\/.*$/gm, '');
  return s;
}

const INPUT_RE = /<(Input|input|Textarea|textarea|Select|select|NativeSelect|Checkbox|Switch|Radio|RadioGroup|DatePicker|TimePicker|MonthPicker|SearchableSelect|FileUpload|Field|FormField|FormSection|FormLayout|Combobox|Slider)[\s>/]/;
const OVERLAY_NAMES = ['Dialog', 'DialogContent', 'AlertDialog', 'AlertDialogContent', 'Sheet', 'SheetContent', 'Drawer', 'DrawerContent', 'RecordDrawer', 'Modal'];

/** index of the `>` that ends the opening tag that starts at `i` (a `<`), skipping strings and {...} expressions; -1 if not found */
function openTagEnd(code, i) {
  let depth = 0;
  let quote = null;
  for (let k = i + 1; k < code.length; k++) {
    const c = code[k];
    if (quote) {
      if (c === '\\') k++;
      else if (c === quote) quote = null;
      continue;
    }
    if (c === '"' || c === "'" || c === '`') {
      quote = c;
      continue;
    }
    if (c === '{') depth++;
    else if (c === '}') depth--;
    else if (c === '>' && depth <= 0) return k;
  }
  return -1;
}

/** the text of the element whose opening tag starts at `start` with name `name` (up to its matching close), or '' for a self-closing tag */
function elementText(code, start, name) {
  const endOpen = openTagEnd(code, start);
  if (endOpen < 0) return '';
  if (code[endOpen - 1] === '/') return '';
  const re = new RegExp('<(/?)' + name.replace(/[.$]/g, '\\$&') + '(?![A-Za-z0-9_.$-])', 'g');
  re.lastIndex = endOpen;
  let depth = 1;
  let m;
  while ((m = re.exec(code))) {
    if (m[1] === '/') {
      depth--;
      if (depth === 0) return code.slice(start, m.index);
    } else {
      const e = openTagEnd(code, m.index);
      if (e > 0 && code[e - 1] !== '/') depth++;
    }
  }
  return code.slice(start); // unbalanced: take the rest of the file
}

function hasModalForm(code) {
  const starts = [];
  const reOpen = new RegExp('<(' + OVERLAY_NAMES.join('|') + ')(?![A-Za-z0-9_.$-])', 'g');
  let m;
  while ((m = reOpen.exec(code))) starts.push([m.index, m[1]]);
  const reRole = /role\s*=\s*["']dialog["']|aria-modal/g;
  while ((m = reRole.exec(code))) {
    const lt = code.lastIndexOf('<', m.index);
    if (lt < 0) continue;
    const nm = /^<([A-Za-z][A-Za-z0-9_.]*)/.exec(code.slice(lt, lt + 60));
    if (nm) starts.push([lt, nm[1]]);
  }
  for (const [idx, name] of starts) {
    const text = elementText(code, idx, name);
    if (text && INPUT_RE.test(text)) return true;
  }
  return false;
}

const TABLE_RE = /<(DataTable|DataList|ListPage|Table|TableHeader|TableBody|TableRow|TableHead|TableCell|TableFooter|table)[\s>/]/;
const FORM_RE = /<(form|FormLayout)[\s>/]/;
const CF_IMPORT_RE = /from\s+['"][^'"]*custom-fields-section['"]/;
const CF_MENTION_RE = /custom[-_ ]?field/i;

const IMPORT_STOP = new Set(['imported', 'imports', 'importing', 'importable', 'importer', 'importers', 're-import', 're-importing', 'already-imported', 'imported_at', 'imports_exports']);
const SHEET_TOKEN = /^(\.?csv|\.xlsx?|text\/csv|application\/vnd\.ms-excel|application\/vnd\.openxmlformats-officedocument\.spreadsheetml\.sheet|application\/csv)$/i;
/** an accept= list that holds ONLY spreadsheet types, or a short list (3 or fewer) that names csv. A document picker that lists .xls or .csv
 *  among .pdf, .doc, .png... (long list) is an attachment picker, not an import. */
function acceptsSpreadsheetOnly(code) {
  for (const m of code.matchAll(/accept\s*=\s*(?:\{\s*)?["'`]([^"'`]*)["'`]/g)) {
    const toks = m[1].split(',').map((t) => t.trim()).filter(Boolean);
    if (toks.length && (toks.every((t) => SHEET_TOKEN.test(t)) || (toks.length <= 3 && toks.some((t) => /csv/i.test(t))))) return true;
  }
  return false;
}
function mentionsImport(code) {
  let bareLabel = false;
  for (const m of code.matchAll(/[A-Za-z0-9_-]*[Ii]mport[A-Za-z0-9_-]*/g)) {
    const t = m[0];
    if (t === 'import') continue; // the ES keyword
    const l = t.toLowerCase();
    if (IMPORT_STOP.has(l) || l.includes('important') || l.includes('importance')) continue;
    if (t === 'Import') {
      bareLabel = true; // a button / title word: only counted with a second hint below
      continue;
    }
    return true;
  }
  if (acceptsSpreadsheetOnly(code)) return true;
  if (/\bparse[A-Za-z]*Csv\b/.test(code)) return true;
  if (bareLabel && /(csv|Csv|CSV|[Uu]pload|type\s*=\s*["']file["'])/.test(code)) return true;
  return false;
}
/** a filter control: FilterBar, a state or handler named ...Filter, a `filters` token or the Filter icon (NOT the Array.filter( method) */
function hasFilter(code) {
  const c = code.replace(/\.filter\s*\(/g, '.(');
  return /\bFilterBar\b|\b[a-z][A-Za-z0-9]*Filter\b|\b[Ff]ilters\b|<Filter[\s/>]|\bFilterIcon\b/.test(c);
}
/** a search box: SearchInput / ListSearch / type=search / a placeholder that says Search / a search state */
function hasSearch(code) {
  return /<(SearchInput|ListSearch)[\s/>]|type\s*=\s*["']search["']|placeholder\s*=\s*(\{\s*)?["'`][^"'`]*[Ss]earch|\bset(Search|SearchTerm|SearchQuery|Query)\b|\bsearch(Term|Text|Query)\b/.test(code);
}
function mentionsExport(code) {
  for (const m of code.matchAll(/[A-Za-z0-9_-]*[Ee]xport[A-Za-z0-9_-]*/g)) {
    if (m[0] !== 'export') return true; // `export` alone is the ES keyword
  }
  if (/\b(downloadCsv|createCsv|toCsv|toCsvValue|csvEscape|csvCell|buildCsv)\b/.test(code)) return true;
  if (/text\/csv/.test(code) && /(createObjectURL|new Blob)/.test(code)) return true;
  return false;
}

function isDetail(relPath) {
  const base = path.posix.basename(relPath, '.tsx');
  if (/detail|profile/i.test(base)) return true;
  return relPath.split('/').some((s) => s === '[id]' || s === '[...id]');
}

function moduleFolder(relPath) {
  const p = relPath.split('/');
  if (p[0] === 'components' && p[1] === 'domain') return { module: 'components/domain/' + (p[2] || ''), rest: p.slice(3, -1) };
  if (p[0] === 'app' && p[1] === 'module') return { module: 'app/module/' + (p.length > 3 ? p[2] : ''), rest: p.slice(3, -1) };
  return { module: 'app/' + (p.length > 2 ? p[1] : '(root)'), rest: p.slice(2, -1) };
}

// ---- scan ---------------------------------------------------------------------------------------------------------
const files = [];
for (const r of SCAN_ROOTS) walk(path.join(G2G, r), files);
const tsx = files.filter((f) => f.endsWith('.tsx')).map(rel).sort();
const scanned = tsx.filter((f) => !IS_TEST.test(f));

// git state, READ-ONLY (GIT_OPTIONAL_LOCKS=0 so even the index is not refreshed): other sessions have uncommitted work in this repo,
// and the main session may want to leave those files out of the denominator.
const gitState = new Map();
let gitHead = 'unknown';
try {
  const env = { ...process.env, GIT_OPTIONAL_LOCKS: '0' };
  const run = (args) => execFileSync('git', ['-C', G2G, ...args], { env, encoding: 'utf8', maxBuffer: 64 * 1024 * 1024 }).split(/\r?\n/).filter(Boolean);
  gitHead = run(['rev-parse', '--short', 'HEAD'])[0] + ' on ' + run(['rev-parse', '--abbrev-ref', 'HEAD'])[0];
  for (const f of run(['ls-files', '-m', '--', 'components/domain', 'app'])) gitState.set(f, 'modified');
  for (const f of run(['ls-files', '-o', '--exclude-standard', '--', 'components/domain', 'app'])) gitState.set(f, 'untracked');
} catch (e) {
  gitHead = 'git not available';
}

const rows = [];
for (const f of scanned) {
  const raw = fs.readFileSync(path.join(G2G, f), 'utf8').replace(/^\uFEFF/, '');
  const code = stripComments(raw);
  const lines = raw === '' ? 0 : raw.split(/\r?\n/).length - (/\r?\n$/.test(raw) ? 1 : 0);
  const k = {
    form: FORM_RE.test(code),
    'modal-form': hasModalForm(code),
    table: TABLE_RE.test(code),
    detail: isDetail(f),
    import: mentionsImport(code),
    export: mentionsExport(code),
    'custom-fields': CF_IMPORT_RE.test(code),
    filter: hasFilter(code),
    search: hasSearch(code),
  };
  const { module, rest } = moduleFolder(f);
  rows.push({
    module_folder: module,
    file: f,
    kinds: Object.keys(k).filter((x) => k[x]).join('|'),
    lines,
    sub_folder: rest.slice(0, 2).join('/'),
    form: +k.form,
    modal_form: +k['modal-form'],
    table: +k.table,
    detail: +k.detail,
    import: +k.import,
    export: +k.export,
    custom_fields: +k['custom-fields'],
    custom_field_allow_new: k['custom-fields'] ? +(code.match(/<CustomFieldsSection[\s\S]*?\/>/g) || []).some((el) => /\ballowNew\b/.test(el)) : 0,
    custom_field_table: k['custom-fields'] ? [...new Set([...code.matchAll(/recordTable\s*=\s*(?:"([A-Za-z0-9_]+)"|'([A-Za-z0-9_]+)'|\{\s*['"]([A-Za-z0-9_]+)['"]\s*\}|\{([^}]+)\})/g)].map((m) => m[1] || m[2] || m[3] || '(expression: ' + m[4].trim() + ')'))].join('|') : '',
    filter: +k.filter,
    search: +k.search,
    inputs: +INPUT_RE.test(code),
    cf_mention: +CF_MENTION_RE.test(code),
    git_state: gitState.get(f) || 'clean',
  });
}
rows.sort((a, b) => (a.module_folder < b.module_folder ? -1 : a.module_folder > b.module_folder ? 1 : a.file < b.file ? -1 : 1));

// ---- write --------------------------------------------------------------------------------------------------------
const esc = (v) => {
  const s = String(v);
  return /[",\n\r]/.test(s) ? '"' + s.replace(/"/g, '""') + '"' : s;
};
const toCsv = (cols, data) => [cols.join(','), ...data.map((r) => cols.map((c) => esc(r[c])).join(','))].join('\n') + '\n';

const cols = ['module_folder', 'file', 'kinds', 'lines', 'sub_folder', 'form', 'modal_form', 'table', 'detail', 'import', 'export', 'custom_fields', 'custom_field_table', 'custom_field_allow_new', 'filter', 'search', 'inputs', 'cf_mention', 'git_state'];
fs.writeFileSync(path.join(HERE, 'ui-forms-tables.csv'), toCsv(cols, rows));

const agg = new Map();
for (const r of rows) {
  const a = agg.get(r.module_folder) || { module_folder: r.module_folder, files: 0, form: 0, modal_form: 0, form_union: 0, table: 0, detail: 0, import: 0, export: 0, custom_fields: 0, filter: 0, search: 0, inputs_only: 0, not_committed: 0, lines: 0 };
  a.files++;
  a.form += r.form;
  a.modal_form += r.modal_form;
  a.form_union += +(r.form || r.modal_form);
  a.table += r.table;
  a.detail += r.detail;
  a.import += r.import;
  a.export += r.export;
  a.custom_fields += r.custom_fields;
  a.filter += r.filter;
  a.search += r.search;
  a.inputs_only += +(r.inputs && !r.form && !r.modal_form);
  a.not_committed += +(r.git_state !== 'clean');
  a.lines += r.lines;
  agg.set(r.module_folder, a);
}
const scols = ['module_folder', 'files', 'form', 'modal_form', 'form_union', 'table', 'detail', 'import', 'export', 'custom_fields', 'filter', 'search', 'inputs_only', 'not_committed', 'lines'];
const sdata = [...agg.values()].sort((a, b) => (a.module_folder < b.module_folder ? -1 : 1));
const total = { module_folder: 'TOTAL' };
for (const c of scols.slice(1)) total[c] = sdata.reduce((s, r) => s + r[c], 0);
fs.writeFileSync(path.join(HERE, 'ui-summary.csv'), toCsv(scols, [...sdata, total]));

// ---- screens: which menu link mounts which component, and what sits under it ----------------------------------------------------------------------
// Source 1: hooks/content-map-*.ts  (read in source: hooks/use-content-map.ts keys one file per module; each entry is { accessLink, component }).
// Source 2: app/**/page.tsx          (a Next.js route; its URL is its folder path).
// For every screen the IMPORT CLOSURE of its root file is walked (static imports, `export ... from`, `import('...')`), up to 4 hops (a barrel index.ts costs one hop and is
// only passed through), staying inside the root's own module folder (pages: the folder of their first components/domain import), at most 80 files. The union of the
// closure's kinds is the screen's kinds.
const ALIAS = [
  ['@/domain/', 'components/domain/'], ['@/components/', 'components/'], ['@/ui/', 'components/ui/'], ['@/shared/', 'components/shared/'],
  ['@/services/', 'services/'], ['@/lib/', 'lib/'], ['@/hooks/', 'hooks/'], ['@/types/', 'types/'], ['@/', ''],
];
const EXT = ['.tsx', '.ts', '/index.tsx', '/index.ts'];
const fileExists = (p) => { try { return fs.statSync(path.join(G2G, p)).isFile(); } catch { return false; } };
function resolveImport(fromFile, spec) {
  let base = null;
  if (spec.startsWith('.')) base = path.posix.normalize(path.posix.join(path.posix.dirname(fromFile), spec));
  else for (const [a, b] of ALIAS) if (spec.startsWith(a)) { base = b + spec.slice(a.length); break; }
  if (base === null) return null;
  for (const e of EXT) if (fileExists(base + e)) return base + e;
  return fileExists(base) ? base : null;
}
const rowByFile = new Map(rows.map((r) => [r.file, r]));
const importsOf = new Map();
function importSpecs(file) {
  if (importsOf.has(file)) return importsOf.get(file);
  const specs = [];
  try {
    const code = stripComments(fs.readFileSync(path.join(G2G, file), 'utf8'));
    for (const m of code.matchAll(/(?:import|export)\s+(?:[^'";]*?\s+from\s+)?['"]([^'"]+)['"]/g)) specs.push(m[1]);
    for (const m of code.matchAll(/import\(\s*['"]([^'"]+)['"]\s*\)/g)) specs.push(m[1]);
  } catch { /* unreadable: no imports */ }
  importsOf.set(file, specs);
  return specs;
}
/** a .ts file inside components/domain or app (a barrel `index.ts`, a local hook): not a screen file, but the walk passes through it */
const isPassThrough = (f) => /\.ts$/.test(f) && !/\.d\.ts$/.test(f) && /^(components\/domain|app)\//.test(f);
function closure(root, pageMode) {
  const modOf = (f) => moduleFolder(f).module;
  let allowed = pageMode ? null : modOf(root);
  const seen = new Map([[root, 0]]);
  const counted = () => [...seen.keys()].filter((f) => rowByFile.has(f)).length;
  let frontier = [root];
  for (let hop = 1; hop <= 4 && counted() < 80; hop++) { // 4 hops: a barrel index.ts costs one
    const next = [];
    for (const f of frontier) {
      for (const spec of importSpecs(f)) {
        const t = resolveImport(f, spec);
        if (!t || seen.has(t) || !(rowByFile.has(t) || isPassThrough(t))) continue; // scanned .tsx files carry kinds; barrels are only passed through
        if (allowed === null && rowByFile.has(t)) allowed = t.startsWith('components/domain/') ? modOf(t) : modOf(root);
        if (modOf(t) !== allowed && modOf(t) !== modOf(root)) continue;
        seen.set(t, hop);
        next.push(t);
        if (counted() >= 80) break;
      }
    }
    frontier = next;
  }
  for (const f of [...seen.keys()]) if (!rowByFile.has(f)) seen.delete(f); // barrels leave no trace in the result
  return seen;
}
const KIND_COLS = ['form', 'modal_form', 'table', 'detail', 'import', 'export', 'custom_fields', 'filter', 'search'];
const screens = [];
const screenFiles = [];
function addScreen(source, accessLink, menuId, submenuId, component, rootFile, pageMode) {
  const seen = rootFile && (rowByFile.has(rootFile) || isPassThrough(rootFile)) ? closure(rootFile, pageMode) : new Map();
  const s = { source, access_link: accessLink, menu_id: menuId, submenu_id: submenuId, component, root_file: rootFile || '(unresolved)', files: seen.size };
  for (const c of KIND_COLS) s[c] = 0;
  for (const f of seen.keys()) for (const c of KIND_COLS) s[c] = Math.max(s[c], rowByFile.get(f)[c]);
  screens.push(s);
  for (const [f, hop] of seen) screenFiles.push({ source, access_link: accessLink, file: f, hops: hop });
}
// navigation constants (lib/gtg-navigation.ts: `export const NAME = '/module/...'`, the value sometimes on the next line)
const navConst = new Map();
try {
  const nav = fs.readFileSync(path.join(G2G, 'lib/gtg-navigation.ts'), 'utf8');
  for (const m of nav.matchAll(/export const ([A-Z0-9_]+)\s*=\s*['"`]([^'"`]+)['"`]/g)) navConst.set(m[1], m[2]);
} catch { /* no constants */ }
for (const name of fs.readdirSync(path.join(G2G, 'hooks')).filter((n) => /^content-map-.+\.ts$/.test(n) && n !== 'content-map-utils.ts').sort()) {
  const code = stripComments(fs.readFileSync(path.join(G2G, 'hooks', name), 'utf8'));
  const comps = new Map();
  for (const m of code.matchAll(/const\s+(\w+)\s*=\s*createLazyComponent\(\s*\(\)\s*=>\s*import\(\s*['"]([^'"]+)['"]\s*\)/g)) comps.set(m[1], m[2]);
  for (const m of code.matchAll(/\{\s*([^{}]*?)\bcomponent:\s*(\w+)\s*[,}]/g)) {
    const props = m[1];
    const al = /accessLink:\s*(?:'([^']*)'|"([^"]*)"|([A-Z0-9_]+))/.exec(props);
    const link = al ? (al[1] ?? al[2] ?? navConst.get(al[3]) ?? '(unresolved constant ' + al[3] + ')') : '';
    const menuId = (/\bmenuId:\s*'?(\d+)'?/.exec(props) || [])[1] || '';
    const submenuId = (/\bsubmenuId:\s*'?(\d+)'?/.exec(props) || [])[1] || '';
    const spec = comps.get(m[2]);
    const root = spec ? resolveImport('hooks/' + name, spec) : null;
    addScreen('hooks/' + name, link || '(menuId ' + menuId + ' / submenuId ' + submenuId + ')', menuId, submenuId, m[2], root, false);
  }
}
for (const f of scanned.filter((x) => x.startsWith('app/') && x.endsWith('/page.tsx'))) {
  const url = '/' + f.slice('app/'.length, -'/page.tsx'.length).split('/').filter((s) => !/^\(.*\)$/.test(s)).join('/');
  addScreen('app page', url === '/' ? '/' : url, '', '', path.posix.basename(path.posix.dirname(f)), f, true);
}
screens.sort((a, b) => (a.source + a.access_link < b.source + b.access_link ? -1 : 1));
fs.writeFileSync(path.join(HERE, 'ui-screens.csv'), toCsv(['source', 'access_link', 'menu_id', 'submenu_id', 'component', 'root_file', 'files', ...KIND_COLS], screens));
fs.writeFileSync(path.join(HERE, 'ui-screens-files.csv'), toCsv(['source', 'access_link', 'file', 'hops'], screenFiles));

// ---- API calls: which UI file reaches which route -------------------------------------------------------------------------------------------------
// The client is `apiClient.<verb>('<path>')` (services/core/api-client.ts; its base URL is `/api`, lib/api-config.ts resolveApiBaseUrl), mostly wrapped by a function in
// services/** that a screen imports. Per file under services/, lib/, hooks/, components/domain/ and app/ every apiClient call is read (verb, path, the function that holds it).
// A UI file is linked to a call when it holds the call itself, or imports a module (following `export ... from`, 3 hops) that holds a function whose NAME the file uses.
// Path normalisation: a template part `${...}` or a `{param}` becomes `{}`; the query string is dropped; the path is prefixed with `api/` so it can be compared with
// `php artisan route:list` URIs. Blind spots: calls built from variables, a plain `fetch(`, and a function name that is reused (a generic name is ignored).
const CALL_RE = /apiClient\.(get|getBlob|getFile|post|postForm|put|putForm|patch|delete|deleteWithBody)\s*(?:<[^()]*>)?\s*\(\s*(['"`])((?:\\.|(?!\2)[^\\])*)\2/g;
const CALL_CONST_RE = /apiClient\.(get|getBlob|getFile|post|postForm|put|putForm|patch|delete|deleteWithBody)\s*(?:<[^()]*>)?\s*\(\s*([A-Za-z_]\w*)\s*(?:\+\s*(['"`])((?:\\.|(?!\3)[^\\])*)\3)?\s*[,)]/g;
const VERB = { get: 'GET', getBlob: 'GET', getFile: 'GET', post: 'POST', postForm: 'POST', put: 'PUT', putForm: 'PUT', patch: 'PATCH', delete: 'DELETE', deleteWithBody: 'DELETE' };
const GENERIC_FN = new Set(['get', 'set', 'list', 'create', 'update', 'delete', 'remove', 'save', 'load', 'fetch', 'post', 'put', 'patch', 'request', 'send', 'run', 'open', 'close', 'add', 'apply', 'check', 'find', 'read', 'write', 'call', 'execute', 'handle', 'submit', 'all', 'one', 'index', 'show', 'store', 'destroy', 'edit', 'default']);
function normPath(raw) {
  const p = raw.split('?')[0].replace(/\$\{[^}]*\}/g, '\u0001');
  const segs = p.split('/').filter(Boolean).map((s) => (s === '\u0001' ? '{}' : s.replace(/\u0001/g, ''))).filter(Boolean);
  return 'api/' + segs.join('/');
}
function enclosingFunction(text, index) {
  const before = text.slice(Math.max(0, index - 3000), index).split('\n');
  for (let i = before.length - 1; i >= Math.max(0, before.length - 60); i--) {
    const l = before[i];
    const m = /^\s{0,8}(?:export\s+)?(?:async\s+)?function\s+(\w+)/.exec(l) || /^\s{0,8}(?:export\s+)?const\s+(\w+)\s*(?::[^=]+)?=\s*(?:async\s*)?(?:\(|[A-Za-z_]\w*\s*=>)/.exec(l)
      || /^\s{0,8}(\w+)\s*:\s*(?:async\s*)?(?:\(|[A-Za-z_]\w*\s*=>)/.exec(l) || /^\s{0,8}(?:async\s+)?(\w+)\s*(?:<[^>]*>)?\s*\([^)]*\)\s*(?::[^{=]+)?\{\s*$/.exec(l);
    if (m && !['if', 'for', 'while', 'switch', 'catch', 'function', 'return'].includes(m[1])) return m[1];
  }
  return '';
}
/** the exported object literal the call sits in (`export const crmService = {`), '' when the call is in a plain function */
function enclosingObject(text, index) {
  const before = text.slice(0, index);
  const m = [...before.matchAll(/(?:^|\n)(?:export\s+)?const\s+(\w+)\s*(?::[^=\n]+)?=\s*\{\s*(?:\n|$)/g)];
  return m.length ? m[m.length - 1][1] : '';
}
const callsByFile = new Map();
const apiScanFiles = [];
for (const d of ['services', 'lib', 'hooks', 'components', 'app']) if (fs.existsSync(path.join(G2G, d))) walk(path.join(G2G, d), apiScanFiles);
for (const abs of apiScanFiles) {
  if (!/\.(ts|tsx)$/.test(abs) || /\.(test|spec)\.tsx?$/.test(abs)) continue;
  const f = rel(abs);
  const text = fs.readFileSync(abs, 'utf8');
  if (!text.includes('apiClient.')) continue;
  const code = stripComments(text);
  const consts = new Map(); // file-level `const BASE = '/competency/approvals'` style constants, so `${BASE}/${id}` and `BASE + '/x'` resolve
  for (const m of code.matchAll(/(?:^|\n)\s*(?:export\s+)?const\s+([A-Za-z_]\w*)\s*(?::\s*string\s*)?=\s*(['"`])((?:\\.|(?!\2)[^\\$])*)\2\s*(?:as const)?\s*[;\n]/g)) consts.set(m[1], m[3]);
  const sub = (s) => s.replace(/\$\{\s*([A-Za-z_]\w*)\s*\}/g, (all, n) => (consts.has(n) ? consts.get(n) : all));
  const list = [];
  for (const m of code.matchAll(CALL_RE)) list.push({ fn: enclosingFunction(code, m.index), obj: enclosingObject(code, m.index), verb: VERB[m[1]], path: normPath(sub(m[3])) });
  // first argument is a constant: apiClient.get(BASE) or apiClient.get(BASE + '/x') or apiClient.get(BASE + `/${id}`)
  for (const m of code.matchAll(CALL_CONST_RE)) {
    if (!consts.has(m[2])) continue;
    list.push({ fn: enclosingFunction(code, m.index), obj: enclosingObject(code, m.index), verb: VERB[m[1]], path: normPath(consts.get(m[2]) + (m[4] ? sub(m[4]) : '')) });
  }
  if (list.length) callsByFile.set(f, list);
}
function reexportReach(file, depth, acc) {
  if (acc.has(file) || depth < 0) return;
  acc.add(file);
  if (!/^(services|lib|hooks)\//.test(file)) return;
  try {
    const code = stripComments(fs.readFileSync(path.join(G2G, file), 'utf8'));
    for (const m of code.matchAll(/export\s+(?:\*|\{[^}]*\})(?:\s+as\s+\w+)?\s+from\s+['"]([^'"]+)['"]/g)) {
      const t = resolveImport(file, m[1]);
      if (t) reexportReach(t, depth - 1, acc);
    }
  } catch { /* skip */ }
}
// a function counts as USED when the file calls it (`name(`), imports it by name (`import { name } from`), reaches it as a member (`service.name`, also as a callback)
// or destructures it (`const { name } = service`); a bare word in a string or a prop is not enough
const fnRe = new Map();
const wordRe = (w) => {
  if (!fnRe.has(w)) {
    const call = new RegExp('\\b' + w + '\\s*\\(');
    const imp = new RegExp('import\\s*\\{[^}]*\\b' + w + '\\b[^}]*\\}\\s*from');
    const member = new RegExp('\\.\\s*' + w + '\\b');
    const destructure = new RegExp('(?:const|let)\\s*\\{[^}]*\\b' + w + '\\b[^}]*\\}\\s*=');
    fnRe.set(w, { test: (code) => call.test(code) || imp.test(code) || member.test(code) || destructure.test(code) });
  }
  return fnRe.get(w);
};
const apiRows = new Set();
for (const r of rows) {
  const code = stripComments(fs.readFileSync(path.join(G2G, r.file), 'utf8'));
  for (const c of callsByFile.get(r.file) || []) apiRows.add([r.file, c.verb, c.path, 'direct' + (c.fn ? '#' + c.fn : '')].join('\t'));
  const reach = new Set();
  for (const spec of importSpecs(r.file)) {
    const t = resolveImport(r.file, spec);
    if (t && /^(services|lib|hooks)\//.test(t)) reexportReach(t, 3, reach);
  }
  for (const mod of reach) {
    for (const c of callsByFile.get(mod) || []) {
      if (!c.fn) continue;
      // a generic name (submit, list, create...) only counts when the file calls it on the service object: `crmService.create(`
      const generic = c.fn.length < 4 || GENERIC_FN.has(c.fn);
      const used = generic ? Boolean(c.obj) && new RegExp('\\b' + c.obj + '\\s*\\.\\s*' + c.fn + '\\s*\\(').test(code) : wordRe(c.fn).test(code);
      if (used) apiRows.add([r.file, c.verb, c.path, mod + '#' + (c.obj ? c.obj + '.' : '') + c.fn].join('\t'));
    }
  }
}
// calls held by files outside the UI scan (components/settings, shell ...) are kept as `direct` rows too, so a route is known to have a front-end caller
for (const [f, list] of callsByFile) {
  if (rowByFile.has(f) || !/^(components|app)\//.test(f)) continue;
  for (const c of list) apiRows.add([f, c.verb, c.path, 'direct, outside the UI scan' + (c.fn ? '#' + c.fn : '')].join('\t'));
}
const apiCallRows = [...apiRows].sort().map((l) => { const [ui_file, verb, p, via] = l.split('\t'); return { ui_file, verb, path: p, via }; });
fs.writeFileSync(path.join(HERE, 'ui-api-calls.csv'), toCsv(['ui_file', 'verb', 'path', 'via'], apiCallRows));
const callSites = [...callsByFile.values()].reduce((s, l) => s + l.length, 0);

// scope: every .tsx outside the scanned roots, by top folder, so the blind spot has a size
const outside = new Map();
function countDir(dir, label) {
  const all = [];
  if (fs.existsSync(dir)) walk(dir, all);
  outside.set(label, all.filter((f) => f.endsWith('.tsx') && !IS_TEST.test(rel(f))).length);
}
for (const d of fs.readdirSync(path.join(G2G, 'components'), { withFileTypes: true })) {
  if (d.isDirectory() && d.name !== 'domain') countDir(path.join(G2G, 'components', d.name), 'components/' + d.name);
}
countDir(path.join(G2G, 'packages'), 'packages');
countDir(path.join(G2G, 'lib'), 'lib');
countDir(path.join(G2G, 'hooks'), 'hooks');
const scopeRows = [
  { folder: 'components/domain', tsx_files: scanned.filter((f) => f.startsWith('components/domain/')).length, scanned: 'yes' },
  { folder: 'app', tsx_files: scanned.filter((f) => f.startsWith('app/')).length, scanned: 'yes' },
  ...[...outside.entries()].sort().map(([folder, n]) => ({ folder, tsx_files: n, scanned: 'no (outside the brief)' })),
  { folder: 'test files skipped under components/domain and app', tsx_files: tsx.length - scanned.length, scanned: 'no (tests)' },
];
fs.writeFileSync(path.join(HERE, 'ui-scope.csv'), toCsv(['folder', 'tsx_files', 'scanned'], scopeRows));

console.log('g2gv0                  :', G2G);
console.log('tsx files scanned      :', rows.length, '(tests skipped: ' + (tsx.length - scanned.length) + ')');
console.log('module folders         :', agg.size);
console.log('form (<form/FormLayout):', total.form, '| modal-form:', total.modal_form, '| union:', total.form_union);
console.log('table:', total.table, '| detail:', total.detail, '| import:', total.import, '| export:', total.export, '| custom-fields:', total.custom_fields, '| filter:', total.filter, '| search:', total.search, '| inputs-only:', total.inputs_only);
console.log('git (read-only)        :', gitHead, '| files modified or untracked in the scanned folders:', total.not_committed);
const cm = screens.filter((s) => s.source.startsWith('hooks/'));
console.log('screens (content map)  :', cm.length, '| unresolved component file:', cm.filter((s) => s.root_file === '(unresolved)').length, '| app pages:', screens.length - cm.length);
console.log('apiClient call sites   :', callSites, 'in', callsByFile.size, 'files | UI file -> route links:', apiCallRows.length, 'from', new Set(apiCallRows.map((x) => x.ui_file)).size, 'UI files');
console.log('wrote                  : ui-forms-tables.csv, ui-summary.csv, ui-scope.csv, ui-screens.csv, ui-screens-files.csv, ui-api-calls.csv in', HERE);
