@extends('layouts.app')

@php
    // Business Development can see that Sourcing/Operations assignment and
    // the comment thread exist on an RFQ, but they're blurred and inert —
    // a deliberate role-specific UI choice, not a permission gap. That holds
    // even on an RFQ sent back to them (Rfq::isReturnedToBusinessDevelopment()):
    // they can fix its details there, but re-assigning it is Senior
    // Operations' job — see RfqController::assign().
    $restrictAssignment = auth()->user()->hasRole('Business Development');

    // Sourcing can work their assigned task without seeing who created it
    // (Business Development), who routed it (Operations), or which other
    // Sourcing partners are also on it — they still see their own entry.
    $restrictSourcingView = auth()->user()->hasRole('Sourcing');

    // Opened from a split part's row (?part=, Rfq::detailsUrl()), the page is
    // about that part ($pagePart): its progress, its step details, the actions
    // on it alone and its timeline — the RFQ's own details and the discussion
    // staying. An Admin can switch to the whole RFQ (?flow=whole) and back;
    // everyone else sees the part they came from.
    $focusPart = $rfq->isSplit() && in_array((int) request('part'), range(1, $rfq->splitTotal()), true) ? (int) request('part') : null;
    $canSwitchFlow = $focusPart !== null && auth()->user()->hasRole('Admin');
    $pagePart = $focusPart !== null && ! ($canSwitchFlow && request('flow') === 'whole') ? $focusPart : null;
    $inPage = fn ($assignee) => $pagePart === null || $assignee->pivot->part_number === $pagePart;
    $pageAssignees = $rfq->assignees->filter($inPage);

    // Only a Sourcing member actually assigned to a part of this RFQ can
    // mark that part complete, and only once. Every part is completed on its
    // own — someone holding several gets a Mark Complete for each — and the
    // RFQ only hands off to Data Entry once all of its parts have been. See
    // Rfq::completeSourcingPart().
    $myParts = $restrictSourcingView ? $rfq->assignees->where('id', auth()->id())->filter($inPage) : collect();
    // Not a part stopped on its own (Rfq::changePartStatus()) — out of every
    // queue, and with nothing to be done on it, until it's set going again.
    $myOpenParts = $myParts->whereNull('pivot.status')->whereNull('pivot.completed_at');

    // Data Entry sent one of this Sourcing viewer's parts back for rework —
    // flagged here so a banner with the reason can show up front, rather
    // than the reappearing Mark Complete button being the only clue.
    $myReturnedParts = $myOpenParts->whereNotNull('pivot.returned_at');

    // Admin can mark any open part complete too — as its assigned member,
    // who the prompt names — see RfqController::completeSourcing(). Not the
    // ones already offered above, if Admin also holds Sourcing.
    $adminOpenParts = auth()->user()->hasRole('Admin')
        ? $pageAssignees->whereNull('pivot.status')->whereNull('pivot.completed_at')->whereNotIn('pivot.part_number', $myOpenParts->pluck('pivot.part_number'))
        : collect();

    // Parts Data Entry has sent to finalize (Send to Finalize), waiting on
    // their Sourcing member's Finalize — this viewer's own, or, for Admin,
    // every one of them, finalized as its member. See
    // RfqController::finalize().
    $finalizableParts = $rfq->status === 'Pending'
        ? (auth()->user()->hasRole('Admin') ? $pageAssignees : $myParts)->filter(fn ($assignee) => $assignee->pivot->isAwaitingFinalize() && ! $assignee->pivot->isStopped())
        : collect();

    // Senior Operations' Reassign (and Admin's): each part on the page that can
    // go to someone else (_reassign_button) — one button for one part, a menu
    // for several.
    $reassignableParts = auth()->user()->hasAnyRole(['HBDs Operations', 'Admin'])
        ? $pageAssignees->filter(fn ($assignee) => $rfq->canReplaceSourcing($assignee->pivot->part_number))
        : collect();

    // This Sourcing viewer's parts still pending with them, to say why
    // (_pending_reason_button) — and why the RFQ is still pending, on
    // hovering its status (_pending_reason_badge): the parts on the page,
    // and for Sourcing, who doesn't see the other members, only their own.
    $pendingReasonParts = $myParts->filter(fn ($assignee) => $rfq->canGivePendingReason(auth()->user(), $assignee->pivot->part_number));
    $pagePendingReasons = $rfq->status === 'Pending'
        ? $rfq->pendingReasons()->filter(fn (array $pending) => ($pagePart === null || $pending['part'] === $pagePart)
            && (! $restrictSourcingView || $myParts->contains(fn ($assignee) => $assignee->pivot->part_number === $pending['part'])))->values()
        : collect();

    // Sourcing never gets access to the assign controls at all — it's a
    // receiving role, not an assigning one — enforced server-side too, see
    // RfqController::assign()/assignOperations().
    $canSeeAssignButtons = ! $restrictSourcingView;

    // Operations doesn't need a separate "Assign Operations" picker — when
    // they assign Sourcing, they're implicitly recorded as the one routing
    // it (see RfqController::assign()), so just the one button is shown.
    // Admin isn't offered it either: it's only a way to name someone in
    // Operations, which is Operations' own call.
    $canSeeAssignOperationsButton = $canSeeAssignButtons && ! auth()->user()->hasAnyRole(['HBDs Operations', 'Admin']);

    // Senior Operations' second review — only shown while the RFQ is
    // actually sitting in that stage, same as it only appears on the
    // Review queue while it's there. See Rfq::completeSeniorOpsReview() /
    // rejectToStage().
    // None of these while a part's on hold: acting on the RFQ as a whole would
    // move it on past the part — the others are dealt with one by one
    // meanwhile (RfqController::abortIfPartOnHold()).
    $hasPartOnHold = $rfq->partsOnHold() !== [];

    $canApproveSeniorOpsReview = auth()->user()->hasAnyRole(['HBDs Operations', 'Admin']) && $rfq->stage === 'senior_ops_review' && ! $hasPartOnHold;
    $canRejectSeniorOps = $canApproveSeniorOpsReview;

    // Head of Business Development's own review — same "only while it's
    // actually theirs to decide" rule. See Rfq::approveByHeadOfBd() /
    // rejectToStage().
    $canDecideHeadOfBdReview = auth()->user()->hasAnyRole(['Head of Business Development', 'Admin']) && $rfq->stage === 'head_of_bd_review' && ! $hasPartOnHold;

    // GM Assistant's own turn — same rule again. See
    // Rfq::recordGmAssistantDetails().
    $canSubmitGmAssistantDetails = auth()->user()->hasAnyRole(['GMs Operations', 'Admin']) && $rfq->stage === 'gm_assistant' && ! $hasPartOnHold;

    // General Manager's final approval — same rule again. See
    // Rfq::approveByGm() / rejectToStage().
    $canApproveGm = auth()->user()->hasAnyRole(['General Manager', 'Admin']) && $rfq->stage === 'gm_review' && ! $hasPartOnHold;
    $canRejectGm = $canApproveGm;

    // Business Development's closing action — the true end of the
    // lifecycle. See Rfq::closeOut().
    $canCloseRfq = auth()->user()->hasAnyRole(['Business Development', 'Admin']) && $rfq->stage === 'bd_closing' && ! $hasPartOnHold;

    // On one part, the decision on it alone, as on the review lists — never
    // the whole RFQ's, which would decide every part at once.
    $partDecision = null;
    if ($pagePart !== null) {
        $viewer = auth()->user();
        $partDecision = match (true) {
            $viewer->hasAnyRole(['HBDs Operations', 'Admin']) && $rfq->partAwaitsSeniorOpsReview($pagePart) => 'senior_ops_review',
            $viewer->hasAnyRole(['Head of Business Development', 'Admin']) && $rfq->partAwaitsHeadOfBdReview($pagePart) => 'head_of_bd_review',
            $viewer->hasAnyRole(['GMs Operations', 'Admin']) && $rfq->partAwaitsGmAssistant($pagePart) => 'gm_assistant',
            $viewer->hasAnyRole(['General Manager', 'Admin']) && $rfq->partAwaitsGmApproval($pagePart) => 'gm_review',
            $viewer->hasAnyRole(['Business Development', 'Admin']) && $rfq->partAwaitsBdClosing($pagePart) => 'bd_closing',
            default => null,
        };
        $canApproveSeniorOpsReview = $canRejectSeniorOps = $partDecision === 'senior_ops_review';
        $canDecideHeadOfBdReview = $partDecision === 'head_of_bd_review';
        $canSubmitGmAssistantDetails = $partDecision === 'gm_assistant';
        $canApproveGm = $canRejectGm = $partDecision === 'gm_review';
        $canCloseRfq = $partDecision === 'bd_closing';
    }

    // The one shared reject modal (_reject_modal) works for whichever of
    // the review or closing steps is theirs to decide right now — its route name and the
    // stages it can send the RFQ back to (Rfq::rejectTargetStages()) both
    // follow from which.
    $rejectFromStage = match (true) {
        $canRejectSeniorOps => 'senior_ops_review',
        $canDecideHeadOfBdReview => 'head_of_bd_review',
        $canSubmitGmAssistantDetails => 'gm_assistant',
        $canRejectGm => 'gm_review',
        $canCloseRfq => 'bd_closing',
        default => null,
    };
    $rejectRouteName = match ($rejectFromStage) {
        'senior_ops_review' => 'admin.rfqs.reject-senior-ops',
        'head_of_bd_review' => 'admin.rfqs.reject-head-of-bd',
        'gm_assistant' => 'admin.rfqs.reject-gm-assistant',
        'gm_review' => 'admin.rfqs.reject-gm',
        'bd_closing' => 'admin.rfqs.reject-bd',
        default => null,
    };
    $rejectTargetStages = $rejectFromStage ? \App\Models\Rfq::rejectTargetStages($rejectFromStage) : [];
    $rejectRole = match ($rejectFromStage) {
        'senior_ops_review' => 'HBDs Operations',
        'head_of_bd_review' => 'Head of Business Development',
        'gm_assistant' => 'GMs Operations',
        'gm_review' => 'General Manager',
        'bd_closing' => 'Business Development',
        default => null,
    };

    // A Sourcing assignee sees their own split RFQ number (e.g.
    // "RFQ1001-P2 of P3") once more than one person is sharing the work;
    // everyone else sees the master number. See Rfq::sourcingSplitNumberFor().
    $displayRfqNumber = match (true) {
        $pagePart !== null && (! $restrictSourcingView || $pageAssignees->contains('id', auth()->id())) => $rfq->partNumberLabel($pagePart),
        $restrictSourcingView && $rfq->assignees->contains('id', auth()->id()) => $rfq->sourcingSplitNumberFor(auth()->user()),
        default => $rfq->rfq_number,
    };

    // Drives the vertical Progress stepper below — one boolean per stage,
    // in the same top-to-bottom order they're drawn in, so the first not
    // yet done is "where things stand right now". A closed RFQ has every
    // stage done, so $currentStep comes back null — nothing to highlight,
    // it's finished.
    $stepDone = [
        'created' => true,
        'operations' => $rfq->operationsAssignee !== null,
        'sourcing' => $rfq->assignees->isNotEmpty() && $rfq->allSourcingPartsCompleted(),
        'data_entry' => $rfq->data_entry_completed_at !== null,
        'finalize' => $rfq->finalized_at !== null,
        'senior_ops' => $rfq->senior_ops_reviewed_at !== null,
        'head_of_bd' => $rfq->head_of_bd_approved_at !== null,
        'gm_assistant' => $rfq->gm_assistant_completed_at !== null,
        'gm_review' => $rfq->gm_approved_at !== null,
        'closed' => $rfq->bd_closed_at !== null,
    ];
    if ($pagePart !== null) {
        $pagePivot = $rfq->assigneeForPart($pagePart)?->pivot;
        $stepDone = array_merge($stepDone, [
            'sourcing' => $pagePivot?->completed_at !== null,
            'data_entry' => $pagePivot?->data_entry_completed_at !== null,
            'finalize' => $pagePivot?->finalized_at !== null,
            'senior_ops' => $pagePivot?->senior_ops_reviewed_at !== null,
            'head_of_bd' => $pagePivot?->head_of_bd_approved_at !== null,
            'gm_assistant' => $pagePivot?->gm_assistant_completed_at !== null,
            'gm_review' => $pagePivot?->gm_approved_at !== null,
            'closed' => $pagePivot?->bd_closed_at !== null,
        ]);
    }
    $currentStep = collect($stepDone)->search(false, true);

    // Most stages are taken part by part on a split RFQ, each part going on as
    // soon as it's through — so how many parts have got past each one, for
    // the tabs below the chart to show while the stage as a whole isn't done.
    $stepPartColumns = [
        'sourcing' => 'completed_at',
        'data_entry' => 'data_entry_completed_at',
        'finalize' => 'finalized_at',
        'senior_ops' => 'senior_ops_reviewed_at',
        'head_of_bd' => 'head_of_bd_approved_at',
        'gm_assistant' => 'gm_assistant_completed_at',
        'gm_review' => 'gm_approved_at',
        'closed' => 'bd_closed_at',
    ];
    $stepPartsDone = collect($stepPartColumns)->map(
        fn (string $column) => $pageAssignees->filter(fn ($assignee) => $assignee->pivot->{$column} !== null)->count()
    );

    // The latest time the Head sent something back — which part it was about,
    // if it was one part (RfqComment::concernsPart()) — so only that part's
    // branch shows it as sent back, rather than every one.
    $latestRejection = $rfq->comments->where('action', 'rejected')->last();
    // On one part's page ($pagePart), whether that rejection is about this
    // part (or the whole RFQ) — another part's isn't shown here.
    $rejectionInPage = $pagePart === null || $latestRejection === null || $latestRejection->concernsPart($pagePart);

    // Which tab opens by default in the Step Details panel below the
    // Progress chart — whichever stage is currently in play, or Closed
    // once every stage is done and there's nothing left "current".
    $activeStep = $currentStep ?? 'closed';

    $stepTabs = [
        'created' => ['label' => 'Created', 'icon' => 'bi-flag'],
        'operations' => ['label' => 'Operations', 'icon' => 'bi-diagram-2'],
        'sourcing' => ['label' => 'Sourcing', 'icon' => 'bi-people'],
        'data_entry' => ['label' => 'Data Entry', 'icon' => 'bi-keyboard'],
        'finalize' => ['label' => 'Finalize', 'icon' => 'bi-check2-all'],
        'senior_ops' => ['label' => 'Senior Ops', 'icon' => 'bi-clipboard2-check'],
        'head_of_bd' => ['label' => 'Head of BD', 'icon' => 'bi-person-check'],
        'gm_assistant' => ['label' => 'GMs Operations', 'icon' => 'bi-file-earmark-text'],
        'gm_review' => ['label' => 'General Manager', 'icon' => 'bi-award'],
        'closed' => ['label' => 'Closed', 'icon' => 'bi-check2-all'],
    ];

    // Some roles see only their part of the workflow, on the Progress chart
    // ($rfqProgressTree, pruned to these steps) and in these tabs. Sourcing:
    // Senior Operations' assignment, their own Sourcing and Finalize, Data
    // Entry and Senior Operations' review — not who created it, nor anything
    // after that review. Business Development: Senior Operations' boxes alone
    // — the assignment and the review. Data Entry: Sourcing's and their own.
    // A step they don't see opens on the latest of theirs it's reached.
    $visibleSteps = match (true) {
        $restrictSourcingView => ['operations', 'sourcing', 'data_entry', 'finalize', 'senior_ops'],
        $restrictAssignment => ['operations', 'senior_ops'],
        auth()->user()->hasRole('Data Entry') => ['sourcing', 'data_entry'],
        default => null,
    };

    if ($visibleSteps !== null) {
        $stepOrder = array_keys($stepTabs);
        $reached = array_filter($visibleSteps, fn (string $step) => array_search($step, $stepOrder, true) <= array_search($activeStep, $stepOrder, true));
        $stepTabs = array_intersect_key($stepTabs, array_flip($visibleSteps));
        $activeStep = array_key_exists($activeStep, $stepTabs) ? $activeStep : (end($reached) ?: $visibleSteps[0]);
    }

    // Progress is drawn by public/js/admin.js (renderRfqProgressChart): a
    // card per stage, each with its person's round picture ('person' —
    // photo, initial, or masked), joined by curved lines. Once Sourcing splits, every branch keeps its own copy of the rest of
    // the chain (Senior Operations Approval onward) all the way to Closed,
    // rather than merging back into one shared node — each split reads as
    // its own complete path top to bottom. Each part goes through those
    // stages on its own, so every branch shows its own part's progress: a
    // stage goes green on the branch as soon as that part has been through
    // it, whatever the others are up to — Closed included, since Business
    // Development closes part by part too. See public/js/admin.js
    // (renderRfqProgressChart) and the #rfq-progress-data script below.
    //
    // Blurred content (Sourcing not seeing another partner's identity, or
    // who created/routed/approved outside their own sphere) is masked
    // server-side into a plain label — and a lock for the picture — here
    // rather than styled, so it never reaches the page at all.
    $maskIfBlurred = fn (?string $label, bool $blurred) => $blurred ? 'Restricted' : ($label ?? 'Unknown');

    // The person a box is about — whoever did that step, or is on it — for
    // its round picture (their photo, or their initial): nobody yet, null;
    // someone this viewer mustn't know, masked (a lock, same as the name).
    $personOf = fn (?\App\Models\User $person, bool $blurred = false) => match (true) {
        $person === null => null,
        $blurred => ['masked' => true],
        default => ['name' => $person->name, 'photo' => $person->avatarUrl(), 'initial' => $person->initial()],
    };

    $nodeState = fn (bool $done, bool $current = false, bool $returned = false) => match (true) {
        $returned => 'returned',
        $done => 'done',
        $current => 'current',
        default => 'pending',
    };

    // Senior Operations Approval → Closed, duplicated per branch (see
    // comment above), each copy going by its own part's progress — or the
    // RFQ's own when there's no part to speak of ($part null: nobody's been
    // assigned to that branch). $rfqNumber identifies which split a given
    // copy belongs to once there's more than one — null for a single, unsplit
    // RFQ or a branch that's currently masked from this viewer, and
    // rendered on its own line rather than folded into the title. Each
    // node's `meta` is a list of 0-2 further short lines — who (role/
    // actor) on its own line, when (date and time) on its own, rather
    // than "Name · Date" packed together. `step` tags which Step Details
    // tab (below the chart) this node belongs to, so selecting a tab can
    // highlight every node — across every branch — for that stage. See
    // public/js/admin.js (renderRfqProgressChart), which renders name,
    // rfq_number, and every meta entry each as their own line, and reads
    // `step` to drive the tab-select highlight.
    $buildTailChain = function (?string $rfqNumber, ?\App\Models\RfqAssignment $part = null) use ($rfq, $maskIfBlurred, $personOf, $restrictSourcingView, $nodeState, $stepDone, $latestRejection) {
        // Who did each stage and when, for this part — or the RFQ, with no part.
        $seniorOpsAt = $part ? $part->senior_ops_reviewed_at : $rfq->senior_ops_reviewed_at;
        $seniorOpsBy = $part ? $part->seniorOpsReviewedBy : $rfq->seniorOpsReviewedBy;
        $headAt = $part ? $part->head_of_bd_approved_at : $rfq->head_of_bd_approved_at;
        $headBy = $part ? $part->headOfBdApprovedBy : $rfq->headOfBdApprovedBy;
        $assistantAt = $part ? $part->gm_assistant_completed_at : $rfq->gm_assistant_completed_at;
        $assistantBy = $part ? $part->gmAssistantCompletedBy : $rfq->gmAssistantCompletedBy;
        $gmAt = $part ? $part->gm_approved_at : $rfq->gm_approved_at;
        $gmBy = $part ? $part->gmApprovedBy : $rfq->gmApprovedBy;
        // An RFQ closed whole, before parts were closed one by one, has no
        // closing recorded on its parts — it's the RFQ's own.
        $closedAt = $part?->bd_closed_at ?? $rfq->bd_closed_at;
        $closedBy = $part?->bd_closed_at ? $part->bdClosedBy : $rfq->bdClosedBy;
        // Senior Operations' review is reached once the part's been finalized.
        $finalized = $part ? $part->finalized_at !== null : $stepDone['finalize'];

        // Sent back from here — Senior Operations' second review, the Head,
        // or the General Manager — and not yet redone: on every branch when
        // it was the whole RFQ, on just the part's own when it was one part.
        $rejectedHere = fn (string $stage, $doneAt) => $rfq->reject_from_stage === $stage
            && $rfq->rejected_at !== null
            && $doneAt === null
            && ($part === null || $latestRejection === null || $latestRejection->concernsPart($part->part_number));
        $seniorOpsRejected = $rejectedHere('senior_ops_review', $seniorOpsAt);
        $headRejected = $rejectedHere('head_of_bd_review', $headAt);
        $gmRejected = $rejectedHere('gm_review', $gmAt);

        $closed = [
            'name' => 'Closed',
            'step' => 'closed',
            'rfq_number' => $rfqNumber,
            'meta' => $closedAt
                ? [$maskIfBlurred($closedBy?->name, $restrictSourcingView), $closedAt->toBusinessTimezone()->format('M d, Y g:i A')]
                : [$gmAt !== null ? 'Ready for Business Development' : 'Not yet reached'],
            'state' => $nodeState($closedAt !== null, $gmAt !== null && $closedAt === null),
            'person' => $closedAt ? $personOf($closedBy, $restrictSourcingView) : null,
            'children' => [],
        ];

        $gmReview = [
            'name' => 'General Manager',
            'step' => 'gm_review',
            'rfq_number' => $rfqNumber,
            'meta' => match (true) {
                $gmAt !== null => ['Approved by '.$maskIfBlurred($gmBy?->name, $restrictSourcingView), $gmAt->toBusinessTimezone()->format('M d, Y g:i A')],
                $gmRejected => ['Rejected by '.$maskIfBlurred($rfq->rejectedBy?->name, $restrictSourcingView), 'Returned to '.\App\Models\Rfq::stageLabel($rfq->reject_target_stage)],
                default => [$assistantAt !== null ? 'Awaiting approval' : 'Not yet reached'],
            },
            'state' => $nodeState($gmAt !== null, $assistantAt !== null && $gmAt === null, $gmRejected),
            'person' => $personOf($gmAt !== null ? $gmBy : ($gmRejected ? $rfq->rejectedBy : null), $restrictSourcingView),
            'children' => [$closed],
        ];

        $gmAssistant = [
            'name' => 'GMs Operations',
            'step' => 'gm_assistant',
            'rfq_number' => $rfqNumber,
            'meta' => $assistantAt
                ? [$maskIfBlurred($assistantBy?->name, $restrictSourcingView), $assistantAt->toBusinessTimezone()->format('M d, Y g:i A')]
                : [$headAt !== null ? 'Awaiting GM Assistant' : 'Not yet reached'],
            'state' => $nodeState($assistantAt !== null, $headAt !== null && $assistantAt === null),
            'person' => $assistantAt ? $personOf($assistantBy, $restrictSourcingView) : null,
            'children' => [$gmReview],
        ];

        $headOfBd = [
            'name' => 'Head of Business Development',
            'step' => 'head_of_bd',
            'rfq_number' => $rfqNumber,
            'meta' => match (true) {
                $headAt !== null => ['Approved by '.$maskIfBlurred($headBy?->name, $restrictSourcingView), $headAt->toBusinessTimezone()->format('M d, Y g:i A')],
                $headRejected => ['Rejected by '.$maskIfBlurred($rfq->rejectedBy?->name, $restrictSourcingView), 'Returned to '.\App\Models\Rfq::stageLabel($rfq->reject_target_stage)],
                default => [$seniorOpsAt !== null ? 'Awaiting review' : 'Not yet reached'],
            },
            'state' => $nodeState($headAt !== null, $seniorOpsAt !== null && $headAt === null, $headRejected),
            'person' => $personOf($headAt !== null ? $headBy : ($headRejected ? $rfq->rejectedBy : null), $restrictSourcingView),
            'children' => [$gmAssistant],
        ];

        return [
            'name' => 'Senior Operations Approval',
            'step' => 'senior_ops',
            'rfq_number' => $rfqNumber,
            'meta' => match (true) {
                $seniorOpsAt !== null => [$maskIfBlurred($seniorOpsBy?->name, $restrictSourcingView), $seniorOpsAt->toBusinessTimezone()->format('M d, Y g:i A')],
                $seniorOpsRejected => ['Rejected by '.$maskIfBlurred($rfq->rejectedBy?->name, $restrictSourcingView), 'Returned to '.\App\Models\Rfq::stageLabel($rfq->reject_target_stage)],
                default => [$finalized ? 'Awaiting review' : 'Not yet reached'],
            },
            'state' => $nodeState($seniorOpsAt !== null, $finalized && $seniorOpsAt === null, $seniorOpsRejected),
            'person' => $personOf($seniorOpsAt !== null ? $seniorOpsBy : ($seniorOpsRejected ? $rfq->rejectedBy : null), $restrictSourcingView),
            'children' => [$headOfBd],
        ];
    };

    // On one part ($pagePart), the chart shows its flow alone — the RFQ's
    // steps up to Sourcing, then its one branch.
    $chartPart = $pagePart;

    // One branch per planned Sourcing part — including parts nobody's been
    // assigned to yet, which show as an "Unassigned" branch that stays
    // pending all the way down (see Rfq::sourcingParts()) — or the one part
    // the chart's focused on.
    $sourcingBranches = [];
    foreach ($rfq->sourcingParts() as $part) {
        if ($chartPart !== null && $part['part'] !== $chartPart) {
            continue;
        }

        $assignee = $part['assignee'];

        if ($assignee === null) {
            $rfqNumber = $rfq->split_count !== null && $rfq->isSplit() ? $part['number'] : null;

            $sourcingBranches[] = [
                'name' => 'Unassigned',
                'role' => 'Sourcing',
                'step' => 'sourcing',
                'rfq_number' => $rfqNumber,
                'meta' => ['Not yet assigned'],
                'state' => 'pending',
                'children' => [[
                    'name' => 'Unassigned',
                    'role' => 'Data Entry',
                    'step' => 'data_entry',
                    'rfq_number' => $rfqNumber,
                    'meta' => ['Awaiting Sourcing'],
                    'state' => 'pending',
                    'children' => [[
                        'name' => 'Unassigned',
                        'role' => 'Finalize',
                        'step' => 'finalize',
                        'rfq_number' => $rfqNumber,
                        'meta' => ['Not yet reached'],
                        'state' => 'pending',
                        'children' => [$buildTailChain($rfqNumber)],
                    ]],
                ]],
            ];

            continue;
        }

        $isOtherSourcingPartner = $restrictSourcingView && $assignee->id !== auth()->id();
        $blurred = $restrictAssignment || $isOtherSourcingPartner;
        $nameLabel = $maskIfBlurred($assignee->name, $blurred);
        // Which part it is isn't hidden from anyone — only another Sourcing
        // partner's is, from Sourcing.
        $rfqNumber = $isOtherSourcingPartner ? null : $part['number'];

        $sourcingDone = $assignee->pivot->completed_at !== null;
        $deIsDone = $assignee->pivot->data_entry_completed_at !== null;
        $deIsReturned = ! $deIsDone && $assignee->pivot->returned_at !== null;
        // Its Sourcing member sent it back instead of finalizing it.
        $deIsReturnedBySourcing = ! $deIsDone && $assignee->pivot->data_entry_returned_at !== null;
        $deIsPaused = ! $deIsDone && $assignee->pivot->isDataEntryPaused();
        $deIsRunning = ! $deIsDone && $assignee->pivot->hasDataEntryStarted();

        // The Data Entry box is Data Entry's: whoever sent it to finalize, or
        // is on it now (their Start), or else whoever it's been given to by
        // name (as Rfq::dataEntryHolderId(): handed over, or named ahead by
        // Senior Operations) — the part's Sourcing member is on the Sourcing
        // and Finalize boxes. Nobody yet: just "Data Entry". Sourcing never
        // learns who in Data Entry it was.
        $deWorker = match (true) {
            $deIsDone => $assignee->pivot->dataEntryCompletedBy,
            $deIsRunning => $assignee->pivot->dataEntryStartedBy,
            $sourcingDone || $assignee->pivot->isDataEntryChosenByOperations() => $assignee->pivot->dataEntryAssignee,
            default => null,
        };
        $deNameLabel = $restrictSourcingView || $deWorker === null ? 'Data Entry' : $deWorker->name;

        $deMeta = match (true) {
            $deIsDone => ['Sent to finalize', $assignee->pivot->data_entry_completed_at->toBusinessTimezone()->format('M d, Y g:i A')],
            $deIsPaused => ['Paused: '.$assignee->pivot->data_entry_pause_reason, 'Since '.$assignee->pivot->data_entry_paused_at->toBusinessTimezone()->format('M d, Y g:i A')],
            $deIsRunning => ['Working on it', 'Started '.$assignee->pivot->data_entry_started_at->toBusinessTimezone()->format('M d, Y g:i A')],
            $deIsReturned => ['Returned — rework needed'],
            $deIsReturnedBySourcing => [$assignee->pivot->isRejectedBySourcing() ? 'Rejected by Sourcing' : 'Returned by Sourcing'],
            $sourcingDone => ['Awaiting Start'],
            default => ['Awaiting Sourcing'],
        };

        // The part's Sourcing member finalizes it once Data Entry has sent it
        // to finalize — see Rfq::finalizePart().
        $finalizedAt = $assignee->pivot->finalized_at;
        $finalizeNode = [
            'name' => $nameLabel,
            'role' => 'Finalize',
            'step' => 'finalize',
            'rfq_number' => $rfqNumber,
            'meta' => match (true) {
                $finalizedAt !== null => ['Finalized', $finalizedAt->toBusinessTimezone()->format('M d, Y g:i A')],
                $deIsDone => ['Awaiting Finalize'],
                default => ['Not yet reached'],
            },
            'state' => $nodeState($finalizedAt !== null, $deIsDone && $finalizedAt === null),
            'person' => $personOf($assignee, $blurred),
            'children' => [$buildTailChain($rfqNumber, $assignee->pivot)],
        ];

        $dataEntryNode = [
            'name' => $deNameLabel,
            'role' => 'Data Entry',
            'step' => 'data_entry',
            'rfq_number' => $rfqNumber,
            'meta' => $deMeta,
            'state' => $nodeState($deIsDone, returned: $deIsReturned || $deIsReturnedBySourcing),
            // Sourcing never learns who in Data Entry it was.
            'person' => $restrictSourcingView ? null : $personOf($deWorker),
            'children' => [$finalizeNode],
        ];

        $sourcingBranches[] = [
            'name' => $nameLabel,
            'role' => 'Sourcing',
            'step' => 'sourcing',
            'rfq_number' => $rfqNumber,
            'meta' => $sourcingDone
                ? ['Completed', $assignee->pivot->completed_at->toBusinessTimezone()->format('M d, Y g:i A')]
                : ['Pending since', $assignee->pivot->created_at->toBusinessTimezone()->format('M d, Y g:i A')],
            'state' => $nodeState($sourcingDone),
            'person' => $personOf($assignee, $blurred),
            'children' => [$dataEntryNode],
        ];
    }

    $operationsNode = [
        'name' => 'Assigned by Operations',
        'step' => 'operations',
        'rfq_number' => $rfq->rfq_number,
        'meta' => $rfq->operationsAssignee
            ? [$maskIfBlurred($rfq->operationsAssignee->name, $restrictSourcingView), $rfq->operations_assigned_at->toBusinessTimezone()->format('M d, Y g:i A')]
            : ['Not yet assigned'],
        'state' => $nodeState($stepDone['operations'], $currentStep === 'operations'),
        'person' => $personOf($rfq->operationsAssignee, $restrictSourcingView),
        'children' => [[
            'name' => 'Assigned to Sourcing',
            'step' => 'sourcing',
            'rfq_number' => $rfq->rfq_number,
            'meta' => $rfq->assignees->isEmpty() ? ['Not yet assigned'] : ($rfq->hasUnassignedParts() ? ['Some parts still open'] : []),
            'state' => $nodeState($stepDone['sourcing'], $currentStep === 'sourcing'),
            'children' => $sourcingBranches,
        ]],
    ];

    $rfqProgressTree = [
        'name' => 'RFQ Created',
        'step' => 'created',
        'rfq_number' => $rfq->rfq_number,
        'meta' => ['Created by '.$maskIfBlurred($rfq->creator?->name, $restrictSourcingView), $rfq->created_at->toBusinessTimezone()->format('M d, Y g:i A')],
        'state' => 'done',
        'person' => $personOf($rfq->creator, $restrictSourcingView),
        'children' => [$operationsNode],
    ];

    // A role that sees only some steps ($visibleSteps) gets the chart pruned
    // to them: a box it doesn't see goes, and what came after it takes its
    // place under the nearest box it does — so Business Development's
    // Senior Operations' assignment leads straight to each part's review.
    if ($visibleSteps !== null) {
        $pruneTo = function (array $node) use (&$pruneTo, $visibleSteps): array {
            $children = array_merge(...array_map($pruneTo, $node['children']));

            return in_array($node['step'], $visibleSteps, true) ? [['children' => $children] + $node] : $children;
        };

        $rfqProgressTree = $pruneTo($rfqProgressTree)[0] ?? $rfqProgressTree;
    }

    // Each box's step icon — the same as its Step Details tab's — for the
    // round picture where there's nobody to show.
    $withIcons = function (array $node) use (&$withIcons, $stepTabs): array {
        return ['icon' => $stepTabs[$node['step']]['icon'] ?? 'bi-circle', 'children' => array_map($withIcons, $node['children'])] + $node;
    };
    $rfqProgressTree = $withIcons($rfqProgressTree);
