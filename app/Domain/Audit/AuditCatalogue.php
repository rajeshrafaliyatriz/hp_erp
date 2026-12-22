<?php

namespace App\Domain\Audit;

/**
 * THE AUDIT CATALOGUE: which events exist, in whose words.
 *
 * One file per module under `Catalogue/` returns an array `type => definition`. A module joins the audit log by adding ONE entry here and ONE `Audit::event(...)->write()`
 * call where the action happens. Nothing else changes: the screen, the API, the filters, the export and the rights all read this.
 *
 * Definition keys (all optional except `label`):
 *   module, sub_module   where it happened, in the menu's words (module is a key of config('audit.modules'))
 *   tier                 security | business | activity
 *   label                the action in two or three words ("Role assigned")
 *   subject              the entity_type of the record the event is about
 *   summary              a template for the sentence (see SummaryRenderer), or
 *   summary_payload      a static callable "Class::method" that turns the stored payload JSON into a sentence (used by older events)
 *   fields               field => [label, type, ref, map, kind, class]: what a before/after of this event may contain (see ChangeSet)
 *   changes              false when the action has no before/after by nature (a sign-in): the row is then "full", not "partial"
 *
 * An event whose type is NOT here still gets a readable row (a generic sentence from its type), marked "partial": the catalogue is how it becomes complete.
 */
final class AuditCatalogue
{
    /** @var array<string, array<string,mixed>>|null */
    private static ?array $all = null;

    /** @return array<string, array<string,mixed>> */
    public static function all(): array
    {
        if (self::$all !== null) {
            return self::$all;
        }

        $all = [];
        $files = glob(__DIR__ . '/Catalogue/*.php') ?: [];
        sort($files);

        foreach ($files as $file) {
            foreach ((array) require $file as $type => $definition) {
                if (isset($all[$type])) {
                    throw new \LogicException("Audit catalogue: '{$type}' is defined twice (second time in " . basename($file) . ').');
                }

                $all[$type] = $definition;
            }
        }

        return self::$all = $all;
    }

    /**
     * Add definitions at run time (a test, or a module that builds its entries from its own configuration). A type already defined stays as it is: the first definition wins.
     *
     * @param array<string, array<string,mixed>> $definitions
     */
    public static function register(array $definitions): void
    {
        self::$all = self::all() + $definitions;
    }

    /** @return array<string,mixed>|null */
    public static function definition(string $type): ?array
    {
        return self::all()[$type] ?? null;
    }

    public static function has(string $type): bool
    {
        return isset(self::all()[$type]);
    }

    /**
     * The action in words. A type with three or more words drops the first one, which only names the module ("crm.lead.created" is "Lead created", "gtm.workflow.run_completed"
     * is "Workflow run completed"); a two-word type keeps both ("employee.hired" is "Employee hired").
     */
    public static function label(string $type): string
    {
        if (isset(self::definition($type)['label'])) {
            return (string) self::definition($type)['label'];
        }

        $words = explode('.', $type);

        return LabelRegistry::humanize(implode(' ', count($words) >= 3 ? array_slice($words, 1) : $words));
    }

    /** The module KEY of an event: its catalogue entry, else the first word of its type through config('audit.prefix_module'), else that word. */
    public static function moduleFor(string $type): string
    {
        $definition = self::definition($type);

        if (isset($definition['module'])) {
            return (string) $definition['module'];
        }

        $prefix = strtolower(explode('.', $type, 2)[0]);

        return self::canonicalModule((string) (((array) config('audit.prefix_module', []))[$prefix] ?? $prefix));
    }

    /** The listed module an older or stray module key belongs to (config audit.module_aliases); a key that is not an alias is itself. */
    public static function canonicalModule(string $key): string
    {
        return (string) (((array) config('audit.module_aliases', []))[$key] ?? $key);
    }

    /** @return list<string> the keys that mean this listed module (read-side only) */
    public static function aliasesOf(string $module): array
    {
        return array_keys(array_filter((array) config('audit.module_aliases', []), static fn ($to) => $to === $module));
    }

    public static function moduleName(string $key): string
    {
        return (string) (((array) config('audit.modules', []))[$key] ?? LabelRegistry::humanize($key));
    }

    public static function tierFor(string $type): string
    {
        $definition = self::definition($type);

        if (isset($definition['tier'])) {
            return (string) $definition['tier'];
        }

        return in_array(strtolower(explode('.', $type, 2)[0]), ['auth', 'access', 'rights', 'role', 'audit', 'login'], true) ? 'security' : 'business';
    }

    /** Must the action fail when its audit row cannot be written? (config('audit.fail_closed'), shell patterns) */
    public static function failsClosed(string $type): bool
    {
        foreach ((array) config('audit.fail_closed', []) as $pattern) {
            if (fnmatch((string) $pattern, $type)) {
                return true;
            }
        }

        return false;
    }

    public static function flush(): void
    {
        self::$all = null;
    }
}
