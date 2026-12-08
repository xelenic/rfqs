<?php

use App\Models\Rfq;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

uses(LazilyRefreshDatabase::class);

// The RFQ list looks up its Sourcing and Senior Operations members, so every
// workflow role has to exist whether or not anyone holds it.
beforeEach(function () {
    foreach (Rfq::WORKFLOW_ROLES as $role) {
        Role::findOrCreate($role);
    }
});

function indexUrl(array $query): string
{
    return route('admin.rfqs.index', $query);
}

it('groups the workflow by role in the Admin sidebar', function () {
    $response = test()->actingAs(userWithRole('Admin'))
        ->get(indexUrl(['status' => 'Pending']))
        ->assertOk();

    // A node for each role, the "RFQ Management" parent they all hang from,
    // Human Resource after it, with HR Executive under it, then Reports with
    // its five groups (Sourcing, Data Entry, Marketing, General Manager, RFQ tracking).
    expect(substr_count($response->getContent(), 'sidebar-group-title'))->toBe(count(Rfq::WORKFLOW_ROLES) + 9);

    foreach ([
        ['status' => 'Pending', 'view' => 'closing', 'role' => 'business-development'],
        ['status' => 'Pending', 'view' => 'returns', 'role' => 'business-development'],
        ['status' => 'Pending', 'role' => 'hbds-operations'],
        ['status' => 'Pending', 'view' => 'review', 'role' => 'hbds-operations'],
        ['status' => 'Pending', 'role' => 'sourcing'],
        ['status' => 'Pending', 'view' => 'returns', 'role' => 'sourcing'],
        ['status' => 'Pending', 'role' => 'data-entry'],
        ['status' => 'Pending', 'role' => 'head-of-business-development'],
        ['status' => 'Pending', 'role' => 'gms-operations'],
        ['status' => 'Pending', 'role' => 'general-manager'],
    ] as $query) {
        $response->assertSee(e(indexUrl($query)), false);
    }
});

it('hangs every role\'s group under one "RFQ Management" parent node', function () {
    $html = test()->actingAs(userWithRole('Admin'))
        ->get(indexUrl(['status' => 'Pending']))
        ->assertOk()
        ->assertSee('RFQ Management')
        ->getContent();

    // The parent is one collapsible node of its own…
    expect($html)->toContain('data-bs-target="#sidebar-group-role-stages"')
        ->toContain('<div class="collapse show sidebar-group-children" id="sidebar-group-role-stages">');

    // …with every role's group inside it, and nothing else of the sidebar's.
    $parent = Str::between($html, 'id="sidebar-group-role-stages">', '<script>');

    foreach (Rfq::WORKFLOW_ROLES as $role) {
        expect($parent)->toContain('data-sidebar-group="'.Str::slug($role).'"');
    }
    expect($parent)->not->toContain('href="'.route('admin.dashboard').'"')
        ->not->toContain('href="'.route('admin.messages.index').'"');
});

it('makes each group collapsible, showing its queue count on the heading', function () {
    Rfq::factory()->create(['stage' => 'head_of_bd_review']);
    Rfq::factory()->create(['stage' => 'senior_ops_review']);
    Rfq::factory()->create(['stage' => 'senior_ops_review']);

    $response = test()->actingAs(userWithRole('Admin'))
        ->get(indexUrl(['status' => 'Pending']))
        ->assertOk();

    foreach (Rfq::WORKFLOW_ROLES as $role) {
        $slug = Str::slug($role);

        // Open until someone collapses it.
        $response->assertSee('data-bs-target="#sidebar-group-'.$slug.'"', false)
            ->assertSee('<div class="collapse show sidebar-group-links" id="sidebar-group-'.$slug.'">', false);
    }

    // Senior Operations' two queues add up on its heading — all three RFQs
    // are still unassigned, and two of them are in review — while Head of
    // Business Development's one is its own. A group with nothing waiting
    // shows no count.
    // RFQ Management, the parent, adds all of them up: 5 and 1 make 6.
    $response->assertSee('class="nav-link-count sidebar-group-count" title="5 waiting"', false)
        ->assertSee('class="nav-link-count sidebar-group-count" title="1 waiting"', false)
        ->assertSee('class="nav-link-count sidebar-group-count" title="6 waiting"', false);
    expect(substr_count($response->getContent(), 'sidebar-group-count'))->toBe(3);
});

