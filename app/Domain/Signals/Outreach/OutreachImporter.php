<?php

namespace App\Domain\Signals\Outreach;

use App\Domain\Geo\GeoPlace;
use App\Domain\Geo\GeoWriter;
use App\Domain\Signals\Support\SignalPlace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Bulk "import a customer list" for the Outreach tab. It is a thin loop over OutreachWriter, so every rule that applies to adding one company or one person by hand applies
 * to each row here (bad email / phone refused, duplicates recognised, tenant taken from the token, people saved "unverified" with source "manual"). Nothing is sent.
 *
 * A row is one person at one company. The company is found by name (re-used if it is already here, else created); then, when the row names a person, that person is added.
 * A row with only a company creates the company. A preview (`$commit = false`) runs the very same code inside a transaction that is rolled back, so duplicates INSIDE the
 * request are seen as duplicates, exactly as the real import will see them, and nothing is stored.
 *
 * The file is filed under what the Outreach screen had chosen (`$scope`): the place (country / state / city) goes onto every company and person whose row names no place of its
 * own (the file's own state or city always wins), and the product / sub-product / ICP are recorded per company in g2g_company_scope. A choice that cannot be kept is refused
 * before anything is stored, never dropped silently.
 */
class OutreachImporter
{
    /** The most rows one request may carry; the screen sends a bigger file in parts of this size or less. */
    public const MAX_ROWS = 1000;

    public function __construct(private readonly OutreachWriter $writer)
    {
    }

    /**
     * @param list<array<string, mixed>> $rows   keys: company, website, industry, state, city, address, company_phone, company_email, name, designation, department, email, phone, linkedin
     * @param array<string, mixed> $scope        product, sub_product, icp (filter values) and country, state, city (place names) chosen on the screen; all optional
     * @return array{summary: array<string, int>, rows: list<array<string, mixed>>, warnings: list<string>}|array{error: string, problems: list<string>}
     */
    public function run(int $tenant, int $actor, array $rows, bool $commit, array $scope = []): array
    {
        $prepared = $this->prepare($tenant, $scope);
        if (isset($prepared['error'])) {
            return $prepared;
        }
        ['place' => $place, 'tags' => $tags, 'warnings' => $warnings] = $prepared;

        $rows = array_slice(array_values($rows), 0, self::MAX_ROWS);
        $out = [];
        $count = ['rows' => count($rows), 'companies_created' => 0, 'companies_existing' => 0, 'people_created' => 0, 'people_duplicate' => 0, 'skipped' => 0, 'failed' => 0];

        DB::beginTransaction();
        try {
            foreach ($rows as $i => $row) {
                $result = $this->one($tenant, $actor, (array) $row, $place, $tags);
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

        return ['summary' => $count, 'rows' => $out, 'warnings' => $warnings];
    }

    /**
     * The chosen place as ids, and the chosen product / sub-product / ICP as stored values; or a refusal in words.
     *
     * @param array<string, mixed> $scope
     * @return array{place: ?GeoPlace, tags: ?array<string, mixed>, warnings: list<string>}|array{error: string, problems: list<string>}
     */
    private function prepare(int $tenant, array $scope): array
    {
        $warnings = [];

        $place = null;
        $words = array_filter([
            'country' => $this->text($scope['country'] ?? null), 'state' => $this->text($scope['state'] ?? null), 'city' => $this->text($scope['city'] ?? null),
        ], fn ($v) => $v !== null);
        if ($words !== []) {
            if (! GeoWriter::ready('company') || ! GeoWriter::ready('signal_contact')) {
                return ['error' => 'The place you chose cannot be saved on this server yet (its database change has not been applied). Clear the Country, State and City filters, or ask for the update.', 'problems' => ['place_not_ready']];
            }
            $place = SignalPlace::resolver()->resolve($words + ['source' => 'selected'], null);
            if ($place->isEmpty() || (isset($words['state']) && $place->toArray()['state_id'] === null) || (isset($words['city']) && $place->toArray()['city_id'] === null)) {
                return ['error' => 'The place you chose (' . implode(', ', array_reverse($words)) . ') is not in the list of places, so nothing was imported. Choose it from the lists, or clear the place.', 'problems' => ['place_unknown']];
            }
        }

        $tags = null;
        $chosen = array_filter([$scope['product'] ?? null, $scope['sub_product'] ?? null, $scope['icp'] ?? null], fn ($v) => trim((string) $v) !== '' && trim((string) $v) !== 'none');
        if ($chosen !== []) {
            $normalised = (new OutreachFacets($tenant))->normaliseScope($scope);
            if ($normalised['problems'] !== []) {
                return ['error' => $normalised['problems'][0] . ' Nothing was imported.', 'problems' => $normalised['problems']];
            }
            if (! Schema::hasTable('g2g_company_scope')) {
                return ['error' => 'The product, sub-product and ICP you chose cannot be saved on this server yet (its database change has not been applied). Clear those filters, or ask for the update.', 'problems' => ['scope_not_ready']];
            }
            $tags = $normalised['scope'];
        }

        return ['place' => $place, 'tags' => $tags, 'warnings' => $warnings];
    }

    /** @param array<string, mixed> $row @param array<string, mixed>|null $tags @return array<string, mixed> */
    private function one(int $tenant, int $actor, array $row, ?GeoPlace $place, ?array $tags): array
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

        // The file's own place wins; the chosen place fills the rows that name none.
        $ownPlace = $this->text($row['state'] ?? null) !== null || $this->text($row['city'] ?? null) !== null;
        $chosen = ! $ownPlace && $place !== null ? ['state_id' => $place->toArray()['state_id'], 'city_id' => $place->toArray()['city_id']] : [];

        $made = $this->writer->addCompany($tenant, $actor, array_filter([
            'name' => $company, 'website' => $this->text($row['website'] ?? null), 'industry' => $this->text($row['industry'] ?? null), 'state' => $this->text($row['state'] ?? null),
            'location' => $this->text($row['city'] ?? null), 'phone' => $this->text($row['company_phone'] ?? null), 'email' => $this->text($row['company_email'] ?? null),
            'address' => $this->text($row['address'] ?? null),
        ], fn ($v) => $v !== null) + $chosen);

        $createdCompany = false;
        if ($made['ok'] ?? false) {
            $companyId = (int) $made['id'];
            $createdCompany = true;
        } elseif (($made['code'] ?? '') === 'exists' && isset($made['company_id'])) {
            $companyId = (int) $made['company_id'];
        } else {
            return ['status' => 'failed', 'reason' => (string) ($made['message'] ?? 'The company could not be added.'), 'field' => $made['field'] ?? null];
        }
        if ($tags !== null) {
            $this->file($tenant, $actor, $companyId, $tags);
        }

        $base = ['company_id' => $companyId, 'company_created' => $createdCompany, 'company_existing' => ! $createdCompany];
        if (! $hasPerson) {
            return ['status' => $createdCompany ? 'added' : 'unchanged', 'reason' => $createdCompany ? null : 'The company was already here; the row has no person.'] + $base;
        }

        $person = $this->writer->addPerson($tenant, $actor, array_filter([
            'company_id' => $companyId, 'full_name' => $name, 'designation' => $this->text($row['designation'] ?? null), 'department' => $this->text($row['department'] ?? null),
            'email' => $email, 'phone' => $phone, 'linkedin_url' => $linkedin,
        ], fn ($v) => $v !== null) + $chosen);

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

    /**
     * File the company under what was chosen. A company that already has a value for a part keeps it: an import fills what is empty, it never overwrites a choice made earlier.
     *
     * @param array<string, mixed> $tags
     */
    private function file(int $tenant, int $actor, int $companyId, array $tags): void
    {
        $existing = DB::table('g2g_company_scope')->where('sub_institute_id', $tenant)->where('company_id', $companyId)->first();
        if ($existing === null) {
            DB::table('g2g_company_scope')->insert($tags + ['sub_institute_id' => $tenant, 'company_id' => $companyId, 'source' => 'import', 'created_by' => $actor, 'created_at' => now(), 'updated_at' => now()]);

            return;
        }
        $fill = [];
        foreach (['product_master_id', 'sub_product_value', 'customer_model'] as $column) {
            if (($existing->{$column} ?? null) === null && ($tags[$column] ?? null) !== null) {
                $fill[$column] = $tags[$column];
            }
        }
        if ($fill !== []) {
            DB::table('g2g_company_scope')->where('sub_institute_id', $tenant)->where('id', $existing->id)->update($fill + ['updated_at' => now()]);
        }
    }

    private function text(mixed $value): ?string
    {
        $v = trim((string) ($value ?? ''));

        return $v === '' ? null : $v;
    }
}
