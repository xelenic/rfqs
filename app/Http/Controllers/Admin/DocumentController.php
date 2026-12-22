<?php

namespace App\Http\Controllers\Admin;

use App\DocumentGuides;
use App\Http\Controllers\Controller;
use App\Models\Document;
use App\Models\DocumentRead;
use App\Models\Role;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The Documentation page, since 2026-12-21 at the user's request. Whoever
 * has documents.manage (Admin to begin with) uploads documents (Documents
 * tab) and puts them in order as each role's step-by-step guide (Role guides
 * tab, App\DocumentGuides, since 2026-12-22) — any role but Admin. Everyone
 * in a role reads its guide in order under My guides: a step opens once the
 * one before it is marked read, and they mark a step read once they've
 * opened it and confirm they've finished it.
 */
class DocumentController extends Controller
{
    /**
     * The page's tabs: their own guides, and — with documents.manage — every
     * document, and each role's guide.
     */
    private const TABS = ['mine', 'manage', 'guides'];

    public function index(Request $request): View
    {
        $user = $request->user();
        $manages = $user->canManageDocuments();
        $guides = DocumentGuides::for($user);

        // Anyone signed in may open it — with nothing given to their roles,
        // it says so (the sidebar only links it once there's something).
        $tab = in_array($request->query('tab'), self::TABS, true) ? $request->query('tab') : ($manages ? 'manage' : 'mine');
        $tab = $manages ? $tab : 'mine';

        $roles = $manages ? DocumentGuides::roles() : collect();
        $guideRole = $tab === 'guides' ? ($roles->firstWhere('id', $request->integer('role')) ?? $roles->first()) : null;
        $guideSteps = $guideRole ? DocumentGuides::documentsOf($guideRole) : collect();

        return view('admin.documents.index', [
            'tab' => $tab,
            'manages' => $manages,
            'guides' => $guides,
            'documents' => $manages ? Document::query()->with(['roles', 'uploader', 'reads'])->latest()->get() : collect(),
            'people' => $manages ? User::query()->active()->with('roles')->orderBy('name')->get() : collect(),
            'roles' => $roles,
            'guideRole' => $guideRole,
            'guideSteps' => $guideSteps,
            'guideProgress' => $guideRole ? $this->progressThrough($guideRole, $guideSteps->modelKeys()) : collect(),
            // Each document's step in each role's guide.
            'stepNumbers' => $manages
                ? DB::table('document_role')->orderBy('position')->orderBy('document_id')->get(['role_id', 'document_id'])->groupBy('role_id')
                    ->map(fn ($rows) => $rows->pluck('document_id')->flip()->map(fn (int $index) => $index + 1)->all())
                    ->all()
                : [],
            'extensions' => Document::EXTENSIONS,
            'maxMegabytes' => intdiv(Document::MAX_KILOBYTES, 1024),
        ]);
    }

    /**
     * Uploads a document, and puts it at the end of the guide of each role
     * ticked, if any.
     */
    public function store(Request $request): RedirectResponse
    {
        $this->abortUnlessManages($request);

        $validated = $request->validateWithBag('createDocument', $this->rules() + [
            'file' => ['required', 'file', 'mimes:'.implode(',', Document::EXTENSIONS), 'max:'.Document::MAX_KILOBYTES],
        ], $this->messages());

        $file = $request->file('file');

        $document = DB::transaction(function () use ($request, $validated, $file) {
            $document = Document::query()->create([
                'title' => $validated['title'],
                'description' => $validated['description'] ?? null,
                'path' => $file->store(Document::DIRECTORY, Document::DISK),
                'original_name' => $file->getClientOriginalName(),
                'mime_type' => $file->getMimeType(),
                'size' => $file->getSize(),
                'uploaded_by' => $request->user()->id,
            ]);

            DocumentGuides::giveTo($document, $validated['roles'] ?? []);

            return $document;
        });

        return redirect()->route('admin.documents.index', ['tab' => 'manage'])
            ->with('status', ($validated['roles'] ?? []) !== []
                ? "Uploaded \"{$document->title}\" — it's the last step of the guides of the roles you gave it to. Change its place on Role guides."
                : "Uploaded \"{$document->title}\". Add it to a role's guide on Role guides, so they can read it.");
    }

