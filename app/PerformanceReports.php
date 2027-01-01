<?php

namespace App;

use App\Models\Attendance;
use App\Models\BdExpectedRfq;
use App\Models\BdExpectedRfqVersion;
use App\Models\ProcurementEvaluation;
use App\Models\Rfq;
use App\Models\RfqComment;
use App\Models\RfqReturn;
use App\Models\RfqStep;
use App\Models\Role;
use App\Models\Setting;
use App\Models\SourcingDayFigure;
use App\Models\SourcingExpectedRfq;
use App\Models\User;
use App\Notifications\GmAssistantIdle;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The figures behind Admin's performance reports (Admin\PerformanceReportController):
 * Sourcing's daily report and monthly evaluation, Data Entry's daily report.
 * Every figure is worked out from the records the workflow keeps, so it
 * matches the RFQs as they stand:
 *
 * - An RFQ counts once per person however many of its parts they had, and
 *   once in a total however many people had it.
 * - Its items are the RFQ's number of items (rfqs.number_of_items).
 * - A part was "received" by a Sourcing member when their first stretch on it
 *   started (rfq_steps), or — with none — when it was assigned.
 * - Finalized is the member's Finalize (rfq_user.finalized_at, finalized_by),
 *   which is when their quotation is complete. Data Entry's completion is
 *   their Send to Finalize (data_entry_completed_at, data_entry_completed_by).
 * - Pending is a part its member had received, and hadn't finalized, at the
 *   end of the day; one on hold — whether or not its hold said it's waiting
 *   for the customer's clarification (Rfq::changeStatus()) — is counted
 *   apart, as pending for the customer, and a cancelled one not at all. Holds are read back from the thread, so a past day is as it was.
 * - Times are working time (Setting::workingSecondsBetween(), in the person's
 *   own hours), and days are days in Setting::timezone().
 */
class PerformanceReports
{
    /**
     * The most days a daily report covers at once.
     */
    public const MAX_DAYS = 93;

    /**
     * How the person reports' rows can be ordered.
     *
     * @var array<string, string>
     */
    public const SORTS = ['name' => 'Name', 'date' => 'Date', 'rfqs' => 'RFQ count', 'items' => 'Item count'];

    /**
     * The thread actions that stop or restart an RFQ or a part.
     *
     * @var array<int, string>
     */
    private const STOP_ACTIONS = ['put_on_hold', 'cancelled', 'resumed', 'reopened'];

    /**
     * How GMs Operations' idle time report groups its days (?by=).
     *
     * @var array<string, string>
     */
    public const IDLE_GROUPINGS = ['day' => 'Day', 'week' => 'Week', 'month' => 'Month'];

    /**
     * Each person's approved attendance (Attendance::book()), loaded once a
     * person, by user id — what isOnLeave() reads.
     *
     * @var array<int, array<int, array<string, string>>>
     */
    private array $attendanceBooks = [];

    /**
     * Everyone who holds $role — deactivated accounts too, for the work they
     * did — by name.
     *
     * @return Collection<int, User>
     */
    public static function people(string $role): Collection
    {
        return User::query()
            ->whereHas('roles', fn ($roles) => $roles->where('slug', Role::slugFor($role)))
            ->orderBy('name')
            ->get();
    }

    /**
     * The days from $from to $to ("Y-m-d"), no later than today.
     *
     * @return array<int, string>
     */
    public static function daysBetween(string $from, string $to): array
    {
        $today = Setting::today();
        $days = [];

        for ($day = CarbonImmutable::parse($from); $day->toDateString() <= min($to, $today); $day = $day->addDay()) {
            $days[] = $day->toDateString();
        }

        return $days;
    }

    /**
     * Sourcing's daily report: for each of $people on each day from $from to
     * $to that was a working day for them (or they finalized something on),
     * the RFQs they finalized and their items, and — at the end of the day —
     * the ones still pending with them and their items, and the ones on hold
     * (customer: every hold, since 2026-12-28, at the user's request). With each person's figures across the
     * whole range (pending and waiting as at its last day), and the total.
     * Each figure keeps the parts behind it (parts: finalized, pending,
     * customer — each [rfq_id, part_number, user_id, at], at being when it was
     * finalized, or when the person received it), for the Sourcing Summary's
     * RFQ lists (sourcingSummaryRfqs()).
     *
     * @param  Collection<int, User>  $people
     * @return array{rows: Collection<int, array<string, mixed>>, people: Collection<int, array<string, mixed>>, total: array<string, mixed>, asOf: string}
     */
    public function sourcingDaily(Collection $people, string $from, string $to): array
    {
        $ids = $people->pluck('id')->all();
        $parts = $this->parts(fn ($query) => $query->where(fn ($q) => $q->whereIn('rfq_user.user_id', $ids)->orWhereIn('rfq_user.finalized_by', $ids)));
        $receipts = $this->receipts($ids, $parts);
        $events = $this->stopEvents($parts->pluck('rfq_id')->unique()->all());
        $items = $parts->pluck('items', 'rfq_id');
        $days = self::daysBetween($from, $to);
        $asOf = end($days) ?: $to;

        $entry = fn (object $part, int $personId, CarbonInterface $at) => ['rfq_id' => (int) $part->rfq_id, 'part_number' => $part->part_number, 'user_id' => $personId, 'at' => $at];

        $finalizedBy = fn (User $person, CarbonInterface $start, CarbonInterface $end) => $parts
            ->filter(fn (object $part) => $part->finalized_at !== null
                && (int) ($part->finalized_by ?? $part->user_id) === $person->id
                && $part->finalized_at->between($start, $end))
            ->map(fn (object $part) => $entry($part, $person->id, $part->finalized_at))
            ->values();

        $openWith = function (User $person, CarbonInterface $at) use ($parts, $receipts, $events, $entry): array {
            $open = ['pending' => collect(), 'customer' => collect()];

            foreach ($parts->where('user_id', $person->id) as $part) {
                $received = $receipts->get("{$part->rfq_id}|{$part->part_number}|{$person->id}")['at'] ?? $part->assigned_at;

                if ($received > $at || ($part->finalized_at !== null && $part->finalized_at <= $at)) {
                    continue;
                }

                match ($this->stateAt($events[$part->rfq_id] ?? [], $part->part_number, $at)) {
                    'cancelled' => null,
                    'customer', 'hold' => $open['customer']->push($entry($part, $person->id, $received)),
                    default => $open['pending']->push($entry($part, $person->id, $received)),
                };
            }

            return $open;
        };

        // $finalized and $open's are parts ($entry); an RFQ counts once, however many of its parts are there.
        $figures = function (Collection $finalized, array $open) use ($items): array {
            $ids = collect(['finalized' => $finalized, 'pending' => $open['pending'], 'customer' => $open['customer']])
                ->map(fn (Collection $theParts) => $theParts->pluck('rfq_id')->unique()->values());

            return [
                'finalized' => $ids['finalized']->count(),
                'finalized_items' => $this->itemsOf($ids['finalized'], $items),
                'pending' => $ids['pending']->count(),
                'pending_items' => $this->itemsOf($ids['pending'], $items),
                'customer' => $ids['customer']->count(),
                'ids' => $ids->all(),
                'parts' => ['finalized' => $finalized, 'pending' => $open['pending'], 'customer' => $open['customer']],
            ];
        };

        $rows = collect();
        $summaries = collect();

        foreach ($people as $person) {
            foreach ($days as $day) {
                [$start, $end] = $this->dayBounds($day);
                $finalized = $finalizedBy($person, $start, $end);

                if ($finalized->isEmpty() && ! $this->isWorkingDay($day, $person)) {
                    continue;
                }

                $rows->push(['user' => $person, 'date' => $day] + $figures($finalized, $openWith($person, min($end, now()))));
            }

            [$rangeStart] = $this->dayBounds($from);
            [, $rangeEnd] = $this->dayBounds($asOf);
            $summaries->push(['user' => $person] + $figures($finalizedBy($person, $rangeStart, $rangeEnd), $openWith($person, min($rangeEnd, now()))));
        }

        $union = fn (string $key) => $summaries->flatMap(fn (array $summary) => $summary['parts'][$key])->values();

        return [
            'rows' => $rows,
            'people' => $summaries,
            'total' => $figures($union('finalized'), ['pending' => $union('pending'), 'customer' => $union('customer')]),
            'asOf' => $asOf,
        ];
    }

    /**
     * The Sourcing Summary: one row a person over the days from $from to $to —
     * sourcingDaily()'s figures across the range (pending and waiting as at
     * its last day), and what's typed in by hand (SourcingDayFigure), added
     * up — null where nothing was given. Its "received" is what Senior
     * Operations received from them: the RFQs they finalized, the same figure
     * (since 2026-11-03, at the user's request). With the total: each RFQ once,
     * and the typed-in figures added up. Since 2026-11-17, at the user's
     * request, a deactivated account with nothing in the range
     * (hasSourcingWork()) is left out, unless $keepDeactivated (they were
     * picked by name).
     *
     * @param  Collection<int, User>  $people
     * @return array{rows: Collection<int, array<string, mixed>>, total: array<string, mixed>, asOf: string}
     */
    public function sourcingSummary(Collection $people, string $from, string $to, bool $keepDeactivated = false): array
    {
        $ids = $people->pluck('id')->all();
        $daily = $this->sourcingDaily($people, $from, $to);
        $typedIn = SourcingDayFigure::query()->whereIn('user_id', $ids)->where('day', '>=', $from)->where('day', '<=', $to)->get()->groupBy('user_id');
        $added = fn (Collection $rows, string $field) => $rows->whereNotNull($field)->isEmpty() ? null : (int) $rows->sum($field);
        $expected = $this->expectedRfqs($people, self::daysBetween($from, $to));
        $usual = $this->usualExpectedRfqs($people, $to);

        $rows = $daily['people']->map(function (array $summary) use ($typedIn, $added, $expected, $usual) {
            $person = $summary['user'];
            $mine = $typedIn->get($person->id, collect());

            return $summary + ['received' => $summary['finalized']]
                + collect(array_keys(SourcingDayFigure::CALL_FIELDS))->mapWithKeys(fn (string $field) => [$field => $added($mine, $field)])->all()
                + [
                    // Day by day, their assigned count, else what was typed in (expectedRfqs()).
                    'expected_rfqs' => self::addedUp($expected[$person->id] ?? []),
                    // Only what was typed in, and their assigned count on the
                    // (last) day — for the one day's sheet: the assigned
                    // count shown, else a box for the typed-in figure.
                    'expected_rfqs_typed' => $added($mine, 'expected_rfqs'),
                    'expected_rfqs_usual' => $usual[$person->id],
                ];
        })->reject(fn (array $row) => ! $keepDeactivated && $row['user']->isDeactivated() && ! self::hasSourcingWork($row))->values();

        return [
            'rows' => $rows,
            'total' => $daily['total'] + ['received' => $daily['total']['finalized']] + collect([...array_keys(SourcingDayFigure::CALL_FIELDS), 'expected_rfqs'])->mapWithKeys(fn (string $field) => [$field => $added($rows, $field)])->all(),
            'asOf' => $daily['asOf'],
        ];
    }

    /**
     * The RFQs behind one of the Sourcing Summary's figures, for the popup
     * opened by clicking it: $list is finalized (RFQ Finalized Successfully,
     * and its items), pending (No of Pending RFQ, and its items) or customer
     * (on hold, pending for the customer's clarification), for $people from $from to
     * $to, exactly as sourcingDaily() counts them — so the RFQs and their
     * items add up to the figure. One line an RFQ (each once, however many
     * of its parts are in it), earliest first, with those parts: whose,
     * when they finalized or received it, and whether it's waiting for the
     * customer's clarification now (customerNow).
     *
     * @param  Collection<int, User>  $people
     * @param  'finalized'|'pending'|'customer'  $list
     * @return array{rows: Collection<int, array{rfq: Rfq, items: int, parts: Collection<int, array{part: int, person: ?User, at: CarbonInterface, customerNow: bool}>}>, rfqs: int, items: int, asOf: string}
     */
    public function sourcingSummaryRfqs(Collection $people, string $from, string $to, string $list): array
    {
        $daily = $this->sourcingDaily($people, $from, $to);
        $parts = $daily['people']->flatMap(fn (array $summary) => $summary['parts'][$list]);
        $rfqIds = $parts->pluck('rfq_id')->unique()->values()->all();
        $rfqs = Rfq::query()->with('assignees')->whereKey($rfqIds)->get()->keyBy('id');
        $events = $this->stopEvents($rfqIds);
        $everyone = $people->keyBy('id');
        $now = now();

        $rows = $parts->groupBy('rfq_id')
            ->filter(fn (Collection $theParts, int $rfqId) => $rfqs->has($rfqId))
            ->map(fn (Collection $theParts, int $rfqId) => [
                'rfq' => $rfqs->get($rfqId),
                'items' => (int) $rfqs->get($rfqId)->number_of_items,
                'parts' => $theParts->sortBy([['part_number', 'asc'], ['user_id', 'asc']])->map(fn (array $part) => [
                    'part' => $part['part_number'],
                    'person' => $everyone->get($part['user_id']),
                    'at' => $part['at'],
                    'customerNow' => $this->stateAt($events[$rfqId] ?? [], $part['part_number'], $now) === 'customer',
                ])->values(),
            ])
            ->sortBy([
                fn (array $a, array $b) => $a['parts']->min(fn (array $part) => $part['at']->getTimestamp()) <=> $b['parts']->min(fn (array $part) => $part['at']->getTimestamp()),
                fn (array $a, array $b) => strnatcmp((string) $a['rfq']->rfq_number, (string) $b['rfq']->rfq_number),
            ])
            ->values();

        return [
            'rows' => $rows,
            'rfqs' => $rows->count(),
            'items' => $rows->sum('items'),
            'asOf' => $daily['asOf'],
        ];
    }

