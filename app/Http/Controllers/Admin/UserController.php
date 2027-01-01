<?php

namespace App\Http\Controllers\Admin;

use App\DayTimeline;
use App\Http\Controllers\Controller;
use App\Models\Attendance;
use App\Models\BdExpectedRfq;
use App\Models\BdExpectedRfqVersion;
use App\Models\JobCategory;
use App\Models\Rfq;
use App\Models\RfqComment;
use App\Models\RfqStep;
use App\Models\Role;
use App\Models\Setting;
use App\Models\SourcingDayFigure;
use App\Models\SourcingExpectedRfq;
use App\Models\User;
use App\Models\WorkingSchedule;
use App\Notifications\AccountCreated;
use App\PerformanceReports;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Throwable;

class UserController extends Controller implements HasMiddleware
{
    /**
     * The months a Business Development person's page shows their expected
     * RFQs against those they closed: this one and the five before it.
     */
    private const BD_PRODUCTIVITY_MONTHS = 6;

    /**
     * How many people the Users list shows a page.
     */
    public const PER_PAGE = 20;

    /**
     * What's said when an employee number is refused (employeeNumberRules()).
     *
     * @var array<string, string>
     */
    /**
     * How the Users list can be sorted (?sort=, with ?dir=asc|desc), and what
     * each is called in its Sort by menu. Without one it's newest first.
     *
     * @var array<string, string>
     */
    public const SORTS = [
        'name' => 'Name',
        'employee_number' => 'Employee number',
        'role' => 'Role',
    ];

    private const EMPLOYEE_NUMBER_MESSAGES = [
        'employee_number.regex' => 'The employee number must be exactly 3 digits, like 007.',
        'employee_number.unique' => 'That employee number belongs to someone active already.',
    ];

    public static function middleware(): array
    {
        return [
            new Middleware('permission:users.view', only: ['index', 'show']),
            new Middleware('permission:users.create', only: ['store', 'sendPasswordLink']),
            new Middleware('permission:users.edit', only: ['update']),
            new Middleware('permission:users.delete', only: ['destroy']),
        ];
    }

