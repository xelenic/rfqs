{{--
    The Documentation page (DocumentController::index()). With documents.manage
    it has Documents (_manage — upload, edit, delete, who has read each) and
    Role guides (_guides — each role's documents as a step-by-step guide, in
    order), and My guides if one of their roles has a guide. Everyone else has
    My guides alone (_mine): their role's guide, read step by step, each step
    opening once the one before it is marked read.

    Expects: $tab ('manage', 'guides' or 'mine'), $manages, $guides (theirs,
    App\DocumentGuides::for()), and for managers $documents (with roles,
    uploader and reads), $people (active, with roles), $roles (those that can
    have a guide), $guideRole, $guideSteps, $guideProgress, $stepNumbers (role
    id => document id => step), $extensions, $maxMegabytes.
--}}
@extends('layouts.app')

@section('title', 'Documentation')

@section('content')
    @php
        $failedCreate = $errors->createDocument->any();
        $failedEdit = $errors->editDocument->any() ? (int) old('document_id') : null;
        $unreadMine = $guides->sum(fn (array $guide) => $guide['total'] - $guide['readCount']);
    @endphp

    @if ($manages)
        <ul class="nav nav-pills rfq-view-toggle mb-3">
            <li class="nav-item">
                <a href="{{ route('admin.documents.index', ['tab' => 'manage']) }}" class="nav-link {{ $tab === 'manage' ? 'active' : '' }}" @if ($tab === 'manage') aria-current="page" @endif>
                    <i class="bi bi-folder2-open"></i> Documents
                    <span class="rfq-tab-count">{{ $documents->count() }}</span>
                </a>
            </li>
            <li class="nav-item">
                <a href="{{ route('admin.documents.index', ['tab' => 'guides']) }}" class="nav-link {{ $tab === 'guides' ? 'active' : '' }}" @if ($tab === 'guides') aria-current="page" @endif>
                    <i class="bi bi-signpost-split"></i> Role guides
                </a>
            </li>
            @if ($guides->isNotEmpty() || $tab === 'mine')
                <li class="nav-item">
                    <a href="{{ route('admin.documents.index', ['tab' => 'mine']) }}" class="nav-link {{ $tab === 'mine' ? 'active' : '' }}" @if ($tab === 'mine') aria-current="page" @endif>
                        <i class="bi bi-journal-bookmark"></i> My guides
                        @if ($unreadMine > 0)
                            <span class="rfq-tab-count" title="{{ $unreadMine }} not read yet">{{ $unreadMine }}</span>
                        @endif
                    </a>
                </li>
            @endif
        </ul>
    @endif

    @if ($tab === 'manage')
        @include('admin.documents._manage')
    @elseif ($tab === 'guides')
        @include('admin.documents._guides')
    @else
        @include('admin.documents._mine')
    @endif

    {{-- A refused save: back in its popup, as it was sent. --}}
    @if ($tab === 'manage' && ($failedCreate || $failedEdit))
        @push('scripts')
            <script>
                document.addEventListener('DOMContentLoaded', function () {
                    var modal = document.getElementById('{{ $failedCreate ? 'createDocumentModal' : 'editDocumentModal-'.$failedEdit }}');
                    if (modal) {
                        bootstrap.Modal.getOrCreateInstance(modal).show();
                    }
                });
            </script>
        @endpush
    @endif
@endsection
