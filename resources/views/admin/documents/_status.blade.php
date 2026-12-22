{{--
    Where someone is with a document: read (and when), opened but not marked
    read, or not opened yet.

    Expects: $read (DocumentRead or null).
--}}
@if ($read?->read_at)
    <span class="badge badge-soft-success" title="Marked read {{ $read->read_at->toBusinessTimezone()->format('M d, Y g:i A') }}">
        <i class="bi bi-check2-circle"></i> Read · {{ $read->read_at->toBusinessTimezone()->format('M d, Y g:i A') }}
    </span>
@elseif ($read?->opened_at)
    <span class="badge badge-soft-info" title="First opened {{ $read->opened_at->toBusinessTimezone()->format('M d, Y g:i A') }}">
        <i class="bi bi-eye"></i> Opened · not marked read
    </span>
@else
    <span class="badge badge-soft-orange"><i class="bi bi-circle-fill" style="font-size: .5em; vertical-align: middle;"></i> Not opened</span>
@endif