    /**
     * Whether a Sourcing Summary row has anything in it: RFQs finalized,
     * pending or waiting for the customer, or figures typed in. An assigned
     * expected count alone isn't anything they did.
     *
     * @param  array<string, mixed>  $row
     */
    private static function hasSourcingWork(array $row): bool
    {
        return $row['finalized'] > 0 || $row['pending'] > 0 || $row['customer'] > 0
            || collect([...array_keys(SourcingDayFigure::CALL_FIELDS), 'expected_rfqs_typed'])->contains(fn (string $field) => $row[$field] !== null);
    }

    /**
     * Each of $people's usual expected RFQs on $day ("Y-m-d"), set on their
     * user page (SourcingExpectedRfq) — null for anyone without one, or for
     * whom it isn't a working day (Setting::weekOn()).
     *
     * @param  Collection<int, User>  $people
     * @return array<int, ?int>
     */
    public function usualExpectedRfqs(Collection $people, string $day): array
    {
        $usual = SourcingExpectedRfq::lookup($people->pluck('id')->all());

        return $people->mapWithKeys(fn (User $person) => [
            $person->id => $this->isWorkingDay($day, $person) ? $usual($person->id, $day) : null,
        ])->all();
    }

    /**
     * Each of $people's expected RFQs on each of $days ("Y-m-d"): on one of
     * their working days (Setting::weekOn()), the count assigned on their
     * user page (SourcingExpectedRfq), if they have one; else the figure
     * typed in for the day (SourcingDayFigure). Null where there's neither.
     * Since 2026-11-12, at the user's request, an assigned count comes first.
     *
     * @param  Collection<int, User>  $people
     * @param  array<int, string>  $days
     * @return array<int, array<string, ?int>>
     */
    public function expectedRfqs(Collection $people, array $days): array
    {
        $ids = $people->pluck('id')->all();
        $typedIn = SourcingDayFigure::query()->whereIn('user_id', $ids)->whereIn('day', $days)->whereNotNull('expected_rfqs')->get()
            ->groupBy('user_id')
            ->map(fn (Collection $figures) => $figures->pluck('expected_rfqs', 'day'));
        $usual = SourcingExpectedRfq::lookup($ids);

        return $people->mapWithKeys(fn (User $person) => [$person->id => collect($days)->mapWithKeys(fn (string $day) => [
            $day => ($this->isWorkingDay($day, $person) ? $usual($person->id, $day) : null) ?? $typedIn->get($person->id)?->get($day),
        ])->all()])->all();
    }

    /**
     * Everyone in Sourcing's expected RFQs on each of $days, added up
     * (expectedRfqs()) — null on a day nobody had any. For the Sourcing
     * Summary's list of days.
     *
     * @param  array<int, string>  $days
     * @return Collection<string, ?int>
     */
    public function expectedOn(array $days): Collection
    {
        $expected = $this->expectedRfqs(self::people('Sourcing'), $days);

        return collect($days)->mapWithKeys(fn (string $day) => [$day => self::addedUp(array_column($expected, $day))]);
    }

    /**
     * $figures added up, leaving out the ones not given — or null when none
     * was.
     *
     * @param  array<array-key, ?int>  $figures
     */
    private static function addedUp(array $figures): ?int
    {
        $given = array_filter($figures, fn (?int $figure) => $figure !== null);

        return $given === [] ? null : array_sum($given);
    }

    /**
     * How many RFQs Senior Operations received from Sourcing on each of $days
     * ("Y-m-d"): those someone in Sourcing finalized that day — each RFQ once,
     * however many of its parts were finalized. The same figure as the day's
     * sheet's Total of RFQs finalized. For the Sourcing Summary's list of days.
     *
     * @param  array<int, string>  $days
     * @return Collection<string, int>
     */
    public function receivedOn(array $days): Collection
    {
        $ids = self::people('Sourcing')->pluck('id')->all();

        return $this->parts(fn ($query) => $query->where(fn ($q) => $q->whereIn('rfq_user.user_id', $ids)->orWhereIn('rfq_user.finalized_by', $ids)))
            ->filter(fn (object $part) => $part->finalized_at !== null && in_array((int) ($part->finalized_by ?? $part->user_id), $ids, true))
            ->groupBy(fn (object $part) => $part->finalized_at->setTimezone(Setting::timezone())->toDateString())
            ->only($days)
            ->map(fn (Collection $parts) => $parts->pluck('rfq_id')->unique()->count());
    }

    /**
     * Data Entry's daily report: for each of $people on each day from $from
     * to $to that was a working day for them (or they sent something to
     * finalize on), the RFQs they sent to finalize, those RFQs' items, the
     * line items they added, and their working time on Data Entry that day.
     * With each person's figures across the range, and the total.
     *
     * @param  Collection<int, User>  $people
     * @return array{rows: Collection<int, array<string, mixed>>, people: Collection<int, array<string, mixed>>, total: array<string, mixed>}
     */
    public function dataEntryDaily(Collection $people, string $from, string $to): array
    {
        $ids = $people->pluck('id')->all();
        $parts = $this->parts(fn ($query) => $query->whereIn('rfq_user.data_entry_completed_by', $ids));
        $items = $parts->pluck('items', 'rfq_id');
        $stretches = RfqStep::query()->where('step', 'data_entry')->whereIn('worked_by', $ids)->get();
        $days = self::daysBetween($from, $to);

        $figures = function (User $person, CarbonInterface $start, CarbonInterface $end) use ($parts, $items, $stretches): array {
            $completed = $parts->filter(fn (object $part) => (int) $part->data_entry_completed_by === $person->id
                && $part->data_entry_completed_at !== null
                && $part->data_entry_completed_at->between($start, $end));

            $seconds = $stretches->where('worked_by', $person->id)->sum(function (RfqStep $stretch) use ($start, $end, $person): int {
                $from = max($stretch->started_at, $start);
                $to = min($stretch->ended_at ?? now(), $end);

                return $from < $to ? Setting::workingSecondsBetween($from, $to, $person->id) : 0;
            });

            return [
                'completed' => $completed->pluck('rfq_id')->unique()->count(),
                'items' => $this->itemsOf($completed->pluck('rfq_id'), $items),
                'line_items' => (int) $completed->sum('data_entry_entries'),
                'seconds' => (int) $seconds,
                'ids' => $completed->pluck('rfq_id')->unique()->values(),
            ];
        };

        $rows = collect();
        $summaries = collect();

        foreach ($people as $person) {
            foreach ($days as $day) {
                [$start, $end] = $this->dayBounds($day);
                $ofTheDay = $figures($person, $start, $end);

                if ($ofTheDay['completed'] === 0 && $ofTheDay['seconds'] === 0 && ! $this->isWorkingDay($day, $person)) {
                    continue;
                }

                $rows->push(['user' => $person, 'date' => $day] + $ofTheDay);
            }

            [$rangeStart] = $this->dayBounds($from);
            [, $rangeEnd] = $this->dayBounds(end($days) ?: $to);
            $summaries->push(['user' => $person] + $figures($person, $rangeStart, $rangeEnd));
        }

        $completed = $summaries->flatMap(fn (array $summary) => $summary['ids'])->unique()->values();

        return [
            'rows' => $rows,
            'people' => $summaries,
            'total' => [
                'completed' => $completed->count(),
                'items' => $this->itemsOf($completed, $items),
                'line_items' => (int) $summaries->sum('line_items'),
                'seconds' => (int) $summaries->sum('seconds'),
            ],
        ];
    }

    /**
     * Sourcing's monthly evaluation for $month ("Y-m"): for each of $people,
     * the RFQs they received in it and those RFQs' items, the quotations they
     * completed (finalized) in it, and the average working time from
     * receiving a part to finalizing it. With the total.
     *
     * @param  Collection<int, User>  $people
     * @return array{rows: Collection<int, array<string, mixed>>, total: array<string, mixed>}
     */
    public function sourcingMonthly(Collection $people, string $month): array
    {
        $ids = $people->pluck('id')->all();
        $parts = $this->parts(fn ($query) => $query->where(fn ($q) => $q->whereIn('rfq_user.user_id', $ids)->orWhereIn('rfq_user.finalized_by', $ids)));
        $receipts = $this->receipts($ids, $parts);
        $items = $parts->pluck('items', 'rfq_id');
        $start = CarbonImmutable::parse("{$month}-01", Setting::timezone())->startOfMonth();
        $end = $start->endOfMonth();

        $rows = $people->map(function (User $person) use ($parts, $receipts, $items, $start, $end): array {
            $received = $receipts
                ->filter(fn (array $receipt) => $receipt['user_id'] === $person->id && $receipt['at']->between($start, $end))
                ->pluck('rfq_id')->unique()->values();

            $finalized = $parts->filter(fn (object $part) => $part->finalized_at !== null
                && (int) ($part->finalized_by ?? $part->user_id) === $person->id
                && $part->finalized_at->between($start, $end));

            $durations = $finalized->map(fn (object $part) => Setting::workingSecondsBetween(
                min($receipts->get("{$part->rfq_id}|{$part->part_number}|{$person->id}")['at'] ?? $part->assigned_at, $part->finalized_at),
                $part->finalized_at,
                $person->id,
            ));

            return [
                'user' => $person,
                'received' => $received->count(),
                'completed' => $finalized->pluck('rfq_id')->unique()->count(),
                'average' => $durations->isEmpty() ? null : (int) round($durations->avg()),
                'items' => $this->itemsOf($received, $items),
                'durations' => $durations,
                'ids' => ['received' => $received, 'completed' => $finalized->pluck('rfq_id')->unique()->values()],
            ];
        })->values();

        $received = $rows->flatMap(fn (array $row) => $row['ids']['received'])->unique()->values();
        $durations = $rows->flatMap(fn (array $row) => $row['durations']);

        return [
            'rows' => $rows,
            'total' => [
                'received' => $received->count(),
                'completed' => $rows->flatMap(fn (array $row) => $row['ids']['completed'])->unique()->count(),
                'average' => $durations->isEmpty() ? null : (int) round($durations->avg()),
                'items' => $this->itemsOf($received, $items),
            ],
        ];
    }

    /**
     * A Sourcing member's daily report — since 2026-12-29, at the user's
     * request, on their Daily RFQ Report page: for each day from $from to
     * $to (no later than today) that was a working day for them, or had
     * something in it, the RFQs that
     *
     * - received: reached them — a part's first Sourcing stretch with them,
     *   else when it was given to them (receipts());
     * - completed: they finalized (rfq_user.finalized_at / finalized_by);
     * - overdue: went over Sourcing's target with them, on the day their
     *   Sourcing work on it last finished, or today while it's still with
     *   them (overdueParts());
     * - rejected: a reviewer rejected back to them (rfq_returns to
     *   'sourcing' that weren't a Return for changes).
     *
     * These are the Sourcing KPI's C, D, J and I (sourcingKpi()), so a
     * month's days add up to its row there. A day counts an RFQ once in each
     * figure, and the total counts it once across the days. Each figure
     * keeps its RFQ ids.
     *
     * @return array{days: Collection<int, array{date: string, received: int, completed: int, overdue: int, rejected: int, ids: array<string, Collection<int, int>>}>, total: array{received: int, completed: int, overdue: int, rejected: int, ids: array<string, Collection<int, int>>}}
     */
    public function sourcingDayReport(User $person, string $from, string $to): array
    {
        $days = self::daysBetween($from, $to);
        [$start] = $this->dayBounds($from);
        [, $end] = $this->dayBounds(end($days) ?: $to);
        $zone = Setting::timezone();
        $appZone = config('app.timezone');
        $parts = $this->ownSourcingParts($person);

        $events = collect([
            'received' => $this->receivedEvents($person, $parts),
            'completed' => $parts
                ->filter(fn (object $part) => $part->finalized_at !== null && (int) ($part->finalized_by ?? $part->user_id) === $person->id)
                ->map(fn (object $part) => ['rfq_id' => (int) $part->rfq_id, 'at' => $part->finalized_at]),
            'overdue' => $this->overdueParts([$person->id], $start, $end)
                ->map(fn (array $part) => ['rfq_id' => $part['rfq_id'], 'at' => $part['at']]),
            'rejected' => DB::table('rfq_returns')
                ->where('user_id', $person->id)
                ->where('target_stage', 'sourcing')
                ->where('is_return', false)
                ->whereBetween('created_at', [$start->setTimezone($appZone), $end->setTimezone($appZone)])
                ->get(['rfq_id', 'created_at'])
                ->map(fn (object $return) => ['rfq_id' => (int) $return->rfq_id, 'at' => CarbonImmutable::parse($return->created_at, $appZone)]),
        ])->map(fn (Collection $theirs) => $theirs
            ->filter(fn (array $event) => $event['at']->between($start, $end))
            ->map(fn (array $event) => $event + ['day' => CarbonImmutable::instance($event['at'])->setTimezone($zone)->toDateString()])
            ->values());

        $figures = function (Collection $byFigure): array {
            $ids = $byFigure->map(fn (Collection $theirs) => $theirs->pluck('rfq_id')->unique()->values());

            return $ids->map->count()->all() + ['ids' => $ids->all()];
        };

        $rows = collect($days)
            ->map(fn (string $day) => ['date' => $day] + $figures($events->map(fn (Collection $theirs) => $theirs->where('day', $day))))
            ->filter(fn (array $row) => $row['received'] + $row['completed'] + $row['overdue'] + $row['rejected'] > 0 || $this->isWorkingDay($row['date'], $person))
            ->values();

        return ['days' => $rows, 'total' => $figures($events)];
    }

    /**
     * How many RFQs reached $person in Sourcing today, this month (days in
     * the working hours' time zone) and altogether — sourcingDayReport()'s
     * received, without the rest of it. Each RFQ once.
     *
     * @return array{today: int, month: int, total: int}
     */
    public function receivedRfqFigures(User $person): array
    {
        $today = Setting::today();
        [$dayStart, $dayEnd] = $this->dayBounds($today);
        [$monthStart] = $this->dayBounds(substr($today, 0, 8).'01');
        $events = $this->receivedEvents($person, $this->ownSourcingParts($person));
        $count = fn (Collection $events) => $events->pluck('rfq_id')->unique()->count();

        return [
            'today' => $count($events->filter(fn (array $event) => $event['at']->between($dayStart, $dayEnd))),
            'month' => $count($events->filter(fn (array $event) => $event['at']->between($monthStart, $dayEnd))),
            'total' => $count($events),
        ];
    }

