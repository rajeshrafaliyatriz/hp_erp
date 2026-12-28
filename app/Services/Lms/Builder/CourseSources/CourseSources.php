<?php

namespace App\Services\Lms\Builder\CourseSources;

use InvalidArgumentException;

/** The modules a course-automation can read its work from. Adding a module = adding one CourseSource here; nothing else changes. */
final class CourseSources
{
    /** @return array<string,CourseSource> */
    public static function all(): array
    {
        $out = [];
        foreach ([new CompetencySource(), new SkillSource(), new JobRoleSource()] as $s) {
            $out[$s->key()] = $s;
        }

        return $out;
    }

    public static function get(string $key): CourseSource
    {
        return self::all()[strtolower(trim($key))] ?? throw new InvalidArgumentException("'{$key}' is not a module this automation can make courses from.");
    }

    public static function exists(string $key): bool
    {
        return isset(self::all()[strtolower(trim($key))]);
    }
}