    public function index(Request $request): View
    {
        $sort = array_key_exists((string) $request->query('sort'), self::SORTS) ? (string) $request->query('sort') : null;
        $descending = $request->query('dir') === 'desc';
        $employeeNumber = substr(preg_replace('/\D/', '', $request->string('employee_number')->toString()), 0, 3);
        $filterRoles = Role::query()->orderBy('name')->get(['id', 'name']);
        $roleId = $filterRoles->firstWhere('id', $request->integer('role'))?->id;

        $users = User::query()
            ->with(['roles', 'jobCategories', 'extraWorkingHours' => fn ($ranges) => $ranges->current()])
            ->when($request->string('search')->trim()->toString(), function ($query, $search) {
                $query->where(function ($q) use ($search) {
                    $q->where('name', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%")
                        ->orWhere('employee_number', $search);
                });
            })
            // Everyone, or just the active or the deactivated (?state=).
            ->when($request->query('state') === 'active', fn ($query) => $query->active())
            ->when($request->query('state') === 'deactivated', fn ($query) => $query->whereNotNull('deactivated_at'))
            // Employee numbers starting with what's typed: "04" finds 040–049.
            ->when($employeeNumber !== '', fn ($query) => $query->where('users.employee_number', 'like', $employeeNumber.'%'))
            ->when($roleId, fn ($query) => $query->whereHas('roles', fn ($roles) => $roles->whereKey($roleId)))
            ->tap(fn ($query) => $this->sortUsers($query, $sort, $descending))
            ->paginate(self::PER_PAGE)
            ->withQueryString();

        return view('admin.users.index', [
            'users' => $users,
            'search' => $request->string('search')->toString(),
            'state' => in_array($request->query('state'), ['active', 'deactivated'], true) ? $request->query('state') : null,
            'deactivatedCount' => User::query()->whereNotNull('deactivated_at')->count(),
            'employeeNumber' => $employeeNumber,
            'filterRoles' => $filterRoles,
            'roleId' => $roleId,
            'sort' => $sort,
            'descending' => $descending,
            'roles' => $this->assignableRoles($request->user()),
            'jobCategories' => JobCategory::query()->orderBy('name')->get(['id', 'name']),
            // For the Edit user form's expected RFQs.
            'expectedRfqs' => self::expectedRfqsNow($users->getCollection()),
            // And Business Development's usual expected RFQs a month.
            'bdExpectedRfqs' => BdExpectedRfqVersion::currentFor($users->getCollection()->pluck('id')->all()),
        ]);
    }

    /**
     * Orders the Users list by $sort (one of SORTS), or newest first without
     * one. People without an employee number, or without a role, come last
     * either way; someone with several roles sorts by the first of them A–Z.
     * Ties go by name.
     *
     * @param  Builder<User>  $query
     */
    private function sortUsers(Builder $query, ?string $sort, bool $descending): void
    {
        $direction = $descending ? 'desc' : 'asc';

        match ($sort) {
            'name' => $query->orderBy('users.name', $direction),
            'employee_number' => $query->orderByRaw('users.employee_number is null')->orderBy('users.employee_number', $direction),
            'role' => $query->orderByRaw('(select count(*) from model_has_roles where model_has_roles.model_id = users.id and model_has_roles.model_type = ?) = 0', [(new User)->getMorphClass()])
                ->orderBy(
                    Role::query()->selectRaw('min(roles.name)')
                        ->join('model_has_roles', 'model_has_roles.role_id', '=', 'roles.id')
                        ->whereColumn('model_has_roles.model_id', 'users.id')
                        ->where('model_has_roles.model_type', (new User)->getMorphClass()),
                    $direction,
                ),
            default => $query->latest(),
        };

        if ($sort !== null && $sort !== 'name') {
            $query->orderBy('users.name');
        }
    }

    /**
     * One person's page, opened from the Users list: who they are and what
     * they do here — their RFQ work in numbers (workOf()), the parts in
     * their hands now, what they've done lately and, for the people whose
     * time is tracked, the last two weeks' attendance and their extra hours.
     * The list's own actions are here too, and come back to this page.
     */
    public function show(Request $request, User $user): View
    {
        $user->load(['roles', 'jobCategories', 'extraWorkingHours' => fn ($ranges) => $ranges->current(), 'defaultDataEntryUser', 'defaultForSourcing']);
        $isTracked = $user->hasAnyRole(array_keys(RfqStep::ROLE_STEPS));

        return view('admin.users.show', [
            'user' => $user,
            'isTracked' => $isTracked,
            'canManage' => $request->user()->hasRole('Admin') || ! $user->hasRole('Admin'),
            'roles' => $this->assignableRoles($request->user()),
            'jobCategories' => JobCategory::query()->orderBy('name')->get(['id', 'name']),
            'work' => $this->workOf($user, $isTracked),
            'partsInHand' => $this->partsInHand($user),
            'activity' => $this->activityOf($user),
            ...$this->dayOf($request, $user),
            'attendance' => $isTracked ? $this->recentAttendanceOf($user) : null,
            'timeOff' => $isTracked ? $this->timeOffOf($user) : null,
            ...$this->hoursOf($user),
            // Whom in Data Entry a Sourcing member's parts go to, to begin
            // with — set with users.sourcing-setup.
            'dataEntryPeople' => $user->hasRole('Sourcing') && $request->user()->can('users.sourcing-setup')
                ? User::query()->holdingRole('Data Entry')->orderBy('name')->get()
                : collect(),
            // A Sourcing member's usual expected RFQs a working day, each
            // version latest first — set with users.sourcing-setup.
            'expectedRfqVersions' => $user->hasRole('Sourcing')
                ? SourcingExpectedRfq::query()->where('user_id', $user->id)->orderByDesc('starts_on')->get()
                : collect(),
            // Today's, for the Edit user form and the Expected RFQ count card.
            'currentExpectedRfqs' => self::expectedRfqsNow([$user])[$user->id],
            // A Business Development person's usual expected RFQs a month now,
            // for the Edit user form and their Expected RFQs card, with their
            // last months against it.
            'currentBdExpectedRfqs' => BdExpectedRfqVersion::currentFor([$user->id])[$user->id],
            'bdProductivity' => $this->bdProductivityOf($user),
        ]);
    }

    /**
     * A Sourcing member's expected RFQ count — how many RFQs they're expected
     * to hand in a working day — the Sourcing Summary's figure (and its
     * dropdown's) on any day of theirs nobody set one for. Blank sets none.
     * The first count counts for past days too; a change, from today on
     * (SourcingExpectedRfq::setFor()). With users.sourcing-setup, from the
     * member's page.
     */
    public function updateExpectedRfqs(Request $request, User $user): RedirectResponse
    {
        abort_unless($request->user()->can('users.sourcing-setup'), 403, 'Your role can\'t set someone\'s expected RFQs.');
        abort_unless($user->hasRole('Sourcing'), 422, 'Only someone in Sourcing has RFQs expected of them.');

        $validated = $request->validateWithBag('expected_rfqs', [
            'expected_rfqs' => ['nullable', 'integer', 'min:0', 'max:'.SourcingDayFigure::MAX_FIGURE],
        ], [
            'expected_rfqs.*' => 'Pick the expected RFQ count from the list.',
        ]);

        $expected = isset($validated['expected_rfqs']) ? (int) $validated['expected_rfqs'] : null;
        SourcingExpectedRfq::setFor($user->id, $expected, $request->user()->id);

        return redirect()->route('admin.users.show', $user)->with('status', $expected === null
            ? "{$user->name} has no expected RFQ count now."
            : "{$user->name}'s expected RFQ count is {$expected} a working day.");
    }

    /**
     * A Business Development person's usual expected RFQs a month
     * (BdExpectedRfqVersion::setFor()), from their page — with
     * reports.bd-expected-rfqs, since 2027-01-02 at the user's request. It
     * counts from this month on, every month until it's changed; blank sets
     * none from this month. A single month can still be given its own on
     * Reports → Marketing · Productivity.
     */
    public function updateBdExpectedRfqs(Request $request, User $user): RedirectResponse
    {
        abort_unless($request->user()->canSetBdExpectedRfqs(), 403, 'Your role can\'t set Business Development\'s expected RFQs.');
        abort_unless($user->hasRole('Business Development'), 422, 'Only someone in Business Development has RFQs expected of them a month.');

        $validated = $request->validateWithBag('bd_expected_rfqs', [
            'bd_expected_rfqs' => ['nullable', 'integer', 'min:0', 'max:'.BdExpectedRfq::MAX_EXPECTED],
        ], [
            'bd_expected_rfqs.*' => 'Give the expected RFQs a month as a whole number from 0 to '.number_format(BdExpectedRfq::MAX_EXPECTED).'.',
        ]);

        $expected = isset($validated['bd_expected_rfqs']) ? (int) $validated['bd_expected_rfqs'] : null;
        BdExpectedRfqVersion::setFor($user->id, $expected, $request->user()->id);

        return redirect()->route('admin.users.show', $user)->with('status', $expected === null
            ? "{$user->name} has no expected RFQs a month from this month on."
            : "{$user->name} is expected to close {$expected} RFQs a month, from this month on.");
    }

    /**
     * A Business Development person's last months
     * (PerformanceReports::marketingProductivity()): each month's expected
     * RFQs against those they closed, and whether the month had a count of
     * its own (BdExpectedRfq) — oldest first; null for anyone else.
     *
     * @return array<string, array{expected: ?int, closed: int, achieved: ?float, left: ?int, monthOnly: bool}>|null
     */
    private function bdProductivityOf(User $user): ?array
    {
        if (! $user->hasRole('Business Development')) {
            return null;
        }

        $thisMonth = CarbonImmutable::now(Setting::timezone())->startOfMonth();
        $months = array_map(fn (int $back) => $thisMonth->subMonthsNoOverflow($back)->format('Y-m'), range(self::BD_PRODUCTIVITY_MONTHS - 1, 0));
        $figures = (new PerformanceReports)->marketingProductivity(collect([$user]), $months)[$user->id];
        $monthOnly = BdExpectedRfq::lookup([$user->id], $months)[$user->id] ?? [];

        return array_map(
            fn (string $month) => $figures[$month] + ['monthOnly' => array_key_exists($month, $monthOnly)],
            array_combine($months, $months),
        );
    }

    /**
     * The working week their time counts in today (Setting::weekOn()) and
     * where it's from — their own, their role's or the company's; their own,
     * if they have one (WorkingSchedule); and what they'd work without it:
     * the first of their roles with its own hours, else the company's.
     *
     * @return array{workingWeek: array<string, array{working: bool, start: string, end: string, lunch_start: ?string, lunch_end: ?string}>, weekSource: array{source: string, role: ?string}, ownHours: ?WorkingSchedule, fallbackHours: string}
     */
    private function hoursOf(User $user): array
    {
        $today = Setting::today();
        $roleWithHours = WorkingSchedule::roleOrder()
            ->whereIn('id', $user->roles->pluck('id'))
            ->first(fn (Role $role) => WorkingSchedule::currentFor($role) !== null);

        return [
            'workingWeek' => Setting::weekOn($today, $user->id),
            'weekSource' => Setting::weekSourceOn($today, $user->id),
            'ownHours' => WorkingSchedule::currentFor($user),
            'fallbackHours' => $roleWithHours !== null ? "{$roleWithHours->name}'s hours" : 'the company\'s working hours',
        ];
    }

    /**
     * Their RFQ work in numbers. Each figure is for whoever holds the role
     * it's about — or has done it anyway, like someone who's since changed
     * role: the RFQs they've created and closed, the Sourcing parts they've
     * done, the parts they've sent to finalize. And for the people whose
     * time is tracked, their working time on RFQs begun in the last 30 days,
     * counted as the Time Spent report does — only the days they were
     * present.
     *
     * @return array<int, array{label: string, value: string, caption: string, icon: string, tone: string}>
     */
    private function workOf(User $user, bool $isTracked): array
    {
        $figures = [
            ['role' => 'Business Development', 'label' => 'RFQs created', 'count' => Rfq::query()->where('created_by', $user->id)->count(), 'caption' => 'All time', 'icon' => 'bi-plus-circle', 'tone' => 'primary'],
            ['role' => 'Sourcing', 'label' => 'Parts sourced', 'count' => DB::table('rfq_user')->where('user_id', $user->id)->whereNotNull('completed_at')->count(), 'caption' => 'Assigned to Data Entry', 'icon' => 'bi-check2-circle', 'tone' => 'success'],
            ['role' => 'Data Entry', 'label' => 'Sent to finalize', 'count' => DB::table('rfq_user')->where('data_entry_completed_by', $user->id)->count(), 'caption' => 'Parts entered', 'icon' => 'bi-send-check', 'tone' => 'violet'],
            ['role' => 'Business Development', 'label' => 'RFQs closed', 'count' => Rfq::query()->where('bd_closed_by', $user->id)->count(), 'caption' => 'All time', 'icon' => 'bi-flag-fill', 'tone' => 'teal'],
        ];

        $work = collect($figures)
            ->filter(fn (array $figure) => $figure['count'] > 0 || $user->hasRole($figure['role']))
            ->map(fn (array $figure) => [
                'label' => $figure['label'],
                'value' => (string) $figure['count'],
                'caption' => $figure['caption'],
                'icon' => $figure['icon'],
                'tone' => $figure['tone'],
            ])
            ->values()
            ->all();

        if ($isTracked) {
            $now = now();
            $book = Attendance::book([$user->id]);
            $seconds = RfqStep::query()
                ->where('started_at', '>=', $now->copy()->subDays(30))
                ->where(fn ($steps) => $steps
                    ->where('worked_by', $user->id)
                    ->orWhere(fn ($unclaimed) => $unclaimed->whereNull('worked_by')->where('assignee_id', $user->id)))
                ->get()
                ->filter(fn (RfqStep $step) => $step->workerId() === $user->id)
                ->sum(fn (RfqStep $step) => $step->secondsByAttendance($book, $now)['present']);

            $work[] = ['label' => 'Working time', 'value' => Setting::durationLabel((int) $seconds), 'caption' => 'On RFQs, last 30 days', 'icon' => 'bi-stopwatch', 'tone' => 'warning'];
        }

        return $work;
    }

    /**
     * The parts in their hands now, longest-held first: Sourcing's to
     * complete — those sent back for rework among them — or to finalize, and
     * the one Data Entry has started and not yet sent on. Only RFQs still
     * pending, and no part stopped on its own.
     *
     * @return SupportCollection<int, array{rfq: Rfq, label: string, state: string, badge: string, since: ?CarbonInterface}>
     */
    private function partsInHand(User $user): SupportCollection
    {
        $isSourcingWork = fn ($parts) => $parts->where('rfq_user.user_id', $user->id)
            ->whereNull('rfq_user.finalized_at')
            ->where(fn ($open) => $open->whereNull('rfq_user.completed_at')->orWhereNotNull('rfq_user.data_entry_completed_at'));
        $isDataEntryWork = fn ($parts) => $parts->where('rfq_user.data_entry_started_by', $user->id)
            ->whereNull('rfq_user.data_entry_completed_at');

        return Rfq::query()
            ->where('rfqs.status', 'Pending')
            ->whereHas('assignees', fn ($parts) => $parts->whereNull('rfq_user.status')
                ->where(fn ($either) => $either->where($isSourcingWork)->orWhere($isDataEntryWork)))
            ->with('assignees')
            ->get()
            ->flatMap(fn (Rfq $rfq) => $rfq->assignees
                ->filter(fn (User $holder) => $holder->pivot->status === null)
                ->map(function (User $holder) use ($rfq, $user) {
                    $part = $holder->pivot;
                    $isTheirs = $holder->id === $user->id;

                    [$state, $badge, $since] = match (true) {
                        $isTheirs && $part->isAwaitingFinalize() => ['To finalize', 'badge-soft-info', $part->data_entry_completed_at],
                        $isTheirs && $part->completed_at === null => [$part->progressLabel(), $part->progressBadgeClass(), $part->returned_at ?? $part->created_at],
                        (int) $part->data_entry_started_by === $user->id && $part->data_entry_started_at !== null && $part->data_entry_completed_at === null => ['Data Entry started', 'badge-soft-primary', $part->data_entry_started_at],
                        default => [null, null, null],
                    };

                    return $state === null ? null : [
                        'rfq' => $rfq,
                        'label' => $rfq->partNumberLabel($part->part_number),
                        'state' => $state,
                        'badge' => $badge,
                        'since' => $since,
                    ];
                })
                ->filter())
            ->sortBy(fn (array $item) => $item['since']?->getTimestamp() ?? 0)
            ->values();
    }

    /**
     * The day of theirs their Recent activity shows as a timeline
     * (App\DayTimeline) — the one asked for (?day=), today by default and
     * never a later one — and, when nothing was done on it, the last day
     * before it something was.
     *
     * @return array{dayTimeline: array<string, mixed>, lastActiveDay: ?string}
     */
    private function dayOf(Request $request, User $user): array
    {
        $today = Setting::today();
        $asked = $request->query('day');
        $day = is_string($asked) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $asked, $date) === 1 && checkdate((int) $date[2], (int) $date[3], (int) $date[1])
            ? min($asked, $today)
            : $today;
        $timeline = DayTimeline::for($user, $day);

        return [
            'dayTimeline' => $timeline,
            'lastActiveDay' => $timeline['entries']->isEmpty() ? DayTimeline::lastActiveDay($user, $day) : null,
        ];
    }