    /**
     * Changes a document's title, description and roles — and its file, if a
     * new one is chosen. A role it's new to gets it as its guide's last step.
     * Who has read it stays as it was.
     */
    public function update(Request $request, Document $document): RedirectResponse
    {
        $this->abortUnlessManages($request);

        $validated = $request->validateWithBag('editDocument', $this->rules() + [
            'file' => ['nullable', 'file', 'mimes:'.implode(',', Document::EXTENSIONS), 'max:'.Document::MAX_KILOBYTES],
        ], $this->messages());

        $previousPath = null;
        $changes = ['title' => $validated['title'], 'description' => $validated['description'] ?? null];

        if ($file = $request->file('file')) {
            $previousPath = $document->path;
            $changes += [
                'path' => $file->store(Document::DIRECTORY, Document::DISK),
                'original_name' => $file->getClientOriginalName(),
                'mime_type' => $file->getMimeType(),
                'size' => $file->getSize(),
            ];
        }

        DB::transaction(function () use ($document, $changes, $validated) {
            $document->update($changes);
            DocumentGuides::giveTo($document, $validated['roles'] ?? []);
        });

        if ($previousPath !== null) {
            Storage::disk(Document::DISK)->delete($previousPath);
        }

        return redirect()->route('admin.documents.index', ['tab' => 'manage'])->with('status', "Saved \"{$document->title}\".");
    }

    /**
     * Deletes a document, its file and who had read it — and its step in
     * every guide, the steps after it moving up one.
     */
    public function destroy(Request $request, Document $document): RedirectResponse
    {
        $this->abortUnlessManages($request);

        $document->delete();

        return redirect()->route('admin.documents.index', ['tab' => 'manage'])->with('status', "Deleted \"{$document->title}\".");
    }

    /**
     * Adds a document as the last step of $role's guide.
     */
    public function addStep(Request $request, Role $role): RedirectResponse
    {
        $this->abortUnlessManages($request);
        abort_if($role->slug === DocumentGuides::GUIDELESS_ROLE, 404);

        $validated = $request->validateWithBag('guide', [
            'document_id' => ['required', 'integer', Rule::exists('documents', 'id')],
        ], [
            'document_id.required' => 'Choose a document to add.',
        ]);

        $document = Document::query()->findOrFail($validated['document_id']);
        DocumentGuides::append($document, $role->id);

        return $this->backToGuide($role, "Added \"{$document->title}\" as the last step of {$role->name}'s guide.");
    }

    /**
     * Moves a step of $role's guide one place earlier or later (direction
     * 'up' or 'down').
     */
    public function moveStep(Request $request, Role $role, Document $document): RedirectResponse
    {
        $this->abortUnlessManages($request);

        $validated = $request->validate(['direction' => ['required', Rule::in(['up', 'down'])]]);

        DocumentGuides::move($role, $document, $validated['direction']);

        return $this->backToGuide($role, "Moved \"{$document->title}\" ".($validated['direction'] === 'up' ? 'up' : 'down').'.');
    }

    /**
     * Takes a document off $role's guide — the document itself stays.
     */
    public function removeStep(Request $request, Role $role, Document $document): RedirectResponse
    {
        $this->abortUnlessManages($request);

        DB::table('document_role')->where('role_id', $role->id)->where('document_id', $document->id)->delete();

        return $this->backToGuide($role, "Took \"{$document->title}\" off {$role->name}'s guide.");
    }

    /**
     * A document's page: the document itself — shown in place where the
     * browser can, else to download — and, for someone reading it as a step
     * of their guide (?guide=role id), which step it is, Mark as read, and
     * the next step, open once this one is read. Opening it notes that they
     * have (Document::markOpenedBy()). A step still locked sends them back
     * to their guides.
     */
    public function show(Request $request, Document $document): View|RedirectResponse
    {
        $user = $request->user();
        $step = DocumentGuides::stepOf($user, $document, $request->integer('guide') ?: null);

        if (! $user->canManageDocuments()) {
            abort_if($step === null, 403, 'This document isn\'t given to your role.');

            if (! $step['step']['unlocked']) {
                return redirect()->route('admin.documents.index')
                    ->with('error', "\"{$document->title}\" opens once you've read \"{$step['blockedBy']->title}\" — read the steps in order.");
            }
        }

        if ($step !== null && $step['step']['unlocked']) {
            $document->markOpenedBy($user);
        }

        return view('admin.documents.show', [
            'document' => $document->load('uploader'),
            'step' => $step,
            'read' => $step !== null ? $document->readBy($user) : null,
            'manages' => $user->canManageDocuments(),
        ]);
    }

