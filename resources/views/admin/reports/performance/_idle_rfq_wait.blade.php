{{--
    One RFQ's "Idle while it waited" on the idle time report, in its popup
    (_idle_breakdown with $show 'rfq'): the sum, when and why it reached GMs
    Operations' step and stopped waiting, and its wait in order (idle,
    working on another part, or outside working hours), with what's outside
    the report's dates at either end.

    Expects what _idle_breakdown has ($exact, $breakdownUrl, $rfqLink), with
    $wait (PerformanceReports::gmOperationsWaitedPart()).
--}}
@php
    $spansDays = $wait['segments']->first()['from']->toDateString() !== $wait['segments']->last()['to']->toDateString();
    $when = fn (\Carbon\CarbonInterface $at) => $spansDays ? $at->format('M d, g:i A') : $at->format('g:i A');
    $stamp = fn (\Carbon\CarbonInterface $at) => $at->format('M d, Y g:i A');
    $clock = fn (int $seconds) => \App\Models\Setting::elapsedLabel($seconds);
    $ended = $wait['left'] ?? now(\App\Models\Setting::timezone());
    $countedFrom = $wait['counted_from']->toDateString();
    $countedTo = $wait['counted_to']->toDateString();
@endphp

{{-- The sum. --}}
<div class="idle-sum mb-3" data-idle-sum>
    <div class="idle-sum-row"><span>{{ $wait['label'] }} waiting, in their working hours</span><span>{{ $exact($wait['waiting']) }}</span></div>
    <div class="idle-sum-row"><span><span class="idle-sum-sign">−</span> While they had another part started</span><span>{{ $exact($wait['busy']) }}</span></div>
    <div class="idle-sum-row is-result"><span><span class="idle-sum-sign">=</span> Idle while it waited</span><span>{{ $exact($wait['idle']) }}</span></div>
</div>

{{-- 1. How long it waited. --}}
<h6 class="idle-breakdown-heading"><span class="idle-step">1</span> How long it waited</h6>
<dl class="idle-wait-facts">
    <dt>Reached {{ $operationsName }}</dt>
    <dd>
        {{ $stamp($wait['reached']) }}
        <span class="text-muted-soft">· {{ match ($wait['reached_because']) {
            'resumed' => 'resumed there after being stopped',
            'returned' => 'sent back to '.$operationsName,
            default => 'approved by the Head of Business Development',
        } }}</span>
    </dd>
    <dt>Stopped waiting</dt>
    <dd>
        @if ($wait['left'] === null)
            <span class="badge badge-soft-danger">Still waiting</span> <span class="text-muted-soft">· nobody has started it yet</span>
        @else
            {{ $stamp($wait['left']) }}
            <span class="text-muted-soft">· {{ match ($wait['left_because']) {
                'started' => $wait['started_by'] !== null ? 'started by '.$wait['started_by']->name : 'started',
                'submitted' => 'submitted',
                default => 'stopped: '.($wait['stopped_as'] ?? 'no longer pending'),
            } }}</span>
        @endif
    </dd>
    <dt>How long</dt>
    <dd>
        {{ $clock(max(0, $ended->getTimestamp() - $wait['reached']->getTimestamp())) }} by the clock, of which {{ $exact($wait['waiting']) }} in their working hours
        @if ($wait['segments']->contains('kind', 'outside'))
            <div class="text-muted-soft small">Only {{ $stamp($wait['counted_from']) }} – {{ $stamp($wait['counted_to']) }}, inside the report's dates, counts here.</div>
        @endif
    </dd>
</dl>

{{-- 2. The wait in order. --}}
<h6 class="idle-breakdown-heading mt-3"><span class="idle-step">2</span> The wait, in order</h6>
<p class="small mb-2">
    Only their working hours count. Time it waited while they had another part started isn't idle: they were working.
</p>
<div class="table-responsive">
    <table class="table table-sm mb-0 report-table idle-breakdown-table">
        <thead>
            <tr>
                <th>From</th>
                <th>To</th>
                <th>What</th>
                <th class="text-end">Waiting</th>
                <th class="text-end">Idle</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($wait['segments'] as $segment)
                <tr @class(['is-idle' => $segment['kind'] === 'idle', 'text-muted-soft' => in_array($segment['kind'], ['off', 'outside'], true)])>
                    <td class="text-nowrap">{{ $when($segment['from']) }}</td>
                    <td class="text-nowrap">{{ $when($segment['to']) }}</td>
                    <td>
                        @switch ($segment['kind'])
                            @case ('idle')
                                <span class="badge badge-soft-danger">Idle</span> <span class="small">· nothing started</span>
                                @break
                            @case ('busy')
                                <span class="badge badge-soft-success">Working</span>
                                <span class="small">
                                    on
                                    @foreach ($segment['worked_on'] as $workedOn)
                                        {!! $rfqLink($workedOn['rfq'], $workedOn['part'], $workedOn['label']) !!}@if (! $loop->last), @endif
                                    @endforeach
                                    · not idle
                                </span>
                                @break
                            @case ('off')
                                <span class="badge badge-soft-secondary">Outside working hours</span> <span class="small">· {{ $clock($segment['seconds']) }}, not counted</span>
                                @break
                            @default
                                <span class="badge badge-soft-secondary">Outside the report's dates</span> <span class="small">· {{ $clock($segment['seconds']) }}, not counted</span>
                        @endswitch
                    </td>
                    <td class="text-end text-nowrap">{{ in_array($segment['kind'], ['idle', 'busy'], true) ? $exact($segment['seconds']) : '—' }}</td>
                    <td class="text-end text-nowrap fw-semibold">{{ $segment['kind'] === 'idle' ? $exact($segment['seconds']) : '' }}</td>
                </tr>
            @endforeach
        </tbody>
        <tfoot>
            <tr class="fw-bold">
                <td colspan="3">Total</td>
                <td class="text-end text-nowrap">{{ $exact($wait['waiting']) }}</td>
                <td class="text-end text-nowrap">{{ $exact($wait['idle']) }}</td>
            </tr>
        </tfoot>
    </table>
</div>

<p class="small text-muted-soft mt-2 mb-0">
    <i class="bi bi-info-circle"></i>
    This is {{ $wait['label'] }} on its own. When other RFQs waited at the same time, the same minutes count for each of them too, but only once in idle with work waiting.
    @if (\Carbon\CarbonImmutable::parse($countedFrom)->diffInDays(\Carbon\CarbonImmutable::parse($countedTo)) < 31)
        <button type="button" class="btn btn-link btn-sm p-0 align-baseline" data-idle-breakdown="{{ $breakdownUrl(['from' => $countedFrom, 'to' => $countedTo], 'waiting') }}">See idle with work waiting for {{ $countedFrom === $countedTo ? 'that day' : 'those days' }} <i class="bi bi-arrow-right"></i></button>
    @endif
</p>
