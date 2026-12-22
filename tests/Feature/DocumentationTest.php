<?php

use App\DocumentGuides;
use App\Models\Document;
use App\Models\DocumentRead;
use App\Models\Rfq;
use App\Models\Role as AppRole;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    Storage::fake(Document::DISK);

    foreach ([...Rfq::WORKFLOW_ROLES, 'Admin'] as $role) {
        Role::findOrCreate($role);
    }
});

/**
 * The id of the role the code calls $role.
 */
function docRoleId(string $role): int
{
    return AppRole::findBySlug(AppRole::slugFor($role))->id;
}

/**
 * A document given to $roles, its PDF on the disk.
 *
 * @param  array<int, string>  $roles
 */
function documentFor(array $roles, string $title = 'Data Entry handbook'): Document
{
    $document = Document::factory()->create(['title' => $title]);
    Storage::disk(Document::DISK)->put($document->path, '%PDF-1.4 handbook');
    DocumentGuides::giveTo($document, array_map(docRoleId(...), $roles));

    return $document;
}

// ---- Uploading and giving to roles ---------------------------------------------

it('lets an Admin upload a document and give it to roles', function () {
    $admin = userWithRole('Admin');

    test()->actingAs($admin)->post(route('admin.documents.store'), [
        'title' => 'Data Entry handbook',
        'description' => 'How to enter line items.',
        'file' => UploadedFile::fake()->create('handbook.pdf', 120, 'application/pdf'),
        'roles' => [docRoleId('Data Entry'), docRoleId('Sourcing')],
    ])->assertRedirect(route('admin.documents.index', ['tab' => 'manage']))->assertSessionHasNoErrors();

    $document = Document::query()->sole();

    expect($document->only(['title', 'description', 'original_name', 'mime_type', 'uploaded_by']))->toBe([
        'title' => 'Data Entry handbook',
        'description' => 'How to enter line items.',
        'original_name' => 'handbook.pdf',
        'mime_type' => 'application/pdf',
        'uploaded_by' => $admin->id,
    ])
        ->and($document->roles->pluck('slug')->sort()->values()->all())->toBe(['data-entry', 'sourcing']);

    Storage::disk(Document::DISK)->assertExists($document->path);
});

it('refuses a file that could run in the browser, a missing title or file, and anyone without documents.manage', function () {
    $admin = userWithRole('Admin');

    test()->actingAs($admin)->post(route('admin.documents.store'), [
        'title' => 'Page',
        'file' => UploadedFile::fake()->create('page.html', 4, 'text/html'),
    ])->assertSessionHasErrorsIn('createDocument', ['file']);

    test()->actingAs($admin)->post(route('admin.documents.store'), ['title' => ''])
        ->assertSessionHasErrorsIn('createDocument', ['title' => 'Give the document a title.', 'file' => 'Choose the file to upload.']);

    $dataEntry = userWithRole('Data Entry');
    $document = documentFor(['Data Entry']);

    test()->actingAs($dataEntry)->post(route('admin.documents.store'), ['title' => 'Mine', 'file' => UploadedFile::fake()->create('mine.pdf', 4, 'application/pdf')])->assertForbidden();
    test()->actingAs($dataEntry)->post(route('admin.documents.guides.add', AppRole::findBySlug('sourcing')), ['document_id' => $document->id])->assertForbidden();
    test()->actingAs($dataEntry)->put(route('admin.documents.update', $document), ['title' => 'Renamed'])->assertForbidden();
    test()->actingAs($dataEntry)->delete(route('admin.documents.destroy', $document))->assertForbidden();

    expect(Document::query()->count())->toBe(1)
        ->and($document->fresh()->roles)->toHaveCount(1);
});

