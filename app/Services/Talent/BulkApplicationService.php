<?php

namespace App\Services\Talent;

use App\Support\MailGate;
use App\Support\MailSender;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * The bulk actions on candidates (22 Dec 2026): assign a recruiter, add / remove tags, and send one e-mail to many candidates. See Docs/talent-management/BULK-ACTIONS-CONTRACT.md.
 *
 * ── THE THREE RULES EVERY METHOD HERE FOLLOWS ──────────────────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * 1. THE TENANT IS THE CALLER'S, AND EVERY ID IS LOOKED UP INSIDE IT. A bulk request names applications by id, and ids are guessable. The `sub_institute_id` predicate (and
 *    `deleted_at IS NULL`) sits INSIDE the lookup query, so an id that belongs to another organisation is simply "not found": reported per id, indistinguishable from an id
 *    that does not exist, and never a whole-request failure (one stale checkbox must not throw away the other 199).
 *
 * 2. A PER-CANDIDATE ANSWER, NEVER A VERDICT ON THE BATCH. Whatever could not be done is listed with its reason (`skipped`, or `results`), so the person who clicked sees exactly
 *    what happened to each candidate.
 *
 * 3. E-MAIL LEAVES ONLY THROUGH ONE DOOR, AND THAT DOOR CHECKS THE ORGANISATION'S MAIL GATE FIRST. `deliver()` is the only place that can send, and the batch asks
 *    MailGate::allowedForTenant() before it gets there; a closed gate means nothing is sent, every candidate is "not sent" with the gate's own reason, and every row is still
 *    logged. A test replaces `deliver()` (or closes the gate); no test ever needs a real mail server.
 */
class BulkApplicationService
{
    /** Most candidates in one assign / tag request. */
    public const MAX_IDS = 200;

    /** Most candidates in one e-mail batch (each is a real send, one at a time). */
    public const MAX_EMAIL_IDS = 50;

    /** Most tags one candidate can carry. */
    public const MAX_TAGS_PER_CANDIDATE = 10;

    /** Longest tag, in characters. The column is varchar(40) on purpose: see the migration. */
    public const TAG_MAX_LENGTH = 40;

    /** The hiring-team roles that may recruit a candidate. */
    public const RECRUITER_ROLES = ['Recruiter', 'HR Manager'];

    public const NOT_FOUND = 'Candidate not found.';

    public const SEND_FAILED = 'The mail server did not accept this message.';

    public const HELD_BACK = 'The message was held back by the e-mail safety rules.';

    public const BATCH_NOT_FOUND = 'No batch with this reference was found. A batch is kept for ' . BulkEmailBatch::KEEP_HOURS . ' hours.';

    // ── who can be a recruiter ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * The roster: active hiring-team members of THIS organisation with role Recruiter or HR Manager. One query serves both the dropdown and the check on a submitted recruiter,
     * so the screen can never offer somebody the endpoint then refuses. Names only, no e-mail.
     *
     * @return list<array{user_id:int, name:string, role:string}>
     */
    public function recruiters(int $tenant): array
    {
        $people = [];

        foreach ($this->rosterQuery($tenant)->orderBy('u.first_name')->orderBy('u.last_name')->orderBy('m.id')->get(['m.user_id', 'm.role', 'u.first_name', 'u.last_name']) as $row) {
            // one entry per person, even if somebody holds both roles
            if (isset($people[$row->user_id])) {
                continue;
            }

            $people[(int) $row->user_id] = [
                'user_id' => (int) $row->user_id,
                'name' => trim(($row->first_name ?? '') . ' ' . ($row->last_name ?? '')) ?: 'Unknown employee',
                'role' => (string) $row->role,
            ];
        }

        return array_values($people);
    }

    public function isRecruiterOfTenant(int $tenant, int $userId): bool
    {
        return $this->rosterQuery($tenant)->where('m.user_id', $userId)->exists();
    }

    private function rosterQuery(int $tenant)
    {
        return DB::table('talent_team_members as m')
            ->join('tbluser as u', function ($join) use ($tenant) {
                $join->on('u.id', '=', 'm.user_id')->where('u.sub_institute_id', '=', $tenant)->whereNull('u.deleted_at');
            })
            ->where('m.sub_institute_id', $tenant)
            ->whereNull('m.deleted_at')
            ->where('m.active', 1)
            ->whereIn('m.role', self::RECRUITER_ROLES);
    }

