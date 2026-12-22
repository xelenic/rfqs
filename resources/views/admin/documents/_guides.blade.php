{{--
    Documentation → Role guides (DocumentController::index(), documents.manage):
    each role's step-by-step guide (App\DocumentGuides) — any role but Admin.
    The roles down the left, with their steps; the one open on the right, its
    steps in order to move up or down or take off, a document to add as the
    last step, and how far each of its people has read.

    Expects: $roles (those that can have a guide), $guideRole (the one open),
    $guideSteps (its documents in step order), $guideProgress (each of its
    people and how many steps they've read), $documents (every document),
    $stepNumbers (role id => document id => step).
--}}
@if ($roles->isEmpty())
    <div class="card"><div class="card-body text-center text-muted-soft py-5">There are no roles to make a guide for.</div></div>
@else
    <div class="row g-3">
        <div class="col-lg-3">
            <div class="list-group document-guide-roles">
                @foreach ($roles as $role)
                    @php $count = count($stepNumbers[$role->id] ?? []); @endphp
                    <a href="{{ route('admin.documents.index', ['tab' => 'guides', 'role' => $role->id]) }}"
                       @class(['list-group-item list-group-item-action d-flex justify-content-between align-items-center', 'active' => $guideRole?->is($role)])
                       @if ($guideRole?->is($role)) aria-current="true" @endif>
                        <span>{{ $role->name }}</span>
                        <span @class(['badge rounded-pill', 'bg-light text-muted' => ! $guideRole?->is($role), 'bg-white text-primary' => $guideRole?->is($role)]) title="{{ $count }} {{ \Illuminate\Support\Str::plural('step', $count) }}">{{ $count }}</span>
                    </a>
                @endforeach
            </div>
        </div>

        <div class="col-lg-9">
            <div class="card mb-3">
                <div class="card-header d-flex align-items-center justify-content-between flex-wrap gap-2">
                    <span class="fw-semibold">{{ $guideRole->name }} guide</span>
                    <span class="text-muted-soft small">{{ $guideSteps->count() }} {{ \Illuminate\Support\Str::plural('step', $guideSteps->count()) }} · each opens once the one before it is marked read</span>
                </div>

                @if ($guideSteps->isEmpty())
                    <div class="card-body text-center text-muted-soft py-4">
                        No steps yet — add the first document below.
                    </div>
                @else
                    <ol class="list-group list-group-flush document-guide-steps">
                        @foreach ($guideSteps as $index => $document)
                            <li class="list-group-item d-flex align-items-center gap-3" data-guide-step="{{ $document->id }}">
                                <span class="document-step-number">{{ $index + 1 }}</span>
                                <i class="bi {{ $document->icon() }} fs-4 text-primary"></i>
                                <div class="flex-grow-1 min-w-0">
                                    <a href="{{ route('admin.documents.show', $document) }}" class="fw-semibold text-decoration-none">{{ $document->title }}</a>
                                    <div class="small text-muted-soft">{{ $document->fileLabel() }}</div>
                                </div>
                                <div class="d-inline-flex gap-1">
                                    @foreach (['up' => ['bi-arrow-up', 'Move up', $index === 0], 'down' => ['bi-arrow-down', 'Move down', $index === $guideSteps->count() - 1]] as $direction => [$icon, $label, $atEnd])
                                        <form method="POST" action="{{ route('admin.documents.guides.move', [$guideRole, $document]) }}" class="d-inline">
                                            @csrf
                                            @method('PATCH')
                                            <input type="hidden" name="direction" value="{{ $direction }}">
                                            <button type="submit" class="btn btn-sm btn-outline-secondary" title="{{ $label }}" aria-label="{{ $label }}: {{ $document->title }}" @disabled($atEnd)><i class="bi {{ $icon }}"></i></button>
                                        </form>
                                    @endforeach
                                    <form method="POST" action="{{ route('admin.documents.guides.remove', [$guideRole, $document]) }}" class="d-inline"
                                          data-confirm="Take &quot;{{ $document->title }}&quot; off {{ $guideRole->name }}'s guide? The document itself stays on the Documents tab." data-confirm-title="Take off the guide" data-confirm-ok="Take it off">
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit" class="btn btn-sm btn-outline-danger" title="Take off this guide" aria-label="Take {{ $document->title }} off this guide"><i class="bi bi-x-lg"></i></button>
                                    </form>
                                </div>
                            </li>
                        @endforeach
                    </ol>
                @endif

                <div class="card-footer bg-white">
                    @php $notInGuide = $documents->reject(fn ($document) => isset($stepNumbers[$guideRole->id][$document->id])); @endphp
                    @if ($documents->isEmpty())
                        <span class="small text-muted-soft">No documents yet — <a href="{{ route('admin.documents.index', ['tab' => 'manage']) }}">upload one</a> first.</span>
                    @elseif ($notInGuide->isEmpty())
                        <span class="small text-muted-soft">Every document is in this guide. <a href="{{ route('admin.documents.index', ['tab' => 'manage']) }}">Upload another</a> to add a step.</span>
                    @else
                        <form method="POST" action="{{ route('admin.documents.guides.add', $guideRole) }}" class="d-flex flex-wrap align-items-center gap-2" novalidate>
                            @csrf
                            <label for="guide-add-document" class="small fw-semibold mb-0">Add a step</label>
                            <select name="document_id" id="guide-add-document" class="form-select form-select-sm @error('document_id', 'guide') is-invalid @enderror" style="max-width: 360px;">
                                <option value="">Choose a document…</option>
                                @foreach ($notInGuide as $document)
                                    <option value="{{ $document->id }}">{{ $document->title }}</option>
                                @endforeach
                            </select>
                            <button type="submit" class="btn btn-sm btn-primary"><i class="bi bi-plus-lg"></i> Add as step {{ $guideSteps->count() + 1 }}</button>
                            @error('document_id', 'guide')
                                <div class="small text-danger w-100">{{ $message }}</div>
                            @enderror
                        </form>
                    @endif
                </div>
            </div>

            {{-- How far each of the role's people has read. --}}
            @if ($guideSteps->isNotEmpty())
                <div class="card mb-3">
                    <div class="card-header fw-semibold">Who has read it</div>
                    @if ($guideProgress->isEmpty())
                        <div class="card-body small text-muted-soft">Nobody has this role.</div>
                    @else
                        <ul class="list-group list-group-flush">
                            @foreach ($guideProgress as ['person' => $person, 'read' => $read])
                                <li class="list-group-item d-flex align-items-center gap-3" data-guide-progress="{{ $person->id }}">
                                    <div class="d-flex align-items-center gap-2" style="min-width: 200px;"><x-avatar :user="$person" class="assignee-avatar" /> {{ $person->name }}</div>
                                    <div class="progress flex-grow-1" style="height: 8px;" role="progressbar" aria-label="{{ $person->name }}'s progress" aria-valuenow="{{ $read }}" aria-valuemin="0" aria-valuemax="{{ $guideSteps->count() }}">
                                        <div @class(['progress-bar', 'bg-success' => $read === $guideSteps->count()]) style="width: {{ round($read / $guideSteps->count() * 100) }}%"></div>
                                    </div>
                                    <span @class(['small text-nowrap', 'text-success fw-semibold' => $read === $guideSteps->count(), 'text-muted-soft' => $read < $guideSteps->count()])>
                                        {{ $read === $guideSteps->count() ? 'Finished' : "{$read} of {$guideSteps->count()} read" }}
                                    </span>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </div>
            @endif
        </div>
    </div>
@endif