    /**
     * What they've done lately, latest first: each workflow step they took —
     * the comment it left (RfqComment::ACTIONS) — and each RFQ they created.
     *
     * @return SupportCollection<int, array{at: CarbonInterface, rfq: Rfq, label: string, context: ?string, icon: string, tone: string}>
     */
    private function activityOf(User $user, int $limit = 10): SupportCollection
    {
        $actions = RfqComment::query()
            ->where('user_id', $user->id)
            ->whereNotNull('action')
            ->with('rfq')
            ->latest()
            ->limit($limit)
            ->get()
            ->filter(fn (RfqComment $comment) => $comment->rfq !== null)
            ->map(fn (RfqComment $comment) => [
                'at' => $comment->created_at,
                'rfq' => $comment->rfq,
                'label' => (string) $comment->actionLabel(),
                'context' => $comment->actionContext(),
                'icon' => $comment->actionIcon(),
                'tone' => $comment->actionTone(),
            ]);

        $created = Rfq::query()
            ->where('created_by', $user->id)
            ->latest()
            ->limit($limit)
            ->get()
            ->map(fn (Rfq $rfq) => [
                'at' => $rfq->created_at,
                'rfq' => $rfq,
                'label' => 'Created',
                'context' => null,
                'icon' => 'bi-plus-circle',
                'tone' => 'primary',
            ]);

        return $actions->concat($created)->sortByDesc('at')->take($limit)->values();
    }