it('numbers each role\'s step in workflow order, marking the one open and the ones with work waiting', function () {
    Rfq::factory()->create(['stage' => 'head_of_bd_review']);

    $html = test()->actingAs(userWithRole('Admin'))
        ->get(indexUrl(['status' => 'Pending', 'role' => 'sourcing']))
        ->assertOk()
        ->getContent();

    // 1 to 7, in the workflow's order.
    $positions = collect(Rfq::WORKFLOW_ROLES)->map(function (string $role, int $index) use ($html) {
        expect($html)->toContain('<span class="visually-hidden">Stage '.($index + 1).': </span>'.$role.'</span>');

        return strpos($html, 'data-sidebar-group="'.Str::slug($role).'"');
    });
    expect($positions->all())->toBe($positions->sort()->values()->all());

    // Sourcing's page is open; Senior Operations (the RFQ is unassigned) and
    // the Head of Business Development have something waiting; the rest don't.
    expect($html)->toContain('<span class="sidebar-step-number is-current" aria-hidden="true">3</span>')
        ->toContain('<span class="sidebar-step-number is-waiting" aria-hidden="true">2</span>')
        ->toContain('<span class="sidebar-step-number is-waiting" aria-hidden="true">5</span>')
        ->toContain('<span class="sidebar-step-number " aria-hidden="true">4</span>');
});

it('leaves every other role\'s sidebar as it was', function () {
    foreach (['Sourcing', 'HBDs Operations', 'Business Development'] as $role) {
        test()->actingAs(userWithRole($role))
            ->get(indexUrl(['status' => 'Pending']))
            ->assertOk()
            ->assertDontSee('sidebar-group-title', false);
    }
});

it('counts each role\'s queue company-wide', function () {
    [$riley, $sam] = [userWithRole('Sourcing'), userWithRole('Sourcing')];

    Rfq::factory()->create(['stage' => 'senior_ops_review']);
    Rfq::factory()->create(['stage' => 'head_of_bd_review']);
    Rfq::factory()->create(['stage' => 'gm_assistant']);
    Rfq::factory()->create(['stage' => 'gm_review']);
    Rfq::factory()->create(['stage' => 'bd_closing']);

    // One part each with Riley and Sam; Riley's is sent back for rework.
    $split = splitAmong(Rfq::factory()->create(), [1 => $riley, 2 => $sam]);
    $split->returnSourcingPart(1, 'Missing quote', userWithRole('Data Entry'));

    // Sam's finished part is waiting on Data Entry.
    $split->completeSourcingPart(2);

    expect(Rfq::queueCounts())->toBe([
        'closing' => 1,
        'bd_returns' => 0,
        'bd_rejected' => 0,
        // The five stage RFQs have no Sourcing assignees, and neither does anything else…
        'unassigned' => 5,
        'ops_review' => 1,
        'ops_returns' => 0,
        'ops_rejected' => 0,
        // Riley's part was sent back by Data Entry, so it's a return rather than a pending part
        // (not a reviewer's rejection); Sam's is with Data Entry.
        'sourcing_pending' => 0,
        'sourcing_returns' => 1,
        'sourcing_rejected' => 0,
        'data_entry' => 1,
        'data_entry_returns' => 0,
        'data_entry_rejected' => 0,
        'head_of_bd' => 1,
        'head_of_bd_returns' => 0,
        'head_of_bd_rejected' => 0,
        'gm_assistant' => 1,
        'gm_assistant_returns' => 0,
        'gm_assistant_rejected' => 0,
        'gm_review' => 1,
        'gm_rejected' => 0,
        'on_hold' => 0,
        'cancelled' => 0,
    ]);
});

