<?php

namespace App\Domain\Automation\Definition;

use App\Domain\Automation\Condition\ConditionEvaluator;
use App\Domain\Automation\Registry\ActionDef;
use App\Domain\Automation\Registry\ParamDef;
use App\Domain\Automation\Approval\ApprovalSteps;
use App\Domain\Automation\Registry\ProviderRegistry;
use App\Domain\Automation\Support\InternalPath;
use App\Domain\Automation\Support\Status;
use App\Domain\Automation\Support\Template;
use App\Domain\Automation\Support\TargetResolver;
use App\Domain\Automation\Time\InvalidScheduleRule;
use App\Domain\Automation\Time\ScheduleRule;

/**
 * Checks a workflow definition (CONTRACT.md section 4) BEFORE it can be saved, and normalises it.
 *
 * Every complaint is ONE plain sentence a non-technical person can act on, filed under the field it belongs to ("steps.0.params.title"), because the builder
 * shows each next to its field. Nothing here reads the database, sends anything, or runs anything: it is pure, so it is cheap to test and safe to call on every
 * keystroke of the builder's preview.
 *
 * What it refuses, and why each rule exists:
 *   - an unknown step type, event, field or parameter (a workflow that can never run is worse than one that cannot be saved);
 *   - more steps than config('automation.limits.max_steps') (blast radius);
 *   - a step aimed at people outside the workflow's scope (a department head's workflow may not reach another department);
 *   - a step that changes shared records of a module in a personal, team or department workflow (only the people it is aimed at may be affected there);
 *   - an event with no named person in a personal, team or department workflow (those workflows are about a person);
 *   - a step aimed at "the person it is about", their manager or their department head in a workflow that does not start from one person (a schedule, a button, an event about a
 *     group): there is nobody to point to, and the run would be refused at the moment it starts, long after the person who built it has gone home. A personal workflow is the
 *     exception for "the person it is about": its runs are always about its owner. An `approval` step is left to its own decider rule (ApprovalSteps::deciderAllowed), as it was;
 *   - a `{{word}}` the trigger cannot supply.
 */
final class DefinitionValidator
{
    private const STEP_KEY = '/^[a-z][a-z0-9_]{0,38}$/';

    /** What a `wait` step may be. 30 days is the longest a run is allowed to sleep. */
    private const WAIT_UNITS = ['minutes' => 1, 'hours' => 60, 'days' => 1440];

    private const WAIT_MAX_MINUTES = 43200;