    // ── assign a recruiter ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Sets (or, with null, clears) the recruiter of every candidate found in the caller's organisation. The recruiter has been checked against the roster by the caller.
     *
     * @param  list<int>  $ids
     * @return array{updated:int, skipped:list<array{application_id:int, reason:string}>}
     */
    public function assignRecruiter(int $tenant, int $actor, array $ids, ?int $recruiterId): array
    {
        $ids = $this->uniqueIds($ids);
        $found = $this->foundIds($tenant, $ids);

        if ($found !== []) {
            DB::table('talent_job_applications')
                ->where('sub_institute_id', $tenant)
                ->whereIn('id', $found)
                ->update(['recruiter_id' => $recruiterId, 'updated_by' => $actor, 'updated_at' => now()]);
        }

        return ['updated' => count($found), 'skipped' => $this->notFound($ids, $found)];
    }

    // ── tags ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** A tag as stored: trimmed, inner runs of whitespace collapsed to one space. */
    public static function normaliseTag(string $tag): string
    {
        return trim(preg_replace('/\s+/u', ' ', $tag) ?? '');
    }

    /** Why a NORMALISED tag is not allowed, or null when it is. Letters (any script), digits, space and - _ / & . only. */
    public static function tagProblem(string $tag): ?string
    {
        $shown = mb_substr($tag, 0, self::TAG_MAX_LENGTH);

        if ($tag === '') {
            return 'A tag cannot be empty.';
        }

        if (mb_strlen($tag) > self::TAG_MAX_LENGTH) {
            return 'The tag "' . $shown . '..." is longer than ' . self::TAG_MAX_LENGTH . ' characters.';
        }

        if (preg_match('/^[\p{L}\p{M}\p{N} \-_\/&.]+$/u', $tag) !== 1) {
            return 'The tag "' . $shown . '" can only contain letters, numbers, spaces and - _ / & .';
        }

        return null;
    }

    /** The key two spellings of one tag share ("Java" and "java"). */
    public static function tagKey(string $tag): string
    {
        return mb_strtolower($tag, 'UTF-8');
    }

    /**
     * The tags in use in the caller's organisation with how many candidates carry each, most used first. "Java" and "java" on different candidates are one tag here; the
     * spelling shown is the first one alphabetically.
     *
     * @return list<array{tag:string, count:int}>
     */
    public function tagCounts(int $tenant): array
    {
        $rows = DB::table('talent_application_tags as t')
            ->join('talent_job_applications as a', function ($join) use ($tenant) {
                $join->on('a.id', '=', 't.application_id')->where('a.sub_institute_id', '=', $tenant)->whereNull('a.deleted_at');
            })
            ->where('t.sub_institute_id', $tenant)
            ->get(['t.application_id', 't.tag']);

        $counts = [];
        foreach ($rows as $row) {
            $key = self::tagKey($row->tag);
            $counts[$key] ??= ['tag' => $row->tag, 'count' => 0];
            $counts[$key]['count']++;
            if (strcmp($row->tag, $counts[$key]['tag']) < 0) {
                $counts[$key]['tag'] = $row->tag;
            }
        }

        $list = array_values($counts);
        usort($list, static fn (array $a, array $b) => [$b['count'], self::tagKey($a['tag'])] <=> [$a['count'], self::tagKey($b['tag'])]);

        return $list;
    }