it('shows Admin every Sourcing member\'s open parts on the Sourcing page', function () {
    $admin = userWithRole('Admin');
    [$riley, $sam] = [userWithRole('Sourcing'), userWithRole('Sourcing')];
    $rfq = splitAmong(Rfq::factory()->create(['rfq_number' => 'RFQ2001', 'subject' => 'Chiller replacement']), [1 => $riley, 2 => $sam, 3 => $riley]);
    $rfq->completeSourcingPart(2);

    test()->actingAs($admin)
        ->get(indexUrl(['status' => 'Pending', 'role' => 'sourcing']))
        ->assertOk()
        ->assertSee('Pending RFQs · Sourcing')
        ->assertSee('Chiller replacement')
        ->assertSee('RFQ2001-P1 of P3')
        ->assertSee('RFQ2001-P3 of P3')
        // Sam finished their part, so it's no longer pending.
        ->assertDontSee('RFQ2001-P2 of P3')
        // (Names also sit in the Assign Sourcing modal's pick-list, so match the table cell.)
        ->assertSee('<td>'.e($riley->name).'</td>', false)
        ->assertDontSee('<td>'.e($sam->name).'</td>', false)
        // Admin can mark each open part complete, as its assigned member —
        // Riley's two, not Sam's finished one (see AdminSourcingCompleteTest).
        ->assertSee('data-assignee-id="'.$riley->id.'"', false)
        ->assertDontSee('data-assignee-id="'.$sam->id.'"', false);
});

it('shows Admin the parts sent back on the Sourcing returns page', function () {
    $admin = userWithRole('Admin');
    [$riley, $sam] = [userWithRole('Sourcing'), userWithRole('Sourcing')];
    $rfq = splitAmong(Rfq::factory()->create(['rfq_number' => 'RFQ2002']), [1 => $riley, 2 => $sam]);
    $rfq->returnSourcingPart(2, 'Wrong supplier', userWithRole('Data Entry'));

    test()->actingAs($admin)
        ->get(indexUrl(['status' => 'Pending', 'view' => 'returns', 'role' => 'sourcing']))
        ->assertOk()
        ->assertSee('Returns · Sourcing')
        ->assertSee('RFQ2002-P2 of P2')
        ->assertSee('Wrong supplier')
        ->assertSee('<td>'.e($sam->name).'</td>', false)
        ->assertDontSee('RFQ2002-P1 of P2');
});

it('opens each stage\'s own queue for Admin', function (string $slug, string $stage, string $heading) {
    $inQueue = Rfq::factory()->create(['stage' => $stage, 'subject' => 'In this queue']);
    Rfq::factory()->create(['stage' => 'closed', 'status' => 'Pending', 'subject' => 'Somewhere else']);

    test()->actingAs(userWithRole('Admin'))
        ->get(indexUrl(['status' => 'Pending', 'role' => $slug]))
        ->assertOk()
        ->assertSee($heading)
        ->assertSee('In this queue')
        ->assertDontSee('Somewhere else');
})->with([
    'Head of Business Development' => ['head-of-business-development', 'head_of_bd_review', 'Review · Head of Business Development'],
    'GMs Operations' => ['gms-operations', 'gm_assistant', 'Review · GMs Operations'],
    'General Manager' => ['general-manager', 'gm_review', 'Review · General Manager'],
]);

it('opens the second-queue views for Admin', function (string $slug, string $view, string $stage, string $heading) {
    Rfq::factory()->create(['stage' => $stage, 'subject' => 'In this queue']);
    Rfq::factory()->create(['stage' => 'closed', 'status' => 'Pending', 'subject' => 'Somewhere else']);

    test()->actingAs(userWithRole('Admin'))
        ->get(indexUrl(['status' => 'Pending', 'view' => $view, 'role' => $slug]))
        ->assertOk()
        ->assertSee($heading)
        ->assertSee('In this queue')
        ->assertDontSee('Somewhere else');
})->with([
    'Senior Operations review' => ['hbds-operations', 'review', 'senior_ops_review', 'Review · HBDs Operations'],
    'Business Development closing' => ['business-development', 'closing', 'bd_closing', 'Ready to Close · Business Development'],
]);