    /**
     * $person's Sourcing parts: the ones they hold, and the ones they
     * finalized.
     *
     * @return Collection<int, object>
     */
    private function ownSourcingParts(User $person): Collection
    {
        return $this->parts(fn ($query) => $query->where(fn ($q) => $q->where('rfq_user.user_id', $person->id)->orWhere('rfq_user.finalized_by', $person->id)));
    }

    /**
     * When each of $person's parts reached them (receipts()).
     *
     * @param  Collection<int, object>  $parts
     * @return Collection<int, array{rfq_id: int, at: CarbonImmutable}>
     */
    private function receivedEvents(User $person, Collection $parts): Collection
    {
        return $this->receipts([$person->id], $parts)
            ->filter(fn (array $receipt) => $receipt['user_id'] === $person->id)
            ->map(fn (array $receipt) => ['rfq_id' => $receipt['rfq_id'], 'at' => $receipt['at']])
            ->values();
    }

    /**
     * Business Development's productivity, month by month ("Y-m", months in
     * Setting::timezone()) — since 2027-01-02, at the user's request: each
     * of $people's expected RFQs for the month — the month's own count
     * (BdExpectedRfq) if it was given one, else their usual count in effect
     * then (BdExpectedRfqVersion); null with neither — against the RFQs
     * they closed in it — status Completed, closed by
     * them (bd_closed_by) with bd_closed_at in the month, whenever the RFQ
     * was created: the RFQs closed count on their user page. achieved is
     * closed as a share of expected, to two places — null when none is set,
     * or it's 0; left is what's still to close, never below 0.
     *
     * @param  Collection<int, User>  $people
     * @param  array<int, string>  $months
     * @return array<int, array<string, array{expected: ?int, closed: int, achieved: ?float, left: ?int}>>
     */
    public function marketingProductivity(Collection $people, array $months): array
    {
        $ids = $people->pluck('id')->all();
        $zone = Setting::timezone();
        $appZone = config('app.timezone');
        $sorted = collect($months)->sort()->values();
        $start = CarbonImmutable::parse($sorted->first().'-01', $zone)->startOfMonth()->setTimezone($appZone);
        $end = CarbonImmutable::parse($sorted->last().'-01', $zone)->endOfMonth()->setTimezone($appZone);

        $closed = [];
        DB::table('rfqs')
            ->whereIn('bd_closed_by', $ids)
            ->where('status', 'Completed')
            ->whereBetween('bd_closed_at', [$start, $end])
            ->get(['bd_closed_by', 'bd_closed_at'])
            ->each(function (object $rfq) use (&$closed, $zone, $appZone): void {
                $month = CarbonImmutable::parse($rfq->bd_closed_at, $appZone)->setTimezone($zone)->format('Y-m');
                $closed[$rfq->bd_closed_by][$month] = ($closed[$rfq->bd_closed_by][$month] ?? 0) + 1;
            });

        $monthOnly = BdExpectedRfq::lookup($ids, $months);
        $usual = BdExpectedRfqVersion::lookup($ids, $months);
        $figures = [];

        foreach ($ids as $id) {
            foreach ($months as $month) {
                $figures[$id][$month] = self::productivityOf($monthOnly[$id][$month] ?? $usual[$id][$month] ?? null, $closed[$id][$month] ?? 0);
            }
        }

        return $figures;
    }

    /**
     * Several people's productivity for a month added up
     * (marketingProductivity()): every RFQ closed, and the expected counts
     * set — null when nobody has one. achieved and left are of the people
     * with an expected count only, so RFQs closed by someone with none set
     * don't count towards anyone else's.
     *
     * @param  array<int, array{expected: ?int, closed: int, achieved: ?float, left: ?int}>  $figures
     * @return array{expected: ?int, closed: int, achieved: ?float, left: ?int, closedOfExpected: int}
     */
    public static function productivityTotal(array $figures): array
    {
        $withExpected = array_filter($figures, fn (array $figure) => $figure['expected'] !== null);
        $expected = $withExpected === [] ? null : array_sum(array_column($withExpected, 'expected'));
        $closedOfExpected = array_sum(array_column($withExpected, 'closed'));

        return ['closed' => array_sum(array_column($figures, 'closed'))]
            + self::productivityOf($expected, $closedOfExpected)
            + ['closedOfExpected' => $closedOfExpected];
    }

    /**
     * One month's expected count against the RFQs closed.
     *
     * @return array{expected: ?int, closed: int, achieved: ?float, left: ?int}
     */
    private static function productivityOf(?int $expected, int $closed): array
    {
        return [
            'expected' => $expected,
            'closed' => $closed,
            'achieved' => $expected ? round($closed / $expected * 100, 2) : null,
            'left' => $expected === null ? null : max(0, $expected - $closed),
        ];
    }

    /**
     * The Marketing report: for each of $people — Business Development —
     * the RFQs they created from $from to $to ("Y-m-d", days in
     * Setting::timezone()), and how those RFQs stand now: completed (closed,
     * status Completed), still open (Pending or On Hold), cancelled — with
     * the share completed, to two places (0 with none created) and their
     * items. Since 2026-12-04, at the user's request. Someone deactivated who
     * created nothing in the range is left out, unless $keepDeactivated. The
     * total adds up the rows.
     *
     * @param  Collection<int, User>  $people
     * @return array{rows: Collection<int, array<string, mixed>>, total: array<string, int|float>}
     */
    public function marketing(Collection $people, string $from, string $to, bool $keepDeactivated = false): array
    {
        $zone = Setting::timezone();
        $start = CarbonImmutable::parse($from, $zone)->startOfDay()->setTimezone(config('app.timezone'));
        $end = CarbonImmutable::parse($to, $zone)->endOfDay()->setTimezone(config('app.timezone'));

        $created = DB::table('rfqs')
            ->whereIn('created_by', $people->pluck('id')->all())
            ->whereBetween('created_at', [$start, $end])
            ->groupBy('created_by')
            ->selectRaw('created_by, count(*) as total, coalesce(sum(number_of_items), 0) as items')
            ->selectRaw('sum(case when status = ? then 1 else 0 end) as completed', ['Completed'])
            ->selectRaw('sum(case when status = ? then 1 else 0 end) as cancelled', [Rfq::CANCELLED])
            ->get()
            ->keyBy('created_by');

        $rate = fn (int $completed, int $total) => $total === 0 ? 0.0 : round($completed / $total * 100, 2);

        $rows = $people->map(function (User $person) use ($created, $rate): array {
            $figures = $created->get($person->id);
            $total = (int) ($figures->total ?? 0);
            $completed = (int) ($figures->completed ?? 0);
            $cancelled = (int) ($figures->cancelled ?? 0);

            return [
                'user' => $person,
                'total' => $total,
                'completed' => $completed,
                'open' => $total - $completed - $cancelled,
                'cancelled' => $cancelled,
                'rate' => $rate($completed, $total),
                'items' => (int) ($figures->items ?? 0),
            ];
        })
            ->reject(fn (array $row) => ! $keepDeactivated && $row['user']->isDeactivated() && $row['total'] === 0)
            ->values();

        $sum = fn (string $key) => (int) $rows->sum($key);

        return [
            'rows' => $rows,
            'total' => [
                'total' => $sum('total'),
                'completed' => $sum('completed'),
                'open' => $sum('open'),
                'cancelled' => $sum('cancelled'),
                'rate' => $rate($sum('completed'), $sum('total')),
                'items' => $sum('items'),
            ],
        ];
    }

    /**
     * The GM Rejections report: each time the General Manager rejected an
     * RFQ, or a part of one, back to GMs Operations from $from to $to
     * ("Y-m-d", days in Setting::timezone()), latest first — Rejects only,
     * not Returns for changes. Since 2026-12-08, at the user's request. Each
     * has who rejected it, who in GMs Operations had submitted it (submitters,
     * several when a whole split went back), the reason given — from the
     * thread, null if that comment's been deleted — and the parts sent back,
     * as they stand now. Only those $submitterIds had submitted, when given,
     * and only RFQs $viewer may see. With how many rejections there were, of
     * how many RFQs, and each submitter's, most first.
     *
     * Since 2026-12-09, at the user's request, also the rejection percentage
     * (rate): the RFQs rejected ÷ the RFQs completed × 100, to two places —
     * completed being closed in the same dates (bd_closed_at, as the
     * dashboards count it), and submitted by $submitterIds too when given.
     * Null with none completed. An RFQ rejected needn't be one of those
     * completed, so it can pass 100.
     *
     * @param  array<int, int>|null  $submitterIds
     * @return array{rows: Collection<int, array<string, mixed>>, rejections: int, rfqs: int, completed: int, rate: ?float, people: Collection<int, array{user: User, count: int}>}
     */
    public function gmRejections(User $viewer, string $from, string $to, ?array $submitterIds = null): array
    {
        [$start] = $this->dayBounds($from);
        [, $end] = $this->dayBounds($to);
        [$start, $end] = [$start->setTimezone(config('app.timezone')), $end->setTimezone(config('app.timezone'))];

        // One rejection a batch: a whole RFQ's parts went back together.
        $batches = RfqReturn::query()
            ->where('from_stage', 'gm_review')
            ->where('target_stage', 'gm_assistant')
            ->where('is_return', false)
            ->whereBetween('created_at', [$start, $end])
            ->whereHas('rfq', fn ($rfqs) => $rfqs->visibleTo($viewer))
            ->with(['rfq.assignees', 'returnedBy'])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get()
            ->groupBy('batch');

        $submittersOf = fn (Collection $returns) => $returns->map(fn (RfqReturn $return) => (int) ($return->part_before['gm_assistant_completed_by'] ?? 0))->filter()->unique()->values();

        if ($submitterIds !== null) {
            $batches = $batches->filter(fn (Collection $returns) => $submittersOf($returns)->intersect($submitterIds)->isNotEmpty());
        }

        $users = User::query()->whereIn('id', $batches->flatMap($submittersOf)->unique())->get()->keyBy('id');
        $comments = RfqComment::query()
            ->whereIn('rfq_id', $batches->map(fn (Collection $returns) => $returns->first()->rfq_id)->unique())
            ->where('action', 'rejected')
            ->get()
            ->groupBy('rfq_id');

        $rows = $batches->map(function (Collection $returns) use ($submittersOf, $users, $comments): array {
            $first = $returns->first();

            // The thread's record of it: posted with it, by the same person, about the same part.
            $comment = $comments->get($first->rfq_id)?->first(fn (RfqComment $comment) => $comment->user_id === $first->returned_by
                && $comment->created_at->between($first->created_at, $first->created_at->copy()->addSeconds(10))
                && ! ($comment->meta['returned'] ?? false)
                && ($first->whole ? ! isset($comment->meta['part']) : (int) ($comment->meta['part'] ?? $first->part_number) === $first->part_number));

            return [
                'rfq' => $first->rfq,
                'label' => $first->whole ? $first->rfq->rfq_number : $first->rfq->partNumberLabel($first->part_number),
                'part' => $first->whole ? null : $first->part_number,
                'at' => $first->created_at,
                'rejectedBy' => $first->returnedBy,
                'submitters' => $submittersOf($returns)->map(fn (int $id) => $users->get($id))->filter()->values(),
                'reason' => $comment?->body,
                'parts' => $returns->map(fn (RfqReturn $return) => $first->rfq->assigneeForPart($return->part_number)?->pivot)->values(),
            ];
        })->values();

        $rejected = $rows->map(fn (array $row) => $row['rfq']->id)->unique()->count();
        $completed = Rfq::query()
            ->visibleTo($viewer)
            ->whereBetween('rfqs.bd_closed_at', [$start, $end])
            ->when($submitterIds !== null, fn ($rfqs) => $rfqs->where(fn ($theirs) => $theirs
                ->whereIn('rfqs.gm_assistant_completed_by', $submitterIds)
                ->orWhereHas('assignees', fn ($parts) => $parts->whereIn('rfq_user.gm_assistant_completed_by', $submitterIds))))
            ->count();

        return [
            'rows' => $rows,
            'rejections' => $rows->count(),
            'rfqs' => $rejected,
            'completed' => $completed,
            'rate' => $completed === 0 ? null : round($rejected / $completed * 100, 2),
            'people' => $rows->flatMap(fn (array $row) => $row['submitters'])
                ->groupBy('id')
                ->map(fn (Collection $times) => ['user' => $times->first(), 'count' => $times->count()])
                ->sortBy([['count', 'desc'], fn (array $one, array $other) => strcasecmp($one['user']->name, $other['user']->name)])
                ->values(),
        ];
    }

