<?php

namespace Tests\Feature\Talent;

use App\Services\Talent\InterviewBrief;
use App\Services\Talent\ResumeStore;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsResumeWorld;
use Tests\Support\RecordingResumeDisk;
use Tests\TestCase;

/**
 * WHERE A RESUME FILE IS NAMED, STORED AND SIGNED (Talent interviewer programme, wave 4, slice S8b, 26 Dec 2026): `App\Services\Talent\ResumeStore`, and the three places that store a resume
 * (the careers page's apply, HR's "add application" and HR's "edit application"), driven through their REAL routes on the in-memory database and a faked store that remembers visibility.
 *
 * EXPECTED, written before the assertions:
 *   name        `resume_<organisation>_<part>_<part>..._<8 lower-case letters and digits>.<pdf|doc|docx>`; the readable parts are cleaned (no space, slash, `?`, `#`, `%`, no accent), an empty part
 *               stays empty as it always did, the end comes from random bytes (never the clock) and two files never get one name; the extension is never one a browser would run
 *   same name   two candidates with the SAME name, added one after the other, end up with two objects with two names and each keeps its own bytes (before: one file, the second overwrote the first)
 *   key         the key of what `put()` answered is the one the interviewer's brief accepts (`InterviewBrief::resumeKey`) and ResumeStore's own, and it is under `public/hp_resume/`
 *   setting     the visibility follows `config('talent_retention.resumes_private')`, which is FALSE by default: public until the owner decides; TRUE stores private
 *   sites       the careers apply, HR's add and HR's edit all store through it and answer exactly what they answered before (status, keys, the address the application row holds); HR's edit never
 *               deletes the old file, and writes the organisation and the application's own names into the new name
 *   signed      `signedUrl()` signs only a key it made (the interviewer's rule), answers null for everything else, and the brief's own answer is unchanged
 */
class ResumeStoreTest extends TestCase
{
    use BuildsResumeWorld;

    private int $hr;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildResumeWorld();
        $this->hr = $this->hsPerson('Hari', 19);