it('lets an Admin build each role\'s guide: add a step, move it, take it off', function () {
    $admin = userWithRole('Admin');
    $role = AppRole::findBySlug('data-entry');
    $handbook = documentFor(['Data Entry']);
    $checklist = documentFor(['Data Entry'], 'Line item checklist');
    $policy = documentFor([], 'Leave policy');

    expect(DocumentGuides::documentsOf($role)->pluck('title')->all())->toBe(['Data Entry handbook', 'Line item checklist']);

    test()->actingAs($admin)->post(route('admin.documents.guides.add', $role), ['document_id' => $policy->id])
        ->assertRedirect(route('admin.documents.index', ['tab' => 'guides', 'role' => $role->id]))->assertSessionHasNoErrors();
    test()->actingAs($admin)->patch(route('admin.documents.guides.move', [$role, $policy]), ['direction' => 'up']);
    test()->actingAs($admin)->patch(route('admin.documents.guides.move', [$role, $policy]), ['direction' => 'up']);
    test()->actingAs($admin)->patch(route('admin.documents.guides.move', [$role, $policy]), ['direction' => 'up']);

    expect(DocumentGuides::documentsOf($role)->pluck('title')->all())->toBe(['Leave policy', 'Data Entry handbook', 'Line item checklist']);

    test()->actingAs($admin)->patch(route('admin.documents.guides.move', [$role, $handbook]), ['direction' => 'down']);
    test()->actingAs($admin)->delete(route('admin.documents.guides.remove', [$role, $policy]));

    expect(DocumentGuides::documentsOf($role)->pluck('title')->all())->toBe(['Line item checklist', 'Data Entry handbook'])
        ->and(Document::query()->whereKey($policy->id)->exists())->toBeTrue();

    test()->actingAs($admin)->get(route('admin.documents.index', ['tab' => 'guides', 'role' => $role->id]))->assertOk()
        ->assertSee('Data Entry guide')
        ->assertSeeInOrder(['Line item checklist', 'Data Entry handbook', 'Add a step', 'Leave policy']);

    test()->actingAs(userWithRole('Data Entry'))->post(route('admin.documents.guides.add', $role), ['document_id' => $policy->id])->assertForbidden();
});

it('never gives a document to Admin, nor lists Admin among the guides', function () {
    $admin = userWithRole('Admin');
    $document = documentFor(['Data Entry']);

    test()->actingAs($admin)->post(route('admin.documents.store'), [
        'title' => 'For Admin',
        'file' => UploadedFile::fake()->create('admin.pdf', 10, 'application/pdf'),
        'roles' => [docRoleId('Admin')],
    ])->assertSessionHasErrorsIn('createDocument', ['roles.0' => 'Documents can be given to any role but Admin.']);

    test()->actingAs($admin)->post(route('admin.documents.guides.add', AppRole::findBySlug('admin')), ['document_id' => $document->id])->assertNotFound();

    test()->actingAs($admin)->get(route('admin.documents.index', ['tab' => 'guides']))->assertOk()
        ->assertDontSee('href="'.e(route('admin.documents.index', ['tab' => 'guides', 'role' => docRoleId('Admin')])).'"', false)
        ->assertSee('href="'.e(route('admin.documents.index', ['tab' => 'guides', 'role' => docRoleId('Sourcing')])).'"', false);

    test()->actingAs($admin)->get(route('admin.documents.index'))->assertOk()
        ->assertDontSee('id="create-document-role-'.docRoleId('Admin').'"', false);
});

it('takes Admin off the documents given to it, and numbers the steps there are by upload', function () {
    $migration = require database_path('migrations/2026_12_21_235721_add_position_to_document_role_table.php');
    $first = Document::factory()->create();
    $second = Document::factory()->create();
    $migration->down();

    DB::table('document_role')->insert([
        ['document_id' => $second->id, 'role_id' => docRoleId('Data Entry')],
        ['document_id' => $first->id, 'role_id' => docRoleId('Data Entry')],
        ['document_id' => $first->id, 'role_id' => docRoleId('Admin')],
    ]);

    $migration->up();

    expect(DB::table('document_role')->where('role_id', docRoleId('Admin'))->exists())->toBeFalse()
        ->and(DB::table('document_role')->orderBy('position')->pluck('document_id')->all())->toBe([$first->id, $second->id])
        ->and(DB::table('document_role')->orderBy('position')->pluck('position')->all())->toBe([1, 2]);
});