    /**
     * The Data Entry Rejections report: each time a Sourcing member rejected
     * a part to Data Entry at Finalize, for an error in what was entered
     * (Rfq::returnToDataEntry() with $asReject), from $from to $to ("Y-m-d",
     * days in Setting::timezone()), latest first. Since 2026-12-20, at the
     * user's request. Each has who had done the Data Entry (person), who
     * rejected it, the reason, and the part as it stands now. Returns aren't
     * errors, so they aren't here. Only those $personIds had entered, when
     * given, and only RFQs $viewer may see. With each person's count, most
     * first.
     *
     * The rejection percentage (rate) is worked out as the GM Rejections
     * report's is (gmRejections()): the RFQs rejected ÷ the RFQs completed ×
     * 100, to two places — completed being Data Entry's, as their daily report
     * counts it (data_entry_completed_at) — null with none. One rejected and
     * not yet sent to finalize again isn't completed, so it can pass 100.
     *
     * @param  array<int, int>|null  $personIds
     * @return array{rows: Collection<int, array<string, mixed>>, rejections: int, rfqs: int, completed: int, rate: ?float, people: Collection<int, array{user: User, count: int}>}
     */
    public function dataEntryRejections(User $viewer, string $from, string $to, ?array $personIds = null): array
    {
        [$start] = $this->dayBounds($from);
        [, $end] = $this->dayBounds($to);
        [$start, $end] = [$start->setTimezone(config('app.timezone')), $end->setTimezone(config('app.timezone'))];

        $personOf = fn (RfqReturn $return): int => (int) ($return->part_before['data_entry_completed_by'] ?? 0);

        $returns = RfqReturn::query()
            ->where('from_stage', 'finalize')
            ->where('target_stage', 'data_entry')
            ->where('is_return', false)
            ->whereBetween('created_at', [$start, $end])
            ->whereHas('rfq', fn ($rfqs) => $rfqs->visibleTo($viewer))
            ->with(['rfq.assignees', 'returnedBy'])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get()
            ->when($personIds !== null, fn (Collection $all) => $all->filter(fn (RfqReturn $return) => in_array($personOf($return), $personIds, true)));

        $users = User::query()->whereIn('id', $returns->map($personOf)->unique())->get()->keyBy('id');

        $rows = $returns->map(fn (RfqReturn $return): array => [
            'rfq' => $return->rfq,
            'label' => $return->rfq->partNumberLabel($return->part_number),
            'part' => $return->part_number,
            'at' => $return->created_at,
            'person' => $users->get($personOf($return)),
            'rejectedBy' => $return->returnedBy,
            'reason' => $return->reason,
            'now' => $return->rfq->assigneeForPart($return->part_number)?->pivot,
        ])->values();

        $rejected = $rows->map(fn (array $row) => $row['rfq']->id)->unique()->count();
        $completed = Rfq::query()
            ->visibleTo($viewer)
            ->whereHas('assignees', fn ($parts) => $parts
                ->whereBetween('rfq_user.data_entry_completed_at', [$start, $end])
                ->when($personIds !== null, fn ($theirs) => $theirs->whereIn('rfq_user.data_entry_completed_by', $personIds)))
            ->count();

        return [
            'rows' => $rows,
            'rejections' => $rows->count(),
            'rfqs' => $rejected,
            'completed' => $completed,
            'rate' => $completed === 0 ? null : round($rejected / $completed * 100, 2),
            'people' => $rows->pluck('person')->filter()
                ->groupBy('id')
                ->map(fn (Collection $times) => ['user' => $times->first(), 'count' => $times->count()])
                ->sortBy([['count', 'desc'], fn (array $one, array $other) => strcasecmp($one['user']->name, $other['user']->name)])
                ->values(),
        ];
    }

    /**
     * Sourcing's monthly KPI report for $month ("Y-m") — the business's
     * Monthly Employee RFQ Performance & KPI sheet (2026-11-28): for each of
     * $people,
     *
     * - days (Col A): their working days in the month — days of their own
     *   working week (Setting::weekOn()) that aren't company holidays
     *   (Setting::holidays()) or a leave HR Executive approved
     *   (isOnLeave()), from the day they joined (users.joined_on), up to today in the month we're in, and before they were deactivated;
     * - expected (B): the RFQs expected of them over those days, day by day
     *   by how many working days they'd been with the company on each
     *   (kpiDays(): Setting::KPI_DAILY_RFQS' tiers, then kpiSettledRate(),
     *   and kpiPermanentRate() once they're permanent) — at the full rate when their join date
     *   isn't given (joinedOn null);
     * - received, completed, average and items (C, D, G, H): as
     *   sourcingMonthly() has them;
     * - rateOfExpected and rateOfReceived (E, F): completed as a percentage
     *   of expected, and of received — 0 where there's nothing to divide by;
     * - rejected (I): the RFQs a reviewer rejected back to them at Sourcing
     *   in the month (rfq_returns: a Reject, not a Return for changes);
     * - overdue (J): the RFQs whose Sourcing time went over its target
     *   (overdueRfqs());
     * - callsPerDay (K): their successful supplier calls in the month
     *   (SourcingDayFigure) a working day;
     * - won and winRate (L, M): the RFQs they finalized that the General
     *   Manager approved in the month — what counts as won, as the business
     *   chose on 2026-11-28 — and as a percentage of completed;
     * - unattendedCalls (N): the unattended calls from suppliers they logged;
     * - targetExceeded (the evaluation's o): (completed − overdue) − expected,
     *   less than 0 when they fell short.
     *
     * Since 2026-12-24 the figures entered on someone's Procurement
     * Evaluation (ProcurementEvaluation: days, callsPerDay, won, winRate and
     * unattendedCalls) take the place of the counted ones — entered lists
     * which, and system has what was counted (callsPerDay and winRate worked
     * out from the figures used). permanentOn and segments (how expected
     * adds up, kpiDays()) are for the evaluation.
     *
     * Someone deactivated, or not with the company yet, with nothing in the
     * month is left out, unless $keepDeactivated. The total adds up the rows,
     * its rates worked out from its sums. Percentages are to two places.
     *
     * @param  Collection<int, User>  $people
     * @return array{rows: Collection<int, array<string, mixed>>, total: array<string, mixed>, lastDay: string}
     */
    public function sourcingKpi(Collection $people, string $month, bool $keepDeactivated = false): array
    {
        $zone = Setting::timezone();
        $start = CarbonImmutable::parse("{$month}-01", $zone)->startOfMonth();
        $end = $start->endOfMonth();
        $lastDay = min($end->toDateString(), Setting::today());
        [$from, $until] = [$start->setTimezone(config('app.timezone')), $end->setTimezone(config('app.timezone'))];
        $ids = $people->pluck('id')->all();

        $monthly = $this->sourcingMonthly($people, $month)['rows']->keyBy(fn (array $row) => $row['user']->id);
        $holidays = Setting::holidays();

        $calls = SourcingDayFigure::query()
            ->whereIn('user_id', $ids)
            ->whereBetween('day', [$start->toDateString(), $end->toDateString()])
            ->groupBy('user_id')
            ->selectRaw('user_id, sum(successful_calls) as successful_calls, sum(unattended_calls) as unattended_calls')
            ->get()
            ->keyBy('user_id');

        $rejected = $this->sourcingRejections($ids, $from, $until)
            ->groupBy('user_id')
            ->map(fn (Collection $returns) => $returns->pluck('rfq_id')->unique()->count());

        $won = $this->wonParts($ids, $from, $until)
            ->groupBy('user_id')
            ->map(fn (Collection $parts) => $parts->pluck('rfq_id')->unique()->count());

        $overdue = $this->overdueRfqs($ids, $start, $end);
        $percent = fn (int $part, int $whole) => $whole === 0 ? 0.0 : round($part / $whole * 100, 2);

        $evaluations = ProcurementEvaluation::query()
            ->whereIn('user_id', $ids)
            ->where('month', $month)
            ->get()
            ->keyBy('user_id');

        $rows = $people->map(function (User $person) use ($monthly, $holidays, $start, $lastDay, $calls, $rejected, $won, $overdue, $percent, $evaluations): array {
            ['days' => $countedDays, 'expected' => $expected, 'segments' => $segments] = $this->kpiDays($person, $start->toDateString(), $lastDay, $holidays);
            $figures = $monthly->get($person->id);
            $entered = $evaluations->get($person->id)?->entered() ?? [];
            $successful = (int) ($calls->get($person->id)?->successful_calls ?? 0);
            $completed = (int) $figures['completed'];
            $overdueRfqs = (int) ($overdue[$person->id] ?? 0);
            $countedWins = (int) ($won[$person->id] ?? 0);
            $countedUnattended = (int) ($calls->get($person->id)?->unattended_calls ?? 0);

            // What the business entered on the evaluation takes the place of what's counted.
            $days = $entered['days'] ?? $countedDays;
            $wins = $entered['won'] ?? $countedWins;
            $workedOutCallsPerDay = $days === 0 ? 0.0 : round($successful / $days, 2);
            $workedOutWinRate = $percent($wins, $completed);

            return [
                'user' => $person,
                'joinedOn' => $person->joined_on?->toDateString(),
                'permanentOn' => $person->permanent_on?->toDateString(),
                'days' => $days,
                'expected' => $expected,
                'segments' => $segments,
                'received' => (int) $figures['received'],
                'completed' => $completed,
                'rateOfExpected' => $percent($completed, $expected),
                'rateOfReceived' => $percent($completed, (int) $figures['received']),
                'average' => $figures['average'],
                'durations' => $figures['durations'],
                'items' => (int) $figures['items'],
                'rejected' => (int) ($rejected[$person->id] ?? 0),
                'overdue' => $overdueRfqs,
                'successfulCalls' => $successful,
                'callsPerDay' => $entered['callsPerDay'] ?? $workedOutCallsPerDay,
                'won' => $wins,
                'winRate' => $entered['winRate'] ?? $workedOutWinRate,
                'unattendedCalls' => $entered['unattendedCalls'] ?? $countedUnattended,
                'targetExceeded' => $completed - $overdueRfqs - $expected,
                'entered' => array_keys($entered),
                'system' => [
                    'days' => $countedDays,
                    'callsPerDay' => $workedOutCallsPerDay,
                    'won' => $countedWins,
                    'winRate' => $workedOutWinRate,
                    'unattendedCalls' => $countedUnattended,
                ],
            ];
        })
            // Deactivated, or not joined yet, with nothing in the month: left out.
            ->reject(fn (array $row) => ! $keepDeactivated
                && ($row['user']->isDeactivated() || ($row['joinedOn'] !== null && $row['joinedOn'] > $lastDay))
                && $row['days'] === 0
                && collect(['received', 'completed', 'rejected', 'overdue', 'won', 'successfulCalls', 'unattendedCalls'])->every(fn (string $key) => $row[$key] === 0))
            ->values();

        $sum = fn (string $key) => (int) $rows->sum($key);
        $durations = $rows->flatMap(fn (array $row) => $row['durations']);

        // The calls behind each row's average: an entered average stands for that many calls a working day.
        $callsMade = $rows->sum(fn (array $row) => in_array('callsPerDay', $row['entered'], true) ? $row['callsPerDay'] * $row['days'] : $row['successfulCalls']);

        return [
            'rows' => $rows,
            'total' => [
                'days' => $sum('days'),
                'expected' => $sum('expected'),
                'received' => $sum('received'),
                'completed' => $sum('completed'),
                'rateOfExpected' => $percent($sum('completed'), $sum('expected')),
                'rateOfReceived' => $percent($sum('completed'), $sum('received')),
                'average' => $durations->isEmpty() ? null : (int) round($durations->avg()),
                'items' => $sum('items'),
                'rejected' => $sum('rejected'),
                'overdue' => $sum('overdue'),
                'successfulCalls' => $sum('successfulCalls'),
                'callsPerDay' => $sum('days') === 0 ? 0.0 : round($callsMade / $sum('days'), 2),
                'won' => $sum('won'),
                'winRate' => $percent($sum('won'), $sum('completed')),
                'unattendedCalls' => $sum('unattendedCalls'),
                'targetExceeded' => $sum('targetExceeded'),
            ],
            'lastDay' => $lastDay,
        ];
    }

    /**
     * $person's Procurement Evaluation for $month ("Y-m") — the business's
     * Procurement Evaluation Report (2026-12-24): their Sourcing KPI row
     * (sourcingKpi(), with what was entered by hand in place of what was
     * counted), the average completion time in hours (item j), the form's
     * number — given by hand (numberGiven), else its own (defaultNumber) —
     * and the ratings of items e, f, g, i and j (EvaluationRatings) —
     * null where there's nothing to rate: no RFQs expected, received or
     * completed, no working days, or no part finalized.
     *
     * @return array{row: array<string, mixed>, lastDay: string, averageHours: float|null, number: string, defaultNumber: string, numberGiven: bool, ratings: array<string, int|null>}
     */
    public function procurementEvaluation(User $person, string $month): array
    {
        $report = $this->sourcingKpi(collect([$person]), $month, keepDeactivated: true);
        $row = $report['rows']->first();
        $hours = $row['average'] === null ? null : $row['average'] / 3600;
        $isEntered = fn (string $key) => in_array($key, $row['entered'], true);
        $givenNumber = ProcurementEvaluation::query()->where('user_id', $person->id)->where('month', $month)->value('number');

        return [
            'row' => $row,
            'lastDay' => $report['lastDay'],
            'averageHours' => $hours === null ? null : round($hours, 2),
            'number' => $givenNumber ?? ProcurementEvaluation::defaultNumber($person->id, $month),
            'defaultNumber' => ProcurementEvaluation::defaultNumber($person->id, $month),
            'numberGiven' => $givenNumber !== null,
            'ratings' => [
                'rateOfExpected' => $row['expected'] === 0 ? null : EvaluationRatings::completedRate($row['rateOfExpected']),
                'rateOfReceived' => $row['received'] === 0 ? null : EvaluationRatings::completedRate($row['rateOfReceived']),
                'callsPerDay' => $row['days'] === 0 && ! $isEntered('callsPerDay') ? null : EvaluationRatings::callsPerDay($row['callsPerDay']),
                'winRate' => $row['completed'] === 0 && ! $isEntered('winRate') ? null : EvaluationRatings::winRate($row['winRate']),
                'average' => $hours === null ? null : EvaluationRatings::completionHours($hours),
            ],
        ];
    }