it('lets Admin work Data Entry\'s queue as Data Entry would', function () {
    $riley = userWithRole('Sourcing');
    splitAmong(Rfq::factory()->create(['rfq_number' => 'RFQ2003']), [1 => $riley])->completeSourcingPart(1);

    test()->actingAs(userWithRole('Admin'))
        ->get(indexUrl(['status' => 'Pending', 'role' => 'data-entry']))
        ->assertOk()
        ->assertSee('Ready for Data Entry · Data Entry')
        ->assertSee('<td>'.e($riley->name).'</td>', false)
        ->assertSee('Assign to Data Entry');
});

it('ignores ?role= for anyone but Admin', function () {
    $ops = userWithRole('HBDs Operations');
    Rfq::factory()->create(['stage' => 'head_of_bd_review', 'subject' => 'Awaiting the Head']);

    test()->actingAs($ops)
        ->get(indexUrl(['status' => 'Pending', 'role' => 'head-of-business-development']))
        ->assertOk()
        ->assertSee('Unassigned RFQs')
        ->assertDontSee('· Head of Business Development');
});

it('keeps Admin on the role page being searched', function () {
    test()->actingAs(userWithRole('Admin'))
        ->get(indexUrl(['status' => 'Pending', 'view' => 'returns', 'role' => 'sourcing']))
        ->assertSee('<input type="hidden" name="role" value="sourcing">', false)
        ->assertSee('<input type="hidden" name="view" value="returns">', false);
});

it('sends Admin back to the role page a save came from', function () {
    $admin = userWithRole('Admin');
    $rfq = Rfq::factory()->create();

    test()->actingAs($admin)
        ->patch(route('admin.rfqs.assign-operations', $rfq), [
            'redirect_status' => 'Pending',
            'redirect_role' => 'hbds-operations',
            'redirect_view' => 'review',
        ])
        ->assertRedirect(indexUrl(['status' => 'Pending', 'role' => 'hbds-operations', 'view' => 'review']));

    // Anything that isn't a workflow role or view is dropped.
    test()->actingAs($admin)
        ->patch(route('admin.rfqs.assign-operations', $rfq), [
            'redirect_status' => 'Pending',
            'redirect_role' => 'nonsense',
            'redirect_view' => 'review',
        ])
        ->assertRedirect(indexUrl(['status' => 'Pending']));

    // …and it's Admin's alone.
    test()->actingAs(userWithRole('HBDs Operations'))
        ->patch(route('admin.rfqs.assign-operations', $rfq), [
            'redirect_status' => 'Pending',
            'redirect_role' => 'sourcing',
        ])
        ->assertRedirect(indexUrl(['status' => 'Pending']));
});

it('leaves Assign Operations off Admin\'s list and RFQ pages, but not off everyone else\'s', function () {
    $rfq = Rfq::factory()->create(['status' => 'Pending']);
    $urls = [indexUrl(['status' => 'Pending']), route('admin.rfqs.show', $rfq)];

    // Admin — including through a role's lens — isn't offered it.
    foreach ([...$urls, indexUrl(['status' => 'Pending', 'role' => 'hbds-operations'])] as $url) {
        test()->actingAs(userWithRole('Admin'))->get($url)->assertOk()
            ->assertDontSee('js-assign-operations-rfq', false);
    }

    // Business Development still is (blurred for them, as ever).
    foreach ($urls as $url) {
        test()->actingAs(userWithRole('Business Development'))->get($url)->assertOk()
            ->assertSee('js-assign-operations-rfq', false);
    }
});

