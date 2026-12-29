{{--
    Admin's sidebar: every step of the RFQ workflow, grouped by the role that
    owns it, each group listing that role's own pages (the ones its members
    see in their sidebar) with the size of its queue. Each page opens with
    ?role=<slug> so Admin sees it as that role does — see
    RfqController::index() ($lensRole).

    Laid out as a numbered timeline under one parent, "RFQ Management": every
    role is a step, numbered in workflow order, with a line running down from
    one step's number to the next and its pages beside it (see
    .sidebar-step-number in admin.css). A step's number is highlighted while
    its queues have something waiting, and filled in while one of its pages is
    open. Each step collapses and expands; the ones left collapsed — the
    parent included — are remembered in this browser, and a collapsed
    heading carries its queue's count (the parent's, all of them added up) so
    nothing waiting is hidden.

    Every group ends with Closed RFQs, as every role's own sidebar does.

    After it, "Human Resource", laid out the same way: the people side, with
    HR Executive as its step — the attendance sheets (and what's waiting there
    to make, correct or approve) and everyone's time spent. Then "Reports":
    the performance reports, Sourcing's, Data Entry's and the RFQ tracking
    sheet.
--}}
@php
    // Besides the queues: the attendance sheets to make (working days still
    // without one), correct (returned by HR Executive) or approve.
    // And Sourcing's requests for more RFQs waiting for an answer, for those who answer them.
    $answersRfqRequests = auth()->user()->canAnswerRfqRequests();
    $counts = \App\Models\Rfq::queueCounts() + ['attendance' => count(\App\Models\AttendanceSheet::missingDays())
        + \App\Models\AttendanceSheet::returnedCount()
        + \App\Models\AttendanceSheet::awaitingApprovalCount(),
        'rfq_requests' => $answersRfqRequests ? \App\Models\RfqRequest::waitingCount() : 0];
    $onRfqList = request()->routeIs('admin.rfqs.index');
    $currentRole = $onRfqList ? \App\Models\Rfq::workflowRoleForSlug(request('role')) : null;
    $currentView = in_array(request('view'), \App\Models\Rfq::QUEUE_VIEWS, true) ? request('view') : null;

    // Per group: the pages under it and which of the counts its heading shows
    // while collapsed — a role's queues add up, each item in one only. (Sourcing's
    // pending parts leave out the returns, which have a count of their own; a
    // role's Returns leave out what a reviewer rejected, on its Rejected.) A
    // page's "view" is the role's second queue; its first has none. A page
    // that isn't an RFQ list has a "route" (and the routes it's active on)
    // instead.

    $groups = [
        [
            'role' => 'Business Development', 'badge' => ['closing', 'bd_returns', 'bd_rejected'],
            'links' => [
                ['label' => 'Pending RFQs', 'icon' => 'bi-hourglass-split', 'status' => 'Pending', 'view' => null, 'count' => null, 'hint' => ''],
                ['label' => 'Returns', 'icon' => 'bi-arrow-counterclockwise', 'status' => 'Pending', 'view' => 'returns', 'count' => 'bd_returns', 'hint' => 'sent back by Senior Operations, or returned by a reviewer'],
                ['label' => 'Rejected', 'icon' => 'bi-x-octagon', 'status' => 'Pending', 'view' => 'rejected', 'count' => 'bd_rejected', 'hint' => 'rejected back by a reviewer'],
                ['label' => 'Ready to Close', 'icon' => 'bi-flag', 'status' => 'Pending', 'view' => 'closing', 'count' => 'closing', 'hint' => 'approved by the General Manager, waiting to be closed'],
                ['label' => 'Closed RFQs', 'icon' => 'bi-check2-circle', 'status' => 'Completed', 'view' => null, 'count' => null, 'hint' => ''],
            ],
        ],
        [
            'role' => 'HBDs Operations', 'badge' => ['unassigned', 'ops_review', 'rfq_requests'],
            'links' => [
                ['label' => 'Unassigned RFQs', 'icon' => 'bi-hourglass-split', 'status' => 'Pending', 'view' => null, 'count' => 'unassigned', 'hint' => 'not fully assigned to Sourcing'],
                ['label' => 'Review', 'icon' => 'bi-clipboard2-check', 'status' => 'Pending', 'view' => 'review', 'count' => 'ops_review', 'hint' => 'awaiting second review'],
                // Not in the heading's badge: every one of these is already
                // counted in Unassigned or Review above.
                ['label' => 'Returns', 'icon' => 'bi-arrow-counterclockwise', 'status' => 'Pending', 'view' => 'returns', 'count' => 'ops_returns', 'hint' => 'Sourcing parts sent back, or returned by a reviewer'],
                ['label' => 'Rejected', 'icon' => 'bi-x-octagon', 'status' => 'Pending', 'view' => 'rejected', 'count' => 'ops_rejected', 'hint' => 'rejected back by a reviewer'],
                ['label' => 'On Hold', 'icon' => 'bi-pause-circle', 'status' => \App\Models\Rfq::ON_HOLD, 'view' => null, 'count' => 'on_hold', 'hint' => 'on hold'],
                ['label' => 'Cancelled', 'icon' => 'bi-x-circle', 'status' => \App\Models\Rfq::CANCELLED, 'view' => null, 'count' => 'cancelled', 'hint' => 'cancelled'],
                ['label' => 'RFQ Requests', 'icon' => 'bi-inbox', 'route' => 'admin.rfq-requests.index', 'activeOn' => 'admin.rfq-requests.*', 'count' => 'rfq_requests', 'hint' => 'from Sourcing, waiting for an answer', 'can' => $answersRfqRequests],
                ['label' => 'Closed RFQs', 'icon' => 'bi-check2-circle', 'status' => 'Completed', 'view' => null, 'count' => null, 'hint' => ''],
            ],
        ],
        [
            'role' => 'Sourcing', 'badge' => ['sourcing_pending', 'sourcing_returns', 'sourcing_rejected'],
            'links' => [
                ['label' => 'Pending RFQs', 'icon' => 'bi-hourglass-split', 'status' => 'Pending', 'view' => null, 'count' => 'sourcing_pending', 'hint' => 'parts to complete or finalize'],
                ['label' => 'Returns', 'icon' => 'bi-arrow-counterclockwise', 'status' => 'Pending', 'view' => 'returns', 'count' => 'sourcing_returns', 'hint' => 'parts sent back by Data Entry, or returned by a reviewer'],
                ['label' => 'Rejected', 'icon' => 'bi-x-octagon', 'status' => 'Pending', 'view' => 'rejected', 'count' => 'sourcing_rejected', 'hint' => 'parts rejected back by a reviewer'],
                ['label' => 'Closed RFQs', 'icon' => 'bi-check2-circle', 'status' => 'Completed', 'view' => null, 'count' => null, 'hint' => ''],
            ],
        ],
        [
            'role' => 'Data Entry', 'badge' => ['data_entry', 'data_entry_returns', 'data_entry_rejected'],
            'links' => [
                ['label' => 'Ready for Data Entry', 'icon' => 'bi-hourglass-split', 'status' => 'Pending', 'view' => null, 'count' => 'data_entry', 'hint' => 'parts not marked complete'],
                ['label' => 'Returns', 'icon' => 'bi-arrow-counterclockwise', 'status' => 'Pending', 'view' => 'returns', 'count' => 'data_entry_returns', 'hint' => 'parts returned by a reviewer'],
                ['label' => 'Rejected', 'icon' => 'bi-x-octagon', 'status' => 'Pending', 'view' => 'rejected', 'count' => 'data_entry_rejected', 'hint' => 'parts rejected back by Sourcing or a reviewer'],
                ['label' => 'Closed RFQs', 'icon' => 'bi-check2-circle', 'status' => 'Completed', 'view' => null, 'count' => null, 'hint' => ''],
            ],
        ],
        [
            'role' => 'Head of Business Development', 'badge' => ['head_of_bd', 'head_of_bd_returns', 'head_of_bd_rejected'],
            'links' => [
                ['label' => 'Review', 'icon' => 'bi-hourglass-split', 'status' => 'Pending', 'view' => null, 'count' => 'head_of_bd', 'hint' => 'awaiting approval'],
                ['label' => 'Returns', 'icon' => 'bi-arrow-counterclockwise', 'status' => 'Pending', 'view' => 'returns', 'count' => 'head_of_bd_returns', 'hint' => 'returned to their review by the General Manager'],
                ['label' => 'Rejected', 'icon' => 'bi-x-octagon', 'status' => 'Pending', 'view' => 'rejected', 'count' => 'head_of_bd_rejected', 'hint' => 'rejected back to their review'],
                ['label' => 'Closed RFQs', 'icon' => 'bi-check2-circle', 'status' => 'Completed', 'view' => null, 'count' => null, 'hint' => ''],
            ],
        ],
        [
            'role' => 'GMs Operations', 'badge' => ['gm_assistant', 'gm_assistant_returns', 'gm_assistant_rejected'],
            'links' => [
                ['label' => 'Review', 'icon' => 'bi-hourglass-split', 'status' => 'Pending', 'view' => null, 'count' => 'gm_assistant', 'hint' => 'awaiting submit'],
                ['label' => 'Returns', 'icon' => 'bi-arrow-counterclockwise', 'status' => 'Pending', 'view' => 'returns', 'count' => 'gm_assistant_returns', 'hint' => 'returned by the General Manager'],
                ['label' => 'Rejected', 'icon' => 'bi-x-octagon', 'status' => 'Pending', 'view' => 'rejected', 'count' => 'gm_assistant_rejected', 'hint' => 'rejected back by the General Manager'],
                ['label' => 'Closed RFQs', 'icon' => 'bi-check2-circle', 'status' => 'Completed', 'view' => null, 'count' => null, 'hint' => ''],
            ],
        ],
        [
            'role' => 'General Manager', 'badge' => ['gm_review', 'gm_rejected'],
            'links' => [
                ['label' => 'Review', 'icon' => 'bi-hourglass-split', 'status' => 'Pending', 'view' => null, 'count' => 'gm_review', 'hint' => 'awaiting final approval'],
                ['label' => 'Rejected', 'icon' => 'bi-x-octagon', 'status' => 'Pending', 'view' => 'rejected', 'count' => 'gm_rejected', 'hint' => 'rejected back by Business Development'],
                ['label' => 'Closed RFQs', 'icon' => 'bi-check2-circle', 'status' => 'Completed', 'view' => null, 'count' => null, 'hint' => ''],
            ],
        ],
    ];

    // The two parents, each a timeline of its steps: the RFQ workflow, and
    // Human Resource with HR Executive's pages.
    $seesReports = auth()->user()->canViewPerformanceReports();
    $trees = [
        ['slug' => 'role-stages', 'label' => 'RFQ Management', 'icon' => 'bi-layers', 'groups' => $groups],
        ['slug' => 'human-resource', 'label' => 'Human Resource', 'icon' => 'bi-person-vcard', 'groups' => [
            [
                'role' => 'HR Executive', 'badge' => ['attendance'],
                'links' => [
                    ['label' => 'Attendance', 'icon' => 'bi-person-check', 'route' => 'admin.attendance.index', 'activeOn' => 'admin.attendance.*', 'count' => 'attendance', 'hint' => 'attendance sheets to make, correct or approve', 'can' => auth()->user()->canViewAttendance()],
                    ['label' => 'Time Spent', 'icon' => 'bi-stopwatch', 'route' => 'admin.reports.time-spent', 'activeOn' => 'admin.reports.time-spent', 'count' => null, 'hint' => '', 'can' => auth()->user()->canViewTimeSpentReport()],
                ],
            ],
        ]],
        // Admin's performance reports (Admin\PerformanceReportController).
        ['slug' => 'reports', 'label' => 'Reports', 'icon' => 'bi-graph-up', 'groups' => [
            [
                'role' => 'Sourcing Reports', 'badge' => [],
                'links' => [
                    ['label' => 'Daily Report', 'icon' => 'bi-calendar-day', 'route' => 'admin.reports.sourcing-daily', 'activeOn' => 'admin.reports.sourcing-daily', 'count' => null, 'hint' => '', 'can' => $seesReports],
                    ['label' => 'Summary Report', 'icon' => 'bi-clipboard-data', 'route' => 'admin.reports.sourcing-summary', 'activeOn' => 'admin.reports.sourcing-summary*', 'count' => null, 'hint' => '', 'can' => $seesReports],
                    ['label' => 'Monthly Report', 'icon' => 'bi-calendar3', 'route' => 'admin.reports.sourcing-monthly', 'activeOn' => 'admin.reports.sourcing-monthly', 'count' => null, 'hint' => '', 'can' => $seesReports],
                    ['label' => 'KPI Report', 'icon' => 'bi-speedometer2', 'route' => 'admin.reports.sourcing-kpi', 'activeOn' => 'admin.reports.sourcing-kpi*', 'count' => null, 'hint' => '', 'can' => $seesReports],
                ],
            ],
            [
                'role' => 'Data Entry Reports', 'badge' => [],
                'links' => [
                    ['label' => 'Daily Report', 'icon' => 'bi-keyboard', 'route' => 'admin.reports.data-entry-daily', 'activeOn' => 'admin.reports.data-entry-daily', 'count' => null, 'hint' => '', 'can' => $seesReports],
                    ['label' => 'Rejections', 'icon' => 'bi-x-octagon', 'route' => 'admin.reports.data-entry-rejections', 'activeOn' => 'admin.reports.data-entry-rejections', 'count' => null, 'hint' => '', 'can' => $seesReports],
                ],
            ],
            [
                'role' => 'Marketing Reports', 'badge' => [],
                'links' => [
                    ['label' => 'Marketing Report', 'icon' => 'bi-megaphone', 'route' => 'admin.reports.marketing', 'activeOn' => 'admin.reports.marketing', 'count' => null, 'hint' => '', 'can' => $seesReports],
                ],
            ],
            [
                'role' => 'General Manager Reports', 'badge' => [],
                'links' => [
                    ['label' => 'GM Rejections', 'icon' => 'bi-x-octagon', 'route' => 'admin.reports.gm-rejections', 'activeOn' => 'admin.reports.gm-rejections', 'count' => null, 'hint' => '', 'can' => auth()->user()->canViewGmRejections()],
                ],
            ],
            [
                'role' => 'GMs Operations Reports', 'badge' => [],
                'links' => [
                    ['label' => 'Idle Time', 'icon' => 'bi-hourglass-split', 'route' => 'admin.reports.gm-operations-idle', 'activeOn' => 'admin.reports.gm-operations-idle', 'count' => null, 'hint' => '', 'can' => auth()->user()->canViewGmOperationsIdle()],
                ],
            ],
            [
                'role' => 'RFQ Tracking', 'badge' => [],
                'links' => [
                    ['label' => 'Tracking Sheet', 'icon' => 'bi-table', 'route' => 'admin.reports.rfq-tracking', 'activeOn' => 'admin.reports.rfq-tracking', 'count' => null, 'hint' => '', 'can' => $seesReports],
                ],
            ],
        ]],
    ];

    // Only the pages their role's permissions open (App\Permissions) — a
    // group, or a parent, left with none goes.
    $trees = collect($trees)
        ->map(fn (array $tree) => [...$tree, 'groups' => collect($tree['groups'])
            ->map(fn (array $group) => [...$group, 'links' => array_values(array_filter($group['links'], fn (array $link) => $link['can'] ?? true))])
            ->filter(fn (array $group) => $group['links'] !== [])
            ->values()
            ->all()])
        ->filter(fn (array $tree) => $tree['groups'] !== [])
        ->values()
        ->all();

    // What a group's heading, or a parent's (all its groups added up), shows
    // while it's collapsed.
    $groupCountOf = fn (array $group) => collect($group['badge'])->sum(fn (string $key) => $counts[$key]);

    // Whether a page is the one being viewed. Every group has Closed RFQs —
    // the company-wide list, the same whichever group it's opened from, but
    // with the group's role on its link, so only that group shows it open.
    $isLinkActive = fn (array $group, array $link) => isset($link['route'])
        ? request()->routeIs($link['activeOn'])
        : ($onRfqList
            && request('status') === $link['status']
            && $currentView === $link['view']
            && ($currentRole === $group['role'] || ($currentRole === null && $group['role'] === 'Business Development')));
