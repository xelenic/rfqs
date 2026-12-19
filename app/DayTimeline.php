<?php

namespace App;

use App\Models\Rfq;
use App\Models\RfqComment;
use App\Models\RfqStep;
use App\Models\Setting;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * One person's day on RFQs, as a video editor's timeline shows its clips
 * (admin/users/_day_timeline, on their page's Recent activity): a block for
 * each stretch they worked on a part (RfqStep — Sourcing, Finalize, Data
 * Entry's and GM Assistant's from Start to Pause or finish), placed by when
 * it was, and a marker for anything else they did at a moment. Since
 * 2026-12-19, at the user's request.
 *
 * A day is one in the working hours' time zone (Setting::timezone()). A
 * stretch from the day before, or still going after it, is cut at midnight.
 * Places and lengths are in hours from the day's start, so the page can zoom
 * them. Blocks that overlap (Sourcing has several parts at once) go on
 * lanes of their own; Data Entry, one part at a time, has the one.
 */
final class DayTimeline
{
    /**
     * What finishing each step did with the part.
     *
     * @var array<string, string>
     */
    private const FINISHED = [
        'sourcing' => 'Assigned to Data Entry',
        'finalize' => 'Finalized',
        'data_entry' => 'Sent to Finalize',
        'gm_assistant' => 'Submitted to General Manager',
    ];

    /**
     * The thread's actions that send a part back, or stop work on it.
     *
     * @var array<int, string>
     */
    private const SENT_BACK = ['returned_to_sourcing', 'returned_to_data_entry', 'rejected'];

    /**
     * @var array<int, string>
     */
    private const STOPPED = ['data_entry_paused', 'gm_assistant_paused', 'put_on_hold', 'cancelled', 'reassigned', ...self::SENT_BACK];

    /**
     * How far apart, in seconds, a stretch's end and the thread's record of
     * what ended it can be: both are written in the one request.
     */
    private const SAME_MOMENT = 10;

    /**
     * $user's $day ("Y-m-d"): its blocks by lane, its markers, the two
     * together in order (entries), their working periods that day, where now
     * is (null on any other day), and it all in numbers — the RFQs worked on
     * and the working time on them, time on two at once counted once.
     *
     * @return array{day: string, start: CarbonImmutable, hours: float, now: ?float, working: array<int, array{at: float, length: float}>, lanes: array<int, Collection<int, array<string, mixed>>>, markers: Collection<int, array<string, mixed>>, entries: Collection<int, array<string, mixed>>, rfqs: int, seconds: int, focus: float}
     */
    public static function for(User $user, string $day): array
    {
        $start = CarbonImmutable::parse($day, Setting::timezone())->startOfDay();
        $end = $start->addDay();
        $now = CarbonImmutable::now(Setting::timezone());
        $hoursTo = fn (CarbonInterface|int $at): float => (($at instanceof CarbonInterface ? $at->getTimestamp() : $at) - $start->getTimestamp()) / 3600;

        $steps = self::stepsOf($user)
            ->where('started_at', '<', self::stored($end))
            ->where(fn (Builder $open) => $open->whereNull('ended_at')->orWhere('ended_at', '>', self::stored($start)))
            ->with('rfq.assignees')
            ->orderBy('started_at')
            ->orderBy('id')
            ->get()
            ->filter(fn (RfqStep $step) => $step->rfq !== null && $step->started_at < $now);

        $comments = RfqComment::query()
            ->whereNotNull('action')
            ->whereBetween('created_at', [self::stored($start->subSeconds(self::SAME_MOMENT)), self::stored($end->addSeconds(self::SAME_MOMENT))])
            ->where(fn (Builder $relevant) => $relevant->where('user_id', $user->id)->orWhereIn('rfq_id', $steps->pluck('rfq_id')->unique()))
            ->with('rfq')
            ->orderBy('id')
            ->get()
            ->filter(fn (RfqComment $comment) => $comment->rfq !== null);

        $blocks = $steps->values()->map(function (RfqStep $step, int $index) use ($user, $start, $end, $now, $hoursTo, $comments): array {
            $from = max($start, $step->started_at->toImmutable()->setTimezone($start->timezone));
            $to = min($end, $now, $step->ended_at?->toImmutable()->setTimezone($start->timezone) ?? $now);
            $isRunning = $step->ended_at === null && $now < $end;
            $goesOn = ! $isRunning && ($step->ended_at === null || $step->ended_at > $end);

            return [
                'key' => "block-{$index}",
                'kind' => 'block',
                'rfq' => $step->rfq,
                'part' => $step->part_number,
                'name' => $step->rfq->partNumberLabel($step->part_number),
                'step' => $step->step,
                'label' => RfqStep::LABELS[$step->step] ?? $step->step,
                'from' => $from,
                'to' => $to,
                'at' => $hoursTo($from),
                'length' => $hoursTo($to) - $hoursTo($from),
                'seconds' => Setting::workingSecondsBetween($from, $to, $user->id),
                'startedBefore' => $step->started_at < $start,
                'goesOn' => $goesOn,
                'running' => $isRunning,
                ...match (true) {
                    $isRunning => ['outcome' => 'Still on it', 'detail' => null, 'tone' => 'primary'],
                    $goesOn => ['outcome' => 'Went on after this day', 'detail' => null, 'tone' => 'secondary'],
                    default => self::endingOf($step, $user, $comments),
                },
            ];
        });

        // What they did at a moment — but for what finished a block, which the block says.
        $endsABlock = fn (RfqComment $comment) => $steps->contains(fn (RfqStep $step) => $step->ended_at !== null && self::isAbout($comment, $step) && self::isSameMoment($comment, $step->ended_at));
        $markers = $comments
            ->filter(fn (RfqComment $comment) => $comment->user_id === $user->id && $comment->created_at >= $start && $comment->created_at < $end && ! $endsABlock($comment))
            ->map(fn (RfqComment $comment) => [
                'rfq' => $comment->rfq,
                'part' => isset($comment->meta['part']) ? (int) $comment->meta['part'] : null,
                'name' => $comment->meta['label'] ?? $comment->rfq->rfq_number,
                'label' => (string) $comment->actionLabel(),
                'detail' => $comment->body,
                'from' => $comment->created_at->toImmutable()->setTimezone($start->timezone),
                'icon' => $comment->actionIcon(),
                'tone' => $comment->actionTone(),
            ])
            ->concat(Rfq::query()
                ->where('created_by', $user->id)
                ->where('created_at', '>=', self::stored($start))
                ->where('created_at', '<', self::stored($end))
                ->get()
                ->map(fn (Rfq $rfq) => [
                    'rfq' => $rfq,
                    'part' => null,
                    'name' => $rfq->rfq_number,
                    'label' => 'Created',
                    'detail' => null,
                    'from' => $rfq->created_at->toImmutable()->setTimezone($start->timezone),
                    'icon' => 'bi-plus-circle',
                    'tone' => 'primary',
                ]))
            ->sortBy(fn (array $marker) => $marker['from']->getTimestamp())
            ->values()
            ->map(fn (array $marker, int $index) => ['key' => "marker-{$index}", 'kind' => 'marker', 'at' => $hoursTo($marker['from'])] + $marker);

        $working = collect(Setting::workingPeriodsBetween($start, $end, $user->id))
            ->map(fn (array $period) => ['at' => $hoursTo($period[0]), 'length' => ($period[1] - $period[0]) / 3600])
            ->all();
        $entries = $blocks->concat($markers)->sortBy(fn (array $entry) => $entry['from']->getTimestamp())->values();

        // Where it opens: what they did first that began that day, else their working hours.
        $first = $entries->first(fn (array $entry) => ! ($entry['startedBefore'] ?? false));

        return [
            'day' => $day,
            'start' => $start,
            'hours' => $hoursTo($end),
            'now' => $now >= $start && $now < $end ? $hoursTo($now) : null,
            'working' => $working,
            'lanes' => self::lanes($blocks),
            'markers' => $markers,
            'entries' => $entries,
            'rfqs' => $entries->map(fn (array $entry) => $entry['rfq']->id)->unique()->count(),
            'seconds' => self::secondsOn($blocks, $user),
            'focus' => $first['at'] ?? $working[0]['at'] ?? 8.0,
        ];
    }

    /**
     * The last day before $day they did anything on an RFQ — null if none.
     */
    public static function lastActiveDay(User $user, string $day): ?string
    {
        $before = self::stored(CarbonImmutable::parse($day, Setting::timezone())->startOfDay());

        $latest = collect([
            self::stepsOf($user)->where('ended_at', '<', $before)->max('ended_at'),
            RfqComment::query()->where('user_id', $user->id)->whereNotNull('action')->where('created_at', '<', $before)->max('created_at'),
            Rfq::query()->where('created_by', $user->id)->where('created_at', '<', $before)->max('created_at'),
        ])->filter()->max();

        return $latest === null ? null : CarbonImmutable::parse($latest, config('app.timezone'))->setTimezone(Setting::timezone())->toDateString();
    }

    /**
     * The stretches that are $user's (RfqStep::workerId()): credited to them,
     * or Sourcing's on a part of theirs.
     *
     * @return Builder<RfqStep>
     */
    private static function stepsOf(User $user): Builder
    {
        return RfqStep::query()->where(fn (Builder $theirs) => $theirs
            ->where('worked_by', $user->id)
            ->orWhere(fn (Builder $held) => $held
                ->whereNull('worked_by')
                ->whereIn('step', RfqStep::ROLE_STEPS['Sourcing'])
                ->where('assignee_id', $user->id)));
    }

    /**
     * What ended $step: they finished it, or sent it back; else what the
     * thread says stopped it — a pause, a hold — with the reason given.
     *
     * @param  Collection<int, RfqComment>  $comments
     * @return array{outcome: string, detail: ?string, tone: string}
     */
    private static function endingOf(RfqStep $step, User $user, Collection $comments): array
    {
        $then = $comments->filter(fn (RfqComment $comment) => self::isAbout($comment, $step) && self::isSameMoment($comment, $step->ended_at));
        $why = $step->ended_by_role
            ? $then->first(fn (RfqComment $comment) => $comment->user_id === $user->id && in_array($comment->action, self::SENT_BACK, true))
            : $then->first(fn (RfqComment $comment) => in_array($comment->action, self::STOPPED, true));

        return match (true) {
            $why !== null => ['outcome' => (string) $why->actionLabel(), 'detail' => $why->body, 'tone' => $why->actionTone()],
            $step->ended_by_role => ['outcome' => self::FINISHED[$step->step] ?? 'Finished', 'detail' => null, 'tone' => 'success'],
            default => ['outcome' => 'Stopped', 'detail' => null, 'tone' => 'secondary'],
        };
    }

    /**
     * $blocks (in order) laid out so none overlaps another on its lane: each
     * on the first lane free by then.
     *
     * @param  Collection<int, array<string, mixed>>  $blocks
     * @return array<int, Collection<int, array<string, mixed>>>
     */
    private static function lanes(Collection $blocks): array
    {
        $lanes = [];

        foreach ($blocks->sortBy(fn (array $block) => $block['from']->getTimestamp()) as $block) {
            $free = collect($lanes)->search(fn (Collection $lane) => $lane->last()['to'] <= $block['from']);
            $lane = $free === false ? count($lanes) : $free;
            $lanes[$lane] = ($lanes[$lane] ?? collect())->push($block);
        }

        return $lanes;
    }

    /**
     * The working time $blocks took between them — where they overlap, once.
     *
     * @param  Collection<int, array<string, mixed>>  $blocks
     */
    private static function secondsOn(Collection $blocks, User $user): int
    {
        $seconds = 0;
        $until = null;

        foreach ($blocks->sortBy(fn (array $block) => $block['from']->getTimestamp()) as $block) {
            $from = $until !== null ? max($until, $block['from']) : $block['from'];

            if ($block['to'] > $from) {
                $seconds += Setting::workingSecondsBetween($from, $block['to'], $user->id);
                $until = $block['to'];
            }
        }

        return $seconds;
    }

    private static function isAbout(RfqComment $comment, RfqStep $step): bool
    {
        return $comment->rfq_id === $step->rfq_id
            && (! isset($comment->meta['part']) || (int) $comment->meta['part'] === $step->part_number);
    }

    private static function isSameMoment(RfqComment $comment, CarbonInterface $at): bool
    {
        return abs($comment->created_at->getTimestamp() - $at->getTimestamp()) <= self::SAME_MOMENT;
    }

    /**
     * $at as the database keeps times, for a query.
     */
    private static function stored(CarbonImmutable $at): CarbonImmutable
    {
        return $at->setTimezone(config('app.timezone'));
    }
}