@endphp

@section('title', $displayRfqNumber)

@section('content')
    <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-3">
        <a href="{{ route('admin.rfqs.index', $statusFilter ? ['status' => $statusFilter] : []) }}" class="btn btn-sm btn-outline-secondary">
            <i class="bi bi-arrow-left"></i> Back to RFQs
        </a>

        <div class="d-flex gap-2">
            @if ($reassignableParts->count() === 1)
                @include('admin.rfqs._reassign_button', ['rfq' => $rfq, 'assignee' => $reassignableParts->first()])
            @elseif ($reassignableParts->isNotEmpty())
                <div class="dropdown" data-reassign-menu>
                    <button type="button" class="btn btn-sm btn-outline-primary dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false">
                        <i class="bi bi-person-gear"></i> Reassign
                    </button>
                    <ul class="dropdown-menu dropdown-menu-end">
                        @foreach ($reassignableParts as $reassignablePart)
                            <li>
                                @include('admin.rfqs._reassign_button', [
                                    'rfq' => $rfq,
                                    'assignee' => $reassignablePart,
                                    'buttonClass' => 'dropdown-item',
                                    'buttonText' => 'P'.$reassignablePart->pivot->part_number.' — '.$reassignablePart->name,
                                ])
                            </li>
                        @endforeach
                    </ul>
                </div>
            @endif
            @foreach ($pendingReasonParts as $pendingPart)
                @include('admin.rfqs._pending_reason_button', [
                    'rfq' => $rfq,
                    'part' => $pendingPart->pivot->part_number,
                    'label' => 'Pending reason'.($rfq->isSplit() ? ' P'.$pendingPart->pivot->part_number : ''),
                ])
            @endforeach
            @foreach ($myOpenParts as $myPart)
                @include('admin.rfqs._complete_button', [
                    'rfq' => $rfq,
                    'part' => $myPart->pivot->part_number,
                    'returnTo' => 'show',
                    'label' => 'Assign '.($rfq->isSplit() ? 'P'.$myPart->pivot->part_number.' ' : '').'to Data Entry',
                ])
            @endforeach
            @foreach ($adminOpenParts as $adminPart)
                @include('admin.rfqs._complete_button', [
                    'rfq' => $rfq,
                    'part' => $adminPart->pivot->part_number,
                    'returnTo' => 'show',
                    'label' => 'Assign '.($rfq->isSplit() ? 'P'.$adminPart->pivot->part_number.' ' : '').'to Data Entry',
                ])
            @endforeach
            @foreach ($finalizableParts as $finalizablePart)
                @include('admin.rfqs._finalize_actions', [
                    'rfq' => $rfq,
                    'part' => $finalizablePart->pivot->part_number,
                    'returnTo' => 'show',
                    'finalizeLabel' => 'Finalize'.($rfq->isSplit() ? ' P'.$finalizablePart->pivot->part_number : ''),
                    'returnLabel' => 'Return '.($rfq->isSplit() ? 'P'.$finalizablePart->pivot->part_number.' ' : '').'to Data Entry',
                    'rejectLabel' => 'Reject'.($rfq->isSplit() ? ' P'.$finalizablePart->pivot->part_number : ''),
                ])
            @endforeach
            @if ($canApproveSeniorOpsReview)
                {{-- Its line items verified first (_senior_ops_approve_modal). --}}
                @include('admin.rfqs._senior_ops_approve_button', ['rfq' => $rfq, 'approvePart' => $pagePart])
                <button type="button" class="btn btn-sm btn-outline-danger js-reject-rfq"
                        data-bs-toggle="modal" data-bs-target="#rejectRfqModal"
                        data-action="{{ route('admin.rfqs.reject-senior-ops', $rfq) }}"
                        data-rfq-id="{{ $rfq->id }}"
                        @if ($pagePart) data-part="{{ $pagePart }}" data-label="{{ $rfq->partNumberLabel($pagePart) }}" @endif>
                    <i class="bi bi-arrow-counterclockwise"></i> Reject
                </button>
            @endif
            @if ($canDecideHeadOfBdReview)
                {{-- Its line items finalized first (_head_of_bd_approve_modal). --}}
                @include('admin.rfqs._head_of_bd_approve_button', ['rfq' => $rfq, 'approvePart' => $pagePart])
                <button type="button" class="btn btn-sm btn-outline-danger js-reject-rfq"
                        data-bs-toggle="modal" data-bs-target="#rejectRfqModal"
                        data-action="{{ route('admin.rfqs.reject-head-of-bd', $rfq) }}"
                        data-rfq-id="{{ $rfq->id }}"
                        @if ($pagePart) data-part="{{ $pagePart }}" data-label="{{ $rfq->partNumberLabel($pagePart) }}" @endif>
                    <i class="bi bi-arrow-counterclockwise"></i> Reject
                </button>
                @include('admin.rfqs._return_button', ['rfq' => $rfq, 'action' => route('admin.rfqs.reject-head-of-bd', $rfq), 'part' => $pagePart])
            @endif
            @if ($canSubmitGmAssistantDetails)
                {{-- Part by part: Start, then Pause or Submit (_gm_assistant_actions);
                     the whole RFQ's Submit only with no part to start. --}}
                @forelse ($rfq->partsAwaitingGmAssistant()->filter($inPage) as $gmaPart)
                    <span class="d-inline-flex align-items-center gap-1">
                        @if ($rfq->isSplit())
                            <span class="small text-muted-soft">P{{ $gmaPart->pivot->part_number }}</span>
                        @endif
                        @include('admin.rfqs._gm_assistant_actions', ['rfq' => $rfq, 'part' => $gmaPart->pivot->part_number, 'myRunningGmAssistant' => $myRunningGmAssistant])
                    </span>
                @empty
                    @include('admin.rfqs._gm_assistant_submit', ['rfq' => $rfq, 'part' => null])
                @endforelse
                <button type="button" class="btn btn-sm btn-outline-danger js-reject-rfq"
                        data-bs-toggle="modal" data-bs-target="#rejectRfqModal"
                        data-action="{{ route('admin.rfqs.reject-gm-assistant', $rfq) }}"
                        data-rfq-id="{{ $rfq->id }}"
                        @if ($pagePart) data-part="{{ $pagePart }}" data-label="{{ $rfq->partNumberLabel($pagePart) }}" @endif>
                    <i class="bi bi-arrow-counterclockwise"></i> Reject
                </button>
            @endif
            @if ($canApproveGm)
                <form action="{{ $pagePart ? route('admin.rfqs.approve-gm-part', $rfq) : route('admin.rfqs.approve-gm', $rfq) }}" method="POST"
                      data-confirm="Would you like to approve {{ $pagePart ? $rfq->partNumberLabel($pagePart) : $rfq->rfq_number }}? The RFQ will be forwarded to Business Development for closure.">
                    @csrf
                    @method('PATCH')
                    @if ($pagePart)
                        <input type="hidden" name="part" value="{{ $pagePart }}">
                    @endif
                    @include('admin.rfqs._acting_as', ['role' => 'General Manager'])
                    <button type="submit" class="btn btn-sm btn-success">
                        <i class="bi bi-check2-circle"></i> Approve
                    </button>
                </form>
                <button type="button" class="btn btn-sm btn-outline-danger js-reject-rfq"
                        data-bs-toggle="modal" data-bs-target="#rejectRfqModal"
                        data-action="{{ route('admin.rfqs.reject-gm', $rfq) }}"
                        data-rfq-id="{{ $rfq->id }}"
                        @if ($pagePart) data-part="{{ $pagePart }}" data-label="{{ $rfq->partNumberLabel($pagePart) }}" @endif>
                    <i class="bi bi-arrow-counterclockwise"></i> Reject
                </button>
                @include('admin.rfqs._return_button', ['rfq' => $rfq, 'action' => route('admin.rfqs.reject-gm', $rfq), 'part' => $pagePart])
            @endif
            @if (auth()->user()->canChangeRfqStatus() && $rfq->status !== 'Completed' && $pagePart !== null)
                {{-- On one part: stopping it alone, or setting it going again (Rfq::changePartStatus()). --}}
                @php $statusPivot = $rfq->assigneeForPart($pagePart)?->pivot; @endphp
                @if ($statusPivot?->isStopped())
                    @include('admin.rfqs._status_resume', ['rfq' => $rfq, 'stoppedPart' => $statusPivot, 'showLabel' => true])
                @elseif ($statusPivot && $rfq->status === 'Pending')
                    <button type="button" class="btn btn-sm btn-outline-secondary js-rfq-status"
                            data-bs-toggle="modal" data-bs-target="#rfqStatusModal" data-status="{{ \App\Models\Rfq::ON_HOLD }}"
                            data-part="{{ $pagePart }}" data-label="{{ $rfq->partNumberLabel($pagePart) }}">
                        <i class="bi bi-pause-circle"></i> Put P{{ $pagePart }} on hold
                    </button>
                    <button type="button" class="btn btn-sm btn-outline-danger js-rfq-status"
                            data-bs-toggle="modal" data-bs-target="#rfqStatusModal" data-status="{{ \App\Models\Rfq::CANCELLED }}"
                            data-part="{{ $pagePart }}" data-label="{{ $rfq->partNumberLabel($pagePart) }}">
                        <i class="bi bi-x-circle"></i> Cancel P{{ $pagePart }}
                    </button>
                @endif
            @elseif (auth()->user()->canChangeRfqStatus() && $rfq->status !== 'Completed')
                {{-- Senior Operations stopping an RFQ — on hold, or cancelled — or
                     setting it going again (RfqController::changeStatus()). --}}
                @if ($rfq->status === 'Pending')
                    <button type="button" class="btn btn-sm btn-outline-secondary js-rfq-status"
                            data-bs-toggle="modal" data-bs-target="#rfqStatusModal" data-status="{{ \App\Models\Rfq::ON_HOLD }}">
                        <i class="bi bi-pause-circle"></i> Put on hold
                    </button>
                @else
                    @include('admin.rfqs._status_resume', ['rfq' => $rfq, 'stoppedPart' => null])
                @endif
                @if ($rfq->status !== \App\Models\Rfq::CANCELLED)
                    <button type="button" class="btn btn-sm btn-outline-danger js-rfq-status"
                            data-bs-toggle="modal" data-bs-target="#rfqStatusModal" data-status="{{ \App\Models\Rfq::CANCELLED }}">
                        <i class="bi bi-x-circle"></i> Cancel RFQ
                    </button>
                @endif
            @endif
            @if ($canCloseRfq)
                @include('admin.rfqs._close_button', [
                    'rfq' => $rfq,
                    'part' => $pagePart,
                    'label' => $pagePart ? $rfq->partNumberLabel($pagePart) : $rfq->rfq_number,
                    'hint' => $pagePart ? 'It moves into Closed RFQs. The RFQ closes once every part is closed.' : 'It moves out of Pending into Closed RFQs.',
                ])
                <button type="button" class="btn btn-sm btn-outline-danger js-reject-rfq"
                        data-bs-toggle="modal" data-bs-target="#rejectRfqModal"
                        data-action="{{ route('admin.rfqs.reject-bd', $rfq) }}"
                        data-rfq-id="{{ $rfq->id }}"
                        @if ($pagePart) data-part="{{ $pagePart }}" data-label="{{ $rfq->partNumberLabel($pagePart) }}" @endif>
                    <i class="bi bi-arrow-counterclockwise"></i> Reject
                </button>
            @endif
            @can('rfqs.edit')
                @if ($rfq->assignees->isEmpty() && $canSeeAssignOperationsButton)
                    <button type="button" class="btn btn-sm btn-outline-secondary js-assign-operations-rfq {{ $restrictAssignment ? 'rfq-blurred' : '' }}"
                            {{ $restrictAssignment ? 'disabled' : '' }}
                            data-bs-toggle="modal" data-bs-target="#assignOperationsModal"
                            data-action="{{ route('admin.rfqs.assign-operations', $rfq) }}"
                            data-operations-user-id="{{ $rfq->operations_assigned_by }}"
                            title="{{ $restrictAssignment ? 'Restricted for your role' : '' }}">
                        <i class="bi bi-diagram-2"></i> Assign Operations
                    </button>
                @endif
                @if ($canSeeAssignButtons && $rfq->hasUnassignedParts())
                    @include('admin.rfqs._assign_sourcing_button', ['rfq' => $rfq, 'restrictAssignment' => $restrictAssignment, 'showLabel' => true])
                @endif
            @endcan
            {{-- Admin; Senior Operations and Business Development, till it's closed (Rfq::canBeEditedBy()). --}}
            @if ($rfq->canBeEditedBy(auth()->user()))
                <button type="button" class="btn btn-sm btn-primary js-edit-rfq"
                        data-bs-toggle="modal" data-bs-target="#editRfqModal"
                        data-action="{{ route('admin.rfqs.update', $rfq) }}"
                        data-id="{{ $rfq->id }}"
                        data-wc-number="{{ $rfq->wc_number }}"
                        data-rfq-number="{{ $rfq->rfq_number }}"
                        data-priority-level="{{ $rfq->priority_level }}"
                        data-number-of-items="{{ $rfq->number_of_items }}"
                        data-status="{{ $rfq->status }}"
                        data-subject="{{ $rfq->subject }}"
                        data-description="{{ $rfq->description }}">
                    <i class="bi bi-pencil"></i> Edit
                </button>
            @endif
        </div>
    </div>

    @foreach ($myReturnedParts as $returnedPart)
        <div class="alert alert-danger d-flex align-items-start gap-2 mb-3">
            <i class="bi bi-arrow-counterclockwise fs-5"></i>
            <div>
                <div class="fw-bold">Data Entry sent {{ $rfq->isSplit() ? $rfq->partNumberLabel($returnedPart->pivot->part_number) : 'your part' }} back for rework</div>
                <div>{{ $returnedPart->pivot->return_reason }}</div>
                @if ($returnedPart->pivot->returnLineItemsLabel())
                    <div class="small" data-return-line-items>{{ \Illuminate\Support\Str::ucfirst($returnedPart->pivot->returnLineItemsLabel()) }} before it was sent back.</div>
                @endif
            </div>
        </div>
    @endforeach

    {{-- On one part of a split ($pagePart): what this page is about — and, for
         an Admin, the switch to the whole RFQ and back (?flow=whole). --}}
    @if ($focusPart !== null)
        @php $pageHolder = $rfq->assigneeForPart($focusPart); @endphp
        <div class="alert alert-light border d-flex align-items-center justify-content-between flex-wrap gap-2 mb-3 py-2" data-part-flow>
            <span class="small">
                <i class="bi {{ $pagePart !== null ? 'bi-diagram-2' : 'bi-diagram-3' }}"></i>
                @if ($pagePart !== null)
                    Showing <strong>{{ $rfq->partNumberLabel($focusPart) }}</strong> only{{ $pageHolder && ! ($restrictAssignment || ($restrictSourcingView && $pageHolder->id !== auth()->id())) ? ' — '.$pageHolder->name.'\'s part' : '' }}: its progress, step details, actions and timeline. The RFQ's own details and its discussion are the whole RFQ's.
                @else
                    Showing the <strong>whole RFQ</strong> — all {{ $rfq->splitTotal() }} parts.
                @endif
            </span>
            @if ($canSwitchFlow)
                <div class="btn-group btn-group-sm" role="group" aria-label="Show this part or the whole RFQ">
                    <a href="{{ request()->fullUrlWithQuery(['flow' => null]) }}" class="btn {{ $pagePart !== null ? 'btn-primary' : 'btn-outline-secondary' }}" @if ($pagePart !== null) aria-current="true" @endif>
                        <i class="bi bi-diagram-2"></i> This part ({{ 'P'.$focusPart }})
                    </a>
                    <a href="{{ request()->fullUrlWithQuery(['flow' => 'whole']) }}" class="btn {{ $pagePart === null ? 'btn-primary' : 'btn-outline-secondary' }}" @if ($pagePart === null) aria-current="true" @endif>
                        <i class="bi bi-diagram-3"></i> Whole RFQ ({{ $rfq->splitTotal() }} parts)
                    </a>
                </div>
            @endif
        </div>
    @endif

    @if ($rfq->isStopped())
        {{-- On hold or cancelled by Senior Operations — out of every queue
             until it's set going again. --}}
        <div @class(['alert d-flex align-items-start gap-2 mb-3', 'alert-info' => $rfq->status === \App\Models\Rfq::ON_HOLD, 'alert-secondary' => $rfq->status === \App\Models\Rfq::CANCELLED])>
            <i class="bi {{ $rfq->status === \App\Models\Rfq::ON_HOLD ? 'bi-pause-circle' : 'bi-x-circle' }} fs-5"></i>
            <div>
                <div class="fw-bold">
                    {{ $rfq->status === \App\Models\Rfq::ON_HOLD ? 'On hold' : 'Cancelled' }}
                    @if ($rfq->status_changed_at)
                        since {{ $rfq->status_changed_at->toBusinessTimezone()->format('M d, Y g:i A') }}
                    @endif
                    @if ($rfq->statusChangedBy)
                        by {{ $rfq->statusChangedBy->name }}
                    @endif
                </div>
                @if ($rfq->status_reason)
                    <div>{{ $rfq->status_reason }}</div>
                @endif
                <div class="small">
                    {{ $rfq->status === \App\Models\Rfq::ON_HOLD ? 'Out of every queue, and its time isn\'t counting, until Senior Operations resumes it.' : 'Out of the workflow, unless Senior Operations reopens it.' }}
                </div>
            </div>
        </div>
    @endif

    @php $stoppedParts = $pageAssignees->filter(fn ($assignee) => $assignee->pivot->isStopped()); @endphp
    @if ($stoppedParts->isNotEmpty())
        {{-- Parts of the split stopped on their own (Rfq::changePartStatus()) —
             the rest carries on. Set going again from Senior Operations'
             Assigned tab, or here. --}}
        <div class="alert alert-info d-flex align-items-start gap-2 mb-3">
            <i class="bi bi-sign-stop fs-5"></i>
            <div class="flex-grow-1">
                @foreach ($stoppedParts as $stoppedAssignee)
                    @php $stoppedPivot = $stoppedAssignee->pivot; @endphp
                    <div class="d-flex align-items-start justify-content-between gap-2 {{ $loop->last ? '' : 'mb-2' }}">
                        <div>
                            <div class="fw-bold">
                                {{ $rfq->partNumberLabel($stoppedPivot->part_number) }}
                                {{ $stoppedPivot->isOnHold() ? 'on hold' : 'cancelled' }}
                                @if ($stoppedPivot->status_changed_at)
                                    since {{ $stoppedPivot->status_changed_at->toBusinessTimezone()->format('M d, Y g:i A') }}
                                @endif
                                @if ($stoppedPivot->statusChangedBy)
                                    by {{ $stoppedPivot->statusChangedBy->name }}
                                @endif
                            </div>
                            @if ($stoppedPivot->status_reason)
                                <div>{{ $stoppedPivot->status_reason }}</div>
                            @endif
                            <div class="small">
                                {{ $stoppedPivot->isOnHold() ? 'Out of every queue, and its time isn\'t counting — the RFQ doesn\'t move on past it until it\'s resumed.' : 'Out of the RFQ — the rest carries on without it.' }}
                            </div>
                        </div>
                        @if ($rfq->status === 'Pending' && auth()->user()->canChangeRfqStatus())
                            @include('admin.rfqs._status_resume', ['rfq' => $rfq, 'stoppedPart' => $stoppedPivot])
                        @endif
                    </div>
                @endforeach
            </div>
        </div>
    @endif

    @if ($rfq->isReturnedToBusinessDevelopment())
        <div class="alert alert-danger d-flex align-items-start gap-2 mb-3">
            <i class="bi bi-arrow-counterclockwise fs-5"></i>
            <div>
                <div class="fw-bold">
                    Sent back to Business Development
                    @if ($rfq->bd_return_count > 1)
                        — {{ \App\Models\Rfq::ordinal($rfq->bd_return_count) }} time
                    @endif
                </div>
                <div>By {{ \App\Models\Rfq::stageLabel($rfq->reject_from_stage) }}{{ $rfq->rejectedBy ? ' ('.$rfq->rejectedBy->name.')' : '' }}: {{ $rfq->reject_reason }}</div>
            </div>
        </div>
    @endif

    <div class="card mb-3">
        <div class="card-header d-flex align-items-center justify-content-between flex-wrap gap-2">
            <span class="d-flex align-items-center flex-wrap gap-2">
                Progress
                @if ($chartPart !== null)
                    <span class="badge badge-soft-primary" data-progress-part="{{ $chartPart }}">{{ $rfq->partNumberLabel($chartPart) }} only</span>
                @endif
            </span>
            <div class="btn-group btn-group-sm" role="group" aria-label="Zoom">
                <button type="button" class="btn btn-outline-secondary" id="rfq-progress-zoom-out" title="Zoom out">
                    <i class="bi bi-zoom-out"></i>
                </button>
                <button type="button" class="btn btn-outline-secondary" id="rfq-progress-zoom-reset" title="Reset zoom">
                    <i class="bi bi-aspect-ratio"></i>
                </button>
                <button type="button" class="btn btn-outline-secondary" id="rfq-progress-zoom-in" title="Zoom in">
                    <i class="bi bi-zoom-in"></i>
                </button>
            </div>
        </div>
        <div class="card-body">
            {{-- Drawn by public/js/admin.js (renderRfqProgressChart), left to
                 right: a card per stage, its person's round picture half
                 over its left edge, joined by curved lines.
                 Sourcing splits into one branch per assignee, and each
                 branch keeps going as its own path — Data Entry, Senior
                 Operations Approval, Head of Business Development, GM
                 Assistant, General Manager, Closed — rather than merging
                 back together, so a 3-way split shows three full chains
                 stacked as parallel rows. The zoom buttons above re-render
                 the chart bigger/smaller, type and all. --}}
            <script type="application/json" id="rfq-progress-data">{!! json_encode(['tree' => $rfqProgressTree]) !!}</script>
            <div class="rfq-progress-chart-wrap" data-live-scroll="progress-chart">
                <div id="rfq-progress-chart" class="rfq-progress-chart"></div>
            </div>
            <noscript><p class="text-muted-soft mb-0">Enable JavaScript to see the progress chart.</p></noscript>
        </div>

        {{-- One tab per lifecycle stage — the same 10 stages the Progress
             chart above draws as nodes, but here as a compact read-out of
             exactly what happened (or is still pending) at each one,
             without needing to zoom/pan the chart to read a node's text.
             Opens on whichever stage is currently in play ($activeStep).
             Sourcing/Data Entry re-list every split assignee, since those
             two stages can have more than one of each. --}}
        <div class="card-body border-top">
            <ul class="nav nav-tabs mb-3" id="rfqStepTabs" role="tablist">
                @foreach ($stepTabs as $stepKey => $tab)
                    <li class="nav-item" role="presentation">
                        <button class="nav-link {{ $activeStep === $stepKey ? 'active' : '' }}"
                                id="step-tab-{{ $stepKey }}" data-bs-toggle="tab"
                                data-bs-target="#step-pane-{{ $stepKey }}" type="button" role="tab"
                                aria-controls="step-pane-{{ $stepKey }}"
                                aria-selected="{{ $activeStep === $stepKey ? 'true' : 'false' }}">
                            <i class="bi {{ $tab['icon'] }}"></i>
                            {{ $tab['label'] }}
                            @if ($stepDone[$stepKey])
                                <i class="bi bi-check-circle-fill text-success ms-1" title="Done"></i>
                            @else
                                {{-- A split goes through most stages part by part: some parts done. --}}
                                @if ($rfq->isSplit() && ($stepPartsDone[$stepKey] ?? 0) > 0)
                                    <span class="badge badge-soft-success ms-1" title="{{ $stepPartsDone[$stepKey] }} of {{ $rfq->splitTotal() }} parts done">{{ $stepPartsDone[$stepKey] }}/{{ $rfq->splitTotal() }}</span>
                                @endif
                                @if ($currentStep === $stepKey)
                                    <i class="bi bi-arrow-right-circle text-primary ms-1" title="Current"></i>
                                @endif
                            @endif
                        </button>
                    </li>
                @endforeach
            </ul>

            <div class="tab-content" id="rfqStepTabsContent">
                @isset($stepTabs['created'])
                <div class="tab-pane fade {{ $activeStep === 'created' ? 'show active' : '' }}" id="step-pane-created" role="tabpanel" aria-labelledby="step-tab-created">
                    <dl class="rfq-detail-grid mb-0">
                        <div>
                            <dt>Created</dt>
                            <dd>{{ $rfq->created_at->toBusinessTimezone()->format('M d, Y g:i A') }}</dd>
                        </div>
                        <div>
                            <dt>Created by</dt>
                            <dd>{{ $maskIfBlurred($rfq->creator?->name, $restrictSourcingView) }}</dd>
                        </div>
                    </dl>
                </div>

                @endisset
                @isset($stepTabs['operations'])
                <div class="tab-pane fade {{ $activeStep === 'operations' ? 'show active' : '' }}" id="step-pane-operations" role="tabpanel" aria-labelledby="step-tab-operations">
                    @if ($rfq->operationsAssignee)
                        <dl class="rfq-detail-grid mb-0">
                            <div>
                                <dt>Assigned by</dt>
                                <dd>{{ $maskIfBlurred($rfq->operationsAssignee->name, $restrictSourcingView) }}</dd>
                            </div>
                            <div>
                                <dt>Assigned at</dt>
                                <dd>{{ $rfq->operations_assigned_at->toBusinessTimezone()->format('M d, Y g:i A') }}</dd>
                            </div>
                        </dl>
                    @else
                        <p class="text-muted-soft mb-0">Not yet assigned.</p>
                    @endif
                </div>

                @endisset
                @isset($stepTabs['sourcing'])
                <div class="tab-pane fade {{ $activeStep === 'sourcing' ? 'show active' : '' }}" id="step-pane-sourcing" role="tabpanel" aria-labelledby="step-tab-sourcing">
                    @if ($rfq->assignees->isEmpty() && $rfq->split_count === null)
                        <p class="text-muted-soft mb-0">Not yet assigned.</p>
                    @else
                        {{-- Senior Operations (and Admin) reassign a part from here, at
                             whatever step it's at — see _reassign_button,
                             Rfq::canReplaceSourcing(). --}}
                        @php $canReplaceSourcing = auth()->user()->hasAnyRole(['HBDs Operations', 'Admin']); @endphp
                        <div class="table-responsive">
                            <table class="table table-sm mb-0 align-middle">
                                <thead>
                                    <tr>
                                        <th>Assignee</th>
                                        <th>Split</th>
                                        <th>Status</th>
                                        @if ($canReplaceSourcing)
                                            <th class="text-end"><span class="visually-hidden">Reassign</span></th>
                                        @endif
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($rfq->sourcingParts() as $part)
                                        @continue($pagePart !== null && $part['part'] !== $pagePart)
                                        @php
                                            $tabAssignee = $part['assignee'];
                                            $tabBlurred = $tabAssignee && ($restrictAssignment || ($restrictSourcingView && $tabAssignee->id !== auth()->id()));
                                        @endphp
                                        <tr>
                                            @if ($tabAssignee)
                                                <td>{{ $maskIfBlurred($tabAssignee->name, $tabBlurred) }}</td>
                                                <td>{{ $tabBlurred ? 'Restricted' : $part['number'] }}</td>
                                                <td>
                                                    @if ($tabAssignee->pivot->completed_at !== null)
                                                        <span class="badge bg-success-subtle text-success-emphasis">Completed {{ $tabAssignee->pivot->completed_at->toBusinessTimezone()->format('M d, Y g:i A') }}</span>
                                                    @else
                                                        <span class="badge bg-secondary-subtle text-secondary-emphasis">Pending since {{ $tabAssignee->pivot->created_at->toBusinessTimezone()->format('M d, Y g:i A') }}</span>
                                                    @endif
                                                </td>
                                            @else
                                                <td class="text-muted-soft">Unassigned</td>
                                                <td>{{ $part['number'] }}</td>
                                                <td><span class="badge bg-warning-subtle text-warning-emphasis">Open — waiting for a Sourcing member</span></td>
                                            @endif
                                            @if ($canReplaceSourcing)
                                                <td class="text-end">
                                                    @if ($tabAssignee && $rfq->canReplaceSourcing($part['part']))
                                                        @include('admin.rfqs._reassign_button', ['rfq' => $rfq, 'assignee' => $tabAssignee])
                                                    @endif
                                                </td>
                                            @endif
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                </div>

                @endisset
                @isset($stepTabs['data_entry'])
                <div class="tab-pane fade {{ $activeStep === 'data_entry' ? 'show active' : '' }}" id="step-pane-data_entry" role="tabpanel" aria-labelledby="step-tab-data_entry">
                    @if ($rfq->assignees->isEmpty() && $rfq->split_count === null)
                        <p class="text-muted-soft mb-0">Not yet assigned.</p>
                    @else
                        <div class="table-responsive">
                            <table class="table table-sm mb-0 align-middle">
                                <thead>
                                    <tr>
                                        <th>Assignee</th>
                                        <th>Split</th>
                                        <th>Status</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($rfq->sourcingParts() as $part)
                                        @continue($pagePart !== null && $part['part'] !== $pagePart)
                                        @php
                                            $tabAssignee = $part['assignee'];
                                            $tabBlurred = $tabAssignee && ($restrictAssignment || ($restrictSourcingView && $tabAssignee->id !== auth()->id()));
                                            $tabDeIsDone = $tabAssignee && $tabAssignee->pivot->data_entry_completed_at !== null;
                                            $tabDeIsReturned = $tabAssignee && ! $tabDeIsDone && $tabAssignee->pivot->returned_at !== null;
                                            $tabDeActorName = $restrictSourcingView ? 'Data Entry' : ($tabAssignee?->pivot->dataEntryCompletedBy?->name ?? 'Unknown');
                                        @endphp
                                        <tr>
                                            @if ($tabAssignee)
                                                <td>{{ $maskIfBlurred($tabAssignee->name, $tabBlurred) }}</td>
                                                <td>{{ $tabBlurred ? 'Restricted' : $part['number'] }}</td>
                                                <td>
                                                    @if ($tabDeIsDone)
                                                        <span class="badge bg-success-subtle text-success-emphasis">{{ $tabDeActorName }} · {{ $tabAssignee->pivot->data_entry_completed_at->toBusinessTimezone()->format('M d, Y g:i A') }}@if ($tabAssignee->pivot->data_entry_entries !== null) · {{ trans_choice('1 line item added|:count line items added', $tabAssignee->pivot->data_entry_entries, ['count' => number_format($tabAssignee->pivot->data_entry_entries)]) }}@endif</span>
                                                        @if ($tabAssignee->pivot->lineItemsDiscrepancyLabel())
                                                            <span class="badge bg-danger-subtle text-danger-emphasis"><i class="bi bi-exclamation-diamond"></i> {{ $tabAssignee->pivot->lineItemsDiscrepancyLabel() }}</span>
                                                        @endif
                                                    @elseif ($tabDeIsReturned)
                                                        <span class="badge bg-danger-subtle text-danger-emphasis">Returned — rework needed</span>
                                                    @elseif ($tabAssignee->pivot->data_entry_returned_at !== null)
                                                        <span class="badge bg-danger-subtle text-danger-emphasis">{{ $tabAssignee->pivot->isRejectedBySourcing() ? 'Rejected by Sourcing' : 'Returned by Sourcing' }}</span>
                                                    @elseif ($tabAssignee->pivot->completed_at !== null)
                                                        <span class="badge bg-secondary-subtle text-secondary-emphasis">Awaiting review</span>
                                                    @else
                                                        <span class="badge bg-secondary-subtle text-secondary-emphasis">Awaiting Sourcing</span>
                                                    @endif
                                                </td>
                                            @else
                                                <td class="text-muted-soft">Unassigned</td>
                                                <td>{{ $part['number'] }}</td>
                                                <td><span class="badge bg-secondary-subtle text-secondary-emphasis">Awaiting Sourcing</span></td>
                                            @endif
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                </div>

                {{-- Each part's Sourcing member finalizes it once Data Entry has sent
                     it to finalize — one line per part, kept whole or split. --}}
                @endisset
                @isset($stepTabs['finalize'])
                <div class="tab-pane fade {{ $activeStep === 'finalize' ? 'show active' : '' }}" id="step-pane-finalize" role="tabpanel" aria-labelledby="step-tab-finalize">
                    @if ($rfq->assignees->isEmpty() && $rfq->split_count === null)
                        <p class="text-muted-soft mb-0">Not yet assigned.</p>
                    @else
                        @include('admin.rfqs._step_parts', ['doneColumn' => 'finalized_at', 'byRelation' => 'finalizedBy', 'reachedColumn' => 'data_entry_completed_at', 'awaiting' => 'Awaiting Finalize',
                            'doneNote' => fn ($pivot) => $pivot->submittedLineItems() !== null ? trans_choice('1 line item submitted|:count line items submitted', $pivot->submittedLineItems(), ['count' => number_format($pivot->submittedLineItems())]) : null])
                    @endif
                </div>

                {{-- Senior Operations Approval, the Head, GM Assistant and the General
                     Manager each take a split part by part (_step_parts) — an RFQ
                     kept whole has just the one record of each. --}}
                @endisset
                @isset($stepTabs['senior_ops'])
                <div class="tab-pane fade {{ $activeStep === 'senior_ops' ? 'show active' : '' }}" id="step-pane-senior_ops" role="tabpanel" aria-labelledby="step-tab-senior_ops">
                    @if ($rfq->isSplit())
                        @include('admin.rfqs._step_parts', ['doneColumn' => 'senior_ops_reviewed_at', 'byRelation' => 'seniorOpsReviewedBy', 'reachedColumn' => 'finalized_at', 'awaiting' => 'Awaiting review',
                            'doneNote' => fn ($pivot) => $pivot->verifiedLineItems() !== null ? trans_choice('1 line item verified|:count line items verified', $pivot->verifiedLineItems(), ['count' => number_format($pivot->verifiedLineItems())]) : null])
                    @elseif ($rfq->senior_ops_reviewed_at)
                        @php $verifiedLineItems = $rfq->assigneeForPart(1)?->pivot->verifiedLineItems(); @endphp
                        <dl class="rfq-detail-grid mb-0">
                            <div>
                                <dt>Approved by</dt>
                                <dd>{{ $maskIfBlurred($rfq->seniorOpsReviewedBy?->name, $restrictSourcingView) }}</dd>
                            </div>
                            <div>
                                <dt>Approved at</dt>
                                <dd>{{ $rfq->senior_ops_reviewed_at->toBusinessTimezone()->format('M d, Y g:i A') }}</dd>
                            </div>
                            @if ($verifiedLineItems !== null)
                                <div>
                                    <dt>Actual line items</dt>
                                    <dd>{{ number_format($verifiedLineItems) }}</dd>
                                </div>
                            @endif
                        </dl>
                    @endif
                    @if ($rfq->reject_from_stage === 'senior_ops_review' && $rfq->rejected_at && ! $rfq->senior_ops_reviewed_at && $rejectionInPage)
                        {{-- The latest thing sent back, and which part it was if it was one. --}}
                        <dl class="rfq-detail-grid mb-0 {{ $rfq->isSplit() ? 'mt-3' : '' }}">
                            <div>
                                <dt>Rejected by</dt>
                                <dd>{{ $maskIfBlurred($rfq->rejectedBy?->name, $restrictSourcingView) }}</dd>
                            </div>
                            <div>
                                <dt>Rejected at</dt>
                                <dd>{{ $rfq->rejected_at->toBusinessTimezone()->format('M d, Y g:i A') }}</dd>
                            </div>
                            @if ($latestRejection?->meta['label'] ?? null)
                                <div>
                                    <dt>Part</dt>
                                    <dd>{{ $latestRejection->meta['label'] }}</dd>
                                </div>
                            @endif
                            <div>
                                <dt>Returned to</dt>
                                <dd>{{ \App\Models\Rfq::stageLabel($rfq->reject_target_stage) }}</dd>
                            </div>
                            <div>
                                <dt>Reason</dt>
                                <dd>{{ $rfq->reject_reason }}</dd>
                            </div>
                        </dl>
                    @elseif (! $rfq->isSplit() && ! $rfq->senior_ops_reviewed_at)
                        <p class="text-muted-soft mb-0">{{ $stepDone['finalize'] ? 'Awaiting review.' : 'Not yet reached.' }}</p>
                    @endif
                </div>

                @endisset
                @isset($stepTabs['head_of_bd'])
                <div class="tab-pane fade {{ $activeStep === 'head_of_bd' ? 'show active' : '' }}" id="step-pane-head_of_bd" role="tabpanel" aria-labelledby="step-tab-head_of_bd">
                    @if ($rfq->isSplit())
                        @include('admin.rfqs._step_parts', ['doneColumn' => 'head_of_bd_approved_at', 'byRelation' => 'headOfBdApprovedBy', 'reachedColumn' => 'senior_ops_reviewed_at', 'awaiting' => 'Awaiting review',
                            'doneNote' => fn ($pivot) => $pivot->finalizedLineItems() !== null ? trans_choice('1 line item finalized|:count line items finalized', $pivot->finalizedLineItems(), ['count' => number_format($pivot->finalizedLineItems())]) : null])
                    @elseif ($rfq->head_of_bd_approved_at)
                        @php $finalizedLineItems = $rfq->assigneeForPart(1)?->pivot->finalizedLineItems(); @endphp
                        <dl class="rfq-detail-grid mb-0">
                            <div>
                                <dt>Approved by</dt>
                                <dd>{{ $maskIfBlurred($rfq->headOfBdApprovedBy?->name, $restrictSourcingView) }}</dd>
                            </div>
                            <div>
                                <dt>Approved at</dt>
                                <dd>{{ $rfq->head_of_bd_approved_at->toBusinessTimezone()->format('M d, Y g:i A') }}</dd>
                            </div>
                            @if ($finalizedLineItems !== null)
                                <div>
                                    <dt>Finalized line items</dt>
                                    <dd>{{ number_format($finalizedLineItems) }}</dd>
                                </div>
                            @endif
                        </dl>
                    @endif
                    @if ($rfq->reject_from_stage === 'head_of_bd_review' && $rfq->rejected_at && ! $rfq->head_of_bd_approved_at && $rejectionInPage)
                        {{-- The latest thing sent back, and which part it was if it was one. --}}
                        <dl class="rfq-detail-grid mb-0 {{ $rfq->isSplit() ? 'mt-3' : '' }}">
                            <div>
                                <dt>Rejected by</dt>
                                <dd>{{ $maskIfBlurred($rfq->rejectedBy?->name, $restrictSourcingView) }}</dd>
                            </div>
                            <div>
                                <dt>Rejected at</dt>
                                <dd>{{ $rfq->rejected_at->toBusinessTimezone()->format('M d, Y g:i A') }}</dd>
                            </div>
                            @if ($latestRejection?->meta['label'] ?? null)
                                <div>
                                    <dt>Part</dt>
                                    <dd>{{ $latestRejection->meta['label'] }}</dd>
                                </div>
                            @endif
                            <div>
                                <dt>Returned to</dt>
                                <dd>{{ \App\Models\Rfq::stageLabel($rfq->reject_target_stage) }}</dd>
                            </div>
                            <div>
                                <dt>Reason</dt>
                                <dd>{{ $rfq->reject_reason }}</dd>
                            </div>
                        </dl>
                    @elseif (! $rfq->isSplit() && ! $rfq->head_of_bd_approved_at)
                        <p class="text-muted-soft mb-0">{{ $stepDone['senior_ops'] ? 'Awaiting review.' : 'Not yet reached.' }}</p>
                    @endif
                </div>

                @endisset
                @isset($stepTabs['gm_assistant'])
                <div class="tab-pane fade {{ $activeStep === 'gm_assistant' ? 'show active' : '' }}" id="step-pane-gm_assistant" role="tabpanel" aria-labelledby="step-tab-gm_assistant">
                    @if ($rfq->isSplit())
                        @include('admin.rfqs._step_parts', ['doneColumn' => 'gm_assistant_completed_at', 'byRelation' => 'gmAssistantCompletedBy', 'reachedColumn' => 'head_of_bd_approved_at', 'awaiting' => 'Awaiting GM Assistant'])
                    @elseif ($rfq->gm_assistant_completed_at)
                        <dl class="rfq-detail-grid mb-0">
                            <div>
                                <dt>Completed by</dt>
                                <dd>{{ $maskIfBlurred($rfq->gmAssistantCompletedBy?->name, $restrictSourcingView) }}</dd>
                            </div>
                            <div>
                                <dt>Completed at</dt>
                                <dd>{{ $rfq->gm_assistant_completed_at->toBusinessTimezone()->format('M d, Y g:i A') }}</dd>
                            </div>
                        </dl>
                    @else
                        <p class="text-muted-soft mb-0">{{ $stepDone['head_of_bd'] ? 'Awaiting GM Assistant.' : 'Not yet reached.' }}</p>
                    @endif
                    {{-- Only on an older RFQ: GM Assistant no longer gives them. --}}
                    @if ($rfq->client_details)
                        <div class="fw-semibold small mb-1 mt-3">Client Details</div>
                        <p class="mb-0" style="white-space: pre-line;">{{ $rfq->client_details }}</p>
                    @endif
                    @if ($rfq->payment_terms)
                        <div class="fw-semibold small mb-1 mt-3">Payment Terms</div>
                        <p class="mb-0" style="white-space: pre-line;">{{ $rfq->payment_terms }}</p>
                    @endif
                </div>

                @endisset
                @isset($stepTabs['gm_review'])
                <div class="tab-pane fade {{ $activeStep === 'gm_review' ? 'show active' : '' }}" id="step-pane-gm_review" role="tabpanel" aria-labelledby="step-tab-gm_review">
                    @if ($rfq->isSplit())
                        @include('admin.rfqs._step_parts', ['doneColumn' => 'gm_approved_at', 'byRelation' => 'gmApprovedBy', 'reachedColumn' => 'gm_assistant_completed_at', 'awaiting' => 'Awaiting approval'])
                    @elseif ($rfq->gm_approved_at)
                        <dl class="rfq-detail-grid mb-0">
                            <div>
                                <dt>Approved by</dt>
                                <dd>{{ $maskIfBlurred($rfq->gmApprovedBy?->name, $restrictSourcingView) }}</dd>
                            </div>
                            <div>
                                <dt>Approved at</dt>
                                <dd>{{ $rfq->gm_approved_at->toBusinessTimezone()->format('M d, Y g:i A') }}</dd>
                            </div>
                        </dl>
                    @endif
                    @if ($rfq->reject_from_stage === 'gm_review' && $rfq->rejected_at && ! $rfq->gm_approved_at && $rejectionInPage)
                        {{-- The latest thing sent back, and which part it was if it was one. --}}
                        <dl class="rfq-detail-grid mb-0 {{ $rfq->isSplit() ? 'mt-3' : '' }}">
                            <div>
                                <dt>Rejected by</dt>
                                <dd>{{ $maskIfBlurred($rfq->rejectedBy?->name, $restrictSourcingView) }}</dd>
                            </div>
                            <div>
                                <dt>Rejected at</dt>
                                <dd>{{ $rfq->rejected_at->toBusinessTimezone()->format('M d, Y g:i A') }}</dd>
                            </div>
                            @if ($latestRejection?->meta['label'] ?? null)
                                <div>
                                    <dt>Part</dt>
                                    <dd>{{ $latestRejection->meta['label'] }}</dd>
                                </div>
                            @endif
                            <div>
                                <dt>Returned to</dt>
                                <dd>{{ \App\Models\Rfq::stageLabel($rfq->reject_target_stage) }}</dd>
                            </div>
                            <div>
                                <dt>Reason</dt>
                                <dd>{{ $rfq->reject_reason }}</dd>
                            </div>
                        </dl>
                    @elseif (! $rfq->isSplit() && ! $rfq->gm_approved_at)
                        <p class="text-muted-soft mb-0">{{ $stepDone['gm_assistant'] ? 'Awaiting approval.' : 'Not yet reached.' }}</p>
                    @endif
                </div>

                @endisset
                @isset($stepTabs['closed'])
                <div class="tab-pane fade {{ $activeStep === 'closed' ? 'show active' : '' }}" id="step-pane-closed" role="tabpanel" aria-labelledby="step-tab-closed">
                    @if ($rfq->isSplit())
                        @include('admin.rfqs._step_parts', ['doneColumn' => 'bd_closed_at', 'byRelation' => 'bdClosedBy', 'reachedColumn' => 'gm_approved_at', 'awaiting' => 'Ready to close'])
                    @elseif ($rfq->bd_closed_at)
                        <dl class="rfq-detail-grid mb-0">
                            <div>
                                <dt>Closed by</dt>
                                <dd>{{ $maskIfBlurred($rfq->bdClosedBy?->name, $restrictSourcingView) }}</dd>
                            </div>
                            <div>
                                <dt>Closed at</dt>
                                <dd>{{ $rfq->bd_closed_at->toBusinessTimezone()->format('M d, Y g:i A') }}</dd>
                            </div>
                        </dl>
                    @else
                        <p class="text-muted-soft mb-0">{{ $stepDone['gm_review'] ? 'Ready for Business Development to close.' : 'Not yet reached.' }}</p>
                    @endif
                </div>
                @endisset
            </div>
        </div>
    </div>

    <div class="row g-3">
        <div class="col-lg-8">
            <div class="card mb-3">
                <div class="card-header d-flex align-items-center justify-content-between flex-wrap gap-2">
                    <span>{{ $rfq->subject }}</span>
                    <div class="d-flex gap-2">
                        @include('admin.rfqs._pending_reason_badge', [
                            'rfq' => $rfq,
                            'id' => 'pending-reason-'.$rfq->id,
                            'reasons' => $pagePendingReasons,
                            'badgeClass' => $rfq->statusBadgeClass(),
                            'label' => $rfq->statusLabel(),
                            'hideNames' => $restrictAssignment,
                        ])
                        <span class="badge {{ $rfq->priorityBadgeClass() }}">{{ $rfq->priorityLabel() }} priority</span>
                    </div>
                </div>
                <div class="card-body">
                    <dl class="rfq-detail-grid mb-0">
                        <div>
                            <dt>WC Number</dt>
                            <dd>{{ $rfq->wc_number }}</dd>
                        </div>
                        <div>
                            <dt>RFQ Number</dt>
                            <dd>{{ $displayRfqNumber }}</dd>
                        </div>
                        <div>
                            <dt>Number of items</dt>
                            <dd>{{ $rfq->number_of_items ?? '—' }}</dd>
                        </div>
                        {{-- The quotation number Business Development gave to close it —
                             one for the RFQ, or each closed part's on a split closed
                             part by part with different ones. --}}
                        @php
                            $closingCodes = $pageAssignees
                                ->filter(fn ($assignee) => filled($assignee->pivot->bd_reference_code))
                                ->mapWithKeys(fn ($assignee) => [$rfq->partNumberLabel($assignee->pivot->part_number) => $assignee->pivot->bd_reference_code]);
                        @endphp
                        {{-- Sourcing and Data Entry don't see who made or closed a closed RFQ, nor when. --}}
                        @php $hidesCreatedAndClosed = $rfq->isClosed() && auth()->user()->seesOnlySourcingAndDataEntryTimeline(); @endphp
                        @if (($rfq->bd_reference_code || $closingCodes->isNotEmpty()) && ! $hidesCreatedAndClosed)
                            <div>
                                <dt>Quotation number</dt>
                                <dd>
                                    @if ($closingCodes->unique()->count() > 1)
                                        @foreach ($closingCodes as $partLabel => $code)
                                            <div>{{ $code }} <span class="text-muted-soft small">· {{ $partLabel }}</span></div>
                                        @endforeach
                                    @else
                                        {{ $rfq->bd_reference_code ?? $closingCodes->first() }}
                                    @endif
                                </dd>
                            </div>
                        @endif
                        @if ($rfq->category)
                            <div>
                                <dt>Category</dt>
                                <dd>{{ $rfq->category }}</dd>
                            </div>
                        @endif
                        @unless ($hidesCreatedAndClosed)
                            <div>
                                <dt>Created by</dt>
                                <dd class="{{ $restrictSourcingView ? 'rfq-blurred' : '' }}">{{ $rfq->creator?->name ?? '—' }}</dd>
                            </div>
                            <div>
                                <dt>Created</dt>
                                <dd>{{ $rfq->created_at->toBusinessTimezone()->format('M d, Y \a\t g:i A') }}</dd>
                            </div>
                        @endunless
                        <div>
                            <dt>Last updated</dt>
                            <dd>{{ $rfq->updated_at->toBusinessTimezone()->format('M d, Y \a\t g:i A') }}</dd>
                        </div>
                    </dl>

                    <hr class="my-3">

                    <h2 class="h6 fw-bold mb-2">Description</h2>
                    @if ($rfq->description)
                        <p class="mb-0" style="white-space: pre-line;">{{ $rfq->description }}</p>
                    @else
                        <p class="text-muted-soft mb-0">No description provided.</p>
                    @endif

                    @if ($rfq->client_details)
                        <hr class="my-3">

                        <h2 class="h6 fw-bold mb-2">Client Details</h2>
                        <p class="mb-3" style="white-space: pre-line;">{{ $rfq->client_details }}</p>

                        @if ($rfq->payment_terms)
                            <h2 class="h6 fw-bold mb-2">Payment Terms</h2>
                            <p class="mb-0" style="white-space: pre-line;">{{ $rfq->payment_terms }}</p>
                        @endif
                    @endif
                </div>
            </div>
        </div>

        <div class="col-lg-4">
            <div class="card">
                <div class="card-header">Assigned Sourcing</div>

                <div class="{{ $restrictAssignment ? 'rfq-locked-panel' : '' }}">
                    <div class="card-body {{ $restrictAssignment ? 'rfq-blurred' : '' }}">
                        @foreach ($rfq->sourcingParts() as $part)
                            @continue($pagePart !== null && $part['part'] !== $pagePart)
                            @php $assignee = $part['assignee']; @endphp
                            @if ($assignee)
                                <div class="d-flex align-items-center gap-2 mb-2 {{ ($restrictSourcingView && $assignee->id !== auth()->id()) ? 'rfq-blurred' : '' }}">
                                    <x-avatar :user="$assignee" class="assignee-avatar" />
                                    <div class="flex-grow-1">
                                        <div class="fw-semibold small">{{ $assignee->name }}</div>
                                        <div class="text-muted-soft assignee-email">{{ $assignee->email }}</div>
                                        @if ($rfq->isSplit())
                                            <div class="text-muted-soft small fw-semibold">{{ $part['number'] }}</div>
                                        @endif
                                    </div>
                                    @if ($assignee->pivot->isStopped())
                                        <span class="badge {{ $assignee->pivot->isOnHold() ? 'badge-soft-info' : 'badge-soft-secondary' }}" title="{{ $assignee->pivot->status_reason }}">
                                            <i class="bi {{ $assignee->pivot->isOnHold() ? 'bi-pause-circle' : 'bi-x-circle' }}"></i> {{ $assignee->pivot->isOnHold() ? 'On hold' : 'Cancelled' }}
                                        </span>
                                    @elseif ($assignee->pivot->completed_at)
                                        <span class="badge badge-soft-success" title="Completed {{ $assignee->pivot->completed_at->toBusinessTimezone()->format('M d, Y g:i A') }}">
                                            <i class="bi bi-check-circle-fill"></i> Done
                                        </span>
                                    @elseif ($assignee->pivot->returned_at)
                                        <span class="badge badge-soft-danger" title="{{ $assignee->pivot->return_reason }}">
                                            <i class="bi bi-arrow-counterclockwise"></i> Returned
                                        </span>
                                    @else
                                        <span class="badge badge-soft-secondary">Pending</span>
                                    @endif
                                </div>
                            @elseif ($rfq->split_count !== null)
                                {{-- A planned part nobody holds yet (Operations left it
                                     empty in the Assign Sourcing wizard). --}}
                                <div class="d-flex align-items-center gap-2 mb-2">
                                    <span class="assignee-avatar assignee-avatar-empty"><i class="bi bi-person-dash"></i></span>
                                    <div class="flex-grow-1">
                                        <div class="fw-semibold small text-muted-soft">Unassigned</div>
                                        <div class="text-muted-soft small fw-semibold">{{ $part['number'] }}</div>
                                    </div>
                                    <span class="badge badge-soft-warning">Open</span>
                                </div>
                            @else
                                <p class="text-muted-soft mb-0">Not assigned yet.</p>
                            @endif
                        @endforeach
                    </div>

                    @if ($restrictAssignment)
                        <div class="rfq-locked-overlay">
                            <i class="bi bi-lock-fill"></i>
                            <span>Restricted for your role</span>
                        </div>
                    @endif
                </div>
            </div>

            {{-- Sourcing sees their own role's time alone — not Data Entry's or GM Assistant's. --}}
            @include('admin.rfqs._time_spent', ['rfq' => $rfq, 'onlyRoles' => $restrictSourcingView ? ['Sourcing'] : null])
        </div>
    </div>

    @php
        // A failed reply flashes its parent comment's id — used to decide
        // which single reply box (among possibly many) should re-show the
        // old input and error, and stay expanded after the redirect.
        $failedReplyParentId = old('parent_id');
        // What they see of the timeline — Sourcing and Data Entry only their
        // own part of it (Rfq::activityTimelineFor()) — and its comments.
        $timeline = $rfq->activityTimelineFor(auth()->user(), $pagePart);
        $commentCount = collect($timeline)->where('type', 'comment')->count();

        // Data Entry/Admin can complete an assignee's finished split or send
        // it back to Sourcing right from here — the same actions as the
        // quick-detail modal's, side by side, each asking for a comment (the
        // reason, for a return) in the shared prompt. One line per part still
        // eligible for it (its Sourcing work is done, but Data Entry hasn't
        // processed it yet) — a split RFQ can have more than one at once,
        // including several held by the same person. See
        // RfqController::completeDataEntry() and returnSourcing().
        $canReturnSourcing = auth()->user()->hasAnyRole(['Data Entry', 'Admin']);
        $returnEligibleAssignees = $canReturnSourcing
            ? $pageAssignees->filter(fn ($assignee) => $assignee->pivot->completed_at !== null && $assignee->pivot->data_entry_completed_at === null && ! $assignee->pivot->isStopped())
            : collect();
    @endphp

    {{-- Everyone who can be @mentioned in a comment, with their roles and
         picture, for the dropdown in admin.js (RfqComment::mentionDirectory()) —
         kept as inert JSON so it never executes as markup. --}}
    <script type="application/json" id="rfq-mention-users">{!! json_encode(\App\Models\RfqComment::mentionDirectory(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!}</script>

    <div class="card mb-3">
        <div class="card-header">Activity Timeline ({{ $commentCount }} comments)</div>

        <div class="{{ $restrictAssignment ? 'rfq-locked-panel' : '' }}">
            <div class="card-body {{ $restrictAssignment ? 'rfq-blurred' : '' }}">
                <div class="rfq-timeline">
                    @foreach ($timeline as $entry)
                        @include('admin.rfqs._timeline_entry', [
                            'entry' => $entry,
                            'rfq' => $rfq,
                            'restrictSourcingView' => $restrictSourcingView,
                            'restrictAssignment' => $restrictAssignment,
                            'sourcingUsers' => $sourcingUsers,
                            'failedReplyParentId' => $failedReplyParentId,
                        ])
                    @endforeach
                </div>
            </div>

            @unless ($restrictAssignment)
                <div class="card-footer bg-white">
                    @foreach ($returnEligibleAssignees as $returnAssignee)
                        <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-3 pb-3 border-bottom">
                            <div class="fw-semibold small">
                                {{ $returnAssignee->name }}'s part{{ $rfq->isSplit() ? ' ('.$rfq->partNumberLabel($returnAssignee->pivot->part_number).')' : '' }}
                            </div>
                            <div class="d-flex gap-2">
                                @include('admin.rfqs._complete_button', [
                                    'rfq' => $rfq,
                                    'part' => $returnAssignee->pivot->part_number,
                                    'kind' => 'return',
                                    'who' => $returnAssignee->name,
                                ])
                                @include('admin.rfqs._data_entry_actions', ['rfq' => $rfq, 'part' => $returnAssignee->pivot->part_number, 'who' => $returnAssignee->name])
                            </div>
                        </div>
                    @endforeach

                    <form action="{{ route('admin.rfqs.comments.store', $rfq) }}" method="POST" enctype="multipart/form-data">
                        @csrf
                        <div class="mb-2">
                            <textarea name="body" rows="2" class="form-control js-mention-input @error('body', 'comment') is-invalid @enderror" placeholder="Write a comment... (everyone on this RFQ gets it in Messages — @ to mention someone else)">{{ ! $failedReplyParentId ? old('body') : '' }}</textarea>
                            @error('body', 'comment')
                                <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                            @include('admin.rfqs._attachments_input', ['attachmentsId' => 'comment-attachments'])
                        </div>
                        <button type="submit" class="btn btn-sm btn-primary">Post comment</button>
                    </form>
                </div>
            @endunless

            @if ($restrictAssignment)
                <div class="rfq-locked-overlay">
                    <i class="bi bi-lock-fill"></i>
                    <span>Restricted for your role</span>
                </div>
            @endif
        </div>
    </div>

    @include('admin.rfqs._edit_modal', ['statusFilter' => $statusFilter, 'returnTo' => 'show'])
    @if (auth()->user()->hasAnyRole(['HBDs Operations', 'Admin']))
        @include('admin.rfqs._reassign_modal', ['sourcingUsers' => $sourcingUsers])
    @endif
    @include('admin.rfqs._assign_modal', ['statusFilter' => $statusFilter, 'returnTo' => 'show'])
    @include('admin.rfqs._assign_operations_modal', ['statusFilter' => $statusFilter, 'returnTo' => 'show'])
    @if ($myOpenParts->isNotEmpty() || $adminOpenParts->isNotEmpty() || $returnEligibleAssignees->isNotEmpty() || $finalizableParts->isNotEmpty())
        @include('admin.rfqs._complete_modal')
    @endif
    @if ($finalizableParts->isNotEmpty())
        @include('admin.rfqs._finalize_modal')
    @endif
    @if ($pendingReasonParts->isNotEmpty())
        @include('admin.rfqs._pending_reason_modal')
    @endif
    @if (auth()->user()->hasAnyRole(['Data Entry', 'GMs Operations', 'Admin']))
        @include('admin.rfqs._pause_data_entry_modal')
    @endif
    @if ($rejectFromStage)
        @include('admin.rfqs._reject_modal', ['rejectTargetStages' => $rejectTargetStages, 'rejectRole' => $rejectRole])
    @endif

    @if ($canApproveSeniorOpsReview)
        @include('admin.rfqs._senior_ops_approve_modal')
    @endif
    @if ($canDecideHeadOfBdReview)
        @include('admin.rfqs._head_of_bd_approve_modal')
    @endif
    @if ($canCloseRfq)
        @include('admin.rfqs._close_modal')
    @endif
    @if ($canSubmitGmAssistantDetails)
        @include('admin.rfqs._gm_assistant_submit_modal')
    @endif
    @if (auth()->user()->canChangeRfqStatus() && in_array($rfq->status, ['Pending', \App\Models\Rfq::ON_HOLD], true))
        @include('admin.rfqs._status_modal', ['rfq' => $rfq])
    @endif

    @if ($errors->edit->any())
        @push('scripts')
            <script>
                document.addEventListener('DOMContentLoaded', function () {
                    var modalEl = document.getElementById('editRfqModal');
                    if (modalEl) {
                        bootstrap.Modal.getOrCreateInstance(modalEl).show();
                    }
                });
            </script>
        @endpush
    @endif

    @if ($rejectRouteName && $errors->reject->any())
        @push('scripts')
            <script>
                document.addEventListener('DOMContentLoaded', function () {
                    var modalEl = document.getElementById('rejectRfqModal');
                    var form = document.getElementById('rejectRfqForm');
                    if (modalEl && form) {
                        form.action = @json(route($rejectRouteName, $rfq));
                        bootstrap.Modal.getOrCreateInstance(modalEl).show();
                    }
                });
            </script>
        @endpush
    @endif

    @push('scripts')
        <script>
            document.addEventListener('DOMContentLoaded', function () {
                if (window.renderRfqProgressChart) {
                    window.renderRfqProgressChart();
                }
            });
        </script>
    @endpush
@endsection