    /**
     * Removes, then adds, tags on every candidate found in the caller's organisation. A candidate is changed ALL OR NOTHING: if the tags would leave them above the limit, or a tag
     * the database treats as a duplicate (capitals or accents only) cannot be stored, nothing is changed for that candidate and the candidate is skipped with the reason.
     * A tag to remove that the candidate does not have, and a tag to add that they already have, are no-ops and not an error.
     *
     * @param  list<int>  $ids
     * @param  list<string>  $add     normalised and checked by the caller, no case-insensitive duplicates
     * @param  list<string>  $remove  same
     * @return array{updated:int, skipped:list<array{application_id:int, reason:string}>}
     */
    public function changeTags(int $tenant, int $actor, array $ids, array $add, array $remove): array
    {
        $ids = $this->uniqueIds($ids);
        $found = $this->foundIds($tenant, $ids);
        $skipped = $this->notFound($ids, $found);

        $removeKeys = array_fill_keys(array_map([self::class, 'tagKey'], $remove), true);

        $held = [];
        if ($found !== []) {
            foreach (DB::table('talent_application_tags')->where('sub_institute_id', $tenant)->whereIn('application_id', $found)->orderBy('id')->get(['id', 'application_id', 'tag']) as $row) {
                $held[(int) $row->application_id][] = $row;
            }
        }

        $updated = 0;

        foreach ($found as $applicationId) {
            $rows = $held[$applicationId] ?? [];

            $dropIds = [];
            $kept = [];
            foreach ($rows as $row) {
                $key = self::tagKey($row->tag);
                if (isset($removeKeys[$key])) {
                    $dropIds[] = (int) $row->id;
                } else {
                    $kept[$key] = true;
                }
            }

            $new = [];
            foreach ($add as $tag) {
                if (! isset($kept[self::tagKey($tag)])) {
                    $new[] = $tag;
                }
            }

            if (count($kept) + count($new) > self::MAX_TAGS_PER_CANDIDATE) {
                $skipped[] = ['application_id' => $applicationId, 'reason' => 'A candidate can have at most ' . self::MAX_TAGS_PER_CANDIDATE . ' tags, so nothing was changed for this one.'];

                continue;
            }

            try {
                DB::transaction(function () use ($tenant, $actor, $applicationId, $dropIds, $new) {
                    if ($dropIds !== []) {
                        DB::table('talent_application_tags')->where('sub_institute_id', $tenant)->whereIn('id', $dropIds)->delete();
                    }

                    if ($new !== []) {
                        $now = now();
                        $inserted = DB::table('talent_application_tags')->insertOrIgnore(array_map(
                            static fn (string $tag) => ['sub_institute_id' => $tenant, 'application_id' => $applicationId, 'tag' => $tag, 'created_by' => $actor, 'created_at' => $now, 'updated_at' => $now],
                            $new
                        ));

                        // the table refused one as a duplicate (same tag differing only by capitals or accents, or a parallel request): undo this candidate completely
                        if ($inserted !== count($new)) {
                            throw new \DomainException('duplicate tag');
                        }
                    }
                });
            } catch (\DomainException) {
                $skipped[] = ['application_id' => $applicationId, 'reason' => 'This candidate already has a tag that differs only by capitals or accents, so nothing was changed.'];

                continue;
            }

            $updated++;
        }

        return ['updated' => $updated, 'skipped' => $skipped];
    }

    // ── e-mail ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** The organisation's name for `{company_name}`, or '' when none is recorded. */
    public function companyName(int $tenant): string
    {
        return CandidateMessageRenderer::oneLine((string) DB::table('org_details')->where('sub_institute_id', $tenant)->orderBy('id')->value('legal_name'));
    }