    /**
     * The rejections back to Sourcing of $ids' parts from $from to $until:
     * a reviewer's Reject (rfq_returns to 'sourcing'), not a Return for
     * changes — the Sourcing KPI's Col I, the evaluation's item m. Oldest
     * first.
     *
     * @param  array<int, int>  $ids
     * @return Collection<int, object{user_id: int, rfq_id: int, part_number: int, created_at: string, returned_by: ?int, from_stage: string, reason: ?string}>
     */
    private function sourcingRejections(array $ids, CarbonInterface $from, CarbonInterface $until): Collection
    {
        return DB::table('rfq_returns')
            ->whereIn('user_id', $ids)
            ->where('target_stage', 'sourcing')
            ->where('is_return', false)
            ->whereBetween('created_at', [$from, $until])
            ->orderBy('created_at')
            ->orderBy('id')
            ->get(['user_id', 'rfq_id', 'part_number', 'created_at', 'returned_by', 'from_stage', 'reason'])
            ->map(function (object $rejection) {
                $rejection->user_id = (int) $rejection->user_id;
                $rejection->rfq_id = (int) $rejection->rfq_id;
                $rejection->part_number = (int) $rejection->part_number;

                return $rejection;
            });
    }

    /**
     * The parts $ids finalized that the General Manager approved from $from
     * to $until — what counts as won (the Sourcing KPI's Col L, the
     * evaluation's item h). user_id is whoever finalized it (its holder when
     * that wasn't recorded).
     *
     * @param  array<int, int>  $ids
     * @return Collection<int, array{user_id: int, rfq_id: int, part: int, approved_at: CarbonImmutable, finalized_at: CarbonImmutable}>
     */
    private function wonParts(array $ids, CarbonInterface $from, CarbonInterface $until): Collection
    {
        $zone = config('app.timezone');

        return DB::table('rfq_user')
            ->whereBetween('gm_approved_at', [$from, $until])
            ->whereNotNull('finalized_at')
            ->where(fn (Builder $query) => $query->whereIn('finalized_by', $ids)->orWhere(fn (Builder $holder) => $holder->whereNull('finalized_by')->whereIn('user_id', $ids)))
            ->get(['rfq_id', 'part_number', 'user_id', 'finalized_by', 'gm_approved_at', 'finalized_at'])
            ->map(fn (object $part) => [
                'user_id' => (int) ($part->finalized_by ?? $part->user_id),
                'rfq_id' => (int) $part->rfq_id,
                'part' => (int) $part->part_number,
                'approved_at' => CarbonImmutable::parse($part->gm_approved_at, $zone),
                'finalized_at' => CarbonImmutable::parse($part->finalized_at, $zone),
            ]);
    }

    /**
     * What's behind each value of $person's Procurement Evaluation for $month
     * ("Y-m") — the popup opened by clicking it, since 2026-12-30 at the
     * user's request. Counted exactly as sourcingKpi() counts the form's
     * values, so each list adds up to its value:
     *
     * - days: each day of the month so far (kpiDays()'s calendar) — whether
     *   it was one of their working days and, if not, why; what it expected
     *   (item b); and the successful and unattended calls they entered for
     *   it (g, k). Items a, b, g and k.
     * - parts: each of their parts with something in the month — received
     *   (c, l: receipts()), finalized (d, with its working time from
     *   receiving it: j), approved by the General Manager (h: wonParts()),
     *   over Sourcing's target (n: overdueParts()), rejected back to them
     *   (m: sourcingRejections()) — and whether it's waiting for the
     *   customer's clarification now.
     * - rfqs: those parts' RFQs, keyed by id, with their parts' holders.
     *
     * @return array{days: Collection<int, array<string, mixed>>, parts: Collection<int, array<string, mixed>>, rfqs: Collection<int, Rfq>}
     */
    public function procurementEvaluationDetails(User $person, string $month): array
    {
        $zone = Setting::timezone();
        $appZone = config('app.timezone');
        $start = CarbonImmutable::parse("{$month}-01", $zone)->startOfMonth();
        $end = $start->endOfMonth();
        $lastDay = min($end->toDateString(), Setting::today());
        [$from, $until] = [$start->setTimezone($appZone), $end->setTimezone($appZone)];
        $id = $person->id;

        $calls = SourcingDayFigure::query()
            ->where('user_id', $id)
            ->whereBetween('day', [$start->toDateString(), $end->toDateString()])
            ->get()
            ->keyBy(fn (SourcingDayFigure $figure) => substr((string) $figure->getRawOriginal('day'), 0, 10));

        // Every day of the month so far, and any later day with calls entered.
        $days = collect($this->kpiDays($person, $start->toDateString(), $lastDay, Setting::holidays())['calendar'])
            ->keyBy('date')
            ->union($calls->keys()->mapWithKeys(fn (string $day) => [$day => ['date' => $day, 'kind' => 'later', 'holiday' => null, 'tier' => null, 'rate' => null]]))
            ->sortKeys()
            ->map(fn (array $day) => $day + [
                'successful' => $calls->get($day['date'])?->successful_calls,
                'unattended' => $calls->get($day['date'])?->unattended_calls,
            ])
            ->values();

        $parts = $this->ownSourcingParts($person);
        $receipts = $this->receipts([$id], $parts)->filter(fn (array $receipt) => $receipt['user_id'] === $id);
        $lines = [];
        $line = function (int $rfqId, int $part) use (&$lines): string {
            $key = "{$rfqId}|{$part}";
            $lines[$key] ??= [
                'rfq_id' => $rfqId, 'part' => $part, 'receivedAt' => null, 'received' => null, 'finalizedAt' => null, 'finalized' => null,
                'seconds' => null, 'won' => null, 'overdue' => null, 'rejections' => [], 'customerNow' => false,
            ];

            return $key;
        };

        foreach ($receipts as $receipt) {
            $key = $line($receipt['rfq_id'], $receipt['part']);
            $lines[$key]['receivedAt'] = $receipt['at'];
            $lines[$key]['received'] = $receipt['at']->between($start, $end) ? $receipt['at'] : null;
        }

        foreach ($parts as $part) {
            if ($part->finalized_at === null || (int) ($part->finalized_by ?? $part->user_id) !== $id || ! $part->finalized_at->between($start, $end)) {
                continue;
            }

            $key = $line((int) $part->rfq_id, $part->part_number);
            $received = $receipts->get("{$part->rfq_id}|{$part->part_number}|{$id}")['at'] ?? $part->assigned_at;
            $lines[$key]['receivedAt'] ??= $received;
            $lines[$key]['finalizedAt'] = $part->finalized_at;
            $lines[$key]['finalized'] = $part->finalized_at;
            $lines[$key]['seconds'] = Setting::workingSecondsBetween(min($received, $part->finalized_at), $part->finalized_at, $id);
        }

        foreach ($this->wonParts([$id], $from, $until) as $won) {
            $key = $line($won['rfq_id'], $won['part']);
            $lines[$key]['won'] = $won['approved_at'];
            $lines[$key]['finalizedAt'] = $won['finalized_at'];
        }

        foreach ($this->overdueParts([$id], $start, $end) as $overdue) {
            $lines[$line($overdue['rfq_id'], $overdue['part'])]['overdue'] = $overdue;
        }

        $rejections = $this->sourcingRejections([$id], $from, $until);
        $rejectedBy = User::query()->whereKey($rejections->pluck('returned_by')->filter()->unique()->all())->get()->keyBy('id');

        foreach ($rejections as $rejection) {
            $lines[$line($rejection->rfq_id, $rejection->part_number)]['rejections'][] = [
                'at' => CarbonImmutable::parse($rejection->created_at, $appZone),
                'by' => $rejectedBy->get((int) $rejection->returned_by),
                'from' => $rejection->from_stage,
                'reason' => $rejection->reason,
            ];
        }

        $rfqIds = collect($lines)->pluck('rfq_id')->unique()->values()->all();
        $events = $this->stopEvents($rfqIds);
        $now = now();

        return [
            'days' => $days,
            'parts' => collect($lines)
                ->map(fn (array $part) => ['customerNow' => $this->stateAt($events[$part['rfq_id']] ?? [], $part['part'], $now) === 'customer'] + $part)
                ->values(),
            'rfqs' => Rfq::query()->with('assignees')->whereKey($rfqIds)->get()->keyBy('id'),
        ];
    }

    /**
     * $person's working days from $monthStart to $lastDay ("Y-m-d") — on or
     * after the day they joined, before they were deactivated — and the RFQs
     * expected of them over those days (sourcingKpi(), Cols A and B). Each
     * day's target goes by how many working days they'd been with the company
     * by then, counted from the day they joined (so a tier can change in the
     * month); with no join date, every day's is the full rate. From the day
     * they were made permanent (users.permanent_on), every day's is
     * Setting::kpiPermanentRate() instead, whatever their tier.
     *
     * segments: how expected adds up — the days at each rate, in the order
     * they came (the Procurement Evaluation's item b). calendar: every day
     * from $monthStart to $lastDay — kind is working, holiday (a company
     * holiday), off (not in their working week), leave (a full-day leave HR
     * approved), before (they hadn't joined) or after (deactivated) — with
     * a working day's tier and rate (procurementEvaluationDetails()).
     *
     * @param  array<string, string>  $holidays  Setting::holidays()
     * @return array{days: int, expected: int, segments: array<int, array{label: string, rate: int, days: int}>, calendar: array<int, array{date: string, kind: string, holiday: ?string, tier: ?string, rate: ?int}>}
     */
    private function kpiDays(User $person, string $monthStart, string $lastDay, array $holidays): array
    {
        $isWorkingDay = fn (CarbonImmutable $day): bool => ! array_key_exists($day->toDateString(), $holidays)
            && $this->isWorkingDay($day->toDateString(), $person);

        $joined = $person->joined_on?->toDateString();
        $from = max($monthStart, $joined ?? $monthStart);
        $until = $person->deactivated_at !== null
            ? min($lastDay, $person->deactivated_at->toImmutable()->setTimezone(Setting::timezone())->subDay()->toDateString())
            : $lastDay;

        // Their working days with the company before the month — only as many
        // as it takes to be past the last tier.
        $tenure = 0;
        $pastTiers = array_key_last(Setting::KPI_DAILY_RFQS);

        if ($joined !== null) {
            for ($day = CarbonImmutable::parse($joined); $day->toDateString() < $from && $tenure <= $pastTiers; $day = $day->addDay()) {
                $tenure += $isWorkingDay($day) ? 1 : 0;
            }
        }

        $permanent = $person->permanent_on?->toDateString();
        $days = 0;
        $expected = 0;
        $segments = [];
        $calendar = [];

        for ($day = CarbonImmutable::parse($monthStart); $day->toDateString() <= $lastDay; $day = $day->addDay()) {
            $date = $day->toDateString();
            $entry = ['date' => $date, 'kind' => 'working', 'holiday' => $holidays[$date] ?? null, 'tier' => null, 'rate' => null];
            $entry['kind'] = match (true) {
                $date < $from => 'before',
                $date > $until => 'after',
                array_key_exists($date, $holidays) => 'holiday',
                ! $this->isInWorkingWeek($date, $person) => 'off',
                $this->isOnLeave($date, $person) => 'leave',
                default => 'working',
            };

            if ($entry['kind'] === 'working') {
                $days++;
                $tenure += $joined === null ? 0 : 1;
                [$label, $rate] = $this->kpiTier($joined === null ? null : $tenure, $permanent !== null && $date >= $permanent);
                $expected += $rate;
                $segments[$label] ??= ['label' => $label, 'rate' => $rate, 'days' => 0];
                $segments[$label]['days']++;
                [$entry['tier'], $entry['rate']] = [$label, $rate];
            }

            $calendar[] = $entry;
        }

        return ['days' => $days, 'expected' => $expected, 'segments' => array_values($segments), 'calendar' => $calendar];
    }

    /**
     * What a working day expects (kpiDays()), and what it's called: their
     * $tenure'th working day with the company (null when their join date
     * isn't given), and whether they'd been made permanent by then.
     *
     * @return array{0: string, 1: int}
     */
    private function kpiTier(?int $tenure, bool $isPermanent): array
    {
        if ($isPermanent) {
            return ['Permanent — probation over', Setting::kpiPermanentRate()];
        }

        if ($tenure === null) {
            return ['Join date not set', Setting::kpiSettledRate()];
        }

        $tierFrom = 1;

        foreach (Setting::KPI_DAILY_RFQS as $upTo => $rfqs) {
            if ($tenure <= $upTo) {
                return ["Working days {$tierFrom}–{$upTo}", $rfqs];
            }

            $tierFrom = $upTo + 1;
        }

        return ['After '.array_key_last(Setting::KPI_DAILY_RFQS).' working days', Setting::kpiSettledRate()];
    }

    /**
     * How many RFQs each of $ids let go over Sourcing's target in the month
     * from $start to $end (sourcingKpi(), Col J) — overdueParts(), an RFQ
     * once each. Keyed by person.
     *
     * @param  array<int, int>  $ids
     * @return array<int, int>
     */
    private function overdueRfqs(array $ids, CarbonImmutable $start, CarbonImmutable $end): array
    {
        return $this->overdueParts($ids, $start, $end)
            ->groupBy('user_id')
            ->map(fn (Collection $theirs) => $theirs->pluck('rfq_id')->unique()->count())
            ->all();
    }

