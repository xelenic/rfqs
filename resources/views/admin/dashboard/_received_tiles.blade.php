{{--
    How many RFQs have come in. For HBDs Operations and Admin, through the
    whole system (Rfq::receivedFigures()): today, this month, altogether, and
    how many are waiting for HBDs Operations to assign them to Sourcing.
    Business Development, with $sent, see what they sent HBDs Operations
    (their RFQ Submission Summary). A Sourcing member, with $mine, sees only
    the RFQs that reached them (PerformanceReports::receivedRfqFigures()) and,
    when $figures has it, their parts to work on now (Rfq::sourcingPendingCount()).

    Expects: $figures; optionally $sent (bool), $mine (bool), $waitingUrl
    (where the waiting tile leads, or null), $pendingUrl (the same for the
    parts to work on).
--}}
@php
    $sent ??= false;
    $mine ??= false;
    $waitingUrl ??= null;
    $pendingUrl ??= null;
    $tiles = [
        ['value' => $figures['today'], 'label' => $sent ? 'Sent today' : 'Received today', 'icon' => 'bi-calendar-day', 'tone' => 'primary', 'key' => 'today'],
        ['value' => $figures['month'], 'label' => $sent ? 'Sent this month' : 'Received this month', 'icon' => 'bi-calendar3', 'tone' => 'violet', 'key' => 'month'],
        ['value' => $figures['total'], 'label' => $sent ? 'Total sent' : 'Total received', 'icon' => 'bi-collection', 'tone' => 'success', 'key' => 'total'],
    ];
    if (! $mine) {
        $tiles[] = ['value' => $figures['waiting'], 'label' => 'Waiting to be assigned to Sourcing', 'note' => 'With HBDs Operations', 'url' => $waitingUrl,
            'icon' => 'bi-hourglass-split', 'tone' => $figures['waiting'] > 0 ? 'warning' : 'secondary', 'key' => 'waiting'];
    } elseif (array_key_exists('pending', $figures)) {
        $tiles[] = ['value' => $figures['pending'], 'label' => 'Parts to work on now', 'note' => 'On My Pending RFQs', 'url' => $pendingUrl,
            'icon' => 'bi-hourglass-split', 'tone' => $figures['pending'] > 0 ? 'warning' : 'secondary', 'key' => 'pending'];
    }
@endphp
<div class="today-tiles is-row {{ count($tiles) === 3 ? 'is-three' : '' }}">
    @foreach ($tiles as $tile)
        @php
            $tileBody = '<span class="today-tile-icon"><i class="bi '.e($tile['icon']).'"></i></span>'
                .'<span class="today-tile-value">'.number_format($tile['value']).'</span>'
                .'<span class="today-tile-label">'.e($tile['label']).'</span>'
                .(isset($tile['note']) ? '<span class="today-tile-note">'.e($tile['note']).'</span>' : '');
        @endphp
        @if (($tile['url'] ?? null) !== null)
            <a href="{{ $tile['url'] }}" class="today-tile today-tile-link tone-{{ $tile['tone'] }}" data-received-tile="{{ $tile['key'] }}">{!! $tileBody !!}</a>
        @else
            <div class="today-tile tone-{{ $tile['tone'] }}" data-received-tile="{{ $tile['key'] }}">{!! $tileBody !!}</div>
        @endif
    @endforeach
</div>
