<?php

namespace App\Support\Agents;

use App\Domain\MasterSetup\TenantClock;
use App\Http\Controllers\Api\Leave\Concerns\ResolvesLeaveAuthority;
use App\Http\Controllers\user\tblmenumasterG2gController;
use App\Services\Leave\Policy\LeaveCycle;
use App\Support\PersonalAccessTokenResolver;
use App\Support\RoleKey;
use App\Support\SubjectAuthority;
use App\Support\UserOrganization;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;

/**
 * Who is asking, for which organisation and year, and what this login may open. Everything comes from the verified token,
 * never from the question. Records are read through the ERP's own API as that user, so its rules apply here as well.
 */
final class Scope
{
    use ResolvesLeaveAuthority;

    /** Answers of the API in this question, so that nothing is read twice. @var array<string,array{0:int,1:array}> */
    private array $answers = [];

    /** @var array<string,string>|null */
    private ?array $pages = null;

    private ?int $leaveStart = null;

    /**
     * @param  array<int,int>  $years  the years this organisation has, newest first
     */
    private function __construct(
        public readonly int $user,
        public readonly string $userName,
        public readonly string $roleKey,
        public readonly string $profileName,
        public readonly int $org,
        public readonly string $orgName,
        public readonly int $department,
        public readonly int $syear,
        public readonly array $years,
        private readonly string $token,
    ) {}

    public static function current(Request $request): ?self
    {
        $token = trim((string) ($request->bearerToken() ?: $request->input('token')));
        $user = $token === '' ? null : PersonalAccessTokenResolver::findToken($token)?->tokenable;
        $org = UserOrganization::idOf($user);
        if (! $user || ! $org) {
            return null;
        }
        $rows = DB::table('academic_year')->where('sub_institute_id', $org)->orderByDesc('syear')->get(['syear', 'start_date', 'end_date']);
        $years = $rows->pluck('syear')->map(fn ($y) => (int) $y)->filter()->unique()->values()->all();
        $today = TenantClock::today($org);
        // the year the ERP itself signs in with: the one that holds today
        $now = (int) ($rows->first(fn ($r) => substr((string) $r->start_date, 0, 10) <= $today && substr((string) $r->end_date, 0, 10) >= $today)->syear ?? ($years[0] ?? substr($today, 0, 4)));
        $chosen = (int) $request->header('X-Academic-Year');

        return new self(
            (int) $user->id, trim(preg_replace('/\s+/', ' ', $user->first_name.' '.$user->last_name)) ?: (string) $user->user_name,
            (string) RoleKey::forUser($user), trim((string) DB::table('tbluserprofilemaster')->where('id', $user->user_profile_id)->value('name')),
            $org, trim((string) DB::table('school_setup')->where('id', $org)->value('SchoolName')), (int) $user->department_id,
            in_array($chosen, $years, true) ? $chosen : $now, $years ?: [$now], $token,
        );
    }

    /** One GET of the ERP's own API as the signed-in user. @return array{0:int, 1:array}  status, whole answer */
    public function get(string $path, array $query = []): array
    {
        return $this->answers[$path.'?'.http_build_query($query)] ??= $this->read($path, $query);
    }

    private function read(string $path, array $query): array
    {
        $outer = app('request');
        $inner = Request::create('/api/'.$path, 'GET', $query);
        $inner->headers->replace(['Accept' => 'application/json', 'Authorization' => 'Bearer '.$this->token]);
        app()->instance('request', $inner);
        Facade::clearResolvedInstance('request');
        try {
            $answer = app('router')->dispatch($inner);

            return [$answer->getStatusCode(), json_decode((string) $answer->getContent(), true) ?: []];
        } catch (\Throwable $e) {
            report($e);

            return [500, []];
        } finally {
            app()->instance('request', $outer);
            Facade::clearResolvedInstance('request');
        }
    }

    /**
     * Every page of this login's own sidebar and where it is found there, "HRMS > Leave Management > Leave Requests".
     *
     * @return array<string,string>  link => path
     */
    public function paths(): array
    {
        if ($this->pages !== null) {
            return $this->pages;
        }
        $request = Request::create('/', 'GET');
        $request->headers->set('Authorization', 'Bearer '.$this->token);
        $tree = json_decode((string) app(tblmenumasterG2gController::class)->displaySidebarMenu($request)->getContent(), true)['data'] ?? [];
        $this->pages = [];
        $walk = function (array $nodes, array $above) use (&$walk) {
            foreach ($nodes as $node) {
                $here = [...$above, trim((string) ($node['label'] ?? ''))];
                $link = self::link((string) ($node['access_link'] ?? ''));
                $below = array_merge($node['menus'] ?? [], $node['submenus'] ?? []);
                if ($link !== '' && $link !== '#' && ! $below) {
                    $this->pages[$link] ??= implode(' > ', array_filter($here));
                }
                $walk($below, $here);
            }
        };
        $walk($tree, []);

        return $this->pages;
    }

    /** Has this login any of these pages in its sidebar? */
    public function sees(string ...$links): bool
    {
        return array_intersect_key($this->paths(), array_flip(array_map(self::link(...), $links))) !== [];
    }

    public static function link(string $link): string
    {
        return mb_strtolower(trim((string) strtok($link, '?'), " /\t\n"));
    }

    /** The role in the words of the ERP's own routes: 'admin', 'hr', 'manager' ... */
    public function is(string ...$roles): bool
    {
        return RoleKey::satisfies($this->roleKey, $roles);
    }

    /** One of the named tiers of the ERP's own rule about whose records a role may touch. */
    public function in(array $tier): bool
    {
        return SubjectAuthority::roleSatisfies($this->roleKey, $tier);
    }

    /** What the leave settings of the organisation let this login do, and for whom. @return array{scope:string, approve_leave:bool} */
    public function leave(): array
    {
        return $this->leaveAuthority(['user_id' => $this->user, 'sub_institute_id' => $this->org]);
    }

    /** Ids of the employees whose leave this login may see; null: everybody's. @return array<int,int>|null */
    public function leaveReach(): ?array
    {
        return $this->leaveScopeUserIds(['user_id' => $this->user, 'sub_institute_id' => $this->org]);
    }

    /** The leave year that holds a date, as the leave screens count it. @return array{syear:int, start:string, end:string} */
    public function leaveYear(string $date): array
    {
        $bounds = LeaveCycle::bounds($this->leaveStart ??= LeaveCycle::startMonthFor($this->org), $date);

        return ['syear' => (int) substr($bounds['start'], 0, 4)] + $bounds;
    }
}