it('edits a document, replacing its file, and deletes one with its file and reads', function () {
    $admin = userWithRole('Admin');
    $document = documentFor(['Data Entry']);
    $oldPath = $document->path;

    test()->actingAs($admin)->put(route('admin.documents.update', $document), [
        'title' => 'Handbook, 2nd edition',
        'file' => UploadedFile::fake()->create('handbook-2.pdf', 50, 'application/pdf'),
        'roles' => [docRoleId('Sourcing')],
    ])->assertSessionHasNoErrors();

    $document->refresh();
    expect($document->title)->toBe('Handbook, 2nd edition')
        ->and($document->original_name)->toBe('handbook-2.pdf')
        ->and($document->roles->pluck('slug')->all())->toBe(['sourcing']);
    Storage::disk(Document::DISK)->assertMissing($oldPath);
    Storage::disk(Document::DISK)->assertExists($document->path);

    $document->markReadBy(userWithRole('Sourcing'));

    test()->actingAs($admin)->delete(route('admin.documents.destroy', $document))->assertSessionHas('status');

    expect(Document::query()->count())->toBe(0)
        ->and(DocumentRead::query()->count())->toBe(0);
    Storage::disk(Document::DISK)->assertMissing($document->path);
});

// ---- Reading ---------------------------------------------------------------------------

it('puts Documentation in the sidebar of the roles given a document, with how many they haven\'t read', function () {
    documentFor(['Data Entry']);
    documentFor(['Data Entry'], 'Leave policy');
    documentFor(['Sourcing'], 'Sourcing guide');

    test()->actingAs(userWithRole('Data Entry'))->get(route('admin.settings.edit'))
        ->assertSee('href="'.route('admin.documents.index').'"', false)
        ->assertSee('title="2 not read yet"', false);

    test()->actingAs(userWithRole('Business Development'))->get(route('admin.settings.edit'))
        ->assertDontSee('href="'.route('admin.documents.index').'"', false);

    test()->actingAs(userWithRole('Admin'))->get(route('admin.settings.edit'))
        ->assertSee('href="'.route('admin.documents.index').'"', false);
});

it('lists only the documents given to their roles, with no managing', function () {
    documentFor(['Data Entry']);
    documentFor(['Sourcing'], 'Sourcing guide');

    test()->actingAs(userWithRole('Data Entry'))->get(route('admin.documents.index', ['tab' => 'manage']))->assertOk()
        ->assertSee('Data Entry handbook')
        ->assertDontSee('Sourcing guide')
        ->assertDontSee('Upload document')
        ->assertDontSee('Role guides');

    test()->actingAs(userWithRole('Business Development'))->get(route('admin.documents.index'))->assertOk()
        ->assertSee('No documents have been given to your role yet.');
});

it('notes the first time they open it, and lets them mark it read only after', function () {
    $morgan = userWithRole('Data Entry');
    $document = documentFor(['Data Entry']);

    test()->actingAs($morgan)->from(route('admin.documents.index'))->patch(route('admin.documents.read', $document))
        ->assertRedirect(route('admin.documents.index'))
        ->assertSessionHas('error');
    expect($document->readBy($morgan))->toBeNull();

    test()->travelTo(now()->setTime(9, 0));
    test()->actingAs($morgan)->get(route('admin.documents.show', $document))->assertOk()
        ->assertSee('Mark as read')
        ->assertSee('src="'.route('admin.documents.file', $document).'"', false);
    $openedAt = $document->readBy($morgan)->opened_at;

    test()->travelTo(now()->addHour());
    test()->actingAs($morgan)->get(route('admin.documents.show', $document))->assertOk();
    expect($document->readBy($morgan)->opened_at->equalTo($openedAt))->toBeTrue();

    test()->actingAs($morgan)->patch(route('admin.documents.read', $document))->assertSessionHas('status', 'Marked "Data Entry handbook" as read.');
    $readAt = $document->readBy($morgan)->read_at;

    test()->travelTo(now()->addHour());
    test()->actingAs($morgan)->patch(route('admin.documents.read', $document));

    expect($readAt)->not->toBeNull()
        ->and($document->readBy($morgan)->read_at->equalTo($readAt))->toBeTrue()
        ->and($morgan->unreadDocumentCount())->toBe(0);

    test()->actingAs($morgan)->get(route('admin.documents.index'))->assertOk()
        ->assertSee('Read · ', false)
        ->assertDontSee('title="1 not read yet"', false);
});