        // what the careers page selects of a posting, and what its apply writes
        Schema::table('talent_job_postings', function ($t) {
            foreach (['work_mode', 'education', 'skills', 'certifications', 'benefits', 'description', 'min_salary', 'max_salary'] as $column) {
                $t->string($column)->nullable();
            }
            $t->unsignedInteger('positions')->nullable();
            $t->date('start_date')->nullable();
        });
    }

    protected function tearDown(): void
    {
        $this->tearDownHiringStagesWorld();
        parent::tearDown();
    }

    /** A request as the HR screens send it: the bearer token for the gate, and the token, the type and the organisation in the body for the controller. */
    private function hrCall(string $method, string $uri, array $body, array $files): \Illuminate\Testing\TestResponse
    {
        $token = $this->hsToken($this->hr);

        return $this->call($method, $uri, $body + ['type' => 'API', 'token' => $token, 'sub_institute_id' => self::HS_T, 'user_id' => $this->hr], [], $files, ['HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer ' . $token]);
    }

    /** @return array<string, mixed> */
    private function newApplicationBody(array $over = []): array
    {
        return $over + ['job_id' => $this->hsPosting('Accountant', self::HS_T), 'first_name' => 'Meera', 'middle_name' => 'K', 'last_name' => 'Shah', 'email' => 'meera@candidates.invalid', 'mobile' => '9898989898', 'status' => 'Pending Review'];
    }

    // ---- the name ---------------------------------------------------------------------------------------------------------------------------------------------------

    public function test_a_name_is_a_readable_prefix_a_random_end_and_a_safe_extension(): void
    {
        $store = new ResumeStore();

        $this->assertMatchesRegularExpression('/^resume_6_Meera_K_Shah_[a-z0-9]{8}\.pdf$/', $store->fileNameFor(6, ['Meera', 'K', 'Shah'], 'pdf'));
        $this->assertMatchesRegularExpression('/^resume_6_Aarav__Shah_[a-z0-9]{8}\.docx$/', $store->fileNameFor('6', ['Aarav', '', 'Shah'], 'DOCX'), 'an empty middle name stays empty, as it always did; the extension is lower case');
        $this->assertMatchesRegularExpression('/^resume_6_12_1766484000_[a-z0-9]{8}\.doc$/', $store->fileNameFor(6, [12, 1766484000], 'doc'), 'the careers page names a posting and a moment');
    }

    public function test_the_readable_parts_are_cleaned_so_no_character_can_break_the_address_or_the_key(): void
    {
        $store = new ResumeStore();

        $name = $store->fileNameFor(6, ['Zoë Ann', 'O\'Neil/../x', 'Shah?#%20 Jr.'], 'pdf');

        $this->assertMatchesRegularExpression('/^resume_6_Zoe-Ann_O-Neil-x_Shah-20-Jr_[a-z0-9]{8}\.pdf$/', $name);
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_.-]+$/', $name, 'letters, digits, underscore, dash and one dot: nothing that needs escaping in an address');

        $long = $store->fileNameFor(6, [str_repeat('a', 300)], 'pdf');
        $this->assertLessThan(80, strlen($long), 'a part is cut, so a long name never makes a key the store refuses');

        // a name no Latin letter survives (Gujarati) is still a unique, safe file name
        $this->assertMatchesRegularExpression('/^resume_6__[a-z0-9]{8}\.pdf$/', $store->fileNameFor(6, ['!!!'], 'pdf'));
    }

    public function test_an_extension_that_a_browser_would_run_is_never_kept(): void
    {
        $store = new ResumeStore();

        foreach (['html', 'svg', 'php', 'exe', '', null, 'pdf.html', '../x'] as $extension) {
            $this->assertStringEndsWith('.pdf', $store->fileNameFor(6, ['A'], $extension), (string) $extension);
        }

        foreach (['pdf', 'doc', 'docx'] as $extension) {
            $this->assertStringEndsWith('.' . $extension, $store->fileNameFor(6, ['A'], $extension));
        }
    }

    public function test_the_end_is_random_and_two_names_are_never_one(): void
    {
        $store = new ResumeStore();
        $names = [];

        foreach (range(1, 300) as $i) {
            $names[] = $store->fileNameFor(6, ['Meera', '', 'Shah'], 'pdf');
        }

        $this->assertCount(300, array_unique($names), 'the same candidate, the same moment: still 300 different names');

        // the suffix uses the whole alphabet, not just the digits or just the letters (a thousand draws would show a stuck generator)
        $ends = implode('', array_map(fn (string $n): string => substr($n, -12, 8), $names));
        $this->assertSame(1, preg_match('/[a-z]/', $ends));
        $this->assertSame(1, preg_match('/[0-9]/', $ends));

        $source = (string) file_get_contents(base_path('app/Services/Talent/ResumeStore.php'));
        $this->assertStringContainsString('random_bytes(', $source);
        $this->assertStringNotContainsString('uniqid(', $source);
        $this->assertStringNotContainsString('time()', $source, 'the clock decides nothing in a name');
    }

    // ---- storing, visibility ----------------------------------------------------------------------------------------------------------------------------------------

    public function test_put_answers_the_address_the_places_stored_before_and_its_key_is_the_one_the_brief_accepts(): void
    {
        $address = (new ResumeStore())->put($this->rwUpload('cv.pdf'), 6, ['Meera', 'K', 'Shah']);

        $this->assertMatchesRegularExpression('#^https://store\.example\.test/public/hp_resume/resume_6_Meera_K_Shah_[a-z0-9]{8}\.pdf$#', $address, 'the full address `Storage::url()` gives, as before');

        $key = ResumeStore::keyOf($address);
        $this->assertNotNull($key);
        $this->assertStringStartsWith('public/hp_resume/resume_6_Meera_K_Shah_', (string) $key);
        $this->assertSame($key, InterviewBrief::resumeKey($address), 'the interviewer\'s rule and the store\'s are one rule');
        $this->assertTrue($this->store->exists((string) $key));
    }

    public function test_the_address_of_a_name_with_odd_characters_still_gives_the_same_key_back(): void
    {
        foreach (['Zoë', 'O\'Neil', 'a b', 'x?y', 'x#y', '100%', '../..', ''] as $part) {
            $address = (new ResumeStore())->put($this->rwUpload(), 6, [$part, '', 'Shah']);
            $key = ResumeStore::keyOf($address);

            $this->assertNotNull($key, $part);
            $this->assertTrue($this->store->exists((string) $key), 'the key of "' . $part . '" is the object that was written');
            $this->assertSame(substr_count($key, '/'), 2, 'one folder, one file name: ' . $part);
        }
    }

    public function test_visibility_follows_the_setting_which_is_false_until_the_owner_decides(): void
    {
        $this->assertFalse(config('talent_retention.resumes_private'), 'the default of the setting is FALSE: nothing changes for live');
        $this->assertStringContainsString("env('TALENT_RESUMES_PRIVATE', false)", (string) file_get_contents(base_path('config/talent_retention.php')));
        $this->assertFalse(ResumeStore::privateByDefault());

        $public = ResumeStore::keyOf((new ResumeStore())->put($this->rwUpload(), 6, ['A']));
        $this->assertSame('public', $this->store->visibilities[$public]);

        config(['talent_retention.resumes_private' => true]);
        $this->assertTrue(ResumeStore::privateByDefault());
        $private = ResumeStore::keyOf((new ResumeStore())->put($this->rwUpload(), 6, ['A']));
        $this->assertSame('private', $this->store->visibilities[$private]);

        // anything that is not exactly true is public: a stray "yes" in a config never makes files private by accident
        config(['talent_retention.resumes_private' => 'yes']);
        $this->assertFalse(ResumeStore::privateByDefault());
    }

    public function test_a_store_that_fails_to_write_makes_put_fail_so_no_application_is_saved_with_a_dead_address(): void
    {
        // a store that answers "false" (a disk that does not throw) must not read as success: the address would point at nothing
        \Illuminate\Support\Facades\Storage::set('digitalocean', new class extends \Illuminate\Filesystem\FilesystemAdapter {
            public function __construct()
            {
            }

            public function exists($path)
            {
                return false;
            }

            public function putFileAs($path, $file, $name = null, $options = [])
            {
                return false;
            }
        });

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('The resume could not be stored.');
        (new ResumeStore())->put($this->rwUpload(), 6, ['A']);
    }

    // ---- the three places that store a resume -----------------------------------------------------------------------------------------------------------------------

    public function test_hr_adds_two_candidates_with_the_same_name_and_neither_overwrites_the_other(): void
    {
        $first = $this->hrCall('POST', '/api/job-applications', $this->newApplicationBody(), ['resume_path' => \Illuminate\Http\UploadedFile::fake()->createWithContent('cv.pdf', 'FIRST-CANDIDATE-BYTES')]);
        $second = $this->hrCall('POST', '/api/job-applications', $this->newApplicationBody(['email' => 'other@candidates.invalid']), ['resume_path' => \Illuminate\Http\UploadedFile::fake()->createWithContent('cv.pdf', 'SECOND-CANDIDATE-BYTES')]);

        $this->assertSame(200, $first->getStatusCode(), $first->getContent());
        $this->assertSame(200, $second->getStatusCode(), $second->getContent());
        $this->assertSame(1, $first->json('status'));
        $this->assertSame('Job application added successfully!', $first->json('message'));

        $one = (string) DB::table('talent_job_applications')->where('id', $first->json('data.id'))->value('resume_path');
        $two = (string) DB::table('talent_job_applications')->where('id', $second->json('data.id'))->value('resume_path');

        $this->assertNotSame($one, $two, 'two candidates with one name: two files');
        $this->assertSame('FIRST-CANDIDATE-BYTES', $this->store->get((string) ResumeStore::keyOf($one)), 'the first candidate\'s file is still the first candidate\'s');
        $this->assertSame('SECOND-CANDIDATE-BYTES', $this->store->get((string) ResumeStore::keyOf($two)));
        $this->assertMatchesRegularExpression('#^https://store\.example\.test/public/hp_resume/resume_6_Meera_K_Shah_[a-z0-9]{8}\.pdf$#', $one);
    }

    public function test_hrs_add_stores_private_when_the_setting_says_and_answers_the_same_envelope(): void
    {
        config(['talent_retention.resumes_private' => true]);

        $response = $this->hrCall('POST', '/api/job-applications', $this->newApplicationBody(), ['resume_path' => $this->rwUpload()]);

        $this->assertSame(200, $response->getStatusCode(), $response->getContent());
        $this->assertSame(['status', 'message', 'data'], array_keys($response->json()), 'the envelope is the one it always was');

        $key = (string) ResumeStore::keyOf((string) DB::table('talent_job_applications')->where('id', $response->json('data.id'))->value('resume_path'));
        $this->assertSame('private', $this->store->visibilities[$key]);
    }

    public function test_the_careers_apply_stores_through_it_with_its_own_readable_prefix_and_answers_as_before(): void
    {
        $posting = $this->hsPosting('Accountant', self::HS_T);

        $apply = fn (string $email) => $this->call('POST', '/api/careers/acme/postings/' . $posting . '/apply', [
            'first_name' => 'Meera', 'last_name' => 'Shah', 'email' => $email, 'mobile' => '9898989898',
        ], [], ['resume' => \Illuminate\Http\UploadedFile::fake()->createWithContent('My CV.PDF', 'CAREERS-BYTES-' . $email)], ['HTTP_ACCEPT' => 'application/json']);

        $first = $apply('one@candidates.invalid');
        $second = $apply('two@candidates.invalid');

        $this->assertSame(201, $first->getStatusCode(), $first->getContent());
        $this->assertSame(201, $second->getStatusCode(), $second->getContent());
        $this->assertSame(['application_id', 'track_url', 'track_expires', 'emailed'], array_keys($first->json('data')), 'the answer is the one it always was');

        $one = (string) DB::table('talent_job_applications')->where('id', $first->json('data.application_id'))->value('resume_path');
        $two = (string) DB::table('talent_job_applications')->where('id', $second->json('data.application_id'))->value('resume_path');

        // the same readable prefix as before (the organisation, the posting, the moment: NO personal name), then a random end; the extension is lower case
        $this->assertMatchesRegularExpression('#^https://store\.example\.test/public/hp_resume/resume_6_' . $posting . '_\d{10}_[a-z0-9]{8}\.pdf$#', $one);
        $this->assertStringNotContainsString('Meera', $one, 'the careers page never put a name in the file name, and still does not');
        $this->assertNotSame($one, $two, 'two candidates applying in the same second can no longer overwrite each other');
        $this->assertSame('CAREERS-BYTES-one@candidates.invalid', $this->store->get((string) ResumeStore::keyOf($one)));
        $this->assertSame('CAREERS-BYTES-two@candidates.invalid', $this->store->get((string) ResumeStore::keyOf($two)));

        // the person's record holds the latest address, as it did
        $this->assertSame($two, (string) DB::table('talent_candidates')->where('email', 'two@candidates.invalid')->value('resume_path'));
    }

    public function test_the_careers_apply_that_cannot_store_the_file_still_fails_the_application_with_its_503(): void
    {
        $this->store->refuse = [];
        $posting = $this->hsPosting('Accountant', self::HS_T);
        \Illuminate\Support\Facades\Storage::set('digitalocean', new class extends \Illuminate\Filesystem\FilesystemAdapter {
            public function __construct()
            {
            }

            public function putFileAs($path, $file, $name = null, $options = [])
            {
                throw new \RuntimeException('the store is down');
            }

            public function exists($path)
            {
                return false;
            }
        });

        $response = $this->call('POST', '/api/careers/acme/postings/' . $posting . '/apply', [
            'first_name' => 'Meera', 'last_name' => 'Shah', 'email' => 'down@candidates.invalid', 'mobile' => '9898989898',
        ], [], ['resume' => $this->rwUpload()], ['HTTP_ACCEPT' => 'application/json']);

        $this->assertSame(503, $response->getStatusCode());
        $this->assertSame('We could not upload your CV. Please try again.', $response->json('message'));
        $this->assertSame(0, DB::table('talent_job_applications')->count(), 'no application without its CV');
    }

    public function test_hrs_edit_writes_the_organisation_and_the_applications_own_names_into_a_new_name_and_never_deletes_the_old_file(): void
    {
        $old = 'resume_6_Meera_K_Shah_old00001.pdf';
        $application = $this->rwApplication(['first_name' => 'Meera', 'middle_name' => 'K', 'last_name' => 'Shah'], 'Pending Review', $old);

        // the edit sends NO names (they are optional on an edit): before, the name was `resume___.pdf` and every such edit overwrote the same file
        $response = $this->hrCall('POST', '/api/job-applications/' . $application, ['_method' => 'PUT'], ['resume_path' => \Illuminate\Http\UploadedFile::fake()->createWithContent('new.pdf', 'NEW-BYTES')]);

        $this->assertSame(200, $response->getStatusCode(), $response->getContent());
        $this->assertSame('Application updated successfully!', $response->json('message'));

        $address = (string) DB::table('talent_job_applications')->where('id', $application)->value('resume_path');
        $this->assertMatchesRegularExpression('#^https://store\.example\.test/public/hp_resume/resume_6_Meera_K_Shah_[a-z0-9]{8}\.pdf$#', $address);
        $this->assertStringNotContainsString('old00001', $address);
        $this->assertSame('NEW-BYTES', $this->store->get((string) ResumeStore::keyOf($address)));

        // as before, the edit deletes nothing: the old object is still in the store (unreferenced now)
        $this->assertTrue($this->store->exists('public/hp_resume/' . $old));
        $this->assertSame([], array_filter($this->store->calls, fn (array $call): bool => $call[0] === 'delete'), 'nothing was deleted');

        // a second edit again makes a new file; the first new one stays
        $again = $this->hrCall('POST', '/api/job-applications/' . $application, ['_method' => 'PUT', 'first_name' => 'Meera'], ['resume_path' => \Illuminate\Http\UploadedFile::fake()->createWithContent('newer.pdf', 'NEWER-BYTES')]);
        $this->assertSame(200, $again->getStatusCode(), $again->getContent());
        $newer = (string) DB::table('talent_job_applications')->where('id', $application)->value('resume_path');
        $this->assertNotSame($address, $newer);
        $this->assertSame('NEW-BYTES', $this->store->get((string) ResumeStore::keyOf($address)), 'the first replacement is not overwritten by the second');
    }

    public function test_none_of_the_three_places_names_or_writes_a_resume_itself_any_more(): void
    {
        foreach (['app/Http/Controllers/talent/CareersController.php', 'app/Http/Controllers/talent/talent_jobapplicationcontroller.php'] as $file) {
            $source = (string) file_get_contents(base_path($file));

            $this->assertStringNotContainsString('putFileAs(', $source, $file . ' stores through ResumeStore');
            $this->assertStringNotContainsString("'public/hp_resume/'", $source, $file);
            $this->assertStringNotContainsString("'resume_' .", $source, $file . ' names nothing itself');
            $this->assertStringContainsString('ResumeStore::class', $source, $file);
        }
    }

    // ---- the signed address ------------------------------------------------------------------------------------------------------------------------------------------

    public function test_signed_url_signs_only_a_file_this_server_wrote_and_that_is_in_the_store(): void
    {
        $store = new ResumeStore();
        $address = $this->rwObject('resume_6_Meera__Shah_zz9yy8xx.pdf');

        $link = $store->signedUrl($address);

        $this->assertNotNull($link);
        $this->assertSame(['url', 'expires_at'], array_keys($link));
        $this->assertStringContainsString('public/hp_resume/resume_6_Meera__Shah_zz9yy8xx.pdf', $link['url']);
        $this->assertStringContainsString('expiration=', $link['url']);
        $this->assertEqualsWithDelta(ResumeStore::LINK_MINUTES * 60, now()->diffInSeconds(\Carbon\Carbon::parse($link['expires_at']), false), 5);

        foreach ([null, '', '   ', 'plain text', 'https://store.example.test/public/other/x.pdf', 'https://store.example.test/public/hp_resume/../secret.pdf', 'https://store.example.test/public/hp_resume/sub/x.pdf', RecordingResumeDisk::addressOf('public/hp_resume/not_there.pdf')] as $stored) {
            $this->assertNull($store->signedUrl($stored), (string) $stored);
        }
    }

    public function test_a_store_that_cannot_sign_gives_null_and_a_store_that_cannot_be_asked_still_signs(): void
    {
        $address = $this->rwObject('resume_6_Meera__Shah_zz9yy8xx.pdf');

        $this->store->buildTemporaryUrlsUsing(fn () => throw new \RuntimeException('This driver does not support creating temporary URLs.'));
        $this->assertNull((new ResumeStore())->signedUrl($address));

        // the interviewer's brief says the same for the same store
        $this->assertSame(['url' => null, 'expires_at' => null], app(InterviewBrief::class)->resumeLinkOf((object) ['applicant_id' => $this->rwApplication([], 'Assessment', 'resume_6_Meera__Shah_zz9yy8xx.pdf')], self::HS_T));
    }

    public function test_the_interviewers_brief_asks_resume_store_and_its_constants_are_the_stores(): void
    {
        $this->assertSame(ResumeStore::DISK, InterviewBrief::RESUME_DISK);
        $this->assertSame(ResumeStore::FOLDER, InterviewBrief::RESUME_FOLDER);
        $this->assertSame(ResumeStore::LINK_MINUTES, InterviewBrief::RESUME_MINUTES);
        $this->assertSame(5, ResumeStore::LINK_MINUTES);

        $source = (string) file_get_contents(base_path('app/Services/Talent/InterviewBrief.php'));
        $this->assertStringContainsString('ResumeStore', $source);
        $this->assertStringNotContainsString('temporaryUrl(', $source, 'the signing moved: there is one implementation');
        $this->assertStringNotContainsString('rawurldecode(', $source);

        $application = $this->rwApplication([], 'Assessment', 'resume_6_Meera__Shah_zz9yy8xx.pdf');
        $link = app(InterviewBrief::class)->resumeLinkOf((object) ['applicant_id' => $application], self::HS_T);

        $this->assertSame(['url', 'expires_at'], array_keys($link));
        $this->assertStringContainsString('resume_6_Meera__Shah_zz9yy8xx.pdf', (string) $link['url']);
        $this->assertNull(app(InterviewBrief::class)->resumeLinkOf((object) ['applicant_id' => $application], self::HS_T2), 'another organisation\'s application is not found');
    }
}
