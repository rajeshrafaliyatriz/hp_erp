<?php

namespace App\Domain\Signals\Outreach;

use Illuminate\Support\Facades\DB;

/**
 * Bulk "import a customer list" for the Outreach tab. It is a thin loop over OutreachWriter, so every rule that applies to adding one company or one person by hand applies
 * to each row here (bad email / phone refused, duplicates recognised, tenant taken from the token, people saved "unverified" with source "manual"). Nothing is sent.
 *
 * A row is one person at one company. The company is found by name (re-used if it is already here, else created); then, when the row names a person, that person is added.
 * A row with only a company creates the company. A preview (`$commit = false`) runs the very same code inside a transaction that is rolled back, so duplicates INSIDE the
 * file are seen as duplicates, exactly as the real import will see them, and nothing is stored.
 */
class OutreachImporter
{
    public const MAX_ROWS = 1000;

    public function __construct(private readonly OutreachWriter $writer)
    {
    }

    /**
     * @param list<array<string, mixed>> $rows  keys: company, website, industry, state, city, company_phone, company_email, name, designation, department, email, phone, linkedin
     * @return array{summary: array<string, int>, rows: list<array<string, mixed>>}
     */
    public function run(int $tenant, int $actor, array $rows, bool $commit): array
    {
        $rows = array_slice(array_values($rows), 0, self::MAX_ROWS);
        $out = [];
        $count = ['rows' => count($rows), 'companies_created' => 0, 'companies_existing' => 0, 'people_created' => 0, 'people_duplicate' => 0, 'skipped' => 0, 'failed' => 0];

        DB::beginTransaction();
        try {
            foreach ($rows as $i => $row) {
                $result = $this->one($tenant, $actor, (array) $row);
                $out[] = ['row' => $i + 1] + $result;
                foreach (['companies_created' => 'company_created', 'companies_existing' => 'company_existing', 'people_created' => 'person_created', 'people_duplicate' => 'person_duplicate'] as $key => $flag) {
                    $count[$key] += ! empty($result[$flag]) ? 1 : 0;
                }
                $count['skipped'] += $result['status'] === 'skipped' ? 1 : 0;
                $count['failed'] += $result['status'] === 'failed' ? 1 : 0;
            }
            $commit ? DB::commit() : DB::rollBack();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        return ['summary' => $count, 'rows' => $out];
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private function one(int $tenant, int $actor, array $row): array
    {
        $company = $this->text($row['company'] ?? null);
        $name = $this->text($row['name'] ?? null);
        $email = $this->text($row['email'] ?? null);
        $phone = $this->text($row['phone'] ?? null);
        $linkedin = $this->text($row['linkedin'] ?? null);
        $hasPerson = $name !== null || $email !== null || $phone !== null || $linkedin !== null;

        if ($company === null && ! $hasPerson) {
            return ['status' => 'skipped', 'reason' => 'The row is empty.'];
        }
        if ($company === null) {
            return ['status' => 'failed', 'reason' => 'The company name is missing.'];
        }

        $made = $this->writer->addCompany($tenant, $actor, array_filter([
            'name' => $company, 'website' => $this->text($row['website'] ?? null), 'industry' => $this->text($row['industry'] ?? null), 'state' => $this->text($row['state'] ?? null),
            'location' => $this->text($row['city'] ?? null), 'phone' => $this->text($row['company_phone'] ?? null), 'email' => $this->text($row['company_email'] ?? null),
        ], fn ($v) => $v !== null));

        $createdCompany = false;
        if ($made['ok'] ?? false) {
            $companyId = (int) $made['id'];
            $createdCompany = true;
        } elseif (($made['code'] ?? '') === 'exists' && isset($made['company_id'])) {
            $companyId = (int) $made['company_id'];
        } else {
            return ['status' => 'failed', 'reason' => (string) ($made['message'] ?? 'The company could not be added.'), 'field' => $made['field'] ?? null];
        }

        $base = ['company_id' => $companyId, 'company_created' => $createdCompany, 'company_existing' => ! $createdCompany];
        if (! $hasPerson) {
            return ['status' => $createdCompany ? 'added' : 'unchanged', 'reason' => $createdCompany ? null : 'The company was already here; the row has no person.'] + $base;
        }

        $person = $this->writer->addPerson($tenant, $actor, array_filter([
            'company_id' => $companyId, 'full_name' => $name, 'designation' => $this->text($row['designation'] ?? null), 'department' => $this->text($row['department'] ?? null),
            'email' => $email, 'phone' => $phone, 'linkedin_url' => $linkedin,
        ], fn ($v) => $v !== null));

        if ($person['ok'] ?? false) {
            return ['status' => 'added', 'person_created' => true, 'person_id' => (int) $person['id']] + $base;
        }
        if (($person['code'] ?? '') === 'duplicate') {
            return ['status' => 'unchanged', 'person_duplicate' => true, 'reason' => (string) $person['message']] + $base;
        }

        // The company part of the row went through; only the person was refused (for example, a bad email). The row is reported as failed so it can be fixed and re-uploaded:
        // the company is re-used the next time, never doubled.
        return ['status' => 'failed', 'reason' => (string) ($person['message'] ?? 'The person could not be added.'), 'field' => $person['field'] ?? null] + $base;
    }

    private function text(mixed $value): ?string
    {
        $v = trim((string) ($value ?? ''));

        return $v === '' ? null : $v;
    }
}
