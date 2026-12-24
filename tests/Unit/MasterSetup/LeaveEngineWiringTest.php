<?php

namespace Tests\Unit\MasterSetup;

use App\Domain\MasterSetup\Areas\LeavePolicyArea;
use App\Services\Leave\Policy\LeaveEngineWiring;
use Tests\TestCase;

/**
 * The wiring marker (Master Setup, Track 1c): the Leave policy screen appears only because the real leave code obeys a saved policy. This test keeps it that way: it reads every patched file and
 * fails the day a guard is edited out, and it checks that every file the readers-and-writers inventory (section 14, A to E) names is either patched or written down as left alone, with a reason.
 */
class LeaveEngineWiringTest extends TestCase
{
    private const INVENTORY = 'docs/platform-services/master-setup/_evidence/p1-leave-readers-writers.md';

    public function test_every_patched_file_still_contains_the_guard_that_makes_it_obey_the_engine(): void
    {
        $this->assertNotSame([], LeaveEngineWiring::SITES);

        foreach (LeaveEngineWiring::SITES as $path => $proof) {
            $this->assertFileExists(base_path($path), $path);
            $this->assertGreaterThanOrEqual(12, strlen($proof), "$path: the proof must be a real piece of source, not a word that is everywhere");
            $this->assertStringContainsString($proof, (string) file_get_contents(base_path($path)), "$path no longer contains `$proof`: the real leave code would ignore a saved policy");
        }
    }

    public function test_sites_returns_the_constant(): void
    {
        $this->assertSame(LeaveEngineWiring::SITES, LeaveEngineWiring::sites());
    }

    public function test_a_file_is_patched_or_left_alone_never_both_and_every_left_alone_file_exists_with_a_reason(): void
    {
        $this->assertSame([], array_values(array_intersect(array_keys(LeaveEngineWiring::SITES), array_keys(LeaveEngineWiring::LEFT_ALONE))));

        foreach (LeaveEngineWiring::LEFT_ALONE as $path => $reason) {
            // `g2gv0:` entries are in the other repository; the Getting Started journeys are another session's file that may not be committed with this one
            if (! str_starts_with($path, 'g2gv0:') && ! str_starts_with($path, 'app/Domain/Onboarding/')) {
                $this->assertFileExists(base_path($path), $path);
            }
            $this->assertGreaterThanOrEqual(40, strlen($reason), "$path: say why it was left alone, in a sentence");
        }
    }

    public function test_every_file_the_inventory_names_in_section_14_is_patched_or_left_alone(): void
    {
        $inventory = base_path(self::INVENTORY);
        if (! is_file($inventory)) {
            $this->markTestSkipped('The inventory document is not in this checkout.');
        }

        $text = (string) file_get_contents($inventory);
        $start = strpos($text, '## 14.');
        $end = strpos($text, '## 15.');
        $this->assertNotFalse($start);
        $this->assertNotFalse($end);
        $section = substr($text, (int) $start, (int) $end - (int) $start);

        // the classes it names (a controller, a service, a source, a catalogue, a counter, a context trait) and the one journey file
        preg_match_all('/\b([A-Za-z]+(?:Controller|Service|Counter|Sources|Catalog|Context))\b/', $section, $found);
        $names = array_values(array_unique($found[1]));
        if (str_contains($section, 'Journeys/Hrms.php')) {
            $names[] = 'Hrms';
        }
        $this->assertGreaterThan(15, count($names), 'the section names its files: ' . implode(', ', $names));

        $known = [];
        foreach (array_merge(array_keys(LeaveEngineWiring::SITES), array_keys(LeaveEngineWiring::LEFT_ALONE)) as $path) {
            $known[strtolower(basename($path, '.php'))] = $path;
        }

        $missing = array_values(array_filter($names, fn (string $name) => ! isset($known[strtolower($name)])));
        $this->assertSame([], $missing, 'named in section 14 of the inventory but neither patched nor written down as left alone: ' . implode(', ', $missing));
    }

    public function test_the_leave_policy_screen_has_every_class_it_asks_for(): void
    {
        foreach ((new LeavePolicyArea())->requiredClasses() as $class) {
            $this->assertTrue(class_exists($class), "$class is missing, so the Leave policy screen would stay hidden");
        }
        $this->assertContains(LeaveEngineWiring::class, (new LeavePolicyArea())->requiredClasses());
    }
}