    /**
     * The document's file: shown in place where the browser can — unless
     * ?download — else downloaded. Never run as a page (nosniff, and no HTML
     * or SVG is let in). Only for its managers, and those whose guide has it
     * open to them. Downloading it counts as opening it.
     */
    public function file(Request $request, Document $document): StreamedResponse
    {
        $user = $request->user();

        abort_unless($document->canBeOpenedBy($user), 403, 'This document isn\'t open to you yet.');

        $disk = Storage::disk(Document::DISK);

        abort_unless($disk->exists($document->path), 404);

        if (DocumentGuides::isUnlockedFor($user, $document)) {
            $document->markOpenedBy($user);
        }

        $headers = ['X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store'];

        return $document->isShownInPlace() && ! $request->boolean('download')
            ? $disk->response($document->path, $document->original_name, $headers + ['Content-Type' => $document->mime_type])
            : $disk->download($document->path, $document->original_name, $headers);
    }

    /**
     * Marks a step read — by someone whose guide has it open to them, who
     * has opened it — which opens the next step. Back to where they marked it.
     */
    public function markRead(Request $request, Document $document): RedirectResponse
    {
        $user = $request->user();

        abort_unless(DocumentGuides::isUnlockedFor($user, $document), 403, 'This document isn\'t open to you yet.');

        if ($document->readBy($user)?->opened_at === null) {
            return back()->with('error', "Open \"{$document->title}\" first — you can mark it read once you've been through it.");
        }

        $document->markReadBy($user);

        return back()->with('status', "Marked \"{$document->title}\" as read.");
    }

    /**
     * How far each person in $role is through its guide — steps read of
     * $documentIds — the least far first.
     *
     * @param  array<int, int>  $documentIds
     * @return Collection<int, array{person: User, read: int}>
     */
    private function progressThrough(Role $role, array $documentIds): Collection
    {
        $people = User::query()->active()->whereHas('roles', fn ($roles) => $roles->whereKey($role->id))->orderBy('name')->get();
        $read = DocumentRead::query()->whereIn('document_id', $documentIds)->whereIn('user_id', $people->modelKeys())->whereNotNull('read_at')
            ->selectRaw('user_id, count(*) as steps')->groupBy('user_id')->pluck('steps', 'user_id');

        return $people->map(fn (User $person) => ['person' => $person, 'read' => (int) ($read[$person->id] ?? 0)])
            ->sortBy('read')
            ->values();
    }

    /**
     * What a document's title, description and roles must be — any role but
     * Admin.
     *
     * @return array<string, array<int, mixed>>
     */
    private function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:160'],
            'description' => ['nullable', 'string', 'max:2000'],
            'roles' => ['array'],
            'roles.*' => ['integer', $this->guideRole()],
        ];
    }

    /**
     * A role that can have a guide: one there, and not Admin.
     */
    private function guideRole(): Exists
    {
        return Rule::exists('roles', 'id')->where(fn ($query) => $query->where('slug', '!=', DocumentGuides::GUIDELESS_ROLE));
    }

    /**
     * @return array<string, string>
     */
    private function messages(): array
    {
        $types = strtoupper(implode(', ', Document::EXTENSIONS));
        $megabytes = intdiv(Document::MAX_KILOBYTES, 1024);

        return [
            'title.required' => 'Give the document a title.',
            'roles.*.exists' => 'Documents can be given to any role but Admin.',
            'file.required' => 'Choose the file to upload.',
            'file.file' => "Choose a file — {$types}.",
            'file.uploaded' => "The file didn't upload — keep it under {$megabytes} MB and try again.",
            'file.mimes' => "That type of file can't be uploaded. Choose one of: {$types}.",
            'file.max' => "Keep the file under {$megabytes} MB.",
        ];
    }

    private function backToGuide(Role $role, string $status): RedirectResponse
    {
        return redirect()->route('admin.documents.index', ['tab' => 'guides', 'role' => $role->id])->with('status', $status);
    }

    private function abortUnlessManages(Request $request): void
    {
        abort_unless($request->user()->canManageDocuments(), 403, 'Your role can\'t manage the documentation.');
    }
}