    /**
     * Sends one e-mail per candidate, one at a time, and logs every candidate.
     *
     * The subject and body are the caller's, already checked (no unknown details, no line breaks in the subject, length limits). Each candidate gets their own merge; a candidate's
     * text is built from that candidate's row only.
     *
     * THE BATCH CAN BE REPEATED (BulkEmailBatch). With the same `$batchId`: a repeat of a finished batch returns the stored answer and sends nothing (`replayed`), a repeat while the
     * batch is still going is refused, and a repeat after it died sends only the recipients that are not done. Without one the server makes the id, so every request is its own batch,
     * as it always was. The progress is written down after EVERY recipient, so a crash leaves a true partial record.
     *
     * ONE E-MAIL PER ADDRESS in a batch (capitals and spaces do not make another address): a second application of the same person is "not sent" and says whose address it is.
     * THREE FAILED SENDS IN A ROW STOP THE BATCH: the rest are "not sent" with a sentence that says they were not tried, listed by name in `not_attempted`; a repeat does not try them.
     * A rejected candidate is mailed like anyone else: a rejection mail is a legitimate use, and no rule skips them.
     *
     * @param  list<int>  $ids
     * @return array{batch_id:string, counts:array{sent:int, not_sent:int, failed:int}, mail_open:bool, results:list<array{application_id:int, name:?string, result:string, reason:?string}>, logged:bool, replayed:bool, not_attempted:list<array{application_id:int, name:?string}>}
     *
     * @throws BulkBatchRefused when the batch is still going, was used for another message, or its progress cannot be saved (nothing is sent)
     */
    public function sendEmail(int $tenant, int $actor, array $ids, string $subject, string $body, ?string $batchId = null): array
    {
        $ids = $this->uniqueIds($ids);
        $batchId = strtolower($batchId ?? (string) Str::uuid());
        $fingerprint = hash('sha256', serialize([$ids, $subject, $body]));
        $batch = new BulkEmailBatch($tenant, $batchId);

        // The running mark is taken FIRST and everything else happens under it: two requests for one batch cannot both get past this point.
        try {
            $claimed = $batch->claim();
            $state = $claimed ? BulkEmailBatch::load($tenant, $batchId) : null;
        } catch (Throwable $e) {
            Log::error('talent.bulk_email.batch_state_unavailable', ['exception' => $e::class, 'message' => $e->getMessage()]);
            $batch->release();

            throw BulkBatchRefused::notSaved();
        }

        if (! $claimed) {
            throw BulkBatchRefused::running();
        }

        try {
            // the same id with another message or another list is not a repeat: it is refused, never replayed as if it were the old one and never sent under the old id
            if ($state !== null && ($state['fingerprint'] ?? null) !== $fingerprint) {
                throw BulkBatchRefused::changed();
            }

            if ($state !== null && ($state['status'] ?? null) === 'finished') {
                return BulkEmailBatch::present($state, true);
            }

            return BulkEmailBatch::present($this->runBatch($batch, $state, $tenant, $actor, $ids, $subject, $body, $fingerprint), false);
        } finally {
            $batch->release();
        }
    }

    /**
     * What a batch has done so far, for `GET .../bulk/email/{batch_id}`: the answer the batch gave (counts, one line per candidate with a result, who was never tried) and `state`:
     * 'finished', 'running' (a request is sending now) or 'interrupted' (it stopped before the end; a repeat of the same request carries on). Null when this organisation has no such
     * batch (or it is older than 24 hours). Changes nothing.
     *
     * @return array<string, mixed>|null
     */
    public function emailBatchStatus(int $tenant, string $batchId): ?array
    {
        $state = BulkEmailBatch::load($tenant, $batchId);

        if ($state === null) {
            return null;
        }

        $phase = 'finished';

        if (($state['status'] ?? null) !== 'finished') {
            $phase = BulkEmailBatch::isGoing($tenant, $batchId) ? 'running' : 'interrupted';

            // a batch that died names the message that was in flight when it did: in doubt (a repeat that carries on writes that into the record)
            if ($phase === 'interrupted') {
                $state = BulkEmailBatch::settleInDoubt($state);
            }
        }

        return BulkEmailBatch::present($state, false) + ['state' => $phase];
    }