    /**
     * The parts of $ids' that went over Sourcing's target in the period
     * from $start to $end: a part whose Sourcing time (every round they had
     * it, Rfq::sourcingTimeOf()) is more than its target
     * (Rfq::sourcingTargetSeconds()), counted when their Sourcing work on it
     * last finished — or, while it's still with them, now, if now is in the
     * period. A part put on hold or cancelled, and not picked up again,
     * isn't counted. The Sourcing KPI's Col J (overdueRfqs()) and the
     * Sourcing member's daily report (sourcingDayReport()) both count this.
     *
     * @param  array<int, int>  $ids
     * @return Collection<int, array{rfq_id: int, part: int, user_id: int, at: CarbonInterface, open: bool, seconds: int, target: int}>
     */
    private function overdueParts(array $ids, CarbonImmutable $start, CarbonImmutable $end): Collection
    {
        $now = CarbonImmutable::now();
        $isNowWithin = $now->between($start, $end);

        $parts = RfqStep::query()
            ->where('step', 'sourcing')
            ->whereIn('assignee_id', $ids)
            ->with('rfq:id,priority_level')
            ->orderBy('started_at')
            ->get()
            ->groupBy(fn (RfqStep $stretch) => "{$stretch->rfq_id}|{$stretch->part_number}|{$stretch->assignee_id}")
            ->filter(function (Collection $stretches) use ($isNowWithin, $start, $end): bool {
                $last = $stretches->last();

                return $last->ended_at === null
                    ? $isNowWithin
                    : $last->ended_by_role && $last->ended_at->between($start, $end);
            });

        if ($parts->isEmpty()) {
            return collect();
        }

        $book = Attendance::book($parts->flatten()->pluck('worked_by')->unique()->values());

        return $parts
            ->filter(fn (Collection $stretches) => $stretches->first()->rfq !== null)
            ->map(fn (Collection $stretches) => [
                'rfq_id' => (int) $stretches->first()->rfq_id,
                'part' => (int) $stretches->first()->part_number,
                'user_id' => (int) $stretches->first()->assignee_id,
                'at' => $stretches->last()->ended_at ?? $now,
                'open' => $stretches->last()->ended_at === null,
                'seconds' => (int) $stretches->sum(fn (RfqStep $stretch) => $stretch->secondsExcludingAbsence($book, $now)),
                'target' => (int) $stretches->first()->rfq->sourcingTargetSeconds(),
            ])
            ->filter(fn (array $part) => $part['seconds'] > $part['target'])
            ->values();
    }

    /**
     * Of the RFQs given, the ones waiting for the customer's clarification
     * now — the RFQ, or one of its parts, on a hold that said so.
     *
     * @param  array<int, int>  $rfqIds
     * @return array<int, bool> RFQ id => whether it's waiting
     */
    public function waitingOnCustomer(array $rfqIds): array
    {
        $events = $this->stopEvents($rfqIds);
        $parts = DB::table('rfq_user')->whereIn('rfq_id', $rfqIds)->get(['rfq_id', 'part_number'])->groupBy('rfq_id');
        $now = now();

        return collect($rfqIds)->mapWithKeys(function (int $id) use ($events, $parts, $now) {
            // An RFQ with no parts yet can only be held as a whole.
            $partNumbers = collect($parts->get($id))->map(fn (object $part) => (int) $part->part_number)->whenEmpty(fn () => collect([0]));

            return [$id => $partNumbers->contains(fn (int $part) => $this->stateAt($events[$id] ?? [], $part, $now) === 'customer')];
        })->all();
    }

    /**
     * GMs Operations' idle time report: for each of $people, each day from
     * $from to $to that held working time for them (Setting::workingPeriodsBetween(),
     * their own hours, company holidays off), grouped by $by (IDLE_GROUPINGS):
     *
     * - working: their working seconds, none on a day the approved sheet has
     *   them on leave, less a half day's time off (Attendance::book());
     * - active: the part of it they had a part started at GMs Operations'
     *   step (their gm_assistant rfq_steps stretches, worked_by them);
     * - idle: working less active, with its share of working and the longest
     *   idle stretch (working seconds between two parts, across lunch);
     * - idle_waiting: the part of idle when a part was waiting for GMs
     *   Operations, not yet started by anyone (gmOperationsWaiting()), with
     *   its share of working; waiting_working is all the working time parts
     *   waited, busy or not, and a day's waiting_windows are those stretches
     *   (joined), each with how much of it they were busy and on what;
     * - waited / waited_rfqs: the parts that waited while they were idle,
     *   with that idle time, and how many RFQs those are;
     * - submitted: their stretches they ended by submitting (ended_by_role);
     * - alerts: the idle alerts sent about them (GmAssistantIdle), once each.
     *
     * Today counts up to now. With each person's figures across the range,
     * the total, each day's stretches, worked and idle, in order (an idle
     * one with the parts waiting in it), and waited: each part that waited
     * while a person was idle, one line per person, with when it reached the
     * step, when it left (null while still waiting) and their idle seconds.
     * days holds each person's days (by user id), each with its working
     * periods, counted_until (today: now) and entries, for the "how it's
     * worked out" popup (PerformanceReportController::gmOperationsIdleBreakdown()).
     *
     * @param  Collection<int, User>  $people
     * @return array{rows: Collection<int, array<string, mixed>>, people: Collection<int, array<string, mixed>>, total: array<string, mixed>, timelines: Collection<int, array<string, mixed>>, waited: Collection<int, array<string, mixed>>, days: Collection<int, Collection<int, array<string, mixed>>>}
     */
    public function gmOperationsIdleTime(Collection $people, string $from, string $to, string $by = 'day'): array
    {
        $ids = $people->pluck('id')->all();
        $zone = Setting::timezone();
        $appZone = config('app.timezone');
        $now = CarbonImmutable::now($zone);
        $book = Attendance::book($ids);
        [$rangeStart] = $this->dayBounds($from);
        [, $rangeEnd] = $this->dayBounds($to);

        $stretches = RfqStep::query()
            ->with('rfq')
            ->where('step', 'gm_assistant')
            ->whereIn('worked_by', $ids)
            ->where('started_at', '<=', $rangeEnd->setTimezone($appZone))
            ->where(fn ($open) => $open->whereNull('ended_at')->orWhere('ended_at', '>=', $rangeStart->setTimezone($appZone)))
            ->orderBy('started_at')
            ->get()
            ->groupBy('worked_by');

        $waitingParts = $this->gmOperationsWaitingParts($rangeStart, $rangeEnd, $now);
        $waiting = $this->gmOperationsWaiting($waitingParts);
        $waitedRfqs = Rfq::query()->whereIn('id', $waitingParts->pluck('rfq_id')->unique())->get()->keyBy('id');
        $waitingParts = $waitingParts->map(fn (array $part) => $part + [
            'key' => $part['rfq_id'].'|'.$part['part_number'],
            'rfq' => $waitedRfqs->get($part['rfq_id']),
            'label' => $waitedRfqs->has($part['rfq_id']) ? $waitedRfqs[$part['rfq_id']]->partNumberLabel($part['part_number']) : 'An RFQ since removed',
        ]);

        // One alert goes to several people: count it once, by whom and when.
        $alerts = DatabaseNotification::query()
            ->where('type', GmAssistantIdle::class)
            ->whereBetween('created_at', [$rangeStart->setTimezone($appZone), $rangeEnd->setTimezone($appZone)])
            ->get(['data', 'created_at'])
            ->map(fn (DatabaseNotification $alert) => ['user_id' => (int) ($alert->data['gm_assistant_user_id'] ?? 0), 'at' => CarbonImmutable::instance($alert->created_at)])
            ->unique(fn (array $alert) => $alert['user_id'].'|'.$alert['at']->format('Y-m-d H:i'))
            ->groupBy('user_id');

        $rows = collect();
        $summaries = collect();
        $timelines = collect();
        $days = collect();

        foreach ($people as $person) {
            $theirStretches = $stretches->get($person->id, collect());
            $theirAlerts = $alerts->get($person->id, collect());
            $daily = collect();

            foreach (self::daysBetween($from, $to) as $day) {
                $figures = $this->idleDay($person, $day, $theirStretches, $theirAlerts, $book, $now, $waiting, $waitingParts);

                if ($figures !== null) {
                    $daily->push($figures);
                }
            }

            foreach ($daily->groupBy(fn (array $figures) => match ($by) {
                'week' => CarbonImmutable::parse($figures['date'])->startOfWeek()->toDateString(),
                'month' => substr($figures['date'], 0, 7),
                default => $figures['date'],
            }) as $key => $group) {
                $rows->push(['user' => $person, 'key' => (string) $key, 'from' => $group->first()['date'], 'to' => $group->last()['date']] + $this->idleTotals($group));
            }

            if ($from === $to && $daily->isNotEmpty()) {
                $timelines->push(['user' => $person] + $daily->first());
            }

            $days->put($person->id, $daily);
            $summaries->push(['user' => $person] + $this->idleTotals($daily));
        }

        $partsByKey = $waitingParts->keyBy('key');
        $waited = $summaries
            ->flatMap(fn (array $summary) => collect($summary['waited'])->map(fn (int $seconds, string $key) => [
                'user' => $summary['user'],
                'rfq_id' => $partsByKey[$key]['rfq_id'],
                'rfq' => $partsByKey[$key]['rfq'],
                'part' => $partsByKey[$key]['part_number'],
                'label' => $partsByKey[$key]['label'],
                'reached' => CarbonImmutable::createFromTimestamp($partsByKey[$key]['reached'], $zone),
                'left' => $partsByKey[$key]['left'] !== null ? CarbonImmutable::createFromTimestamp($partsByKey[$key]['left'], $zone) : null,
                'seconds' => $seconds,
            ])->values())
            ->sortBy([['reached', 'asc'], ['label', 'asc']])
            ->values();

        return [
            'rows' => $rows,
            'people' => $summaries,
            'total' => $this->idleTotals($summaries),
            'timelines' => $timelines,
            'waited' => $waited,
            'days' => $days,
        ];
    }

    /**
     * How one part's "Idle while it waited" on $person's idle time report,
     * from $from to $to, is worked out, or null if it didn't wait at GMs
     * Operations' step then. Its wait (gmOperationsWaitingParts(): when and
     * why it reached the step and stopped waiting, and who started it) in
     * order, as segments: idle (their working time with nothing started),
     * busy (working time they had another part started, with which) and off
     * (outside their working hours), with outside (before or after these
     * dates) at either end. waiting is the working time it waited, busy the
     * part of it they were working, and idle the rest: the report's figure.
     *
     * @return array<string, mixed>|null
     */
    public function gmOperationsWaitedPart(User $person, string $from, string $to, int $rfqId, int $partNumber): ?array
    {
        $zone = Setting::timezone();
        $now = CarbonImmutable::now($zone);
        [$rangeStart] = $this->dayBounds($from);
        [, $rangeEnd] = $this->dayBounds($to);
        $wait = $this->gmOperationsWaitingParts($rangeStart, $rangeEnd, $now)
            ->first(fn (array $part) => $part['rfq_id'] === $rfqId && $part['part_number'] === $partNumber);

        if ($wait === null) {
            return null;
        }

        $moment = fn (int $at) => CarbonImmutable::createFromTimestamp($at, $zone);
        $report = $this->gmOperationsIdleTime(collect([$person]), $moment($wait['from'])->toDateString(), $moment($wait['to'])->toDateString());
        // A day's last second (dayBounds()) reads as the midnight it is.
        $moment = fn (int $at) => $moment($at)->format('H:i:s') === '23:59:59' ? $moment($at + 1) : $moment($at);
        $days = $report['days']->get($person->id, collect());
        $periods = $days->flatMap(fn (array $day) => collect($day['periods'])->map(fn (array $period) => [$period['from']->getTimestamp(), $period['to']->getTimestamp()]))->all();
        $stretches = $days->flatMap(fn (array $day) => $day['entries']->where('kind', 'active')->map(fn (array $entry) => [
            $entry['from']->getTimestamp(), $entry['to']->getTimestamp(), ['rfq' => $entry['rfq'], 'part' => $entry['part'], 'label' => $entry['label']],
        ]))->values();

        // Cut the wait wherever working hours or their stretches start or end, and say what each piece was.
        $cuts = collect([$wait['from'], $wait['to']])
            ->merge(collect($periods)->flatten())
            ->merge($stretches->flatMap(fn (array $stretch) => [$stretch[0], $stretch[1]]))
            ->filter(fn (int $at) => $at >= $wait['from'] && $at <= $wait['to'])
            ->unique()
            ->sort()
            ->values();
        $segments = [];

        foreach ($cuts->sliding(2) as $pair) {
            [$pieceFrom, $pieceTo] = $pair->values()->all();
            $working = collect($periods)->contains(fn (array $period) => $period[0] <= $pieceFrom && $pieceTo <= $period[1]);
            $workedOn = $working ? $stretches->filter(fn (array $stretch) => $stretch[0] <= $pieceFrom && $pieceTo <= $stretch[1])->map(fn (array $stretch) => $stretch[2])->unique('label')->values() : collect();
            $kind = ! $working ? 'off' : ($workedOn->isNotEmpty() ? 'busy' : 'idle');
            $last = count($segments) - 1;

            if ($last >= 0 && $segments[$last]['kind'] === $kind && $segments[$last]['to'] === $pieceFrom && $segments[$last]['worked_on']->pluck('label')->all() === $workedOn->pluck('label')->all()) {
                $segments[$last]['to'] = $pieceTo;
            } else {
                $segments[] = ['kind' => $kind, 'from' => $pieceFrom, 'to' => $pieceTo, 'worked_on' => $workedOn];
            }
        }

        $left = $wait['left'] ?? $now->getTimestamp();
        $segments = collect([
            ...($wait['reached'] < $wait['from'] ? [['kind' => 'outside', 'from' => $wait['reached'], 'to' => $wait['from'], 'worked_on' => collect()]] : []),
            ...$segments,
            ...($left > $wait['to'] ? [['kind' => 'outside', 'from' => $wait['to'], 'to' => $left, 'worked_on' => collect()]] : []),
        ])->map(fn (array $segment) => ['from' => $moment($segment['from']), 'to' => $moment($segment['to']), 'seconds' => $segment['to'] - $segment['from']] + $segment);
        $line = $report['waited']->first(fn (array $waited) => $waited['rfq_id'] === $rfqId && $waited['part'] === $partNumber);
        $rfq = $line['rfq'] ?? Rfq::query()->find($rfqId);

        return [
            'rfq' => $rfq,
            'part' => $partNumber,
            'label' => $rfq?->partNumberLabel($partNumber) ?? 'An RFQ since removed',
            'reached' => $moment($wait['reached']),
            'reached_because' => $wait['reached_because'],
            'left' => $wait['left'] !== null ? $moment($wait['left']) : null,
            'left_because' => $wait['left_because'],
            'started_by' => $wait['started_by'] !== null ? User::query()->find($wait['started_by']) : null,
            'stopped_as' => $wait['stopped_as'],
            'counted_from' => $moment($wait['from']),
            'counted_to' => $moment($wait['to']),
            'segments' => $segments,
            'waiting' => (int) $segments->whereIn('kind', ['idle', 'busy'])->sum('seconds'),
            'busy' => (int) $segments->where('kind', 'busy')->sum('seconds'),
            'idle' => (int) $segments->where('kind', 'idle')->sum('seconds'),
        ];
    }

