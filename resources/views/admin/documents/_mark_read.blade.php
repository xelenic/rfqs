{{--
    Mark as read, for someone reading a document as a step of their guide
    (DocumentController::markRead()): open to them once they've opened it,
    asks them to confirm they've finished it, and is gone once it's read —
    which opens the next step.

    Expects: $document, $read (their DocumentRead, or null).
--}}
@if (! $read?->read_at)
    @if ($read?->opened_at)
        <form method="POST" action="{{ route('admin.documents.read', $document) }}" class="d-inline"
              data-confirm="Have you finished reading &quot;{{ $document->title }}&quot;? Once it's marked read, the next step opens." data-confirm-title="Finished reading?" data-confirm-ok="Yes, I've read it">
            @csrf
            @method('PATCH')
            <button type="submit" class="btn btn-sm btn-success text-nowrap"><i class="bi bi-check2-circle"></i> Mark as read</button>
        </form>
    @else
        <span class="d-inline-block" tabindex="0" title="Open it first — you can mark it read once you've been through it">
            <button type="button" class="btn btn-sm btn-outline-success text-nowrap" disabled><i class="bi bi-check2-circle"></i> Mark as read</button>
        </span>
    @endif
@endif