    /**
     * Their attendance on each of their working days of the last two weeks, latest
     * first, as HR Executive approved it (Attendance::statusIn()) — from the
     * day attendance started; null while it isn't kept
     * (Setting::attendanceSince()).
     *
     * @return array<int, array{date: CarbonImmutable, status: string}>|null
     */
    private function recentAttendanceOf(User $user): ?array
    {
        $since = Setting::attendanceSince();

        if ($since === null) {
            return null;
        }

        $book = Attendance::book([$user->id]);
        $today = CarbonImmutable::now(Setting::timezone())->startOfDay();

        return collect(range(0, 13))
            ->map(fn (int $daysAgo) => $today->subDays($daysAgo))
            ->filter(fn (CarbonImmutable $day) => $day->toDateString() >= $since && Setting::weekOn($day->toDateString(), $user->id)[strtolower($day->format('l'))]['working'])
            ->map(fn (CarbonImmutable $day) => ['date' => $day, 'status' => Attendance::statusIn($book, $user->id, $day->toDateString())])
            ->values()
            ->all();
    }

    /**
     * The time off they've taken — leaves and half days this month, this
     * year and in all (Attendance::timeOffTally()) — and each of this year's,
     * latest first; null while attendance isn't kept
     * (Setting::attendanceSince()).
     *
     * @return array{tally: array{month: array{leaves: int, half_days: int}, year: array{leaves: int, half_days: int}, all: array{leaves: int, half_days: int}, pending: array{leaves: int, half_days: int}, last_leave: ?string, last_half_day: ?string}, days: Collection<int, Attendance>}|null
     */
    private function timeOffOf(User $user): ?array
    {
        if (Setting::attendanceSince() === null) {
            return null;
        }

        return [
            'tally' => Attendance::timeOffTally([$user->id])[$user->id],
            'days' => Attendance::timeOffSince($user->id, substr(Setting::today(), 0, 4).'-01-01'),
        ];
    }

