// Re-apply the Master Setup session's committed change (cbd2cd77c: project priorities come from the organisation's own priority set) onto the cleaned ProjectController.
// usage: node lead_apply_priority.js <in> <out>
const fs = require('fs');
const [inFile, outFile] = process.argv.slice(2);
let s = fs.readFileSync(inFile, 'utf8');
const eol = s.includes('\r\n') ? '\r\n' : '\n';
const fail = (m) => { console.error('FAIL: ' + m); process.exit(1); };

// 1. the use line, after the last `use App\Services\TaskManagement\...;` line
const useRe = /^use App\\Services\\TaskManagement\\[A-Za-z]+;\r?$/gm;
let last = null; let m;
while ((m = useRe.exec(s)) !== null) last = m;
if (!last) fail('no use line to anchor on');
const at = last.index + last[0].length;
s = s.slice(0, at) + eol + 'use App\\Services\\TaskManagement\\TaskOptionSetService;' + s.slice(at);

// 2. the constant
const constRe = /^[ \t]*private const PRIORITIES = \['High', 'Medium', 'Low'\];\r?\n/m;
if (!constRe.test(s)) fail('PRIORITIES constant not found');
s = s.replace(constRe, () => '');

// 3. the usages (expect exactly 3 in the cleaned file)
const before = s.split('self::PRIORITIES').length - 1;
if (before !== 3) fail('expected 3 usages of self::PRIORITIES, found ' + before);
s = s.split("'priorities' => self::PRIORITIES").join("'priorities' => $this->priorityNames($context)");
s = s.split('Rule::in(self::PRIORITIES)').join('Rule::in($this->priorityNames($context))');
if (s.includes('self::PRIORITIES')) fail('a usage was left');

// 4. the helper, before the doc comment of projectValidator
const lines = s.split(/\r?\n/);
let idx = lines.findIndex((l) => /private function projectValidator\(/.test(l));
if (idx < 0) fail('projectValidator not found');
let top = idx;
while (top > 0 && /^\s*(\/\*\*|\*|\*\/|\/\/)/.test(lines[top - 1])) top--;
const helper = [
  "    /** The priorities a project may have: the tenant's legal set, the same one a task has (Urgent, High, Medium, Low and its own active priorities). */",
  '    private function priorityNames(array $context): array',
  '    {',
  "        return app(TaskOptionSetService::class)->priorityNames($context['sub_institute_id']);",
  '    }',
  '',
];
lines.splice(top, 0, ...helper);
fs.writeFileSync(outFile, lines.join(eol));
console.log('ok');