    /**
     * Sends to every candidate of the batch that has no outcome yet, in the order they were asked for, and writes the batch's record down after each one. Returns the record.
     *
     * Per candidate, in this order: the answer for a candidate that cannot be mailed is decided and written; for one that can, "being handed to the mail server" is written down
     * BEFORE the send (so a crash in the middle leaves "in doubt", never "not sent"), then the outcome AFTER it, and only then the log row (a crash between the last two loses a log
     * row, and never sends this candidate twice). Every write goes through BulkEmailBatch::save(), which renews the running mark and stops this request (409) when another one has
     * taken the batch over: no message is handed over by a request that has lost the batch, and a request that lost it mid-send writes nothing over the new one's record.
     *
     * @param  array<string, mixed>|null  $state  the record of an earlier, interrupted run of this batch, or null for a new batch
     * @param  list<int>  $ids
     * @return array<string, mixed>
     */
    private function runBatch(BulkEmailBatch $batch, ?array $state, int $tenant, int $actor, array $ids, string $subject, string $body, string $fingerprint): array
    {
        $candidates = $this->candidatesForMail($tenant, $ids);
        $company = $this->companyName($tenant);
        $needed = CandidateMessageRenderer::usedDetails($subject, $body);

        // asked ONCE per run, before the first candidate of the run: a closed gate means nothing at all is sent
        $open = MailGate::allowedForTenant($tenant);
        $gateReason = $open ? null : (MailGate::reasonForTenant($tenant) ?? 'E-mail is switched off for this organisation.');

        $inDoubt = null;

        if ($state === null) {
            $names = [];
            foreach ($ids as $id) {
                $names[$id] = $candidates[$id]['name'] ?? null;
            }

            $state = BulkEmailBatch::fresh($batch->id(), $fingerprint, $ids, $names, $open);
        } else {
            $state['mail_open'] = $open;

            // The message that was being handed to the mail server when the last run stopped may or may not have gone out: it is written down as that, and it is not sent again.
            $inDoubt = $state['current'] ?? null;
            $state = BulkEmailBatch::settleInDoubt($state);
        }

        // before the first send: if the progress cannot be written down, nothing is sent
        try {
            $batch->save($state);
        } catch (BulkBatchRefused $refused) {
            throw $refused;
        } catch (Throwable $e) {
            Log::error('talent.bulk_email.batch_state_unavailable', ['exception' => $e::class, 'message' => $e->getMessage()]);

            throw BulkBatchRefused::notSaved();
        }

        if ($inDoubt !== null && isset($candidates[(int) $inDoubt])) {
            [, $mergedSubject, $mergedBody] = $this->merge($candidates[(int) $inDoubt], $company, $subject, $body);

            if (! $this->logMessage($tenant, (int) $inDoubt, $batch->id(), $actor, $mergedSubject, $mergedBody, 'failed', BulkEmailBatch::IN_DOUBT)) {
                $state['logged'] = false;
            }
        }

        $done = array_flip(array_map('intval', array_column($state['results'], 'application_id')));

        foreach ($state['ids'] as $id) {
            $id = (int) $id;

            if (isset($done[$id])) {
                continue;
            }

            if (! isset($candidates[$id])) {
                BulkEmailBatch::settle($state, $id, 'not_sent', self::NOT_FOUND);
                $batch->save($state);

                continue;
            }

            $candidate = $candidates[$id];
            [$values, $mergedSubject, $mergedBody] = $this->merge($candidate, $company, $subject, $body);

            if ($state['failed_in_a_row'] >= BulkEmailBatch::STOP_AFTER_FAILURES) {
                $result = 'not_sent';
                $reason = BulkEmailBatch::NOT_TRIED;
                $state['not_tried'][] = $id;
            } elseif (($refusal = $this->refusalFor($candidate, $open, $gateReason, $needed, $values, $mergedSubject, $state['addresses'])) !== null) {
                [$result, $reason] = $refusal;
            } else {
                $state['addresses'][BulkEmailBatch::addressKey($candidate['email'])] = $candidate['name'];
                $state['current'] = $id;
                $batch->save($state);

                [$result, $reason] = $this->attempt($tenant, $candidate['email'], $mergedSubject, $mergedBody);

                // only a refusal by the mail server counts: a candidate nobody tried to send to, and a message the safety rules held back, say nothing about the server
                $state['failed_in_a_row'] = match ($result) {
                    'failed' => $state['failed_in_a_row'] + 1,
                    'sent' => 0,
                    default => $state['failed_in_a_row'],
                };
            }

            BulkEmailBatch::settle($state, $id, $result, $reason);
            $batch->save($state);

            if (! $this->logMessage($tenant, $id, $batch->id(), $actor, $mergedSubject, $mergedBody, $result, $reason)) {
                $state['logged'] = false;
            }
        }

        $state['status'] = 'finished';
        $batch->save($state);

        return $state;
    }

    /**
     * One candidate's message: the details that belong to them, and the subject and body with those details filled in.
     *
     * @param  array{name:string, email:string, position:string}  $candidate
     * @return array{0: array<string, string>, 1: string, 2: string}
     */
    private function merge(array $candidate, string $company, string $subject, string $body): array
    {
        $values = ['candidate_name' => $candidate['name'], 'position' => $candidate['position'], 'company_name' => $company];

        return [$values, CandidateMessageRenderer::render($subject, $values), CandidateMessageRenderer::render($body, $values)];
    }