    /**
     * A Sourcing member's usual person in Data Entry — whom their "Assign to
     * Data Entry" picks to begin with — or nobody (anyone there). With users.sourcing-setup,
     * from the member's page. See User::defaultDataEntryUser().
     */
    public function updateDefaultDataEntry(Request $request, User $user): RedirectResponse
    {
        abort_unless($request->user()->can('users.sourcing-setup'), 403, 'Your role can\'t set someone\'s Data Entry person.');
        abort_unless($user->hasRole('Sourcing'), 422, 'Only someone in Sourcing hands parts to Data Entry.');

        $validated = $request->validateWithBag('default_data_entry', [
            'data_entry_user_id' => ['nullable', 'integer', Rule::in(User::query()->holdingRole('Data Entry')->pluck('id'))],
        ], [
            'data_entry_user_id.in' => 'Pick someone in Data Entry from the list.',
        ]);

        $user->forceFill(['default_data_entry_user_id' => $validated['data_entry_user_id'] ?? null])->save();
        $person = $user->defaultDataEntryUser()->first();

        return redirect()->route('admin.users.show', $user)->with('status', $person
            ? "{$user->name}'s parts go to {$person->name} in Data Entry to begin with."
            : "{$user->name}'s parts go to anyone in Data Entry to begin with.");
    }

    /**
     * Back to where something was done to $user from: their own page
     * (return_to "show"), or the Users list.
     */
    private function backFrom(Request $request, User $user): RedirectResponse
    {
        return $request->input('return_to') === 'show'
            ? redirect()->route('admin.users.show', $user)
            : redirect()->route('admin.users.index');
    }

    /**
     * Only an Admin touches an Admin's account: anyone else changing its
     * email, or sending it a password link, could take it over.
     */
    private function abortUnlessCanManage(User $by, User $user): void
    {
        abort_if($user->hasRole('Admin') && ! $by->hasRole('Admin'), 403, 'Only an Admin can change an Admin\'s account.');
    }

    /**
     * The roles ticked on the form, by what they're called now — exactly, not
     * by slug (Role::findByName()), so a role made with a renamed role's old
     * name is the one given.
     *
     * @param  array<int, string>  $names
     * @return Collection<int, Role>
     */
    private function rolesNamed(array $names): Collection
    {
        return Role::query()->whereIn('name', $names)->get();
    }

    /**
     * Rules for an employee number: exactly three digits, and no one else's
     * among the active accounts. A deactivated person's number is free to
     * give again, so they're left out of the check; $user is the person being
     * edited, whose own number doesn't clash with itself.
     *
     * @return array<int, mixed>
     */
    private function employeeNumberRules(?User $user = null): array
    {
        return [
            'nullable',
            'string',
            'regex:/^[0-9]{3}\z/',
            Rule::unique('users', 'employee_number')
                ->whereNull('deactivated_at')
                ->ignore($user?->id),
        ];
    }