    /**
     * One day of $person's idle time report (gmOperationsIdleTime()), or null
     * if the day held no working time for them.
     *
     * @param  Collection<int, RfqStep>  $stretches  theirs at GMs Operations' step
     * @param  Collection<int, array{user_id: int, at: CarbonImmutable}>  $alerts  theirs
     * @param  array<int, array<string, string>>  $book  Attendance::book()
     * @param  array<int, array{0: int, 1: int}>  $waiting  gmOperationsWaiting()
     * @param  Collection<int, array<string, mixed>>  $waitingParts  gmOperationsWaitingParts(), with key and label
     * @return array<string, mixed>|null
     */
    private function idleDay(User $person, string $day, Collection $stretches, Collection $alerts, array $book, CarbonImmutable $now, array $waiting = [], ?Collection $waitingParts = null): ?array
    {
        [$start, $dayEnd] = $this->dayBounds($day);
        $end = min($dayEnd, $now);
        $scheduled = $end > $start ? Setting::workingPeriodsBetween($start, $end, $person->id) : [];

        if ($scheduled === []) {
            return null;
        }

        $status = Attendance::statusIn($book, $person->id, $day);
        $onLeave = $status === Attendance::ABSENT;
        $timeOff = Attendance::timeOffOf($status);
        $periods = $onLeave ? [] : $this->withoutTimeOff($scheduled, $timeOff, $start);

        $worked = $stretches
            ->map(fn (RfqStep $stretch) => [
                max($stretch->started_at->getTimestamp(), $start->getTimestamp()),
                min(($stretch->ended_at ?? $now)->getTimestamp(), $end->getTimestamp()),
                $stretch,
            ])
            ->filter(fn (array $stretch) => $stretch[0] < $stretch[1])
            ->values();
        $busy = $this->mergedIntervals($worked->map(fn (array $stretch) => [$stretch[0], $stretch[1]])->all());

        $working = $this->overlapSeconds($periods, $start->getTimestamp(), $end->getTimestamp());
        $active = (int) collect($busy)->sum(fn (array $interval) => $this->overlapSeconds($periods, $interval[0], $interval[1]));
        $idleWhileWaiting = $this->withoutIntervals($waiting, $busy);
        $idleWaiting = (int) collect($idleWhileWaiting)->sum(fn (array $interval) => $this->overlapSeconds($periods, max($interval[0], $start->getTimestamp()), min($interval[1], $end->getTimestamp())));

        // Each part that waited while they were idle, and for how much of their working time.
        $theDaysParts = ($waitingParts ?? collect())->filter(fn (array $part) => $part['from'] < $end->getTimestamp() && $part['to'] > $start->getTimestamp());
        $waited = $theDaysParts
            ->mapWithKeys(fn (array $part) => [$part['key'] => (int) collect($this->withoutIntervals([[max($part['from'], $start->getTimestamp()), min($part['to'], $end->getTimestamp())]], $busy))
                ->sum(fn (array $interval) => $this->overlapSeconds($periods, $interval[0], $interval[1]))])
            ->filter()
            ->all();

        // When at least one part waited, in their working hours, and how much of that they had a part started.
        $waitingWindows = collect($waiting)
            ->map(fn (array $interval) => $this->piecesWithin($periods, max($interval[0], $start->getTimestamp()), min($interval[1], $end->getTimestamp())))
            ->filter()
            ->map(function (array $pieces) use ($busy, $worked, $theDaysParts): array {
                $overlaps = fn (int $from, int $to) => collect($pieces)->sum(fn (array $piece) => max(0, min($to, $piece[1]) - max($from, $piece[0]))) > 0;
                $windowWorking = (int) collect($pieces)->sum(fn (array $piece) => $piece[1] - $piece[0]);
                $windowBusy = (int) collect($pieces)->sum(fn (array $piece) => $this->overlapSeconds($busy, $piece[0], $piece[1]));

                return [
                    'from' => CarbonImmutable::createFromTimestamp($pieces[0][0], Setting::timezone()),
                    'to' => CarbonImmutable::createFromTimestamp(end($pieces)[1], Setting::timezone()),
                    'working' => $windowWorking,
                    'busy' => $windowBusy,
                    'idle' => $windowWorking - $windowBusy,
                    'parts' => $theDaysParts->filter(fn (array $part) => $overlaps($part['from'], $part['to']))
                        ->map(fn (array $part) => ['rfq' => $part['rfq'], 'part' => $part['part_number'], 'label' => $part['label']])
                        ->values(),
                    'worked_on' => $worked->filter(fn (array $stretch) => $overlaps($stretch[0], $stretch[1]))
                        ->map(fn (array $stretch) => ['rfq' => $stretch[2]->rfq, 'part' => $stretch[2]->part_number, 'label' => $stretch[2]->rfq !== null ? $stretch[2]->rfq->partNumberLabel($stretch[2]->part_number) : 'An RFQ since removed'])
                        ->unique('label')
                        ->values(),
                ];
            })
            ->values();

        // Idle stretches: the gaps between parts within the working day, as working time.
        $gaps = [];

        if ($periods !== []) {
            $cursor = $periods[0][0];

            foreach ([...$busy, [end($periods)[1], end($periods)[1]]] as [$busyFrom, $busyTo]) {
                if ($busyFrom > $cursor && ($seconds = $this->overlapSeconds($periods, $cursor, $busyFrom)) > 0) {
                    $gapTo = min($busyFrom, end($periods)[1]);
                    $gaps[] = ['kind' => 'idle', 'from' => $cursor, 'to' => $gapTo, 'seconds' => $seconds,
                        'waiting' => (int) collect($idleWhileWaiting)->sum(fn (array $interval) => $this->overlapSeconds($periods, max($interval[0], $cursor), min($interval[1], $gapTo))),
                        'parts' => $theDaysParts->filter(fn (array $part) => $this->overlapSeconds($periods, max($part['from'], $cursor), min($part['to'], $gapTo)) > 0)
                            ->map(fn (array $part) => ['rfq' => $part['rfq'], 'part' => $part['part_number'], 'label' => $part['label']])
                            ->values()];
                }

                $cursor = max($cursor, $busyTo);
            }
        }

        $entries = collect($gaps)
            ->merge($worked->map(fn (array $stretch) => [
                'kind' => 'active',
                'from' => $stretch[0],
                'to' => $stretch[1],
                'seconds' => $this->overlapSeconds($periods, $stretch[0], $stretch[1]),
                'label' => $stretch[2]->rfq !== null ? $stretch[2]->rfq->partNumberLabel($stretch[2]->part_number) : 'An RFQ since removed',
                'rfq' => $stretch[2]->rfq,
                'part' => $stretch[2]->part_number,
                'submitted' => $stretch[2]->ended_by_role && $stretch[2]->ended_at !== null && $stretch[2]->ended_at->getTimestamp() <= $end->getTimestamp(),
            ]))
            ->sortBy('from')
            ->map(fn (array $entry) => ['from' => CarbonImmutable::createFromTimestamp($entry['from'], Setting::timezone()), 'to' => CarbonImmutable::createFromTimestamp($entry['to'], Setting::timezone())] + $entry)
            ->values();

        return [
            'date' => $day,
            'working' => $working,
            'active' => $active,
            'idle' => $working - $active,
            'idle_waiting' => $idleWaiting,
            'waiting_working' => (int) $waitingWindows->sum('working'),
            'waiting_windows' => $waitingWindows,
            'waited' => $waited,
            'longest' => (int) collect($gaps)->max('seconds'),
            'submitted' => $stretches->filter(fn (RfqStep $stretch) => $stretch->ended_by_role && $stretch->ended_at !== null
                && $stretch->ended_at->between($start, $end))->count(),
            'alerts' => $alerts->filter(fn (array $alert) => $alert['at']->between($start, $end))->count(),
            'days' => 1,
            'leave_days' => $onLeave ? 1 : 0,
            'unmarked_days' => $status === Attendance::UNMARKED ? 1 : 0,
            'time_off' => $timeOff !== null ? Attendance::timeOffLabelOf($status) : null,
            'periods' => collect($periods)->map(fn (array $period) => [
                'from' => CarbonImmutable::createFromTimestamp($period[0], Setting::timezone()),
                'to' => CarbonImmutable::createFromTimestamp($period[1], Setting::timezone()),
                'seconds' => $period[1] - $period[0],
            ])->all(),
            'counted_until' => $end < $dayEnd ? $end->setTimezone(Setting::timezone()) : null,
            'entries' => $entries,
        ];
    }

    /**
     * The idle time report's figures added up over $rows — idle's share of
     * the working time, and idle with work waiting's (2 places, null with
     * none), the longest idle stretch of them all, and the parts that
     * waited while they were idle (waited: "rfq_id|part" => idle seconds)
     * with how many RFQs those are (waited_rfqs).
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return array{working: int, active: int, idle: int, rate: ?float, idle_waiting: int, waiting_rate: ?float, waiting_working: int, waited: array<string, int>, waited_rfqs: int, longest: int, submitted: int, alerts: int, days: int, leave_days: int, unmarked_days: int}
     */
    private function idleTotals(Collection $rows): array
    {
        $working = (int) $rows->sum('working');
        $idle = (int) $rows->sum('idle');
        $idleWaiting = (int) $rows->sum('idle_waiting');
        $waited = [];

        foreach ($rows as $row) {
            foreach ($row['waited'] as $key => $seconds) {
                $waited[$key] = ($waited[$key] ?? 0) + $seconds;
            }
        }

        return [
            'working' => $working,
            'active' => (int) $rows->sum('active'),
            'idle' => $idle,
            'rate' => $working > 0 ? round($idle / $working * 100, 2) : null,
            'idle_waiting' => $idleWaiting,
            'waiting_rate' => $working > 0 ? round($idleWaiting / $working * 100, 2) : null,
            'waiting_working' => (int) $rows->sum('waiting_working'),
            'waited' => $waited,
            'waited_rfqs' => collect(array_keys($waited))->map(fn (string $key) => strtok($key, '|'))->unique()->count(),
            'longest' => (int) $rows->max('longest'),
            'submitted' => (int) $rows->sum('submitted'),
            'alerts' => (int) $rows->sum('alerts'),
            'days' => (int) $rows->sum('days'),
            'leave_days' => (int) $rows->sum('leave_days'),
            'unmarked_days' => (int) $rows->sum('unmarked_days'),
        ];
    }

    /**
     * When, from $from to $to, at least one part was waiting for GMs
     * Operations with nobody started on it — as Unix timestamp intervals,
     * joined (gmOperationsWaitingParts(), merged).
     *
     * @param  Collection<int, array<string, mixed>>  $parts  gmOperationsWaitingParts()
     * @return array<int, array{0: int, 1: int}>
     */
    private function gmOperationsWaiting(Collection $parts): array
    {
        return $this->mergedIntervals($parts->map(fn (array $part) => [$part['from'], $part['to']])->all());
    }

    /**
     * Each part that was waiting for GMs Operations with nobody started on
     * it, from $from to $to, with when (Unix timestamps, cut to the dates and
     * now). Past waiting isn't logged, so it's rebuilt from each part's own
     * columns: it waited from when it reached the step (the Head of Business
     * Development's approval, or a later resume or return before it was
     * started, as Rfq::gmAssistantWaitingSince() reads it) to its first
     * Start (its first gm_assistant stretch, or gm_assistant_started_at),
     * else its Submit, else being stopped (the part's or the RFQ's status
     * change), else now. Only each part's latest round is known: an earlier
     * round's wait, before a return, is lost. reached and left are uncut;
     * left is null while it's still waiting. reached_because is approved,
     * resumed or returned; left_because is started (by started_by, a user
     * id, when a stretch says who), submitted, stopped (stopped_as: the
     * part's or the RFQ's status) or waiting.
     *
     * @return Collection<int, array{rfq_id: int, part_number: int, from: int, to: int, reached: int, left: ?int, reached_because: string, left_because: string, started_by: ?int, stopped_as: ?string}>
     */
    private function gmOperationsWaitingParts(CarbonImmutable $from, CarbonImmutable $to, CarbonImmutable $now): Collection
    {
        $appZone = config('app.timezone');
        $parts = DB::table('rfq_user')
            ->join('rfqs', 'rfqs.id', '=', 'rfq_user.rfq_id')
            ->whereNotNull('rfq_user.head_of_bd_approved_at')
            ->where('rfq_user.head_of_bd_approved_at', '<=', $to->setTimezone($appZone))
            ->get([
                'rfq_user.rfq_id', 'rfq_user.part_number', 'rfq_user.status as part_status', 'rfq_user.status_changed_at as part_status_changed_at',
                'rfq_user.head_of_bd_approved_at', 'rfq_user.gm_assistant_started_at', 'rfq_user.gm_assistant_completed_at',
                'rfqs.status as rfq_status', 'rfqs.status_changed_at as rfq_status_changed_at', 'rfqs.rejected_at',
            ]);

        if ($parts->isEmpty()) {
            return collect();
        }

        $starts = RfqStep::query()
            ->where('step', 'gm_assistant')
            ->whereIn('rfq_id', $parts->pluck('rfq_id')->unique())
            ->get(['rfq_id', 'part_number', 'started_at', 'worked_by'])
            ->groupBy(fn (RfqStep $stretch) => $stretch->rfq_id.'|'.$stretch->part_number);
        $at = fn (?string $time) => $time !== null ? CarbonImmutable::parse($time, $appZone)->getTimestamp() : null;
        $waits = collect();

        foreach ($parts as $part) {
            $arrived = $at($part->head_of_bd_approved_at);
            $start = collect([
                ...$starts->get($part->rfq_id.'|'.$part->part_number, collect())->map(fn (RfqStep $stretch) => ['at' => $stretch->started_at->getTimestamp(), 'by' => $stretch->worked_by]),
                ['at' => $at($part->gm_assistant_started_at), 'by' => null],
            ])->filter(fn (array $start) => $start['at'] !== null && $start['at'] >= $arrived)->sortBy([['at', 'asc'], [fn (array $one, array $other) => ($one['by'] === null) <=> ($other['by'] === null)]])->first();
            $firstStart = $start['at'] ?? null;

            $stillWaiting = $firstStart === null && $part->gm_assistant_completed_at === null
                && $part->part_status === null && $part->rfq_status === 'Pending';
            $left = $firstStart ?? $at($part->gm_assistant_completed_at) ?? match (true) {
                $part->part_status !== null => $at($part->part_status_changed_at),
                $part->rfq_status !== 'Pending' => $at($part->rfq_status_changed_at),
                default => $now->getTimestamp(),
            };

            if ($left === null) {
                continue;
            }

            // Waiting again from a later resume or return, if it came before it left.
            $arrivals = collect(['approved' => $arrived, 'resumed' => $at($part->part_status === null ? $part->part_status_changed_at : null), 'returned' => $at($part->rejected_at)])
                ->filter(fn (?int $time) => $time !== null && $time < $left)
                ->sortDesc();
            $reached = $arrivals->keys()->first() ?? 'approved';
            $arrived = $arrivals->first() ?? $left;
            $waitFrom = max($arrived, $from->getTimestamp());
            $waitTo = min($left, $to->getTimestamp(), $now->getTimestamp());

            if ($waitFrom < $waitTo) {
                $waits->push(['rfq_id' => (int) $part->rfq_id, 'part_number' => (int) $part->part_number, 'from' => $waitFrom, 'to' => $waitTo,
                    'reached' => $arrived, 'left' => $stillWaiting ? null : $left,
                    'reached_because' => $reached,
                    'left_because' => match (true) {
                        $stillWaiting => 'waiting',
                        $firstStart !== null => 'started',
                        $part->gm_assistant_completed_at !== null => 'submitted',
                        default => 'stopped',
                    },
                    'started_by' => $start['by'] ?? null,
                    'stopped_as' => $firstStart === null && ! $stillWaiting && $part->gm_assistant_completed_at === null ? ($part->part_status ?? $part->rfq_status) : null]);
            }
        }

        return $waits;
    }

