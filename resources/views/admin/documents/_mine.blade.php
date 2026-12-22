{{--
    Documentation → My guides: the step-by-step guide of each of their roles
    that has one (App\DocumentGuides::for()), steps in order. A step read
    shows when; the next one opens; those after it stay locked until the one
    before is marked read.

    Expects: $guides.
--}}
@forelse ($guides as $guide)
    <div class="card mb-3" data-my-guide="{{ $guide['role']->id }}">
        <div class="card-header">
            <div class="d-flex align-items-center justify-content-between flex-wrap gap-2">
                <span class="fw-semibold">{{ $guide['role']->name }} guide</span>
                <span @class(['small', 'text-success fw-semibold' => $guide['readCount'] === $guide['total'], 'text-muted-soft' => $guide['readCount'] < $guide['total']])>
                    {{ $guide['readCount'] === $guide['total'] ? 'Finished — every step read' : "{$guide['readCount']} of {$guide['total']} read" }}
                </span>
            </div>
            <div class="progress mt-2" style="height: 6px;" role="progressbar" aria-label="{{ $guide['role']->name }} guide progress" aria-valuenow="{{ $guide['readCount'] }}" aria-valuemin="0" aria-valuemax="{{ $guide['total'] }}">
                <div @class(['progress-bar', 'bg-success' => $guide['readCount'] === $guide['total']]) style="width: {{ round($guide['readCount'] / $guide['total'] * 100) }}%"></div>
            </div>
        </div>
        <ol class="list-group list-group-flush document-guide-steps">
            @foreach ($guide['steps'] as $step)
                @php $document = $step['document']; @endphp
                <li @class(['list-group-item d-flex align-items-center gap-3', 'document-step-locked' => ! $step['unlocked'], 'document-step-next' => $step['isNext']]) data-step="{{ $step['number'] }}">
                    <span @class(['document-step-number', 'is-read' => $step['isRead']])>
                        @if ($step['isRead'])
                            <i class="bi bi-check-lg"></i>
                        @elseif (! $step['unlocked'])
                            <i class="bi bi-lock-fill"></i>
                        @else
                            {{ $step['number'] }}
                        @endif
                    </span>
                    <i class="bi {{ $document->icon() }} fs-4 {{ $step['unlocked'] ? 'text-primary' : 'text-muted' }}"></i>
                    <div class="flex-grow-1 min-w-0">
                        <div class="small text-muted-soft">Step {{ $step['number'] }}</div>
                        @if ($step['unlocked'])
                            <a href="{{ route('admin.documents.show', [$document, 'guide' => $guide['role']->id]) }}" class="fw-semibold text-decoration-none">{{ $document->title }}</a>
                        @else
                            <span class="fw-semibold text-muted">{{ $document->title }}</span>
                        @endif
                        @if ($document->description)
                            <div class="small text-muted-soft">{{ $document->description }}</div>
                        @endif
                        <div class="small text-muted-soft">{{ $document->fileLabel() }}</div>
                    </div>
                    <div class="text-end">
                        @if ($step['isRead'])
                            <span class="badge badge-soft-success"><i class="bi bi-check2-circle"></i> Read · {{ $step['read']->read_at->toBusinessTimezone()->format('M d, Y g:i A') }}</span>
                            <div class="mt-1">
                                <a href="{{ route('admin.documents.show', [$document, 'guide' => $guide['role']->id]) }}" class="btn btn-sm btn-outline-primary"><i class="bi bi-eye"></i> Open again</a>
                            </div>
                        @elseif ($step['unlocked'])
                            <span class="badge badge-soft-info">{{ $step['read']?->opened_at ? 'Opened · not marked read' : 'Up next' }}</span>
                            <div class="mt-1">
                                <a href="{{ route('admin.documents.show', [$document, 'guide' => $guide['role']->id]) }}" class="btn btn-sm btn-primary"><i class="bi bi-book"></i> {{ $step['read']?->opened_at ? 'Continue' : 'Start reading' }}</a>
                            </div>
                        @else
                            <span class="d-inline-block" tabindex="0" title="Opens once you've marked step {{ $step['number'] - 1 }} read">
                                <button type="button" class="btn btn-sm btn-outline-secondary" disabled><i class="bi bi-lock"></i> Locked</button>
                            </span>
                        @endif
                    </div>
                </li>
            @endforeach
        </ol>
    </div>
@empty
    <div class="card">
        <div class="card-body text-center text-muted-soft py-5">
            <i class="bi bi-journal-bookmark fs-2 d-block mb-2"></i>
            No documents have been given to your role yet.
        </div>
    </div>
@endforelse