    /**
     * The roles $user can give someone: any, for an Admin — and every one
     * but Admin for anyone else who adds people (HR Executive).
     *
     * @return Collection<int, Role>
     */
    private function assignableRoles(User $user): Collection
    {
        return Role::query()
            ->when(! $user->hasRole('Admin'), fn ($roles) => $roles->where('slug', '!=', 'admin'))
            ->orderBy('name')
            ->get();
    }

    /**
     * Adds someone — HR Executive or Admin. By default with no password of
     * their own yet: they're emailed a link to set it (AccountCreated, good
     * for a week and once); if the email can't be sent, the account still
     * stands, and says so — Send link tries again. With users.set-password
     * a password can be set for them instead (sign_in "password"), and then
     * no email goes. Only an Admin can make an Admin.
     */
    public function store(Request $request): RedirectResponse
    {
        $setsPasswords = $request->user()->can('users.set-password');

        $validator = Validator::make($request->all(), [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users,email'],
            'employee_number' => $this->employeeNumberRules(),
            'joined_on' => ['nullable', 'date_format:Y-m-d'],
            'permanent_on' => $this->permanentOnRules($request),
            'expected_rfqs' => $this->expectedRfqsRules($request),
            'bd_expected_rfqs' => $this->bdExpectedRfqsRules($request),
            'sign_in' => ['nullable', Rule::in($setsPasswords ? ['email_link', 'password'] : ['email_link'])],
            'password' => ['exclude_unless:sign_in,password', 'required', 'string', 'min:8', 'confirmed'],
            'roles' => ['array'],
            'roles.*' => ['string', Rule::in($this->assignableRoles($request->user())->pluck('name'))],
            'job_categories' => ['array'],
            'job_categories.*' => ['integer', 'exists:job_categories,id'],
        ], [
            ...self::EMPLOYEE_NUMBER_MESSAGES,
            'permanent_on.after_or_equal' => 'They can\'t be made permanent before the day they joined.',
            'expected_rfqs.*' => 'Pick the expected RFQ count from the list.',
            'bd_expected_rfqs.*' => 'Give the expected RFQs a month as a whole number from 0 to '.number_format(BdExpectedRfq::MAX_EXPECTED).'.',
            'sign_in.in' => 'Your role can\'t set a password for someone — email them a link instead.',
            'roles.*.in' => 'Pick from the roles listed.',
            'job_categories.*.exists' => 'Pick from the job categories listed.',
        ]);

        if ($validator->fails()) {
            return back()->withErrors($validator, 'create')->withInput($request->except(['password', 'password_confirmation']));
        }

        $validated = $validator->validated();
        $setsPassword = ($validated['sign_in'] ?? 'email_link') === 'password';

        $user = User::create([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'employee_number' => $validated['employee_number'] ?? null,
            'joined_on' => $validated['joined_on'] ?? null,
            'permanent_on' => $validated['permanent_on'] ?? null,
            // Without one set here nobody knows it — they set their own from the email.
            'password' => Hash::make($setsPassword ? $validated['password'] : Str::random(64)),
        ]);

        $user->syncRoles($this->rolesNamed($validated['roles'] ?? []));
        $this->syncJobCategories($user, $validated['job_categories'] ?? []);
        $this->saveExpectedRfqs($request, $user, $validated);
        $this->saveBdExpectedRfqs($request, $user, $validated);

        if ($setsPassword) {
            return redirect()->route('admin.users.index')->with('status', 'User created — they can sign in with the password you set.');
        }

        return $this->emailPasswordLink($request, $user, "User created — an email is on its way to {$user->email} to set their password.");
    }

    /**
     * Deactivates $user's account (User::isDeactivated()): they can't sign
     * in, they're signed out of any session they have, and they drop out of
     * every list people are picked from — their name stays on everything
     * they did. Data Entry parts given to them by name and not yet started go
     * back to anyone in Data Entry, and nobody's parts go to them by default
     * any more. What they still hold is said, to hand on. With users.deactivate, never
     * themselves.
     */
    public function deactivate(Request $request, User $user): RedirectResponse
    {
        $admin = $request->user();
        abort_unless($admin->can('users.deactivate'), 403, 'Your role can\'t deactivate an account.');

        if ($admin->is($user)) {
            return back()->with('error', 'You can\'t deactivate your own account.');
        }

        if ($user->isDeactivated()) {
            return back()->with('error', "{$user->name}'s account is already deactivated.");
        }

        $handedBack = DB::transaction(function () use ($user, $admin) {
            $user->forceFill(['deactivated_at' => now(), 'deactivated_by' => $admin->id])->save();
            User::query()->where('default_data_entry_user_id', $user->id)->update(['default_data_entry_user_id' => null]);
            DB::table('sessions')->where('user_id', $user->id)->delete();

            return DB::table('rfq_user')
                ->where('data_entry_assigned_to', $user->id)
                ->whereNull('data_entry_started_at')
                ->whereNull('data_entry_completed_at')
                ->update(['data_entry_assigned_to' => null]);
        });

        $holding = DB::table('rfq_user')
            ->join('rfqs', 'rfqs.id', '=', 'rfq_user.rfq_id')
            ->where('rfqs.status', 'Pending')
            ->whereNull('rfq_user.status')
            ->where(fn ($theirs) => $theirs
                ->where(fn ($sourcing) => $sourcing->where('rfq_user.user_id', $user->id)->whereNull('rfq_user.finalized_at'))
                ->orWhere(fn ($dataEntry) => $dataEntry->where('rfq_user.data_entry_started_by', $user->id)->whereNull('rfq_user.data_entry_completed_at')))
            ->count();

        Log::warning('An Admin deactivated an account.', ['admin_id' => $admin->id, 'user_id' => $user->id, 'user' => $user->email]);

        return back()->with('status', "Deactivated {$user->name} — they can't sign in any more."
            .($handedBack > 0 ? ' '.trans_choice('1 Data Entry part given to them went back to anyone in Data Entry.|:count Data Entry parts given to them went back to anyone in Data Entry.', $handedBack, ['count' => $handedBack]) : '')
            .($holding > 0 ? ' '.trans_choice('They still hold 1 open part — hand it on from its RFQ.|They still hold :count open parts — hand them on from their RFQs.', $holding, ['count' => $holding]) : ''));
    }