    /**
     * $intervals (Unix timestamps, joined) less every one of $remove (joined).
     *
     * @param  array<int, array{0: int, 1: int}>  $intervals
     * @param  array<int, array{0: int, 1: int}>  $remove
     * @return array<int, array{0: int, 1: int}>
     */
    private function withoutIntervals(array $intervals, array $remove): array
    {
        $left = [];

        foreach ($intervals as [$intervalStart, $intervalEnd]) {
            $cursor = $intervalStart;

            foreach ($remove as [$removeStart, $removeEnd]) {
                if ($removeEnd <= $cursor || $removeStart >= $intervalEnd) {
                    continue;
                }

                if ($removeStart > $cursor) {
                    $left[] = [$cursor, $removeStart];
                }

                $cursor = max($cursor, $removeEnd);
            }

            if ($cursor < $intervalEnd) {
                $left[] = [$cursor, $intervalEnd];
            }
        }

        return $left;
    }

    /**
     * $periods (Unix timestamps) less a half day's $off ("HH:MM" to "HH:MM"
     * on $day's date, in the working hours' time zone).
     *
     * @param  array<int, array{0: int, 1: int}>  $periods
     * @param  array{start: string, end: string}|null  $off
     * @return array<int, array{0: int, 1: int}>
     */
    private function withoutTimeOff(array $periods, ?array $off, CarbonImmutable $day): array
    {
        if ($off === null) {
            return $periods;
        }

        $offStart = $day->setTimeFromTimeString($off['start'])->getTimestamp();
        $offEnd = $day->setTimeFromTimeString($off['end'])->getTimestamp();
        $left = [];

        foreach ($periods as [$periodStart, $periodEnd]) {
            foreach ([[$periodStart, min($periodEnd, $offStart)], [max($periodStart, $offEnd), $periodEnd]] as [$pieceStart, $pieceEnd]) {
                if ($pieceStart < $pieceEnd) {
                    $left[] = [$pieceStart, $pieceEnd];
                }
            }
        }

        return $left;
    }

    /**
     * $intervals (Unix timestamps) joined where they meet or overlap,
     * earliest first.
     *
     * @param  array<int, array{0: int, 1: int}>  $intervals
     * @return array<int, array{0: int, 1: int}>
     */
    private function mergedIntervals(array $intervals): array
    {
        usort($intervals, fn (array $one, array $other) => $one[0] <=> $other[0]);
        $merged = [];

        foreach ($intervals as [$intervalStart, $intervalEnd]) {
            $last = count($merged) - 1;

            if ($last >= 0 && $intervalStart <= $merged[$last][1]) {
                $merged[$last][1] = max($merged[$last][1], $intervalEnd);
            } else {
                $merged[] = [$intervalStart, $intervalEnd];
            }
        }

        return $merged;
    }

    /**
     * The pieces of $periods (Unix timestamps) that fall from $from to $to.
     *
     * @param  array<int, array{0: int, 1: int}>  $periods
     * @return array<int, array{0: int, 1: int}>
     */
    private function piecesWithin(array $periods, int $from, int $to): array
    {
        return collect($periods)
            ->map(fn (array $period) => [max($from, $period[0]), min($to, $period[1])])
            ->filter(fn (array $piece) => $piece[0] < $piece[1])
            ->values()
            ->all();
    }

    /**
     * How many seconds of $periods (Unix timestamps) fall from $from to $to.
     *
     * @param  array<int, array{0: int, 1: int}>  $periods
     */
    private function overlapSeconds(array $periods, int $from, int $to): int
    {
        return (int) collect($periods)->sum(fn (array $period) => max(0, min($to, $period[1]) - max($from, $period[0])));
    }

    /**
     * Orders a person report's rows: by name then date, by date then name,
     * or by their RFQ or item count ($counts: the keys they're read from),
     * then name and date. Ascending, or descending with $descending.
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     * @param  array{rfqs: string, items: string}  $counts
     * @return Collection<int, array<string, mixed>>
     */
    public static function sort(Collection $rows, string $sort, bool $descending, array $counts): Collection
    {
        $byName = fn (array $row) => mb_strtolower($row['user']->name);
        $byDate = fn (array $row) => $row['date'] ?? '';

        $keys = match ($sort) {
            'date' => [$byDate, $byName],
            'rfqs' => [fn (array $row) => $row[$counts['rfqs']], $byName, $byDate],
            'items' => [fn (array $row) => $row[$counts['items']], $byName, $byDate],
            default => [$byName, $byDate],
        };

        return $rows->sort(function (array $one, array $other) use ($keys, $descending): int {
            foreach ($keys as $index => $key) {
                $order = $key($one) <=> $key($other);

                if ($order !== 0) {
                    // Only the chosen order turns round; the tie-breakers stay as they are.
                    return $descending && $index === 0 ? -$order : $order;
                }
            }

            return 0;
        })->values();
    }

    /**
     * Every part the query leaves, with its RFQ's items, its times as dates.
     *
     * @param  callable(Builder): mixed  $scope
     * @return Collection<int, object>
     */
    private function parts(callable $scope): Collection
    {
        $query = DB::table('rfq_user')
            ->join('rfqs', 'rfqs.id', '=', 'rfq_user.rfq_id')
            ->select([
                'rfq_user.rfq_id', 'rfq_user.part_number', 'rfq_user.user_id', 'rfq_user.created_at as assigned_at',
                'rfq_user.finalized_at', 'rfq_user.finalized_by',
                'rfq_user.data_entry_completed_at', 'rfq_user.data_entry_completed_by', 'rfq_user.data_entry_entries',
                'rfqs.number_of_items as items',
            ]);
        $scope($query);

        return $query->get()->map(function (object $part) {
            foreach (['assigned_at', 'finalized_at', 'data_entry_completed_at'] as $column) {
                $part->{$column} = $part->{$column} !== null ? CarbonImmutable::parse($part->{$column}, config('app.timezone')) : null;
            }
            $part->part_number = (int) $part->part_number;

            return $part;
        });
    }

    /**
     * When each of $ids first had each part — their first stretch at
     * Sourcing's steps on it — keyed "rfq|part|user", for the parts given
     * and any they had before it was given to someone else. A part they hold
     * without a stretch yet counts from when it was assigned.
     *
     * @param  array<int, int>  $ids
     * @param  Collection<int, object>  $parts
     * @return Collection<string, array{rfq_id: int, part: int, user_id: int, at: CarbonImmutable}>
     */
    private function receipts(array $ids, Collection $parts): Collection
    {
        $receipts = DB::table('rfq_steps')
            ->whereIn('step', RfqStep::ROLE_STEPS['Sourcing'])
            ->whereIn('assignee_id', $ids)
            ->groupBy('rfq_id', 'part_number', 'assignee_id')
            ->selectRaw('rfq_id, part_number, assignee_id, min(started_at) as received_at')
            ->get()
            ->mapWithKeys(fn (object $step) => ["{$step->rfq_id}|{$step->part_number}|{$step->assignee_id}" => [
                'rfq_id' => (int) $step->rfq_id,
                'part' => (int) $step->part_number,
                'user_id' => (int) $step->assignee_id,
                'at' => CarbonImmutable::parse($step->received_at, config('app.timezone')),
            ]]);

        foreach ($parts->whereIn('user_id', $ids) as $part) {
            $receipts->put("{$part->rfq_id}|{$part->part_number}|{$part->user_id}", $receipts->get("{$part->rfq_id}|{$part->part_number}|{$part->user_id}") ?? [
                'rfq_id' => (int) $part->rfq_id,
                'part' => $part->part_number,
                'user_id' => (int) $part->user_id,
                'at' => $part->assigned_at,
            ]);
        }

        return $receipts;
    }

    /**
     * Each RFQ's holds, cancellations and restarts, oldest first, from its
     * thread: when, which part (null: the whole RFQ), and what it left it —
     * 'hold', 'customer' (a hold waiting for the customer's clarification),
     * 'cancelled' or 'running'.
     *
     * @param  array<int, int>  $rfqIds
     * @return array<int, array<int, array{at: CarbonImmutable, part: ?int, state: string}>>
     */
    private function stopEvents(array $rfqIds): array
    {
        $events = [];

        DB::table('rfq_comments')
            ->whereIn('rfq_id', $rfqIds)
            ->whereIn('action', self::STOP_ACTIONS)
            ->orderBy('created_at')
            ->orderBy('id')
            ->get(['rfq_id', 'action', 'meta', 'created_at'])
            ->each(function (object $comment) use (&$events) {
                $meta = json_decode((string) $comment->meta, true) ?: [];

                $events[$comment->rfq_id][] = [
                    'at' => CarbonImmutable::parse($comment->created_at, config('app.timezone')),
                    'part' => isset($meta['part']) ? (int) $meta['part'] : null,
                    'state' => match ($comment->action) {
                        'put_on_hold' => empty($meta['customer_clarification']) ? 'hold' : 'customer',
                        'cancelled' => 'cancelled',
                        default => 'running',
                    },
                ];
            });

        return $events;
    }

    /**
     * Where $part stood at $at by $events (stopEvents()): cancelled if it or
     * its RFQ was, else waiting for the customer if either's hold said so,
     * else on hold, else running.
     *
     * @param  array<int, array{at: CarbonImmutable, part: ?int, state: string}>  $events
     */
    private function stateAt(array $events, int $part, CarbonInterface $at): string
    {
        $whole = 'running';
        $own = 'running';

        foreach ($events as $event) {
            if ($event['at'] > $at) {
                break;
            }

            if ($event['part'] === null) {
                $whole = $event['state'];
            } elseif ($event['part'] === $part) {
                $own = $event['state'];
            }
        }

        foreach (['cancelled', 'customer', 'hold'] as $state) {
            if ($whole === $state || $own === $state) {
                return $state;
            }
        }

        return 'running';
    }

    /**
     * The items of the RFQs given, each once.
     *
     * @param  Collection<int, int>  $rfqIds
     * @param  Collection<int, int|null>  $items  RFQ id => its items
     */
    private function itemsOf(Collection $rfqIds, Collection $items): int
    {
        return (int) $rfqIds->unique()->sum(fn (int $id) => (int) ($items[$id] ?? 0));
    }

    /**
     * The start and end of $day ("Y-m-d") in the working hours' time zone.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function dayBounds(string $day): array
    {
        $start = CarbonImmutable::parse($day, Setting::timezone())->startOfDay();

        return [$start, $start->endOfDay()];
    }

    /**
     * Whether $day is one of $person's working days (Setting::weekOn()) that
     * they weren't on leave (isOnLeave()).
     */
    private function isWorkingDay(string $day, User $person): bool
    {
        return $this->isInWorkingWeek($day, $person) && ! $this->isOnLeave($day, $person);
    }

    /**
     * Whether $day ("Y-m-d") is a working day of $person's week
     * (Setting::weekOn()), leave aside.
     */
    private function isInWorkingWeek(string $day, User $person): bool
    {
        return (bool) (Setting::weekOn($day, $person->id)[strtolower(CarbonImmutable::parse($day)->format('l'))]['working'] ?? false);
    }

    /**
     * Whether $person was on a full-day leave on $day ("Y-m-d"), as HR
     * Executive approved it (Attendance::book()/statusIn()). A day on leave
     * isn't one of their working days. A half day still is; a sheet awaiting
     * approval, or returned, doesn't count yet.
     */
    private function isOnLeave(string $day, User $person): bool
    {
        $this->attendanceBooks[$person->id] ??= Attendance::book([$person->id]);

        return Attendance::statusIn($this->attendanceBooks[$person->id], $person->id, $day) === Attendance::ABSENT;
    }
}