    /**
     * Why this candidate is NOT sent to, as [result, reason]; null when the message can go. The gate is checked FIRST, so a closed gate sends nothing and says why, whatever else is
     * true of the candidate. The address check comes last: it is only a duplicate if everything else about the candidate would have let the message out.
     *
     * @param  array{name:string, email:string, position:string}  $candidate
     * @param  list<string>  $needed  the details the text uses
     * @param  array<string, string>  $values
     * @param  array<string, string>  $addresses  the addresses already tried in this batch (BulkEmailBatch::addressKey) => the name of the candidate they were tried for
     * @return array{0:string, 1:?string}|null
     */
    private function refusalFor(array $candidate, bool $open, ?string $gateReason, array $needed, array $values, string $subject, array $addresses): ?array
    {
        if (! $open) {
            return ['not_sent', $gateReason];
        }

        foreach ($needed as $detail) {
            if (($values[$detail] ?? '') === '') {
                return ['not_sent', 'This candidate has no ' . str_replace('_', ' ', $detail) . ' on record, so {' . $detail . '} cannot be filled in.'];
            }
        }

        if (filter_var($candidate['email'], FILTER_VALIDATE_EMAIL) === false) {
            return ['not_sent', 'No valid e-mail address.'];
        }

        if (mb_strlen($subject) > 191) {
            return ['not_sent', 'The subject is too long once this candidate\'s details are filled in.'];
        }

        $first = $addresses[BulkEmailBatch::addressKey($candidate['email'])] ?? null;

        if ($first !== null) {
            return ['not_sent', 'Same address as ' . ($first !== '' ? $first : 'another candidate') . ', already in this batch.'];
        }

        return null;
    }

    /**
     * Hands one message to the mail server: [result, reason].
     *
     * @return array{0:string, 1:?string}
     */
    private function attempt(int $tenant, string $address, string $subject, string $body): array
    {
        try {
            return $this->deliver($tenant, $address, $subject, $body) ? ['sent', null] : ['not_sent', self::HELD_BACK];
        } catch (Throwable $e) {
            // The exception text can carry an address or a server name: it goes to the log, never to the browser.
            Log::error('talent.bulk_email.send_failed', ['exception' => $e::class, 'message' => $e->getMessage()]);

            return ['failed', self::SEND_FAILED];
        }
    }

    /**
     * THE ONLY DOOR A BULK CANDIDATE E-MAIL LEAVES THROUGH: plain text, through the organisation's own recruitment mail account (or the platform's when it has none). Returns
     * false when the safety listener that sits in front of every outgoing mail (App\Listeners\Communication\GuardOutgoingMail) cancelled the send, because "sent" would be a lie.
     *
     * Tests replace this method; nothing else in the class can send.
     */
    protected function deliver(int $tenant, string $address, string $subject, string $body): bool
    {
        $sent = MailSender::mailer($tenant, 'talent_recruitment')->raw($body, function ($message) use ($address, $subject) {
            $message->to($address)->subject($subject);
        });

        return $sent !== null;
    }