    /**
     * Lets a deactivated account sign in again, and be picked for work.
     * With users.deactivate.
     */
    public function activate(Request $request, User $user): RedirectResponse
    {
        abort_unless($request->user()->can('users.deactivate'), 403, 'Your role can\'t activate an account.');

        if (! $user->isDeactivated()) {
            return back()->with('error', "{$user->name}'s account is already active.");
        }

        // Their number was freed when they left; if someone active has it now, it stays theirs.
        $takenBy = $user->employee_number === null ? null : User::query()->active()
            ->where('employee_number', $user->employee_number)
            ->whereKeyNot($user->id)
            ->first();

        $user->forceFill([
            'deactivated_at' => null,
            'deactivated_by' => null,
            ...($takenBy ? ['employee_number' => null] : []),
        ])->save();

        Log::info('An Admin activated an account.', ['admin_id' => $request->user()->id, 'user_id' => $user->id, 'user' => $user->email]);

        return back()->with('status', "Activated {$user->name} — they can sign in again."
            .($takenBy ? " Their employee number {$takenBy->employee_number} now belongs to {$takenBy->name}, so give them a new one." : ''));
    }

    /**
     * Emails $user a fresh link to set their password — for a link that
     * expired or went astray. Any link sent before stops working.
     */
    public function sendPasswordLink(Request $request, User $user): RedirectResponse
    {
        $this->abortUnlessCanManage($request->user(), $user);

        return $this->emailPasswordLink($request, $user, "A fresh link to set their password is on its way to {$user->email}.");
    }

    /**
     * Sends AccountCreated to $user with a new "new_users" token, then back
     * to the list — or their own page — saying $sent, or, if the mail
     * couldn't go, why not.
     */
    private function emailPasswordLink(Request $request, User $user, string $sent): RedirectResponse
    {
        try {
            $user->notify(new AccountCreated(Password::broker('new_users')->createToken($user), $request->user()));
        } catch (Throwable $exception) {
            report($exception);

            return $this->backFrom($request, $user)
                ->with('error', "The email to {$user->email} couldn't be sent — check the mail settings, then use Send link to try again.");
        }

        return $this->backFrom($request, $user)->with('status', $sent);
    }

    /**
     * Changes someone's details and roles — Admin, or HR Executive (who holds
     * users.edit too). Only an Admin changes an Admin's; only with
     * users.set-password is anyone's password set — HR Executive sends a
     * link to set it instead.
     */
    public function update(Request $request, User $user): RedirectResponse
    {
        $this->abortUnlessCanManage($request->user(), $user);

        $validator = Validator::make($request->all(), [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'employee_number' => $this->employeeNumberRules($user),
            'joined_on' => ['nullable', 'date_format:Y-m-d'],
            'permanent_on' => $this->permanentOnRules($request),
            'expected_rfqs' => $this->expectedRfqsRules($request),
            'bd_expected_rfqs' => $this->bdExpectedRfqsRules($request),
            'password' => $request->user()->can('users.set-password') ? ['nullable', 'string', 'min:8', 'confirmed'] : ['prohibited'],
            'roles' => ['array'],
            'roles.*' => ['string', Rule::in($this->assignableRoles($request->user())->pluck('name'))],
            'job_categories' => ['array'],
            'job_categories.*' => ['integer', 'exists:job_categories,id'],
        ], [
            ...self::EMPLOYEE_NUMBER_MESSAGES,
            'permanent_on.after_or_equal' => 'They can\'t be made permanent before the day they joined.',
            'expected_rfqs.*' => 'Pick the expected RFQ count from the list.',
            'bd_expected_rfqs.*' => 'Give the expected RFQs a month as a whole number from 0 to '.number_format(BdExpectedRfq::MAX_EXPECTED).'.',
            'password.prohibited' => 'Your role can\'t set someone\'s password — send them a link instead.',
            'roles.*.in' => 'Pick from the roles listed.',
            'job_categories.*.exists' => 'Pick from the job categories listed.',
        ]);

        if ($validator->fails()) {
            return back()->withErrors($validator, 'edit')->withInput();
        }

        $validated = $validator->validated();

        $user->name = $validated['name'];
        $user->email = $validated['email'];

        if (array_key_exists('employee_number', $validated)) {
            $user->employee_number = $validated['employee_number'];
        }

        // The day they joined (Sourcing KPI report), when the form sent it.
        if (array_key_exists('joined_on', $validated)) {
            $user->joined_on = $validated['joined_on'];
        }

        // The day they were made permanent (Sourcing KPI report, Procurement Evaluation), when the form sent it.
        if (array_key_exists('permanent_on', $validated)) {
            $user->permanent_on = $validated['permanent_on'];
        }

        if (! empty($validated['password'])) {
            $user->password = Hash::make($validated['password']);
        }

        $user->save();
        $user->syncRoles($this->rolesNamed($validated['roles'] ?? []));
        $this->syncJobCategories($user, $validated['job_categories'] ?? []);
        $this->saveExpectedRfqs($request, $user, $validated);
        $this->saveBdExpectedRfqs($request, $user, $validated);

        return $this->backFrom($request, $user)->with('status', 'User updated successfully.');
    }