@endphp

{{-- Each parent — "RFQ Management", then "Human Resource" — one node with its
     role groups under it as the numbered steps of a timeline. --}}
@foreach ($trees as $tree)
    @php $treeCount = collect($tree['groups'])->sum($groupCountOf); @endphp
    <div class="sidebar-group sidebar-group-root" data-sidebar-group="{{ $tree['slug'] }}">
        <button type="button" class="sidebar-section-title sidebar-group-title"
                data-bs-toggle="collapse" data-bs-target="#sidebar-group-{{ $tree['slug'] }}"
                aria-expanded="true" aria-controls="sidebar-group-{{ $tree['slug'] }}">
            <i class="bi bi-chevron-right sidebar-group-chevron"></i>
            <i class="bi {{ $tree['icon'] }}"></i>
            <span class="sidebar-group-name">{{ $tree['label'] }}</span>
            @if ($treeCount > 0)
                <span class="nav-link-count sidebar-group-count" title="{{ $treeCount }} waiting">{{ $treeCount }}</span>
            @endif
        </button>
        <div class="collapse show sidebar-group-children" id="sidebar-group-{{ $tree['slug'] }}">
            @foreach ($tree['groups'] as $group)
                @php
                    $groupSlug = \Illuminate\Support\Str::slug($group['role']);
                    $groupCount = $groupCountOf($group);
                    $isCurrentStep = collect($group['links'])->contains(fn (array $link) => $isLinkActive($group, $link));
                    $stepState = match (true) {
                        $isCurrentStep => 'is-current',
                        $groupCount > 0 => 'is-waiting',
                        default => '',
                    };
                @endphp
                <div class="sidebar-group" data-sidebar-group="{{ $groupSlug }}">
                    <button type="button" class="sidebar-section-title sidebar-group-title sidebar-step-title"
                            data-bs-toggle="collapse" data-bs-target="#sidebar-group-{{ $groupSlug }}"
                            aria-expanded="true" aria-controls="sidebar-group-{{ $groupSlug }}">
                        <span class="sidebar-step-number {{ $stepState }}" aria-hidden="true">{{ $loop->iteration }}</span>
                        <span class="sidebar-group-name"><span class="visually-hidden">Stage {{ $loop->iteration }}: </span>{{ $group['role'] }}</span>
                        @if ($groupCount > 0)
                            <span class="nav-link-count sidebar-group-count" title="{{ $groupCount }} waiting">{{ $groupCount }}</span>
                        @endif
                        <i class="bi bi-chevron-right sidebar-group-chevron"></i>
                    </button>
                    <div class="collapse show sidebar-group-links" id="sidebar-group-{{ $groupSlug }}">
                        @foreach ($group['links'] as $link)
                            @php
                                $isActive = $isLinkActive($group, $link);
                                $count = $link['count'] ? $counts[$link['count']] : 0;
                                $linkUrl = isset($link['route'])
                                    ? route($link['route'])
                                    : route('admin.rfqs.index', array_filter(['status' => $link['status'], 'view' => $link['view'], 'role' => $groupSlug]));
                            @endphp
                            <a href="{{ $linkUrl }}"
                               class="nav-link {{ $isActive ? 'active' : '' }}">
                                <i class="bi {{ $link['icon'] }}"></i>
                                <span class="nav-link-label">{{ $link['label'] }}</span>
                                @if ($count > 0)
                                    <span class="nav-link-count" title="{{ $count }} {{ $link['hint'] }}">{{ $count }}</span>
                                @endif
                            </a>
                        @endforeach
                    </div>
                </div>
            @endforeach
        </div>
    </div>