it('gives Admin Attendance and Time Spent under Human Resource\'s HR Executive step, after RFQ Management — not in Senior Operations\' group, or a Reports section', function () {
    $html = test()->actingAs(userWithRole('Admin'))->get(route('admin.attendance.index'))->assertOk()->getContent();
    $humanResource = Str::betweenFirst($html, 'id="sidebar-group-hr-executive">', '</div>');
    $seniorOperations = Str::betweenFirst($html, 'id="sidebar-group-senior-operations">', '</div>');

    expect($html)->toContain('<span class="sidebar-group-name">Human Resource</span>')
        ->and(strpos($html, 'Human Resource</span>'))->toBeGreaterThan(strpos($html, 'RFQ Management</span>'))
        // HR Executive is its one step, numbered 1 — and the current one, with Attendance open.
        ->and(Str::after($html, 'Human Resource</span>'))->toMatch('/<span class="sidebar-step-number is-current" aria-hidden="true">1<\/span>\s*<span class="sidebar-group-name"><span class="visually-hidden">Stage 1: <\/span>HR Executive<\/span>/')
        ->and($humanResource)->toContain('href="'.route('admin.attendance.index').'"')
        ->toContain('href="'.route('admin.reports.time-spent').'"')
        // Open on Attendance: its link is the current one.
        ->toMatch('/href="'.preg_quote(route('admin.attendance.index'), '/').'"\s+class="nav-link active"/')
        ->and($seniorOperations)->not->toContain(route('admin.attendance.index'))
        ->not->toContain(route('admin.reports.time-spent'))
        ->and($html)->not->toContain('<div class="sidebar-section-title">Reports</div>');

    // On Time Spent, that's the current one.
    expect(test()->actingAs(userWithRole('Admin'))->get(route('admin.reports.time-spent'))->assertOk()->getContent())
        ->toMatch('/href="'.preg_quote(route('admin.reports.time-spent'), '/').'"\s+class="nav-link active"/');

    // Senior Operations keeps its own Reports section.
    test()->actingAs(userWithRole('HBDs Operations'))->get(route('admin.dashboard'))->assertOk()
        ->assertSee('<div class="sidebar-section-title">Reports</div>', false)
        ->assertSee(route('admin.attendance.index'))
        ->assertSee(route('admin.reports.time-spent'));
});

it('gives every role\'s group in the Admin sidebar its Closed RFQs, opening only that group', function () {
    $admin = userWithRole('Admin');
    Rfq::factory()->create(['rfq_number' => 'RFQ16001', 'status' => 'Completed', 'stage' => 'closed', 'bd_closed_at' => now()]);

    $html = test()->actingAs($admin)->get(indexUrl(['status' => 'Pending']))->assertOk()->getContent();

    foreach (Rfq::WORKFLOW_ROLES as $role) {
        $group = Str::betweenFirst($html, 'id="sidebar-group-'.Str::slug($role).'">', '</div>');

        expect($group)->toContain('href="'.e(indexUrl(['status' => 'Completed', 'role' => Str::slug($role)])).'"')
            ->toContain('Closed RFQs');
    }

    // Opened from Sourcing's group: the company's closed RFQs, with Sourcing's step the current one.
    $closed = test()->actingAs($admin)->get(indexUrl(['status' => 'Completed', 'role' => 'sourcing']))->assertOk()
        ->assertSee('<title>Closed RFQs', false)
        ->assertSee('RFQ16001')
        ->getContent();

    expect(substr_count($closed, 'sidebar-step-number is-current'))->toBe(1)
        ->and(Str::betweenFirst($closed, 'data-sidebar-group="sourcing"', '</button>'))->toContain('is-current')
        ->and(Str::betweenFirst($closed, 'id="sidebar-group-sourcing">', '</div>'))
        ->toMatch('/href="'.preg_quote(e(indexUrl(['status' => 'Completed', 'role' => 'sourcing'])), '/').'"\s+class="nav-link active"/');
});

it('gives Admin an All RFQs link, to every RFQ whatever its status', function () {
    $admin = userWithRole('Admin');
    Rfq::factory()->create(['rfq_number' => 'RFQ17001']);
    Rfq::factory()->create(['rfq_number' => 'RFQ17002', 'status' => 'Completed', 'stage' => 'closed']);
    Rfq::factory()->create(['rfq_number' => 'RFQ17003', 'status' => Rfq::ON_HOLD]);
    Rfq::factory()->create(['rfq_number' => 'RFQ17004', 'status' => Rfq::CANCELLED]);

    $link = 'href="'.route('admin.rfqs.index').'" class="nav-link';

    // Open on the list itself, and on nothing else.
    test()->actingAs($admin)->get(route('admin.rfqs.index'))->assertOk()
        ->assertSee($link.' active"', false)
        ->assertSee('<title>All RFQs', false)
        ->assertSeeInOrder(['<th>Priority</th>', '<th>Status</th>'], false)
        ->assertSee('RFQ17001')
        ->assertSee('RFQ17002')
        ->assertSee('RFQ17003')
        ->assertSee('RFQ17004');

    test()->actingAs($admin)->get(indexUrl(['status' => 'Pending', 'role' => 'sourcing']))->assertOk()
        ->assertSee($link.' "', false);

    // Admin's, the General Manager's and GMs Operations' (below) and Senior Operations' (RfqStatusFilterTest) alone.
    foreach (['Sourcing', 'Data Entry', 'Business Development', 'Head of Business Development'] as $role) {
        test()->actingAs(userWithRole($role))->get(route('admin.dashboard'))->assertOk()
            ->assertDontSee('All RFQs');
    }
});

