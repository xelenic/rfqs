{{--
    A document's page (DocumentController::show()): what it is, the document
    itself — a PDF, photo, video or text shown in place, anything else to
    download — and, for someone reading it as a step of their guide, which
    step of which guide it is, Mark as read (which asks them to confirm
    they've finished it), and the next step: its button stays disabled until
    this one is marked read.

    Expects: $document (with uploader), $step (App\DocumentGuides::stepOf() —
    null when it isn't in their guides, e.g. an Admin looking at it), $read
    (their DocumentRead, or null), $manages.
--}}
@extends('layouts.app')

@section('title', $document->title)

@php
    $backTo = $step !== null ? route('admin.documents.index', ['tab' => 'mine']) : route('admin.documents.index');
    $isRead = $read?->read_at !== null;
    $next = $step['next'] ?? null;
@endphp

@section('breadcrumb')
    <li class="breadcrumb-item"><a href="{{ $backTo }}">Documentation</a></li>
    @if ($step !== null)
        <li class="breadcrumb-item">{{ $step['role']->name }} guide</li>
    @endif
    <li class="breadcrumb-item active" aria-current="page">{{ \Illuminate\Support\Str::limit($document->title, 60) }}</li>
@endsection

@section('content')
    <div class="card mb-3">
        <div class="card-body d-flex align-items-start justify-content-between flex-wrap gap-3">
            <div class="d-flex align-items-start gap-3">
                <i class="bi {{ $document->icon() }} fs-1 text-primary"></i>
                <div>
                    @if ($step !== null)
                        <div class="small fw-semibold text-primary mb-1" data-step-label>Step {{ $step['step']['number'] }} of {{ $step['total'] }} · {{ $step['role']->name }} guide</div>
                    @endif
                    <h2 class="h5 mb-1">{{ $document->title }}</h2>
                    @if ($document->description)
                        <p class="mb-1 text-muted-soft">{{ $document->description }}</p>
                    @endif
                    <div class="small text-muted-soft">
                        {{ $document->original_name }} · {{ $document->fileLabel() }} · added {{ $document->created_at->toBusinessTimezone()->format('M d, Y g:i A') }}@if ($document->uploader) by {{ $document->uploader->name }}@endif
                    </div>
                    @if ($step !== null)
                        <div class="mt-2">@include('admin.documents._status', ['read' => $read])</div>
                    @endif
                </div>
            </div>
            <div class="d-flex flex-wrap align-items-center gap-2">
                <a href="{{ $backTo }}" class="btn btn-sm btn-outline-secondary"><i class="bi bi-arrow-left"></i> Back</a>
                <a href="{{ route('admin.documents.file', [$document, 'download' => 1]) }}" class="btn btn-sm btn-outline-primary"><i class="bi bi-download"></i> Download</a>
            </div>
        </div>
    </div>

    <div class="card mb-3">
        <div class="card-body p-0 document-viewer">
            @switch ($document->kind())
                @case('pdf')
                @case('text')
                    <iframe src="{{ route('admin.documents.file', $document) }}" title="{{ $document->title }}" class="w-100 border-0 d-block" style="height: 78vh;"></iframe>
                    @break
                @case('image')
                    <div class="text-center p-3">
                        <img src="{{ route('admin.documents.file', $document) }}" alt="{{ $document->title }}" class="img-fluid">
                    </div>
                    @break
                @case('video')
                    <video src="{{ route('admin.documents.file', $document) }}" controls class="w-100 d-block" style="max-height: 78vh;"></video>
                    @break
                @default
                    <div class="text-center text-muted-soft py-5 px-3">
                        <i class="bi {{ $document->icon() }} fs-1 d-block mb-2"></i>
                        <p class="mb-3">This type of file can't be shown here — download it to read it.</p>
                        <a href="{{ route('admin.documents.file', [$document, 'download' => 1]) }}" class="btn btn-primary"><i class="bi bi-download"></i> Download {{ $document->original_name }}</a>
                    </div>
            @endswitch
        </div>
    </div>

    {{-- Reading it as a step: confirm it's finished, then on to the next. --}}
    @if ($step !== null)
        <div class="card mb-4 document-step-footer">
            <div class="card-body d-flex align-items-center justify-content-between flex-wrap gap-3">
                <div class="small">
                    @if ($isRead)
                        <span class="text-success fw-semibold"><i class="bi bi-check2-circle"></i> You've read this step.</span>
                        @unless ($next)
                            <span class="text-muted-soft">It's the last step of the {{ $step['role']->name }} guide.</span>
                        @endunless
                    @else
                        <span class="text-muted-soft">Finished reading it? Mark it read to open the next step.</span>
                    @endif
                </div>
                <div class="d-flex flex-wrap align-items-center gap-2">
                    @include('admin.documents._mark_read', ['document' => $document, 'read' => $read])
                    @if ($next)
                        @if ($isRead)
                            <a href="{{ route('admin.documents.show', [$next['document'], 'guide' => $step['role']->id]) }}" class="btn btn-sm btn-primary text-nowrap" data-next-step>
                                Next: {{ \Illuminate\Support\Str::limit($next['document']->title, 40) }} <i class="bi bi-arrow-right"></i>
                            </a>
                        @else
                            <span class="d-inline-block" tabindex="0" title="Mark this step read to go on">
                                <button type="button" class="btn btn-sm btn-primary text-nowrap" disabled data-next-step>
                                    Next: {{ \Illuminate\Support\Str::limit($next['document']->title, 40) }} <i class="bi bi-arrow-right"></i>
                                </button>
                            </span>
                        @endif
                    @elseif ($isRead)
                        <a href="{{ route('admin.documents.index', ['tab' => 'mine']) }}" class="btn btn-sm btn-outline-primary text-nowrap"><i class="bi bi-journal-check"></i> Back to my guides</a>
                    @endif
                </div>
            </div>
        </div>
    @endif
@endsection