@endforeach

{{-- Inline, straight after the groups, so the ones left collapsed last time
     are already collapsed on first paint rather than snapping shut once
     admin.js loads. A group holding the page being viewed always opens. --}}
<script>
    (function () {
        var key = 'rfqms.sidebar.collapsedGroups';
        var read = function () {
            try { return JSON.parse(localStorage.getItem(key)) || []; } catch (e) { return []; }
        };
        var write = function (slugs) {
            try { localStorage.setItem(key, JSON.stringify(slugs)); } catch (e) {}
        };

        var collapsed = read();
        document.querySelectorAll('[data-sidebar-group]').forEach(function (group) {
            if (collapsed.indexOf(group.dataset.sidebarGroup) === -1 || group.querySelector('.nav-link.active')) {
                return;
            }
            var toggle = group.querySelector('[data-bs-toggle="collapse"]');
            group.querySelector('.collapse').classList.remove('show');
            toggle.classList.add('collapsed');
            toggle.setAttribute('aria-expanded', 'false');
        });

        // Other parts of the page use collapses too — only the groups' matter here.
        ['hide', 'show'].forEach(function (action) {
            document.addEventListener(action + '.bs.collapse', function (event) {
                var group = event.target.closest('[data-sidebar-group]');
                if (!group) { return; }
                var slugs = read().filter(function (slug) { return slug !== group.dataset.sidebarGroup; });
                if (action === 'hide') { slugs.push(group.dataset.sidebarGroup); }
                write(slugs);
            });
        });
    })();
</script>