it('gives the General Manager an All RFQs link too, to every RFQ whatever its status or stage', function () {
    $gm = userWithRole('General Manager');
    Rfq::factory()->create(['rfq_number' => 'RFQ17101']);
    Rfq::factory()->create(['rfq_number' => 'RFQ17102', 'status' => 'Completed', 'stage' => 'closed']);
    Rfq::factory()->create(['rfq_number' => 'RFQ17103', 'status' => Rfq::ON_HOLD]);
    Rfq::factory()->create(['rfq_number' => 'RFQ17104', 'status' => Rfq::CANCELLED]);
    Rfq::factory()->create(['rfq_number' => 'RFQ17105', 'stage' => 'senior_ops_review']);

    $link = 'href="'.route('admin.rfqs.index').'" class="nav-link';

    test()->actingAs($gm)->get(route('admin.dashboard'))->assertOk()
        ->assertSee($link.' "', false)
        ->assertSee('All RFQs');

    $page = test()->actingAs($gm)->get(route('admin.rfqs.index'))->assertOk()
        ->assertSee($link.' active"', false)
        ->assertSee('<title>All RFQs', false);

    expect(pageMain($page))->toContain('RFQ17101')
        ->toContain('RFQ17102')
        ->toContain('RFQ17103')
        ->toContain('RFQ17104')
        ->toContain('RFQ17105');

    // Each opens for them.
    foreach (Rfq::query()->get() as $rfq) {
        test()->actingAs($gm)->get(route('admin.rfqs.show', $rfq))->assertOk();
    }

    // Their own Review queue stays as it was.
    test()->actingAs($gm)->get(route('admin.rfqs.index', ['status' => 'Pending']))->assertOk()
        ->assertSee('<title>Review', false)
        ->assertSee($link.' "', false);
});

it('gives GMs Operations an All RFQs link too, to every RFQ whatever its status or stage', function () {
    $gmsOperations = userWithRole('GMs Operations');
    Rfq::factory()->create(['rfq_number' => 'RFQ17201']);
    Rfq::factory()->create(['rfq_number' => 'RFQ17202', 'status' => 'Completed', 'stage' => 'closed']);
    Rfq::factory()->create(['rfq_number' => 'RFQ17203', 'status' => Rfq::ON_HOLD]);
    Rfq::factory()->create(['rfq_number' => 'RFQ17204', 'status' => Rfq::CANCELLED]);
    Rfq::factory()->create(['rfq_number' => 'RFQ17205', 'stage' => 'senior_ops_review']);

    $link = 'href="'.route('admin.rfqs.index').'" class="nav-link';

    test()->actingAs($gmsOperations)->get(route('admin.dashboard'))->assertOk()
        ->assertSee($link.' "', false)
        ->assertSee('All RFQs');

    $page = test()->actingAs($gmsOperations)->get(route('admin.rfqs.index'))->assertOk()
        ->assertSee($link.' active"', false)
        ->assertSee('<title>All RFQs', false);

    expect(pageMain($page))->toContain('RFQ17201')
        ->toContain('RFQ17202')
        ->toContain('RFQ17203')
        ->toContain('RFQ17204')
        ->toContain('RFQ17205');

    foreach (Rfq::query()->get() as $rfq) {
        test()->actingAs($gmsOperations)->get(route('admin.rfqs.show', $rfq))->assertOk();
    }
});
