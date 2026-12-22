<?php

namespace App\Domain\Automation\Definition;

use App\Domain\Automation\Registry\ProviderRegistry;
use App\Domain\Automation\Time\InvalidScheduleRule;
use App\Domain\Automation\Time\ScheduleRule;
use App\Domain\Automation\Time\ScheduleSentence;
use App\Support\RoleKey;
use Throwable;

/**
 * One workflow in one plain sentence: "Every Monday at 9:00 AM (Asia/Kolkata), give the department head a task, then tell you."
 *
 * The same sentence heads the builder, fills the list and opens the run history, so a person reads one workflow the same way everywhere. It uses no technical
 * word (no "trigger", "cron", "payload", "idempotent") and never fails: a definition that cannot be summarised gets a calm fallback, not an exception.
 */
final class Summary
{
    /** @param  array<string, mixed>  $definition */
    public static function sentence(array $definition, ProviderRegistry $registry): string
    {
        try {
            $when = self::when((array) ($definition['trigger'] ?? []), $registry);
            $steps = array_map(static fn (array $s) => self::step($s, $registry), array_values(array_filter((array) ($definition['steps'] ?? []), 'is_array')));

            if ($steps === []) {
                return $when . ', nothing happens yet: add a step.';
            }

            return $when . ', ' . self::join($steps) . '.';
        } catch (Throwable) {
            return 'This workflow has not been set up yet.';
        }
    }

    /** @param  array<string, mixed>  $trigger */
    public static function when(array $trigger, ProviderRegistry $registry): string
    {
        $kind = (string) ($trigger['kind'] ?? '');

        if ($kind === 'manual') {
            return 'When someone presses Run';
        }
        if ($kind === 'event') {
            $def = $registry->trigger((string) ($trigger['event'] ?? ''));
            $label = $def === null ? 'something happens' : lcfirst($def->label);

            return 'When ' . $label . (($trigger['subject'] ?? 'any') === 'self' ? ' to you' : '');
        }
        if ($kind === 'schedule') {
            try {
                return ScheduleSentence::for(ScheduleRule::fromArray((array) ($trigger['rule'] ?? [])));
            } catch (InvalidScheduleRule) {
                return 'On a schedule that is not finished yet';
            }
        }

        return 'When it should start is not chosen yet';
    }

    /** @param  array<string, mixed>  $step */
    private static function step(array $step, ProviderRegistry $registry): string
    {
        $type = (string) ($step['type'] ?? '');
        $p = (array) ($step['params'] ?? []);

        if ($type === 'wait') {
            $n = (int) ($p['amount'] ?? 0);
            $unit = (string) ($p['unit'] ?? 'hours');

            return 'wait ' . $n . ' ' . ($n === 1 ? rtrim($unit, 's') : $unit);
        }

        $to = isset($p['to']) ? self::who((string) $p['to']) : null;
        $core = match ($type) {
            'notify' => 'tell ' . ($to ?? 'someone'),
            'create_task' => 'give ' . ($to ?? 'someone') . ' a task',
            'approval' => 'ask ' . (isset($p['to']) ? self::deciderLabel((string) $p['to']) : 'someone') . ' to approve',
            default => null,
        };
        if ($core !== null) {
            return $core;
        }

        $action = $registry->action($type);

        return $action === null ? 'do something that is not available any more' : lcfirst($action->label) . ($to === null ? '' : ' for ' . $to);
    }

    public static function who(string $to): string
    {
        $word = str_contains($to, ':') ? explode(':', $to, 2)[0] : $to;
        $param = str_contains($to, ':') ? explode(':', $to, 2)[1] : null;

        return match ($word) {
            'owner' => 'you',
            'subject' => 'the person it is about',
            'subject_manager' => 'their manager',
            'subject_department_head' => 'their department head',
            'team' => 'the team',
            'department' => 'the department',
            'user' => 'one named person',
            'role' => 'everyone who is ' . self::roleLabel((string) $param),
            default => 'someone',
        };
    }

    /**
     * Who is ASKED to decide, as a person says it. One of a role decides, so it is "an HR manager", not "everyone who is an HR manager" (which is who a notice
     * reaches).
     */
    public static function deciderLabel(string $to): string
    {
        if (str_starts_with($to, 'role:')) {
            return self::roleLabel(substr($to, 5));
        }

        return self::who($to);
    }

    private static function roleLabel(string $roleKey): string
    {
        if (! in_array($roleKey, RoleKey::ALL, true)) {
            return 'in that role';
        }

        // "an HR manager", "a department head": the way a person says it, with HR in capitals and the article that fits the sound.
        $words = (string) preg_replace('/^hr\b/', 'HR', str_replace('_', ' ', $roleKey));

        return (preg_match('/^(HR|[aeiou])/', $words) === 1 ? 'an ' : 'a ') . $words;
    }

    /** @param  list<string>  $parts */
    private static function join(array $parts): string
    {
        if (count($parts) === 1) {
            return $parts[0];
        }

        return implode(', ', array_slice($parts, 0, -1)) . ', then ' . $parts[count($parts) - 1];
    }
}
