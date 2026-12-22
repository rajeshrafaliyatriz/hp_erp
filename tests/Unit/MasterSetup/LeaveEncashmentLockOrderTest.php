<?php

namespace Tests\Unit\MasterSetup;

use Tests\TestCase;

/**
 * Found by the two-process race of 22 Dec 2026 (`_evidence/e2e/ms_concurrency_encash.py`) and invisible to sqlite: InnoDB (REPEATABLE READ) opens a transaction's read view at its FIRST plain read,
 * so a transaction that reads the request BEFORE it waits for the person's row lock then reads, after the wait, the world as it was before the other approval committed. Two approvals of two
 * requests of one person gave a pay row of 5,032 instead of 9,058 (each saw only its own request).
 *
 * The rule, pinned here in the source because the database that shows it is not the one the tests run on: the person's lock is the FIRST statement of every transaction that decides or
 * cancels a request, and the sum that becomes the pay row is a locking read.
 */
class LeaveEncashmentLockOrderTest extends TestCase
{
    private function body(string $file, string $function): string
    {
        $source = (string) file_get_contents(base_path($file));
        $start = strpos($source, 'function ' . $function . '(');
        $this->assertNotFalse($start, "$function is in $file");
        $next = strpos($source, "\n    /**", $start);

        return substr($source, $start, $next === false ? null : $next - $start);
    }

    public function test_deciding_locks_the_person_before_any_plain_read_inside_the_transaction(): void
    {
        $body = $this->body('app/Services/Leave/Policy/LeaveEncashmentEngine.php', 'decide');
        $inside = substr($body, (int) strpos($body, 'DB::transaction('));

        $lock = strpos($inside, '$this->lockPerson(');
        $firstRead = strpos($inside, 'DB::table(');
        $this->assertNotFalse($lock);
        $this->assertNotFalse($firstRead);
        $this->assertLessThan($firstRead, $lock, 'the lock comes before the first plain read of the transaction');
    }

    public function test_cancelling_locks_the_person_before_any_plain_read_inside_the_transaction(): void
    {
        $body = $this->body('app/Services/Leave/Policy/LeaveEncashmentEngine.php', 'cancel');
        $inside = substr($body, (int) strpos($body, 'DB::transaction('));

        $this->assertLessThan((int) strpos($inside, 'DB::table('), (int) strpos($inside, '$this->lockPerson('), 'the lock comes before the first plain read of the transaction');
    }

    public function test_asking_locks_the_person_first(): void
    {
        $body = $this->body('app/Services/Leave/Policy/LeaveEncashmentEngine.php', 'request');
        $inside = substr($body, (int) strpos($body, 'DB::transaction('));

        $this->assertLessThan((int) strpos($inside, 'DB::table('), (int) strpos($inside, '$this->lockPerson('));
    }

    public function test_the_sum_that_becomes_the_pay_row_is_a_locking_read(): void
    {
        $source = (string) file_get_contents(base_path('app/Services/Payroll/LeaveEncashmentPayroll.php'));
        $sum = strpos($source, "->sum('amount')");
        $this->assertNotFalse($sum);
        $this->assertStringContainsString('->lockForUpdate()', substr($source, $sum - 120, 140), 'the sum of the approved requests is read with a lock, so it sees every committed approval');
    }
}
