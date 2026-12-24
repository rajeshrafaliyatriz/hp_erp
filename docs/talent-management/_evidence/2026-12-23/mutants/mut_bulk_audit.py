"""Mutants for the Audit hand-over of the three bulk routes (23 Dec 2026). The controller is restored from a byte copy and compared; a deletion is replaced by a comment, never by nothing."""
import hashlib
import subprocess

ROOT = 'C:/Users/MILAN/Downloads/hp_erp/'
P = ROOT + 'app/Http/Controllers/talent/BulkApplicationController.php'
TEST = 'tests/Feature/Talent/BulkAuditHandOverTest.php'

orig = open(P, 'rb').read()
sha = hashlib.sha256(orig).hexdigest()
text = orig.decode('utf-8')

M = [
    ('tellAudit hands nothing at all',
     "$request->attributes->set('audit.floor.with', ['detail' => $detail] + $numbers);",
     "// mutant: nothing handed over"),
    ('the numbers are dropped, only the phrase is handed',
     "['detail' => $detail] + $numbers",
     "['detail' => $detail]"),
    ('the recruiter is never named',
     "'recruiter ' . ($this->recruiterName($tenant, $recruiterId) ?? 'chosen from the hiring team')",
     "'recruiter chosen from the hiring team'"),
    ('removal is worded as an assignment',
     "($recruiterId === null ? 'recruiter removed' : 'recruiter '",
     "($recruiterId === null ? 'recruiter chosen' : 'recruiter '"),
    ('the skipped count is always 0',
     "['candidates' => $result['updated'], 'skipped' => count($result['skipped'])]\n        );\n\n        return $this->ok(\n            ($recruiterId",
     "['candidates' => $result['updated'], 'skipped' => 0]\n        );\n\n        return $this->ok(\n            ($recruiterId"),
    ('the candidate count is the number asked for, not the number changed',
     "self::candidates($result['updated']) . ')',\n            ['candidates' => $result['updated'], 'skipped' => count($result['skipped'])]\n        );\n\n        return $this->ok(\n            ($recruiterId",
     "self::candidates(count($request->input('application_ids'))) . ')',\n            ['candidates' => $result['updated'], 'skipped' => count($result['skipped'])]\n        );\n\n        return $this->ok(\n            ($recruiterId"),
    ('one candidate is said in the plural',
     "return $count . ($count === 1 ? ' candidate' : ' candidates');",
     "return $count . ' candidates';"),
    ('the tag names leak into the phrase',
     "$add === [] ? '' : 'adding ' . self::tagsPhrase(count($add))",
     "$add === [] ? '' : 'adding ' . implode('/', $add)"),
    ('the tags to remove are left out of the phrase',
     "$remove === [] ? '' : 'removing ' . self::tagsPhrase(count($remove))",
     "''"),
    ('one tag is said in the plural',
     "return $count . ($count === 1 ? ' tag' : ' tags');",
     "return $count . ' tags';"),
    ('the subject is no longer cleaned of addresses',
     "return trim((string) preg_replace('/\\S+@\\S+/u', '(address left out)', $subject));",
     "return trim($subject);"),
    ('the message body leaks into the phrase',
     "'(subject \"' . self::subjectForAudit($subject) . '\": '",
     "'(subject \"' . self::subjectForAudit($subject) . '\" body ' . $body . ': '"),
    ('the not-tried clause is dropped',
     "($notTried > 0 ? ', stopped early with ' . $notTried . ' not tried' : '')",
     "''"),
    ('a closed gate still hands counts',
     "$result['mail_open'] ? ['sent' => $result['counts']['sent'], 'not_sent' => $result['counts']['not_sent'], 'failed' => $result['counts']['failed']] : []",
     "['sent' => $result['counts']['sent'], 'not_sent' => $result['counts']['not_sent'], 'failed' => $result['counts']['failed']]"),
    ('a closed gate is worded as if it had sent',
     "\"nothing sent, the organisation's e-mail is switched off\"",
     "'0 sent, 0 not sent, 0 failed'"),
    ('a recipient is added to the handed facts',
     "['sent' => $result['counts']['sent'], 'not_sent' => $result['counts']['not_sent'], 'failed' => $result['counts']['failed']] : []",
     "['sent' => $result['counts']['sent'], 'not_sent' => $result['counts']['not_sent'], 'failed' => $result['counts']['failed'], 'first' => (string) ($result['results'][0]['name'] ?? '')] : []"),
]

bad = 0
try:
    for index, (name, old, new) in enumerate(M):
        count = text.count(old)
        assert count == 1, (index, name, count)
        mutated = text.replace(old, new)
        assert mutated != text
        open(P, 'wb').write(mutated.encode('utf-8'))
        lint = subprocess.run(['php', '-l', P], capture_output=True, text=True)
        if lint.returncode != 0:
            print('NOT COMPILABLE', index, name, lint.stdout.strip()[:120], flush=True)
            bad += 1
            continue
        r = subprocess.run(['php', 'vendor/phpunit/phpunit/phpunit', '-c', 'phpunit.xml', TEST], capture_output=True, text=True, cwd=ROOT[:-1])
        killed = 'OK (' not in r.stdout
        print(('KILLED   ' if killed else 'SURVIVED '), index, name, flush=True)
        bad += 0 if killed else 1
finally:
    open(P, 'wb').write(orig)
    assert hashlib.sha256(open(P, 'rb').read()).hexdigest() == sha, 'NOT RESTORED'
print('survivors or uncompilable:', bad, '| file restored byte for byte')
