"""Mutation run for B3 (bulk e-mail batch). Each mutant: apply one text change to one production file, run the batch test class, record which tests fail, restore the file from the saved copy and verify it byte for byte.
Run from the repository root:  python BEB_mutants_b3.py <out file>
"""
import hashlib, os, re, shutil, subprocess, sys

REPO = r'C:\Users\MILAN\Downloads\hp_erp'
SP = r'C:\Users\MILAN\AppData\Local\Temp\claude\c--Users-MILAN-Downloads-hp-erp\a7b0d76c-1334-4a45-9b3a-938e9587fe71\scratchpad'
FIXED = os.path.join(SP, 'BEB_fixed')
FILES = {
    'service': ('app/Services/Talent/BulkApplicationService.php', 'BulkApplicationService.php'),
    'batch': ('app/Services/Talent/BulkEmailBatch.php', 'BulkEmailBatch.php'),
    'controller': ('app/Http/Controllers/talent/BulkApplicationController.php', 'BulkApplicationController.php'),
}
TEST = 'tests/Feature/Talent/BulkEmailBatchTest.php'

M = []  # (label, file key, old, new)

def m(label, key, old, new):
    M.append((label, key, old, new))

m('S1 the stored batch is never read (every request is a new batch)', 'service',
  "$state = $claimed ? BulkEmailBatch::load($tenant, $batchId) : null;", "$state = null;")
m('S2 the fingerprint is not checked (same id, other message: not refused)', 'service',
  "if ($state !== null && ($state['fingerprint'] ?? null) !== $fingerprint) {", "if (false) {")
m('S3 a finished batch is not replayed (it is run again as a resume)', 'service',
  "if ($state !== null && ($state['status'] ?? null) === 'finished') {", "if (false) {")
m('S4 no dedupe of addresses', 'service',
  "$first = $addresses[BulkEmailBatch::addressKey($candidate['email'])] ?? null;", "$first = null;")
m('S5 no circuit breaker', 'service',
  "if ($state['failed_in_a_row'] >= BulkEmailBatch::STOP_AFTER_FAILURES) {", "if (false) {")
m('S6 no write-ahead of the message being sent', 'service',
  "                $state['current'] = $id;\n                $batch->save($state);\n\n                [$result, $reason] = $this->attempt(", "                [$result, $reason] = $this->attempt(")
m('S7 the message in flight at a crash is forgotten instead of settled (so it is sent again)', 'service',
  "            $inDoubt = $state['current'] ?? null;\n            $state = BulkEmailBatch::settleInDoubt($state);", "            $inDoubt = null;\n            $state['current'] = null;")
m('S8 the log row is written BEFORE the outcome is saved', 'service',
  "            BulkEmailBatch::settle($state, $id, $result, $reason);\n            $batch->save($state);\n\n            if (! $this->logMessage($tenant, $id, $batch->id(), $actor, $mergedSubject, $mergedBody, $result, $reason)) {\n                $state['logged'] = false;\n            }\n",
  "            if (! $this->logMessage($tenant, $id, $batch->id(), $actor, $mergedSubject, $mergedBody, $result, $reason)) {\n                $state['logged'] = false;\n            }\n\n            BulkEmailBatch::settle($state, $id, $result, $reason);\n            $batch->save($state);\n")
m('S9 a resume sends to everybody again (done recipients are not skipped)', 'service',
  "            if (isset($done[$id])) {\n                continue;\n            }", "            if (false) {\n                continue;\n            }")
m('S10 a message held back by the safety rules counts as a failure', 'service',
  "                    default => $state['failed_in_a_row'],", "                    default => $state['failed_in_a_row'] + 1,")
m('S11 a candidate nobody tried (no address, no detail) resets the failure count', 'service',
  "                [$result, $reason] = $refusal;\n", "                [$result, $reason] = $refusal;\n                $state['failed_in_a_row'] = 0;\n")
m('S12 the candidates a stopped batch left alone are not named', 'service',
  "                $state['not_tried'][] = $id;\n", "")
m('S13 a request that lost the mark carries on sending', 'service',
  "            if (! $batch->holdsIt()) {\n                throw new BulkBatchRefused(self::BATCH_TAKEN_OVER, 409);\n            }", "            $batch->holdsIt();")
m('S14 the in-doubt message is not logged on a resume', 'service',
  "        if ($inDoubt !== null && isset($candidates[(int) $inDoubt])) {", "        if (false) {")
m('S15 progress is not saved before the first send (a failure to save does not stop the batch)', 'service',
  "        try {\n            $batch->save($state);\n        } catch (Throwable $e) {\n            Log::error('talent.bulk_email.batch_state_unavailable', ['exception' => $e::class, 'message' => $e->getMessage()]);\n\n            throw new BulkBatchRefused(self::BATCH_NOT_SAVED, 503);\n        }",
  "        try {\n            $batch->save($state);\n        } catch (Throwable $e) {\n        }")
m('S16 a failure to take the mark is not turned into a refusal', 'service',
  "            $batch->release();\n\n            throw new BulkBatchRefused(self::BATCH_NOT_SAVED, 503);", "            $batch->release();\n            $claimed = true;")
