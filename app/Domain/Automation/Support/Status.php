<?php

namespace App\Domain\Automation\Support;

/**
 * Every status word the engine writes, in one place, so a screen, a query and a test cannot disagree about spelling.
 *
 * The words are stored as plain strings (not an enum column) on purpose: this estate has already had an enum column drift from its migration (see the
 * migration-is-not-a-schema note), and a status that is a free varchar cannot make an INSERT fail on a host that is one value behind.
 */
final class Status
{
    // The automation itself
    public const DRAFT = 'draft';

    public const ACTIVE = 'active';

    public const PAUSED = 'paused';

    public const ARCHIVED = 'archived';

    // A run
    public const RUN_QUEUED = 'queued';

    public const RUN_RUNNING = 'running';

    public const RUN_WAITING = 'waiting';

    public const RUN_SUCCEEDED = 'succeeded';

    public const RUN_FAILED = 'failed';

    public const RUN_CANCELLED = 'cancelled';

    /** Not started on purpose: the previous run was still going, a limit was reached, or the owner no longer has access. The reason says which. */
    public const RUN_SKIPPED = 'skipped';

    /** A scheduled slot the clock did not start in time (the clock was stopped, or the tick was late). Shown, never hidden. */
    public const RUN_MISSED = 'missed';

    // A step
    public const STEP_PENDING = 'pending';

    public const STEP_RUNNING = 'running';

    /** A `wait` step sleeping until the run's wake_at. */
    public const STEP_WAITING = 'waiting';

    public const STEP_SUCCEEDED = 'succeeded';

    public const STEP_FAILED = 'failed';

    public const STEP_SKIPPED = 'skipped';

    public const STEP_RETRY_WAIT = 'retry_wait';

    public const STEP_CANCELLED = 'cancelled';

    // Triggers
    public const TRIGGER_MANUAL = 'manual';

    public const TRIGGER_EVENT = 'event';

    public const TRIGGER_SCHEDULE = 'schedule';

    // Scopes
    public const SCOPE_PERSONAL = 'personal';

    public const SCOPE_TEAM = 'team';

    public const SCOPE_DEPARTMENT = 'department';

    public const SCOPE_ROLE = 'role';

    public const SCOPE_TENANT = 'tenant';

    /** @var list<string> */
    public const SCOPES = [self::SCOPE_PERSONAL, self::SCOPE_TEAM, self::SCOPE_DEPARTMENT, self::SCOPE_ROLE, self::SCOPE_TENANT];

    /** @var list<string> */
    public const TRIGGERS = [self::TRIGGER_MANUAL, self::TRIGGER_EVENT, self::TRIGGER_SCHEDULE];

    /** The seven module keys that carry a Platform Services row, plus the cross-module one. */
    public const MODULES = ['competency', 'crm', 'hrms', 'lms', 'organization', 'talent', 'task', 'platform'];

    /** @var list<string> a run in one of these will not change again without a person */
    public const RUN_TERMINAL = [self::RUN_SUCCEEDED, self::RUN_FAILED, self::RUN_CANCELLED, self::RUN_SKIPPED, self::RUN_MISSED];

    /** @var list<string> a run in one of these blocks the next one under the `skip` overlap policy */
    public const RUN_OPEN = [self::RUN_QUEUED, self::RUN_RUNNING, self::RUN_WAITING];
}
