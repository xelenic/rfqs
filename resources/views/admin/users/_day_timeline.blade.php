{{--
    One person's day on RFQs, as a video editor's timeline (App\DayTimeline):
    hours along the top, each stretch they worked as a block from when it
    began to when it ended, what else they did as pins, and the same as a log
    below. It scrolls sideways and zooms (--hour, the width of an hour:
    admin.js .js-day-timeline); picking a block or a line shows the other.
    Their working hours are lit, the rest shaded.

    Expects: $user, $dayTimeline (DayTimeline::for()), $lastActiveDay ("Y-m-d"
    or null, when the day's empty), $canOpenRfqs.
--}}
@php
    $day = \Carbon\CarbonImmutable::parse($dayTimeline['day']);
    $today = \App\Models\Setting::today();
    $isToday = $dayTimeline['day'] === $today;
    $dayUrl = fn (string $to) => route('admin.users.show', ['user' => $user, 'tab' => 'activity', 'day' => $to]);
    $hour = fn (float $hours) => number_format($hours, 4, '.', '');
    $clock = fn (\Carbon\CarbonInterface $at) => $at->format('g:i A');
    $took = fn (array $entry) => \App\Models\Setting::durationLabel((int) $entry['from']->diffInSeconds($entry['to'], true));
    $range = fn (array $entry) => ($entry['startedBefore'] ? 'From the day before' : $clock($entry['from'])).' – '.($entry['running'] ? 'now' : ($entry['goesOn'] ? 'the next day' : $clock($entry['to'])));
    $steps = collect($dayTimeline['lanes'])->flatten(1)->pluck('label', 'step')->unique();
@endphp
<div class="card mb-4 day-timeline js-day-timeline" data-person="{{ $user->id }}" data-day="{{ $dayTimeline['day'] }}" data-focus="{{ $hour($dayTimeline['focus']) }}"
     @if ($dayTimeline['now'] !== null) data-now="{{ $hour($dayTimeline['now']) }}" @endif style="--hours: {{ $hour($dayTimeline['hours']) }}">
    <div class="card-header d-flex align-items-center justify-content-between flex-wrap gap-2">
        <form method="GET" action="{{ route('admin.users.show', $user) }}" class="d-flex align-items-center flex-wrap gap-1 js-day-form">
            <input type="hidden" name="tab" value="activity">
            <a href="{{ $dayUrl($day->subDay()->toDateString()) }}" class="btn btn-sm btn-outline-secondary" aria-label="The day before"><i class="bi bi-chevron-left"></i></a>
            <input type="date" name="day" value="{{ $dayTimeline['day'] }}" max="{{ $today }}" class="form-control form-control-sm w-auto" aria-label="Day" required>
            @unless ($isToday)
                <a href="{{ $dayUrl($day->addDay()->toDateString()) }}" class="btn btn-sm btn-outline-secondary" aria-label="The day after"><i class="bi bi-chevron-right"></i></a>
                <a href="{{ $dayUrl($today) }}" class="btn btn-sm btn-outline-secondary">Today</a>
            @endunless
            <noscript><button type="submit" class="btn btn-sm btn-primary">Show</button></noscript>
            <span class="fw-semibold ms-2">{{ $day->format('l, M d, Y') }}</span>
        </form>
        @if ($dayTimeline['entries']->isNotEmpty())
            <div class="d-flex align-items-center gap-1" role="group" aria-label="Zoom">
                <button type="button" class="btn btn-sm btn-outline-secondary" data-zoom="out" aria-label="Zoom out"><i class="bi bi-zoom-out"></i></button>
                <button type="button" class="btn btn-sm btn-outline-secondary" data-zoom="in" aria-label="Zoom in"><i class="bi bi-zoom-in"></i></button>
            </div>
        @endif
    </div>

    @if ($dayTimeline['entries']->isEmpty())
        <div class="card-body text-center text-muted-soft py-4">
            Nothing done on any RFQ on this day.
            @if ($lastActiveDay)
                <div class="mt-2"><a href="{{ $dayUrl($lastActiveDay) }}" class="btn btn-sm btn-outline-primary">Go to {{ \Carbon\CarbonImmutable::parse($lastActiveDay)->format('D, M d, Y') }}, their last active day</a></div>
            @endif
        </div>
    @else
        <div class="day-timeline-facts">
            <span><strong>{{ $dayTimeline['rfqs'] }}</strong> {{ $dayTimeline['rfqs'] === 1 ? 'RFQ' : 'RFQs' }}</span>
            @if ($dayTimeline['lanes'] !== [])
                <span><strong>{{ \App\Models\Setting::durationLabel($dayTimeline['seconds']) }}</strong> of working time on them</span>
            @endif
            <span class="ms-auto d-flex flex-wrap gap-3">
                @foreach ($steps as $step => $stepLabel)
                    <span class="day-timeline-key step-{{ $step }}">{{ $stepLabel }}</span>
                @endforeach
                @if ($dayTimeline['working'] !== [])
                    <span class="day-timeline-key is-off">Off hours</span>
                @endif
            </span>
        </div>

        <div class="day-timeline-scroll" tabindex="0" role="region" aria-label="{{ $user->name }}'s {{ $day->format('F j') }}, hour by hour: scroll sideways">
            <div class="day-timeline-canvas">
                <div class="day-timeline-ruler" aria-hidden="true">
                    @for ($quarter = 0; $quarter < $dayTimeline['hours'] * 4; $quarter++)
                        <span @class(['day-tick', 'is-quarter' => $quarter % 4 !== 0]) style="--at: {{ $quarter / 4 }}">{{ $dayTimeline['start']->addMinutes($quarter * 15)->format($quarter % 4 === 0 ? 'g A' : 'g:i') }}</span>
                    @endfor
                </div>
                <div class="day-timeline-tracks">
                    @foreach ($dayTimeline['working'] as $period)
                        <span class="day-working" style="--at: {{ $hour($period['at']) }}; --len: {{ $hour($period['length']) }}" aria-hidden="true"></span>
                    @endforeach
                    @foreach ($dayTimeline['lanes'] as $lane)
                        <div class="day-lane">
                            @foreach ($lane as $block)
                                <button type="button" data-entry="{{ $block['key'] }}" style="--at: {{ $hour($block['at']) }}; --len: {{ $hour($block['length']) }}"
                                        @class(['day-block', "step-{$block['step']}", 'is-running' => $block['running'], 'is-cut-start' => $block['startedBefore'], 'is-cut-end' => $block['goesOn']])
                                        title="{{ $block['name'] }} · {{ $block['label'] }}&#10;{{ $range($block) }} ({{ $took($block) }})&#10;{{ $block['outcome'] }}">
                                    <span class="day-block-name">{{ $block['name'] }}</span>
                                    <span class="day-block-time">{{ $block['startedBefore'] ? '…' : $block['from']->format('g:i') }} – {{ $block['running'] ? 'now' : ($block['goesOn'] ? '…' : $block['to']->format('g:i')) }}</span>
                                </button>
                            @endforeach
                        </div>
                    @endforeach
                    @if ($dayTimeline['markers']->isNotEmpty())
                        <div class="day-lane is-markers">
                            @foreach ($dayTimeline['markers'] as $marker)
                                <button type="button" data-entry="{{ $marker['key'] }}" class="day-marker tone-{{ $marker['tone'] }}" style="--at: {{ $hour($marker['at']) }}"
                                        title="{{ $marker['name'] }} · {{ $marker['label'] }}&#10;{{ $clock($marker['from']) }}">
                                    <i class="bi {{ $marker['icon'] }}" aria-hidden="true"></i><span class="visually-hidden">{{ $marker['name'] }}: {{ $marker['label'] }}, {{ $clock($marker['from']) }}</span>
                                </button>
                            @endforeach
                        </div>
                    @endif
                    @if ($dayTimeline['now'] !== null)
                        <span class="day-now" style="--at: {{ $hour($dayTimeline['now']) }}" title="Now"></span>
                    @endif
                </div>
            </div>
        </div>

        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0 day-log">
                <thead>
                    <tr>
                        <th>Time</th>
                        <th>RFQ</th>
                        <th>Work</th>
                        <th class="text-end">Took</th>
                        <th>What happened</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($dayTimeline['entries'] as $entry)
                        @php $isBlock = $entry['kind'] === 'block'; @endphp
                        <tr data-entry="{{ $entry['key'] }}">
                            <td class="text-nowrap">{{ $isBlock ? $range($entry) : $clock($entry['from']) }}</td>
                            <td>
                                @if ($canOpenRfqs)
                                    <a href="{{ $entry['rfq']->detailsUrl($entry['part']) }}" class="fw-semibold text-nowrap">{{ $entry['name'] }}</a>
                                @else
                                    <span class="fw-semibold text-nowrap">{{ $entry['name'] }}</span>
                                @endif
                                <div class="text-muted-soft small">{{ $entry['rfq']->subject }}</div>
                            </td>
                            <td>
                                @if ($isBlock)
                                    <span class="day-timeline-key step-{{ $entry['step'] }}">{{ $entry['label'] }}</span>
                                @else
                                    <span class="text-muted-soft">—</span>
                                @endif
                            </td>
                            <td class="text-end text-nowrap">
                                @if ($isBlock)
                                    {{ $took($entry) }}
                                    @if ($entry['seconds'] !== (int) $entry['from']->diffInSeconds($entry['to'], true))
                                        <div class="text-muted-soft small">{{ \App\Models\Setting::durationLabel($entry['seconds']) }} in working hours</div>
                                    @endif
                                @endif
                            </td>
                            <td>
                                <span class="badge badge-soft-{{ $entry['tone'] }}">{{ $isBlock ? $entry['outcome'] : $entry['label'] }}</span>
                                @if ($entry['detail'])
                                    <div class="text-muted-soft small" style="overflow-wrap: anywhere;">{{ \Illuminate\Support\Str::limit($entry['detail'], 160) }}</div>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