m('B1 the running mark is not exclusive (put instead of add)', 'batch',
  "        return Cache::add(self::runKey($this->tenant, $this->batchId), $this->holder, self::ALIVE_SECONDS);", "        Cache::put(self::runKey($this->tenant, $this->batchId), $this->holder, self::ALIVE_SECONDS);\n\n        return true;")
m('B2 the key does not include the organisation', 'batch',
  "return 'talent:bulk-email:' . $tenant . ':' . strtolower($batchId);", "return 'talent:bulk-email:' . strtolower($batchId);")
m('B3 the mark is never let go of', 'batch',
  "            if (Cache::get($key) === $this->holder) {\n                Cache::forget($key);\n            }", "            // not let go")
m('B4 a batch is kept for 100 days instead of 24 hours', 'batch',
  "now()->addHours(self::KEEP_HOURS)", "now()->addHours(self::KEEP_HOURS * 100)")
m('B5 two spellings of one address are two addresses', 'batch',
  "return sha1(mb_strtolower(trim($address), 'UTF-8'));", "return sha1($address);")
m('B6 the mark never runs out (180000 seconds)', 'batch',
  "public const ALIVE_SECONDS = 180;", "public const ALIVE_SECONDS = 180000;")
m('B7 no sign of life after each recipient (the mark is not renewed)', 'batch',
  "        if ($holder === $this->holder) {\n            Cache::put($key, $this->holder, self::ALIVE_SECONDS);\n\n            return true;\n        }", "        if ($holder === $this->holder) {\n            return true;\n        }")
m('B8 a mark that ran out is not taken again', 'batch',
  "        return $holder === null && Cache::add($key, $this->holder, self::ALIVE_SECONDS);", "        return false;")
m('B9 the one in doubt is settled as sent', 'batch',
  "self::settle($state, (int) $id, 'failed', self::IN_DOUBT);", "self::settle($state, (int) $id, 'sent', null);")
m('C1 the batch id is not validated', 'controller',
  "            'batch_id' => ['nullable', 'string', 'uuid'],\n", "")
m('C2 the batch id is not passed on to the service', 'controller',
  "$request->input('application_ids'), $subject, $body, $batchId);", "$request->input('application_ids'), $subject, $body);")
m('C3 the check is not scoped to the caller\'s organisation', 'controller',
  "$this->service->emailBatchStatus($identity['sub_institute_id'], $batch_id)", "$this->service->emailBatchStatus(6, $batch_id)")
m('C4 a replay does not say so in the message', 'controller',
  "        if ($result['replayed']) {", "        if (false) {")
m('C5 a stopped batch does not say so in the message', 'controller',
  "        if ($result['mail_open'] && $notTried > 0) {", "        if (false) {")
m('C6 a refused batch is a 500 instead of the sentence', 'controller',
  "        } catch (BulkBatchRefused $refused) {\n            return response()->json(['status' => 0, 'message' => $refused->getMessage(), 'data' => null], $refused->status);\n        }", "        } catch (\\LogicException $refused) {\n        }")


def md5(path):
    return hashlib.md5(open(path, 'rb').read()).hexdigest()


def run_tests():
    p = subprocess.run(['php', 'vendor/phpunit/phpunit/phpunit', '-c', 'phpunit.xml', TEST], cwd=REPO, capture_output=True, text=True, timeout=420)
    out = p.stdout + p.stderr
    failing = re.findall(r'^\d+\) Tests\\Feature\\Talent\\BulkEmailBatchTest::(\S+)', out, re.M)
    summary = re.findall(r'Tests: (\d+)(?:, Assertions: \d+)?(?:, Errors: (\d+))?(?:, Failures: (\d+))?', re.sub(r'\x1b\[[0-9;]*m', '', out))
    return failing, summary[-1] if summary else None, out


def main(outfile):
    only = sys.argv[2].split(',') if len(sys.argv) > 2 else None
    lines = []
    for label, key, old, new in M:
        code = label.split(' ')[0]
        if only and code not in only:
            continue
        rel, fixed_name = FILES[key]
        path = os.path.join(REPO, rel)
        fixed = os.path.join(FIXED, fixed_name)
        assert md5(path) == md5(fixed), 'working file differs from the saved fixed copy before ' + label
        text = open(path, 'rb').read().decode('utf-8')
        if text.count(old) != 1:
            lines.append(f'{label}: NOT APPLIED (found {text.count(old)} times)')
            continue
        open(path, 'wb').write(text.replace(old, new).encode('utf-8'))
        try:
            failing, summary, _ = run_tests()
        except Exception as e:  # a hung run: the file is restored below
            failing, summary = ['(run failed: %s)' % type(e).__name__], None
        finally:
            shutil.copyfile(fixed, path)
        restored = md5(path) == md5(fixed)
        verdict = 'KILLED by %d test(s)' % len(failing) if failing else 'SURVIVED'
        lines.append(f'{label}: {verdict} {"" if restored else "!!! NOT RESTORED"}')
        for t in failing[:6]:
            lines.append('      - ' + t)
        if len(failing) > 6:
            lines.append('      - ... and %d more' % (len(failing) - 6))
        open(outfile, 'w', encoding='utf-8').write('\n'.join(lines) + '\n')
    open(outfile, 'w', encoding='utf-8').write('\n'.join(lines) + '\nDONE\n')


main(sys.argv[1])