it('serves the file to those it\'s for and its managers only — downloading counts as opening', function () {
    $morgan = userWithRole('Data Entry');
    $document = documentFor(['Data Entry']);

    $shown = test()->actingAs($morgan)->get(route('admin.documents.file', $document))->assertOk();
    expect($shown->headers->get('Content-Type'))->toBe('application/pdf')
        ->and($shown->headers->get('Content-Disposition'))->toStartWith('inline')
        ->and($shown->headers->get('X-Content-Type-Options'))->toBe('nosniff');

    expect(test()->actingAs($morgan)->get(route('admin.documents.file', [$document, 'download' => 1]))->headers->get('Content-Disposition'))->toStartWith('attachment');
    expect($document->readBy($morgan)->opened_at)->not->toBeNull();

    test()->actingAs(userWithRole('Sourcing'))->get(route('admin.documents.file', $document))->assertForbidden();
    test()->actingAs(userWithRole('Sourcing'))->get(route('admin.documents.show', $document))->assertForbidden();
    test()->actingAs(userWithRole('Sourcing'))->patch(route('admin.documents.read', $document))->assertForbidden();

    $admin = userWithRole('Admin');
    test()->actingAs($admin)->get(route('admin.documents.show', $document))->assertOk()->assertDontSee('Mark as read');
    test()->actingAs($admin)->get(route('admin.documents.file', $document))->assertOk();
    expect($document->readBy($admin))->toBeNull();
});

it('shows the Admin who has read each document, of those it\'s for now', function () {
    $document = documentFor(['Data Entry']);
    $morgan = tap(userWithRole('Data Entry'))->update(['name' => 'Morgan Ito']);
    $sam = tap(userWithRole('Data Entry'))->update(['name' => 'Sam Rivera']);
    tap(userWithRole('Data Entry'))->forceFill(['deactivated_at' => now()])->save();
    $document->markReadBy($morgan);
    $document->markOpenedBy($sam);

    test()->actingAs(userWithRole('Admin'))->get(route('admin.documents.index'))->assertOk()
        ->assertSee('1 of 2')
        ->assertSee('Who has read "Data Entry handbook"', false)
        ->assertSeeInOrder(['Sam Rivera', 'Opened · not marked read', 'Morgan Ito', 'Read · '], false);
});

// ---- Step by step ------------------------------------------------------------------------