    /** One row of the log for one candidate. A failed insert is reported (`logged: false`) and logged, never allowed to throw away the answer for mails that were already sent. */
    private function logMessage(int $tenant, int $applicationId, string $batch, int $actor, string $subject, string $body, string $result, ?string $reason): bool
    {
        try {
            DB::table('talent_candidate_messages')->insert([
                'sub_institute_id' => $tenant,
                'application_id' => $applicationId,
                'batch_id' => $batch,
                'sent_by' => $actor,
                'subject' => mb_substr($subject, 0, 191),
                'body' => $body,
                'result' => $result,
                'reason' => $reason === null ? null : mb_substr($reason, 0, 191),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return true;
        } catch (Throwable $e) {
            Log::critical('talent.bulk_email.log_failed', ['batch_id' => $batch, 'application_id' => $applicationId, 'result' => $result, 'exception' => $e::class, 'message' => $e->getMessage()]);

            return false;
        }
    }

    /**
     * What each found candidate's merge needs, from the candidate's own row, and the title of the posting they applied to (looked up inside the same organisation).
     *
     * @param  list<int>  $ids
     * @return array<int, array{name:string, email:string, position:string}>
     */
    private function candidatesForMail(int $tenant, array $ids): array
    {
        $rows = $this->applicationsInTenant($tenant, $ids)->get(['id', 'job_id', 'first_name', 'middle_name', 'last_name', 'email']);

        $titles = $rows->isEmpty() ? [] : DB::table('talent_job_postings')
            ->where('sub_institute_id', $tenant)
            ->whereIn('id', $rows->pluck('job_id')->filter()->unique()->values()->all())
            ->pluck('title', 'id')
            ->all();

        $candidates = [];
        foreach ($rows as $row) {
            $candidates[(int) $row->id] = [
                'name' => CandidateMessageRenderer::oneLine(trim(($row->first_name ?? '') . ' ' . ($row->middle_name ?? '') . ' ' . ($row->last_name ?? ''))),
                'email' => trim((string) $row->email),
                'position' => CandidateMessageRenderer::oneLine((string) ($titles[$row->job_id] ?? '')),
            ];
        }

        return $candidates;
    }

    // ── the application list ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Adds `recruiter_name` and `tags` to the rows of the application list, with two queries for the whole list (not one per row), both scoped to the caller's organisation.
     *
     * Each addition is made only when its source exists on this host (the migration may not have been applied yet), and a failure here never breaks the list itself: the
     * rows come back as they were.
     *
     * @param  Collection<int, object>  $rows
     * @return Collection<int, object>
     */
    public function decorateApplicationRows(Collection $rows, int $tenant): Collection
    {
        if ($rows->isEmpty()) {
            return $rows;
        }

        try {
            if (BulkRecruitingSchema::hasRecruiterColumn()) {
                $recruiterIds = $rows->pluck('recruiter_id')->filter()->unique()->values()->all();

                $names = $recruiterIds === [] ? [] : DB::table('tbluser')
                    ->where('sub_institute_id', $tenant)
                    ->whereIn('id', $recruiterIds)
                    ->get(['id', 'first_name', 'last_name'])
                    ->mapWithKeys(static fn ($u) => [(int) $u->id => trim(($u->first_name ?? '') . ' ' . ($u->last_name ?? '')) ?: null])
                    ->all();

                foreach ($rows as $row) {
                    $row->recruiter_name = $names[(int) ($row->recruiter_id ?? 0)] ?? null;
                }
            }

            if (BulkRecruitingSchema::hasTagsTable()) {
                $tags = [];
                foreach (DB::table('talent_application_tags')->where('sub_institute_id', $tenant)->orderBy('id')->get(['application_id', 'tag']) as $tag) {
                    $tags[(int) $tag->application_id][] = $tag->tag;
                }

                foreach ($rows as $row) {
                    $row->tags = $tags[(int) $row->id] ?? [];
                }
            }
        } catch (Throwable $e) {
            Log::warning('talent.application_list.decorate_failed', ['exception' => $e::class, 'message' => $e->getMessage()]);
        }

        return $rows;
    }

    // ── shared ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * THE LOOKUP: applications of THIS organisation that are not deleted. Every bulk action goes through here, so an id from another organisation is never found.
     *
     * @param  list<int>  $ids
     */
    private function applicationsInTenant(int $tenant, array $ids)
    {
        return DB::table('talent_job_applications')
            ->where('sub_institute_id', $tenant)
            ->whereNull('deleted_at')
            ->whereIn('id', $ids);
    }

    /**
     * The ids that were found, in the order they were asked for.
     *
     * @param  list<int>  $ids
     * @return list<int>
     */
    private function foundIds(int $tenant, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $present = array_flip($this->applicationsInTenant($tenant, $ids)->pluck('id')->map(static fn ($id) => (int) $id)->all());

        return array_values(array_filter($ids, static fn (int $id) => isset($present[$id])));
    }

    /**
     * One entry per id that was not found.
     *
     * @param  list<int>  $ids
     * @param  list<int>  $found
     * @return list<array{application_id:int, reason:string}>
     */
    private function notFound(array $ids, array $found): array
    {
        $present = array_flip($found);

        return array_values(array_map(
            static fn (int $id) => ['application_id' => $id, 'reason' => self::NOT_FOUND],
            array_filter($ids, static fn (int $id) => ! isset($present[$id]))
        ));
    }

    /**
     * The ids as integers, each once, in the order first given. A candidate named twice is processed (and mailed) once.
     *
     * @param  array<int, mixed>  $ids
     * @return list<int>
     */
    public function uniqueIds(array $ids): array
    {
        return array_values(array_unique(array_map('intval', $ids)));
    }
}
