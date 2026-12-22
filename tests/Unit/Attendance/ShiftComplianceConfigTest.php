<?php

namespace Tests\Unit\Attendance;

use PHPUnit\Framework\TestCase;

/**
 * `config/shift_compliance.php` is GENERATED from the statute research (`_evidence/stage0/D-compliance-rules.json`). This test is the drift alarm: if someone hand-edits a
 * figure, drops a citation or URL, puts a non-default rule into the default pack, or writes a precedence into the file, it fails.
 */
final class ShiftComplianceConfigTest extends TestCase
{
    private const JSON = '/Docs/platform-services/shift-schedule/_evidence/stage0/D-compliance-rules.json';

    /** @var array<string,mixed> */
    private array $config;

    /** @var array<string,mixed> */
    private array $json;

    protected function setUp(): void
    {
        $root = dirname(__DIR__, 3);
        if (! is_file($root.self::JSON)) {
            $this->markTestSkipped('the statute evidence file is not in this checkout: '.self::JSON);
        }
        $this->json = json_decode((string) file_get_contents($root.self::JSON), true, 512, JSON_THROW_ON_ERROR);
        $this->config = require $root.'/config/shift_compliance.php';
    }

    public function test_every_rule_of_the_evidence_is_in_the_config_with_every_field(): void
    {
        $this->assertCount(16, $this->json['rules']);
        foreach ($this->json['rules'] as $rule) {
            $this->assertArrayHasKey($rule['id'], $this->config['rules'], $rule['id']);
            $mine = $this->config['rules'][$rule['id']];
            foreach ($rule as $field => $value) {
                $this->assertSame($value, $mine[$field] ?? null, "{$rule['id']}.{$field} must be copied unchanged");
            }
        }
        $this->assertCount(16, $this->config['rules']);
    }

    public function test_the_informational_and_unsettled_lists_are_carried_whole(): void
    {
        $this->assertSame(
            array_column($this->json['informational_rules_not_default'], 'id'),
            array_keys($this->config['informational_rules'])
        );
        foreach ($this->json['informational_rules_not_default'] as $rule) {
            $this->assertSame($rule, $this->config['informational_rules'][$rule['id']], $rule['id']);
            $this->assertFalse($rule['default_enabled'], $rule['id'].' is informational and must never be on by default');
        }
        $this->assertSame($this->json['unsettled'], $this->config['unsettled']);
        $this->assertCount(9, $this->config['unsettled']);
    }

    public function test_every_rule_keeps_its_citation_and_a_primary_source_url(): void
    {
        foreach ($this->config['rules'] + $this->config['informational_rules'] as $id => $rule) {
            $this->assertNotSame('', trim((string) ($rule['citation_text'] ?? '')), "$id citation_text");
            $this->assertMatchesRegularExpression('#^https://\S+$#', (string) ($rule['source_url'] ?? ''), "$id source_url");
            $this->assertSame('primary-read', $rule['confidence'], "$id: only primary-read figures are allowed in the config");
            $this->assertSame('warn', $rule['severity'], "$id severity");
        }
    }

    public function test_the_default_pack_holds_only_default_enabled_shops_rules(): void
    {
        $pack = $this->config['packs']['gujarat_shops'];
        $expected = [];
        foreach ($this->json['rules'] as $r) {
            if ($r['default_enabled'] && str_starts_with($r['id'], 'GJ-SEA-')) $expected[] = $r['id'];
        }

        $this->assertSame('gujarat_shops', $this->config['default_pack']);
        $this->assertSame($expected, $pack['rules']);
        $this->assertSame([], $pack['include_non_default']);
        foreach ($pack['rules'] as $id) $this->assertTrue($this->config['rules'][$id]['default_enabled'], $id);
    }

    public function test_the_osh_pack_is_selectable_and_lists_its_one_non_default_rule_openly(): void
    {
        $pack = $this->config['packs']['osh_code'];

        $this->assertNotSame('osh_code', $this->config['default_pack']);
        $this->assertSame(['OSH-DAILY-8'], $pack['include_non_default']);
        $this->assertFalse($this->config['rules']['OSH-DAILY-8']['default_enabled'], 'the JSON keeps OSH-DAILY-8 off by default; only the pack lists it');
        foreach ($pack['rules'] as $id) {
            $enabled = $this->config['rules'][$id]['default_enabled'];
            $this->assertTrue($enabled || in_array($id, $pack['include_non_default'], true), "$id is not default-enabled and not listed");
        }
        $this->assertSame([], $this->config['packs']['off']['rules']);
    }

    public function test_no_precedence_is_encoded_anywhere_in_the_config(): void
    {
        $bad = '/preced|prevail|govern|supersed|overrid|priority|rank|winner/i';
        $keys = [];
        array_walk_recursive($this->config, function ($v, $k) use (&$keys) {
            $keys[] = (string) $k;
        });
        // Keys of nested arrays too (array_walk_recursive only visits leaves' keys).
        $stack = [$this->config];
        while ($stack) {
            $a = array_pop($stack);
            foreach ($a as $k => $v) {
                $keys[] = (string) $k;
                if (is_array($v)) $stack[] = $v;
            }
        }
        foreach (array_unique($keys) as $k) {
            if (ctype_digit($k)) continue;
            $this->assertDoesNotMatchRegularExpression($bad, $k, "config key '$k' would encode an order or a winner");
        }
        foreach ($this->config['packs'] as $name => $pack) {
            $this->assertDoesNotMatchRegularExpression($bad, $pack['label'], "label of pack $name");
        }
        // The two packs are alternatives: no rule id may appear in both (a rule belongs to ONE regime).
        $shops = $this->config['packs']['gujarat_shops']['rules'];
        $osh = $this->config['packs']['osh_code']['rules'];
        $this->assertSame([], array_values(array_intersect($shops, $osh)));
    }

    public function test_the_two_daily_figures_are_both_present_and_neither_is_marked_as_the_limit(): void
    {
        $this->assertSame(10, $this->config['rules']['GJ-SEA-DAILY-10']['value']);
        $this->assertSame(8, $this->config['rules']['OSH-DAILY-8']['value']);
        // The research flags exactly this pair as needing legal review; the flag must survive generation.
        $this->assertTrue($this->config['rules']['GJ-SEA-DAILY-10']['needs_legal_review']);
        $this->assertTrue($this->config['rules']['OSH-DAILY-8']['needs_legal_review']);
        $unsettled = array_column($this->config['unsettled'], null, 'id');
        $this->assertSame('conflicting', $unsettled['U3']['confidence']);
    }

    public function test_the_evaluator_names_are_ones_the_class_implements(): void
    {
        $known = ['daily_hours', 'weekly_hours', 'spread_over', 'rest_interval_after', 'weekly_rest_gap', 'max_working_days', 'night_work', null];
        foreach ($this->config['rules'] as $id => $rule) {
            $this->assertContains($rule['evaluator'], $known, $id);
        }
        // Overtime, overtime rate and compensatory off need actual hours, so they must NOT claim an evaluator.
        foreach (['GJ-SEA-OT-DAILY-10', 'GJ-SEA-OT-RATE-2X', 'GJ-SEA-OT-QTR-144', 'GJ-SEA-COMPOFF-2M', 'OSH-OT-RATE-CONSENT'] as $id) {
            $this->assertNull($this->config['rules'][$id]['evaluator'], $id);
        }
    }
}
