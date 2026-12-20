{{--
    What a Sourcing member can do with a part Data Entry has sent to
    finalize: Reject it to Data Entry, for an error in what was entered, or
    Return to Data Entry for anything else (each with a reason, in the shared
    prompt — _complete_modal.blade.php must be on the page), or Finalize, which
    asks for the submitted line items (_finalize_modal, on the page too) and
    sends it on to Senior Operations' review. See
    RfqController::rejectDataEntry(), returnDataEntry() and finalize().

    Expects: $rfq, $part (the part number).
    Optional: $returnTo ('show' or 'dashboard'), $redirectRole (Admin's role
    page to come back to, e.g. 'sourcing'), $backModal (id of the modal these
    sit in, which the prompt's Back returns to), $finalizeLabel, $returnLabel,
    $rejectLabel.
--}}
{{-- Short labels, and wrapping where there's no room, so Finalize stays in view. --}}
<div class="d-inline-flex flex-wrap justify-content-end gap-1">
    @include('admin.rfqs._complete_button', [
        'rfq' => $rfq,
        'part' => $part,
        'kind' => 'reject_data_entry',
        'returnTo' => $returnTo ?? null,
        'redirectRole' => $redirectRole ?? null,
        'backModal' => $backModal ?? null,
        'label' => $rejectLabel ?? null,
    ])
    @include('admin.rfqs._complete_button', [
        'rfq' => $rfq,
        'part' => $part,
        'kind' => 'return_data_entry',
        'returnTo' => $returnTo ?? null,
        'redirectRole' => $redirectRole ?? null,
        'backModal' => $backModal ?? null,
        'label' => $returnLabel ?? 'Return',
    ])
    @include('admin.rfqs._finalize_button', [
        'rfq' => $rfq,
        'part' => $part,
        'returnTo' => $returnTo ?? null,
        'redirectRole' => $redirectRole ?? null,
        'backModal' => $backModal ?? null,
        'label' => $finalizeLabel ?? null,
    ])
</div>