it('opens each step of their guide only once the one before it is read', function () {
    $morgan = userWithRole('Data Entry');
    $handbook = documentFor(['Data Entry']);
    $checklist = documentFor(['Data Entry'], 'Line item checklist');
    $policy = documentFor(['Data Entry'], 'Leave policy');
    $guide = docRoleId('Data Entry');

    // Step 2 stays shut while step 1 isn't read.
    test()->actingAs($morgan)->get(route('admin.documents.show', $checklist))
        ->assertRedirect(route('admin.documents.index'))
        ->assertSessionHas('error', '"Line item checklist" opens once you\'ve read "Data Entry handbook" — read the steps in order.');
    test()->actingAs($morgan)->get(route('admin.documents.file', $checklist))->assertForbidden();
    test()->actingAs($morgan)->patch(route('admin.documents.read', $checklist))->assertForbidden();
    expect($checklist->readBy($morgan))->toBeNull();

    test()->actingAs($morgan)->get(route('admin.documents.index'))->assertOk()
        ->assertSeeInOrder(['Data Entry guide', '0 of 3 read', 'Data Entry handbook', 'Start reading', 'Line item checklist', 'Locked', 'Leave policy', 'Locked']);

    // Reading step 1: Next is there, but can't be pressed till it's marked read.
    $page = test()->actingAs($morgan)->get(route('admin.documents.show', [$handbook, 'guide' => $guide]))->assertOk()
        ->assertSee('Step 1 of 3 · Data Entry guide')
        ->assertSee('data-confirm="Have you finished reading &quot;Data Entry handbook&quot;? Once it\'s marked read, the next step opens."', false)
        ->getContent();
    expect($page)->toMatch('/<button type="button" class="btn btn-sm btn-primary text-nowrap" disabled data-next-step>\s*Next: Line item checklist/');

    test()->actingAs($morgan)->patch(route('admin.documents.read', $handbook))->assertSessionHas('status');

    test()->actingAs($morgan)->get(route('admin.documents.show', [$handbook, 'guide' => $guide]))->assertOk()
        ->assertSee('href="'.route('admin.documents.show', [$checklist, 'guide' => $guide]).'" class="btn btn-sm btn-primary text-nowrap" data-next-step', false);

    // Step 2 is open now; step 3 still isn't.
    test()->actingAs($morgan)->get(route('admin.documents.show', [$checklist, 'guide' => $guide]))->assertOk()->assertSee('Step 2 of 3');
    test()->actingAs($morgan)->get(route('admin.documents.show', $policy))->assertRedirect(route('admin.documents.index'));

    test()->actingAs($morgan)->patch(route('admin.documents.read', $checklist));
    test()->actingAs($morgan)->get(route('admin.documents.show', [$policy, 'guide' => $guide]))->assertOk()
        ->assertSee('Step 3 of 3')
        ->assertDontSee('data-next-step', false);
    test()->actingAs($morgan)->patch(route('admin.documents.read', $policy));

    test()->actingAs($morgan)->get(route('admin.documents.show', [$policy, 'guide' => $guide]))->assertOk()
        ->assertSee("It's the last step of the Data Entry guide.", false)
        ->assertSee('Back to my guides');
    test()->actingAs($morgan)->get(route('admin.documents.index'))->assertSee('Finished — every step read');
});

it('keeps a step they\'ve read open, whatever the steps are moved to', function () {
    $morgan = userWithRole('Data Entry');
    $handbook = documentFor(['Data Entry']);
    $checklist = documentFor(['Data Entry'], 'Line item checklist');
    $handbook->markReadBy($morgan);

    // The Admin puts the checklist first: the handbook, read, stays open.
    DocumentGuides::move(AppRole::findBySlug('data-entry'), $checklist, 'up');

    test()->actingAs($morgan)->get(route('admin.documents.show', $handbook))->assertOk()->assertSee('Step 2 of 2');
    test()->actingAs($morgan)->get(route('admin.documents.show', $checklist))->assertOk()->assertSee('Step 1 of 2');
});

it('counts a step read in every guide of theirs it\'s in', function () {
    $both = tap(userWithRole('Data Entry'))->assignRole('Sourcing');
    $shared = documentFor(['Data Entry', 'Sourcing'], 'Company rules');
    $sourcingNext = documentFor(['Sourcing'], 'Supplier call guide');

    test()->actingAs($both)->get(route('admin.documents.show', $sourcingNext))->assertRedirect(route('admin.documents.index'));

    $shared->markReadBy($both);

    test()->actingAs($both)->get(route('admin.documents.show', $sourcingNext))->assertOk()->assertSee('Step 2 of 2 · Sourcing guide');
    test()->actingAs($both)->get(route('admin.documents.index'))->assertOk()
        ->assertSeeInOrder(['Data Entry guide', 'Finished — every step read', 'Sourcing guide', '1 of 2 read']);
});

it('shows the Admin how far each person in the role has read its guide', function () {
    $morgan = tap(userWithRole('Data Entry'))->update(['name' => 'Morgan Ito']);
    $sam = tap(userWithRole('Data Entry'))->update(['name' => 'Sam Rivera']);
    $handbook = documentFor(['Data Entry']);
    $checklist = documentFor(['Data Entry'], 'Line item checklist');
    $handbook->markReadBy($morgan);
    $checklist->markReadBy($morgan);
    $handbook->markReadBy($sam);

    test()->actingAs(userWithRole('Admin'))->get(route('admin.documents.index', ['tab' => 'guides', 'role' => docRoleId('Data Entry')]))->assertOk()
        ->assertSeeInOrder(['Who has read it', 'Sam Rivera', '1 of 2 read', 'Morgan Ito', 'Finished']);
});
