{{--
    Documentation → Documents (DocumentController::index(), documents.manage):
    every document — upload, edit (title, description, file, roles), delete —
    with the guides it's a step of, and who of those it's for has read it (a
    popup per document). A refused save reopens its popup.

    Expects: $documents (with roles, uploader and reads), $people (active,
    with roles), $roles (those that can have a guide), $stepNumbers (role id
    => document id => step), $extensions, $maxMegabytes, $failedCreate,
    $failedEdit.
--}}
    {{-- Every document: upload, edit, delete, and who has read it. --}}
    <div class="card mb-3">
        <div class="card-header d-flex align-items-center justify-content-between flex-wrap gap-2">
            <span class="text-muted-soft small">{{ $documents->count() }} {{ \Illuminate\Support\Str::plural('document', $documents->count()) }} · each is a step of the guides of the roles it's given to — put them in order on Role guides</span>
            <button type="button" class="btn btn-sm btn-primary text-nowrap" data-bs-toggle="modal" data-bs-target="#createDocumentModal">
                <i class="bi bi-upload"></i> Upload document
            </button>
        </div>
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead>
                    <tr>
                        <th>Document</th>
                        <th>In the guides of</th>
                        <th>Read by</th>
                        <th>Uploaded</th>
                        <th class="text-end">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($documents as $document)
                        @php
                            $audience = $document->audience($people);
                            $readers = $document->reads->whereNotNull('read_at')->whereIn('user_id', $audience->modelKeys())->count();
                        @endphp
                        <tr data-document="{{ $document->id }}">
                            <td style="min-width: 240px;">
                                <div class="d-flex align-items-start gap-2">
                                    <i class="bi {{ $document->icon() }} fs-4 text-primary"></i>
                                    <div>
                                        <a href="{{ route('admin.documents.show', $document) }}" class="fw-semibold text-decoration-none">{{ $document->title }}</a>
                                        @if ($document->description)
                                            <div class="small text-muted-soft">{{ \Illuminate\Support\Str::limit($document->description, 140) }}</div>
                                        @endif
                                        <div class="small text-muted-soft">{{ $document->fileLabel() }}</div>
                                    </div>
                                </div>
                            </td>
                            <td>
                                <div class="d-flex flex-wrap gap-1">
                                    @forelse ($document->roles->sortBy('name') as $role)
                                        <a href="{{ route('admin.documents.index', ['tab' => 'guides', 'role' => $role->id]) }}" class="badge badge-soft-secondary text-decoration-none">{{ $role->name }} · step {{ $stepNumbers[$role->id][$document->id] ?? '?' }}</a>
                                    @empty
                                        <span class="small text-muted-soft">No guide yet</span>
                                    @endforelse
                                </div>
                            </td>
                            <td class="text-nowrap">
                                @if ($audience->isEmpty())
                                    <span class="text-muted-soft">—</span>
                                @else
                                    <button type="button" class="btn btn-sm btn-link p-0 text-decoration-none" data-bs-toggle="modal" data-bs-target="#documentReadersModal-{{ $document->id }}" title="Who has read it">
                                        <span @class(['fw-semibold', 'text-success' => $readers === $audience->count()])>{{ $readers }} of {{ $audience->count() }}</span>
                                        <i class="bi bi-people"></i>
                                    </button>
                                @endif
                            </td>
                            <td class="small text-muted-soft text-nowrap">
                                {{ $document->created_at->toBusinessTimezone()->format('M d, Y g:i A') }}
                                @if ($document->uploader)
                                    <div>by {{ $document->uploader->name }}</div>
                                @endif
                            </td>
                            <td class="text-end">
                                <div class="d-inline-flex flex-wrap justify-content-end gap-1">
                                    <a href="{{ route('admin.documents.show', $document) }}" class="btn btn-sm btn-outline-primary text-nowrap"><i class="bi bi-eye"></i> Open</a>
                                    <a href="{{ route('admin.documents.file', [$document, 'download' => 1]) }}" class="btn btn-sm btn-outline-secondary" title="Download" aria-label="Download {{ $document->title }}"><i class="bi bi-download"></i></a>
                                    <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-toggle="modal" data-bs-target="#editDocumentModal-{{ $document->id }}" title="Edit" aria-label="Edit {{ $document->title }}"><i class="bi bi-pencil"></i></button>
                                    <form method="POST" action="{{ route('admin.documents.destroy', $document) }}" class="d-inline"
                                          data-confirm="Delete &quot;{{ $document->title }}&quot;? Its file and who has read it go too — this can't be undone." data-confirm-title="Delete document" data-confirm-ok="Delete">
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit" class="btn btn-sm btn-outline-danger" title="Delete" aria-label="Delete {{ $document->title }}"><i class="bi bi-trash"></i></button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="text-center text-muted-soft py-5">
                                <i class="bi bi-folder2-open fs-2 d-block mb-2"></i>
                                No documents yet — upload one, and give it to the roles who should read it.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    {{-- Upload. --}}
    <div class="modal fade" id="createDocumentModal" tabindex="-1" aria-labelledby="createDocumentModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-lg">
            <form method="POST" action="{{ route('admin.documents.store') }}" enctype="multipart/form-data" class="modal-content" novalidate>
                @csrf
                <div class="modal-header">
                    <h5 class="modal-title" id="createDocumentModalLabel">Upload document</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    @include('admin.documents._fields', [
                        'prefix' => 'create-document',
                        'bag' => 'createDocument',
                        'title' => $failedCreate ? old('title') : '',
                        'description' => $failedCreate ? old('description') : '',
                        'checkedRoles' => $failedCreate ? array_map('intval', (array) old('roles', [])) : [],
                        'fileRequired' => true,
                    ])
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary"><i class="bi bi-upload"></i> Upload</button>
                </div>
            </form>
        </div>
    </div>

    @foreach ($documents as $document)
        @php $editingThis = $failedEdit === $document->id; @endphp
        {{-- Edit. --}}
        <div class="modal fade" id="editDocumentModal-{{ $document->id }}" tabindex="-1" aria-labelledby="editDocumentModalLabel-{{ $document->id }}" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered modal-lg">
                <form method="POST" action="{{ route('admin.documents.update', $document) }}" enctype="multipart/form-data" class="modal-content" novalidate>
                    @csrf
                    @method('PUT')
                    <input type="hidden" name="document_id" value="{{ $document->id }}">
                    <div class="modal-header">
                        <h5 class="modal-title" id="editDocumentModalLabel-{{ $document->id }}">Edit document</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        @include('admin.documents._fields', [
                            'prefix' => 'edit-document-'.$document->id,
                            'bag' => $editingThis ? 'editDocument' : 'none',
                            'title' => $editingThis ? old('title') : $document->title,
                            'description' => $editingThis ? old('description') : $document->description,
                            'checkedRoles' => $editingThis ? array_map('intval', (array) old('roles', [])) : $document->roles->modelKeys(),
                            'fileRequired' => false,
                            'currentFile' => $document->original_name.' ('.$document->fileLabel().')',
                        ])
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary"><i class="bi bi-check2"></i> Save</button>
                    </div>
                </form>
            </div>
        </div>

        {{-- Who it's for, and where each of them is with it. --}}
        <div class="modal fade" id="documentReadersModal-{{ $document->id }}" tabindex="-1" aria-labelledby="documentReadersModalLabel-{{ $document->id }}" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-lg">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title" id="documentReadersModalLabel-{{ $document->id }}">Who has read "{{ $document->title }}"</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body p-0">
                        <table class="table align-middle mb-0">
                            <thead>
                                <tr>
                                    <th>Person</th>
                                    <th>Role</th>
                                    <th>Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($document->audience($people)->sortBy(fn ($person) => $document->reads->firstWhere('user_id', $person->id)?->read_at === null ? 0 : 1) as $person)
                                    <tr>
                                        <td class="text-nowrap"><div class="d-flex align-items-center gap-2"><x-avatar :user="$person" class="assignee-avatar" /> {{ $person->name }}</div></td>
                                        <td class="small text-muted-soft">{{ $person->roles->whereIn('id', $document->roles->modelKeys())->pluck('name')->join(', ') }}</td>
                                        <td>@include('admin.documents._status', ['read' => $document->reads->firstWhere('user_id', $person->id)])</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    @endforeach
