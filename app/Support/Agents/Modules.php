<?php

namespace App\Support\Agents;

/** Every module the agent knows. A new one is added to ALL and nowhere else. */
final class Modules
{
    /** @var array<int,class-string<Module>>  in the order people see them */
    public const ALL = [LeaveTools::class, AttendanceTools::class, TaskTools::class, PeopleTools::class, ExpenseTools::class, OrganizationTools::class, CompetencyTools::class, TalentTools::class, CourseTools::class, AgenticTools::class];

    /** Belongs to every module. */
    public const HELP = ['erp_help' => 'How to do a task in the ERP'];

    /** @return class-string<Module>|null */
    public static function of(string $tool): ?string
    {
        foreach (self::ALL as $module) {
            if (isset($module::LABELS[$tool])) {
                return $module;
            }
        }

        return null;
    }

    /** Names of all tools: what a saved agent may be given. @return array<int,string> */
    public static function tools(): array
    {
        return [...array_keys(array_merge(...array_map(fn ($m) => $m::LABELS, self::ALL))), ...array_keys(self::HELP)];
    }

    public static function label(string $tool): ?string
    {
        return self::HELP[$tool] ?? (self::of($tool) ? self::of($tool)::LABELS[$tool] : null);
    }

    /** What the model is shown for one module: the lookups this login may use, help, then the changes. */
    public static function offered(string $module, Scope $scope): array
    {
        $all = array_filter($module::definitions(), fn ($d) => $module::may($scope, $d['function']['name']));
        $changes = fn ($d) => in_array($d['function']['name'], $module::ACTIONS, true);

        return [...array_values(array_filter($all, fn ($d) => ! $changes($d))), self::help(), ...array_values(array_filter($all, $changes))];
    }

    public static function help(): array
    {
        return Module::tool('erp_help', 'How to do something in the ERP, or where a screen is.', ['question' => ['type' => 'string']], ['question']);
    }

    /**
     * The modules a message names, in the order it names them. Where two claim the same words the longer claim wins.
     *
     * @return array<int,class-string<Module>>
     */
    public static function named(string $message): array
    {
        $message = Words::plain($message);
        foreach (['WORDS', 'WEAK'] as $kind) {
            $claims = [];
            foreach (self::ALL as $module) {
                $words = constant($module.'::'.$kind);
                if ($words !== '' && preg_match_all('/(?<![\p{L}\p{M}])(?:'.$words.')/iu', $message, $m, PREG_OFFSET_CAPTURE)) {
                    foreach ($m[0] as [$text, $at]) {
                        $claims[] = [$at, $at + strlen($text), $module];
                    }
                }
            }
            usort($claims, fn ($a, $b) => ($b[1] - $b[0]) <=> ($a[1] - $a[0]));
            $kept = [];
            foreach ($claims as $claim) {
                if (! array_filter($kept, fn ($k) => $claim[0] < $k[1] && $k[0] < $claim[1])) {
                    $kept[] = $claim;
                }
            }
            if ($kept) {
                sort($kept);

                return array_values(array_unique(array_column(self::meant($kept, $message), 2)));
            }
        }

        return [];
    }

    /**
     * "Late tasks" is about tasks and "raja for some kaam" about leave: a general word counts only without another module's
     * own word, or when the two are asked for together ("late and leave of Rahul").
     *
     * @param  array<int,array{0:int,1:int,2:class-string<Module>}>  $claims  from, to and module, in the order written
     */
    private static function meant(array $claims, string $message): array
    {
        $general = fn ($c) => $c[2]::GENERAL !== '' && preg_match('/^(?:'.$c[2]::GENERAL.')$/iu', substr($message, $c[0], $c[1] - $c[0])) === 1;
        $own = array_filter($claims, fn ($c) => ! $general($c));
        $joined = fn ($a, $b) => preg_match('/^\s*(?:and|ane|aney|aur|plus|with|&|\+|,|અને|તથા)\s*$/iu', substr($message, $a[1], max(0, $b[0] - $a[1]))) === 1;

        return ! $own ? $claims : array_values(array_filter($claims, fn ($c) => ! $general($c)
            || ! array_filter($own, fn ($o) => $o[2] !== $c[2])
            || array_filter($own, fn ($o) => $o[2] === $c[2] || ($o[0] < $c[0] ? $joined($o, $c) : $joined($c, $o)))));
    }

    /**
     * A tool call the model wrote out as words ("leave_list {status: \"pending\"}") instead of making it.
     *
     * @param  array<int,array>  $tools  the ones it was shown
     * @return array<int,array>
     */
    public static function written(string $text, array $tools): array
    {
        $names = implode('|', array_map(fn ($d) => $d['function']['name'], $tools));
        if (! preg_match('/^\W*(?:call:\s*)?('.$names.')\b(.*)$/s', trim($text), $m)) {
            return [];
        }
        preg_match_all('/(\w+)["\']?\s*[:=]\s*(?:"([^"]*)"|\'([^\']*)\'|([^,(){}\s]+))/u', $m[2], $pairs, PREG_SET_ORDER);
        $args = [];
        foreach ($pairs as $p) {
            $args[$p[1]] = ($p[2] ?? '') ?: (($p[3] ?? '') ?: ($p[4] ?? ''));
        }

        return [Module::call($m[1], $args)];
    }

    /** The modules this login may read something of. @return array<int,class-string<Module>> */
    public static function open(Scope $scope): array
    {
        return array_values(array_filter(self::ALL, fn ($m) => $m::open($scope)));
    }

    /** What the browser shows: the open modules with the lookups and changes this login may use, ready-made agents and example questions. */
    public static function list(Scope $scope): array
    {
        $modules = array_map(function ($m) use ($scope) {
            $mine = array_filter($m::LABELS, fn ($tool) => $m::may($scope, $tool), ARRAY_FILTER_USE_KEY);
            $changes = array_intersect_key($mine, array_flip($m::ACTIONS));

            return ['key' => $m::KEY, 'title' => $m::TITLE, 'about' => $m::ABOUT, 'tools' => (object) array_diff_key($mine, $changes), 'changes' => (object) $changes, 'agents' => $m::agents($scope), 'chips' => $m::chips($scope)];
        }, self::open($scope));

        return [...$modules, ['key' => 'general', 'title' => 'General', 'about' => 'How to do a task in the ERP, and questions about anything else.', 'tools' => (object) self::HELP, 'changes' => (object) [], 'agents' => [], 'chips' => []]];
    }
}