    /**
     * The rules for a Sourcing member's expected RFQs a working day on the
     * Add/Edit user form — blank for none; only with users.sourcing-setup,
     * anyone else's form leaves it out.
     *
     * @return array<int, string>
     */
    private function expectedRfqsRules(Request $request): array
    {
        return $request->user()->can('users.sourcing-setup')
            ? ['nullable', 'integer', 'min:0', 'max:'.SourcingDayFigure::MAX_FIGURE]
            : ['exclude'];
    }

    /**
     * Saves the expected RFQs given on the Add/Edit user form, as the
     * Expected RFQ count card does (updateExpectedRfqs(),
     * SourcingExpectedRfq::setFor()) — for someone in Sourcing, and only when
     * it changed, so saving the form as it was adds no new version.
     *
     * @param  array<string, mixed>  $validated
     */
    private function saveExpectedRfqs(Request $request, User $user, array $validated): void
    {
        if (! array_key_exists('expected_rfqs', $validated) || ! $user->refresh()->hasRole('Sourcing')) {
            return;
        }

        $expected = $validated['expected_rfqs'] === null ? null : (int) $validated['expected_rfqs'];

        if ($expected !== self::expectedRfqsNow(collect([$user]))[$user->id]) {
            SourcingExpectedRfq::setFor($user->id, $expected, $request->user()->id);
        }
    }

    /**
     * The rules for a Business Development person's usual expected RFQs a
     * month on the Add/Edit user form: with reports.bd-expected-rfqs only.
     *
     * @return array<int, string>
     */
    private function bdExpectedRfqsRules(Request $request): array
    {
        return $request->user()->canSetBdExpectedRfqs()
            ? ['nullable', 'integer', 'min:0', 'max:'.BdExpectedRfq::MAX_EXPECTED]
            : ['exclude'];
    }

    /**
     * Saves the usual expected RFQs a month given on the Add/Edit user form,
     * as the user page's card does (updateBdExpectedRfqs()) — for someone in
     * Business Development; BdExpectedRfqVersion::setFor() writes nothing
     * when it didn't change.
     *
     * @param  array<string, mixed>  $validated
     */
    private function saveBdExpectedRfqs(Request $request, User $user, array $validated): void
    {
        if (! array_key_exists('bd_expected_rfqs', $validated) || ! $user->refresh()->hasRole('Business Development')) {
            return;
        }

        $expected = $validated['bd_expected_rfqs'] === null ? null : (int) $validated['bd_expected_rfqs'];
        BdExpectedRfqVersion::setFor($user->id, $expected, $request->user()->id);
    }

    /**
     * Each of $users' expected RFQs a working day today (SourcingExpectedRfq),
     * null where there's none — for the Edit user form.
     *
     * @param  iterable<int, User>  $users
     * @return array<int, ?int>
     */
    private static function expectedRfqsNow(iterable $users): array
    {
        $users = collect($users);
        $expectedOn = SourcingExpectedRfq::lookup($users->pluck('id')->all());
        $today = Setting::today();

        return $users->mapWithKeys(fn (User $user) => [$user->id => $expectedOn($user->id, $today)])->all();
    }

    /**
     * The rules for the day someone was made permanent (users.permanent_on):
     * a day, no earlier than the day they joined when that's given.
     *
     * @return array<int, string>
     */
    private function permanentOnRules(Request $request): array
    {
        return array_merge(
            ['nullable', 'date_format:Y-m-d'],
            is_string($request->input('joined_on')) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $request->input('joined_on')) === 1 ? ['after_or_equal:joined_on'] : [],
        );
    }

    /**
     * Tags $user with the job categories they take on ($categoryIds) — for
     * someone in Sourcing or Data Entry (User::JOB_CATEGORY_TAG_ROLES); anyone
     * else has none, so taking those roles off takes the tags too.
     *
     * @param  array<int, int|string>  $categoryIds
     */
    private function syncJobCategories(User $user, array $categoryIds): void
    {
        $user->jobCategories()->sync($user->refresh()->takesJobCategoryTags() ? array_map('intval', $categoryIds) : []);
    }

    public function destroy(Request $request, User $user): RedirectResponse
    {
        if ($user->id === $request->user()->id) {
            return back()->with('error', 'You cannot delete your own account.');
        }

        $user->delete();

        return redirect()->route('admin.users.index')->with('status', 'User deleted successfully.');
    }
}
