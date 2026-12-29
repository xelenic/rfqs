{{--
    How many RFQs have come in through the system (Rfq::receivedFigures()):
    today, this month, altogether, and how many are waiting for HBDs
    Operations to assign them to Sourcing. Sourcing sees them as received
    (their dashboard, the RFQ Requests page); Business Development, with
    $sent, as what they sent HBDs Operations (their RFQ Submission Summary).

    Expects: $figures; optionally $sent (bool), $waitingUrl (where the waiting
    tile leads, or null).
--}}
@php
    $sent ??= false;
    $waitingUrl ??= null;
    $tiles = [
        ['value' => $figures['today'], 'label' => $sent ? 'Sent today' : 'Received today', 'icon' => 'bi-calendar-day', 'tone' => 'primary', 'key' => 'today'],
        ['value' => $figures['month'], 'label' => $sent ? 'Sent this month' : 'Received this month', 'icon' => 'bi-calendar3', 'tone' => 'violet', 'key' => 'month'],
        ['value' => $figures['total'], 'label' => $sent ? 'Total sent' : 'Total received', 'icon' => 'bi-collection', 'tone' => 'success', 'key' => 'total'],
        ['value' => $figures['waiting'], 'label' => 'Waiting to be assigned to Sourcing', 'icon' => 'bi-hourglass-split', 'tone' => $figures['waiting'] > 0 ? 'warning' : 'secondary', 'key' => 'waiting'],
    ];
@endphp
<div class="today-tiles is-row">
    @foreach ($tiles as $tile)
        @php
            $tileBody = '<span class="today-tile-icon"><i class="bi '.e($tile['icon']).'"></i></span>'
                .'<span class="today-tile-value">'.number_format($tile['value']).'</span>'
                .'<span class="today-tile-label">'.e($tile['label']).'</span>'
                .($tile['key'] === 'waiting' ? '<span class="today-tile-note">With HBDs Operations</span>' : '');
        @endphp
        @if ($tile['key'] === 'waiting' && $waitingUrl !== null)
            <a href="{{ $waitingUrl }}" class="today-tile today-tile-link tone-{{ $tile['tone'] }}" data-received-tile="{{ $tile['key'] }}">{!! $tileBody !!}</a>
        @else
            <div class="today-tile tone-{{ $tile['tone'] }}" data-received-tile="{{ $tile['key'] }}">{!! $tileBody !!}</div>
        @endif
    @endforeach
</div>
