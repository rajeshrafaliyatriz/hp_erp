<?php

namespace App\Services\Lms\Builder\CourseSources;

/**
 * Where a course-automation takes its work from: one module's own records (competencies, skills, ...). Every item of the
 * source gets ONE draft course; what "already has a course" means, and what the organisation recorded about the item, is the
 * source's business, so the cycle itself (G2gCompetencyAutopilot) never knows which module it is serving.
 *
 * A source reads only the organisation's own rows (sub_institute_id) and never writes.
 */
interface CourseSource
{
    /** Short key used in URLs and file names: competency, skill. */
    public function key(): string;

    /** Plural name for screens: "Competencies". */
    public function label(): string;

    /** Singular name used inside sentences: "competency". */
    public function noun(): string;

    /** One plain sentence about the data it reads, also handed to the AI that matches a requirement to a source. */
    public function describe(): string;

    /** The tables it reads, for the "reads" line of the agent card. @return array<int,string> */
    public function tables(): array;

    /**
     * Every live item of the organisation, oldest first.
     *
     * @return array<int,array{id:int,name:string,description:string,code:string,type:string,criticality:string,framework_id:int,created_at:?string,attrs:array<string,mixed>}>
     */
    public function items(int $inst): array;

    /** Items that already have a course in the LMS (item id => course id). @return array<int,int> */
    public function courseMap(int $inst): array;

    /**
     * What the organisation recorded about one item, and where its course belongs.
     *
     * @param array<string,mixed> $item a row of items()
     * @return array<string,mixed> ok:bool, reason?:string, department_id, department, jobrole, level, roles, framework, levels
     */
    public function context(int $inst, array $item): array;

    /**
     * The facts the course is written from, label => value, empty ones left out by the caller.
     *
     * @param array<string,mixed> $item
     * @param array<string,mixed> $ctx
     * @return array<string,string>
     */
    public function promptLines(array $item, array $ctx): array;

    /** True when the course should be mapped to the item as a competency (only the competency source). */
    public function mapsAsCompetency(): bool;

    /**
     * What a requirement may narrow the work down to, read from the organisation's real values.
     *
     * @return array<string,array{label:string,options:array<int,array{id:string,label:string}>}>
     */
    public function filterOptions(int $inst): array;

    /**
     * @param array<string,mixed> $item a row of items()
     * @param array<string,string> $filters filter key => chosen option id
     */
    public function matches(array $item, array $filters): bool;
}