    public function __construct(
        private readonly ProviderRegistry $registry,
        private readonly ConditionEvaluator $conditions = new ConditionEvaluator(),
    ) {
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array{errors: array<string, string>, definition: array<string, mixed>, modules: list<string>}
     */
    public function validate(array $raw, string $scopeType, string $defaultTimezone = 'Asia/Kolkata'): array
    {
        $errors = [];
        $modules = [];

        [$trigger, $facts, $triggerModule, $hasSubject] = $this->trigger((array) ($raw['trigger'] ?? []), $scopeType, $defaultTimezone, $errors);
        if ($triggerModule !== null) {
            $modules[] = $triggerModule;
        }

        $conditions = $this->conditionList($raw['conditions'] ?? [], $facts, 'conditions', $errors);
        $steps = $this->steps($raw['steps'] ?? [], $facts, $scopeType, $errors, $modules, $hasSubject);
        $settings = $this->settings((array) ($raw['settings'] ?? []), $errors);

        return [
            'errors' => $errors,
            'definition' => ['trigger' => $trigger, 'conditions' => $conditions, 'steps' => $steps, 'settings' => $settings],
            'modules' => array_values(array_unique(array_filter($modules, static fn ($m) => $m !== '' && $m !== 'platform'))),
        ];
    }

    // ─── trigger ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $raw
     * @param  array<string, string>  $errors
     * @return array{0: array<string, mixed>, 1: array<string, array<string, mixed>>, 2: ?string, 3: bool} the trigger, the facts a condition may name, the module, and whether
     *         every run of this workflow is about one person (true when it is not known yet: a trigger with problems of its own is not given a second complaint)
     */
    private function trigger(array $raw, string $scopeType, string $defaultTimezone, array &$errors): array
    {
        $kind = (string) ($raw['kind'] ?? '');
        $builtins = [
            'now' => ['label' => 'The time the workflow runs', 'type' => 'date'],
            'scheduled_for' => ['label' => 'The time it was due', 'type' => 'date'],
            'owner_name' => ['label' => 'The owner\'s name', 'type' => 'string'],
            'subject_name' => ['label' => 'The name of the person it is about', 'type' => 'string'],
            'today' => ['label' => 'Today\'s date', 'type' => 'date'],
        ];

        if (! in_array($kind, Status::TRIGGERS, true)) {
            $errors['trigger.kind'] = 'Choose how this workflow starts: by hand, when something happens, or on a schedule.';

            return [['kind' => $kind], $builtins, null, true];
        }

        // A run started by hand or by the clock has no person of its own; only a personal workflow's runs are always about someone: the owner (AutomationService::runNow, ScheduleMaterializer).
        $ownerIsTheSubject = $scopeType === Status::SCOPE_PERSONAL;

        if ($kind === Status::TRIGGER_MANUAL) {
            return [['kind' => $kind], $builtins, null, $ownerIsTheSubject];
        }

        if ($kind === Status::TRIGGER_SCHEDULE) {
            $ruleRaw = (array) ($raw['rule'] ?? []);
            $ruleRaw['tz'] = (string) ($ruleRaw['tz'] ?? '') !== '' ? $ruleRaw['tz'] : $defaultTimezone;
            try {
                $rule = ScheduleRule::fromArray($ruleRaw)->toArray();
            } catch (InvalidScheduleRule $e) {
                foreach ($e->errors() as $field => $message) {
                    $errors['trigger.rule.' . $field] = $message;
                }
                $rule = $ruleRaw;
            }

            return [['kind' => $kind, 'rule' => $rule], $builtins, null, $ownerIsTheSubject];
        }

        // An event
        $type = trim((string) ($raw['event'] ?? ''));
        $def = $type === '' ? null : $this->registry->trigger($type);
        $subject = (string) ($raw['subject'] ?? 'any');
        $trigger = ['kind' => $kind, 'event' => $type, 'subject' => in_array($subject, ['any', 'self'], true) ? $subject : 'any'];
        if ($def === null) {
            $errors['trigger.event'] = $type === '' ? 'Choose what has to happen for this workflow to start.' : 'That event is not one this workflow can start from.';

            return [$trigger, $builtins, null, true];
        }
        $aboutAPerson = in_array($scopeType, [Status::SCOPE_PERSONAL, Status::SCOPE_TEAM, Status::SCOPE_DEPARTMENT], true);
        if ($aboutAPerson && $def->subjectPath === null) {
            $errors['trigger.event'] = 'This event is not about one particular person, so a personal, team or department workflow cannot start from it. Use a role or whole-organisation workflow.';
        }
        if ($trigger['subject'] === 'self' && $scopeType !== Status::SCOPE_PERSONAL) {
            $errors['trigger.subject'] = 'Only a personal workflow can listen for events about the owner alone.';
            $trigger['subject'] = 'any';
        }

        $facts = $builtins;
        foreach ($def->fields as $field) {
            if ($field->internal) {
                continue;   // an action's fact, not a person's: no condition and no {{word}} may name it
            }
            $facts[$field->key] = ['label' => $field->label, 'type' => $field->type];
        }

        return [$trigger, $facts, $def->module, $def->subjectPath !== null];
    }

    // ─── conditions ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * @param  array<string, array<string, mixed>>  $facts
     * @param  array<string, string>  $errors
     * @return list<array<string, mixed>>
     */
    private function conditionList(mixed $raw, array $facts, string $path, array &$errors): array
    {
        if (! is_array($raw)) {
            $errors[$path] = 'The conditions must be a list.';

            return [];
        }
        if (count($raw) > 10) {
            $errors[$path] = 'A workflow can have at most 10 conditions.';
        }

        $out = [];
        foreach (array_values($raw) as $i => $condition) {
            $at = $path . '.' . $i;
            $condition = is_array($condition) ? $condition : [];
            $field = (string) ($condition['field'] ?? '');
            $op = (string) ($condition['op'] ?? '');
            $value = $condition['value'] ?? null;

            if (! isset($facts[$field])) {
                $errors[$at . '.field'] = 'Choose one of the facts this workflow knows about.';
            }
            if (! in_array($op, ConditionEvaluator::OPERATORS, true)) {
                $errors[$at . '.op'] = 'Choose how to compare.';
            } elseif (! in_array($op, ['is_empty', 'is_not_empty'], true) && ($value === null || $value === '' || $value === [])) {
                $errors[$at . '.value'] = 'Enter the value to compare with.';
            }
            if (in_array($op, ['>', '>=', '<', '<='], true) && ($facts[$field]['type'] ?? '') === 'number' && ! is_numeric($value)) {
                $errors[$at . '.value'] = 'Enter a number.';
            }
            $out[] = ['field' => $field, 'op' => $op] + (in_array($op, ['is_empty', 'is_not_empty'], true) ? [] : ['value' => $value]);
        }

        return $out;
    }

    // ─── steps ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * @param  array<string, array<string, mixed>>  $facts
     * @param  array<string, string>  $errors
     * @param  list<string>  $modules
     * @return list<array<string, mixed>>
     */
    private function steps(mixed $raw, array $facts, string $scopeType, array &$errors, array &$modules, bool $hasSubject = true): array
    {
        $max = (int) config('automation.limits.max_steps', 12);
        if (! is_array($raw) || $raw === []) {
            $errors['steps'] = 'Add at least one step: what should happen?';

            return [];
        }
        if (count($raw) > $max) {
            $errors['steps'] = 'A workflow can have at most ' . $max . ' steps.';
        }

        $placeholders = array_merge(array_keys($facts), ['subject_name', 'owner_name', 'today']);
        $out = [];
        $seen = [];
        foreach (array_values($raw) as $i => $step) {
            $at = 'steps.' . $i;
            $step = is_array($step) ? $step : [];
            $key = (string) ($step['key'] ?? '');
            $key = $key === '' ? 's' . ($i + 1) : $key;
            if (! preg_match(self::STEP_KEY, $key)) {
                $errors[$at . '.key'] = 'A step\'s name may use lower-case letters, digits and underscores only.';
            } elseif (isset($seen[$key])) {
                $errors[$at . '.key'] = 'Two steps have the same name.';
            }
            $seen[$key] = true;

            $type = (string) ($step['type'] ?? '');
            $params = is_array($step['params'] ?? null) ? $step['params'] : [];

            if ($type === 'wait') {
                $params = $this->waitParams($params, $at, $errors);
            } else {
                $action = $this->registry->action($type);
                if ($action === null) {
                    $errors[$at . '.type'] = $type === '' ? 'Choose what this step does.' : 'That is not something this workflow can do.';
                } else {
                    $modules[] = $action->module;
                    if ($scopeType === Status::SCOPE_PERSONAL && $action->module !== 'platform') {
                        $errors[$at . '.type'] = 'A personal workflow can only remind you or give you tasks. This step belongs to another module.';
                    }
                    if ($action->affects === 'records' && $scopeType !== Status::SCOPE_ROLE && $scopeType !== Status::SCOPE_TENANT) {
                        $errors[$at . '.type'] = 'A personal, team or department workflow can only act on the people it is aimed at. This step changes shared records, so it needs a role or whole-organisation workflow.';
                    }
                    // An approval's decider has its own rule just below (and a test that pins it); it is not asked the question about "the person it is about" here.
                    $params = $this->params($action, $params, $at . '.params', $scopeType, $placeholders, $errors, $type === 'approval' ? true : $hasSubject);
                    if ($type === 'approval' && isset($params['to']) && is_string($params['to']) && ! ApprovalSteps::deciderAllowed($params['to'])) {
                        $errors[$at . '.params.to'] = 'An approval is decided by one named person, by a role, or by the manager or department head of the person the workflow is about.';
                    }
                }
            }

            $when = $this->conditionList($step['when'] ?? [], $facts, $at . '.when', $errors);
            $out[] = ['key' => $key, 'type' => $type, 'when' => $when, 'params' => $params];
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $params
     * @param  array<string, string>  $errors
     * @return array<string, mixed>
     */
    private function waitParams(array $params, string $at, array &$errors): array
    {
        $amount = $params['amount'] ?? null;
        $unit = (string) ($params['unit'] ?? 'hours');
        if (! isset(self::WAIT_UNITS[$unit])) {
            $errors[$at . '.params.unit'] = 'Choose minutes, hours or days.';
            $unit = 'hours';
        }
        if (! is_numeric($amount) || (int) $amount < 1) {
            $errors[$at . '.params.amount'] = 'Enter how long to wait, as a whole number of 1 or more.';

            return ['amount' => $amount, 'unit' => $unit];
        }
        if ((int) $amount * self::WAIT_UNITS[$unit] > self::WAIT_MAX_MINUTES) {
            $errors[$at . '.params.amount'] = 'A workflow can wait at most 30 days.';
        }

        return ['amount' => (int) $amount, 'unit' => $unit];
    }

    /**
     * @param  array<string, mixed>  $given
     * @param  list<string>  $placeholders
     * @param  array<string, string>  $errors
     * @return array<string, mixed>
     */
    private function params(ActionDef $action, array $given, string $at, string $scopeType, array $placeholders, array &$errors, bool $hasSubject = true): array
    {
        $out = [];
        foreach (array_keys($given) as $key) {
            if ($action->param((string) $key) === null) {
                $errors[$at . '.' . $key] = 'This step does not take "' . $key . '".';
            }
        }

        foreach ($action->params as $def) {
            $value = $given[$def->key] ?? null;
            $blank = $value === null || $value === '' || (is_string($value) && trim($value) === '');
            if ($blank) {
                if ($def->required) {
                    $errors[$at . '.' . $def->key] = $def->label . ' is needed.';
                } elseif ($def->default !== null) {
                    $out[$def->key] = $def->default;
                }

                continue;
            }

            $clean = $this->param($def, $value, $at . '.' . $def->key, $scopeType, $errors, $hasSubject);
            $out[$def->key] = $clean;

            if (in_array($def->type, ['string', 'text'], true) && is_string($clean)) {
                foreach (Template::keys($clean) as $key) {
                    if (! in_array($key, $placeholders, true)) {
                        $errors[$at . '.' . $def->key] = '{{' . $key . '}} is not available in this workflow. You can use: ' . implode(', ', array_map(static fn ($k) => '{{' . $k . '}}', $placeholders)) . '.';
                    }
                }
            }
        }

        return $out;
    }

    /** @param  array<string, string>  $errors */
    private function param(ParamDef $def, mixed $value, string $at, string $scopeType, array &$errors, bool $hasSubject = true): mixed
    {
        switch ($def->type) {
            case 'number':
                if (! is_numeric($value)) {
                    $errors[$at] = $def->label . ' must be a number.';

                    return $value;
                }
                $n = $value + 0;
                if (($def->min !== null && $n < $def->min) || ($def->max !== null && $n > $def->max)) {
                    $errors[$at] = $def->label . ' must be between ' . ($def->min ?? 'any') . ' and ' . ($def->max ?? 'any') . '.';
                }

                return $n;
            case 'bool':
                return is_bool($value) ? $value : in_array(strtolower(trim((string) $value)), ['1', 'true', 'yes', 'on'], true);
            case 'enum':
                if (! in_array((string) $value, $def->options, true)) {
                    $errors[$at] = 'Choose one of: ' . implode(', ', $def->options) . '.';
                }

                return (string) $value;
            case 'id':
                if (! ctype_digit((string) $value) || (int) $value < 1) {
                    $errors[$at] = 'Pick one from the list.';

                    return $value;
                }

                return (int) $value;
            case 'target':
                if (! is_string($value) || ! TargetResolver::isShapeAllowed($value, $scopeType)) {
                    $errors[$at] = 'Choose who this reaches. A ' . $scopeType . ' workflow can only reach the people it is allowed to.';
                } elseif (! $hasSubject && in_array($value, ['subject', 'subject_manager', 'subject_department_head'], true)) {
                    // The words are the builder's own (Summary::who), so the sentence names the choice the person is looking at.
                    $errors[$at] = 'This workflow does not start from one particular person, so "' . Summary::who($value) . '" has no one to point to. Choose someone else to reach.';
                }

                return $value;
            case 'path':
                $path = is_string($value) ? trim($value) : '';
                if (! InternalPath::valid($path)) {
                    $errors[$at] = InternalPath::SENTENCE;
                }

                return $path;
            case 'text':
            case 'string':
            default:
                $text = trim((string) (is_scalar($value) ? $value : ''));
                $limit = (int) ($def->max ?? ($def->type === 'text' ? config('automation.limits.max_text_length', 2000) : 255));
                if (mb_strlen($text) > $limit) {
                    $errors[$at] = $def->label . ' can be at most ' . $limit . ' characters.';
                }

                return $text;
        }
    }

    // ─── settings ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $raw
     * @param  array<string, string>  $errors
     * @return array<string, mixed>
     */
    private function settings(array $raw, array &$errors): array
    {
        $defaults = config('automation.schedule', []);
        $retries = $raw['retries'] ?? 3;
        $overlap = (string) ($raw['overlap'] ?? ($defaults['overlap'] ?? 'skip'));
        $misfire = (string) ($raw['misfire'] ?? ($defaults['misfire'] ?? 'fire_once'));
        $grace = $raw['misfire_grace_min'] ?? ($defaults['misfire_grace_min'] ?? 60);

        if (! is_numeric($retries) || (int) $retries < 0 || (int) $retries > 3) {
            $errors['settings.retries'] = 'Retries must be a whole number from 0 to 3.';
            $retries = 3;
        }
        if (! in_array($overlap, ['skip', 'queue_one', 'allow'], true)) {
            $errors['settings.overlap'] = 'Choose what to do when the last run is still going: skip it, wait behind it, or run anyway.';
            $overlap = 'skip';
        }
        if (! in_array($misfire, ['fire_once', 'skip', 'catch_up'], true)) {
            $errors['settings.misfire'] = 'Choose what to do with a run the clock missed.';
            $misfire = 'fire_once';
        }
        if (! is_numeric($grace) || (int) $grace < 0 || (int) $grace > 1440) {
            $errors['settings.misfire_grace_min'] = 'The grace period must be a whole number of minutes from 0 to 1440.';
            $grace = 60;
        }
        if ($misfire === 'catch_up' && $overlap === 'skip') {
            // Catching up means starting every missed run in a burst; "skip while the previous one is going" would then drop all but the first. The two cannot both be meant.
            $errors['settings.overlap'] = 'To catch up on missed runs, let runs overlap or wait behind the last one. "Skip" would drop all but the first.';
        }
        $pause = $raw['pause_after_failures'] ?? 5;
        if (! is_numeric($pause) || (int) $pause < 0 || (int) $pause > 20) {
            $errors['settings.pause_after_failures'] = 'The number of failed runs in a row before the workflow pauses itself must be from 0 (never) to 20.';
            $pause = 5;
        }

        return [
            'retries' => (int) $retries, 'overlap' => $overlap, 'misfire' => $misfire, 'misfire_grace_min' => (int) $grace,
            'pause_after_failures' => (int) $pause,
        ];
    }
}
