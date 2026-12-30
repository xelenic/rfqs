{{--
    One Sourcing member's Procurement Evaluation for a month — the business's
    Procurement Evaluation Report (Admin\PerformanceReportController::
    procurementEvaluation(), App\PerformanceReports::procurementEvaluation()),
    laid out as its form to print and sign: items a–o, each rated item's
    rating (App\EvaluationRatings), the rating structure, the sign-off
    (Setting::evaluationSignOff()) and the notes on item b. The figures the
    form asks to enter by hand (a, g, h, i, k: App\Models\ProcurementEvaluation)
    are entered in the card above it, with reports.evaluation-figures, as
    can the PE No. (its pencil; blank for the form's own).
    Clicking a value opens what's behind it — the days or the RFQs — in
    #evaluationDetailsModal (_evaluation_details).

    Expects: $evaluation (null when nobody's in Sourcing), $person, $everyone,
    $month ("Y-m"), $monthLabel, $thisMonth, $signOff.
--}}
@extends('layouts.app')

@section('title', 'Procurement Evaluation')

@section('content')
    @include('admin.reports.performance._nav')

    <div class="card mb-3">
        <form method="GET" action="{{ route('admin.reports.procurement-evaluation') }}" class="ops-filters report-filters">
            <div class="ops-filters-head">
                <span class="ops-filters-title"><i class="bi bi-funnel"></i> Procurement evaluation</span>
                @if (request()->hasAny(['person', 'month']))
                    <a href="{{ route('admin.reports.procurement-evaluation') }}" class="ops-filters-clear"><i class="bi bi-x-circle"></i> Clear filters</a>
                @endif
            </div>
            <div class="ops-filter-row">
                <label for="evaluation-person" class="ops-filter-label">Employee</label>
                <select name="person" id="evaluation-person" class="form-select form-select-sm w-auto">
                    @foreach ($everyone as $member)
                        <option value="{{ $member->id }}" @selected($person?->id === $member->id)>{{ $member->name }}{{ $member->isDeactivated() ? ' (deactivated)' : '' }}</option>
                    @endforeach
                </select>
            </div>
            <div class="ops-filter-row">
                <label for="evaluation-month" class="ops-filter-label">Month</label>
                <input type="month" name="month" id="evaluation-month" class="form-control form-control-sm w-auto" value="{{ $month }}" max="{{ $thisMonth }}">
            </div>
            <div>
                <button type="submit" class="btn btn-sm btn-primary"><i class="bi bi-arrow-repeat"></i> Show evaluation</button>
            </div>
        </form>
    </div>

    @if ($evaluation === null)
        <div class="card">
            <div class="card-body text-center text-muted-soft py-5">Nobody is in Sourcing yet, so there's nobody to evaluate.</div>
        </div>
    @else
        @php
            $row = $evaluation['row'];
            $ratings = $evaluation['ratings'];
            $isEntered = fn (string $key) => in_array($key, $row['entered'], true);
            $count = fn (int|float $figure) => number_format($figure);
            $percent = fn (float $rate) => number_format($rate, 2).'%';
            $day = fn (?string $date) => $date === null ? null : \Carbon\CarbonImmutable::parse($date)->format('M d, Y');
            $signed = fn (int $figure) => $figure > 0 ? '+'.number_format($figure) : ($figure < 0 ? '−'.number_format(abs($figure)) : '0');

            $tenure = collect([
                $row['joinedOn'] ? 'Joined '.$day($row['joinedOn']) : 'Join date not set',
                $row['permanentOn'] ? 'permanent from '.$day($row['permanentOn']) : 'on probation (no permanent date set)',
            ])->join(' · ');
            $expectedWorking = collect($row['segments'])
                ->map(fn (array $segment) => trans_choice('1 day|:count days', $segment['days']).' × '.$segment['rate'].' ('.$segment['label'].')')
                ->join(' + ');

            // Each of the form's items: [letter, what it is, how it's got, value, rating (or false: not a rated item), the KPI key entered in its place].
            $itemNames = \App\Models\ProcurementEvaluation::ITEMS;
            $items = [
                ['a', $itemNames['a'],
                    $isEntered('days') ? 'Entered by hand. The system counted '.$count($row['system']['days']).'.' : 'From the system: the days of their working week that weren\'t company holidays or a full-day leave HR approved.',
                    $count($row['days']), false, 'days'],
                ['b', $itemNames['b'],
                    ($expectedWorking !== '' ? $expectedWorking.'. ' : 'No working days. ').$tenure.'.',
                    $count($row['expected']), false, null],
                ['c', $itemNames['c'], 'From the system: the RFQs they were given a part of in the month.', $count($row['received']), false, null],
                ['d', $itemNames['d'], 'From the system: the RFQs they finalized in the month.', $count($row['completed']), false, null],
                ['e', $itemNames['e'], 'Total quotations completed ÷ Expected RFQ to be completed × 100 = '.$count($row['completed']).' ÷ '.$count($row['expected']).' × 100.',
                    $row['expected'] === 0 ? '—' : $percent($row['rateOfExpected']), $ratings['rateOfExpected'], null],
                ['f', $itemNames['f'], 'Total quotations completed ÷ Total RFQ received × 100 = '.$count($row['completed']).' ÷ '.$count($row['received']).' × 100.',
                    $row['received'] === 0 ? '—' : $percent($row['rateOfReceived']), $ratings['rateOfReceived'], null],
                ['g', $itemNames['g'],
                    $isEntered('callsPerDay') ? 'Entered by hand. From the calls they entered, the system worked out '.number_format($row['system']['callsPerDay'], 2).'.' : 'From the system: the '.$count($row['successfulCalls']).' successful supplier calls they entered ÷ the '.$count($row['days']).' working days (a).',
                    number_format($row['callsPerDay'], 2), $ratings['callsPerDay'], 'callsPerDay'],
                ['h', $itemNames['h'],
                    $isEntered('won') ? 'Entered by hand. The system counted '.$count($row['system']['won']).' approved by the General Manager.' : 'From the system: the RFQs they finalized that the General Manager approved in the month.',
                    $count($row['won']), false, 'won'],
                ['i', $itemNames['i'],
                    $isEntered('winRate') ? 'Entered by hand. Total winning quotations ÷ Total quotations completed × 100 would be '.$percent($row['system']['winRate']).'.' : 'Total winning quotations ÷ Total quotations completed × 100 = '.$count($row['won']).' ÷ '.$count($row['completed']).' × 100.',
                    $row['completed'] === 0 && ! $isEntered('winRate') ? '—' : $percent($row['winRate']), $ratings['winRate'], 'winRate'],
                ['j', $itemNames['j'], 'From the system: the working hours from receiving a part to finalizing it, on average over the parts they finalized.',
                    $evaluation['averageHours'] === null ? '—' : number_format($evaluation['averageHours'], 2).' hours', $ratings['average'], null],
                ['k', $itemNames['k'],
                    $isEntered('unattendedCalls') ? 'Entered by hand. The system counted '.$count($row['system']['unattendedCalls']).'.' : 'From the system: the unattended calls from suppliers they entered for the month.',
                    $count($row['unattendedCalls']), false, 'unattendedCalls'],
                ['l', $itemNames['l'], 'From the system: the items of the RFQs they received.', $count($row['items']), false, null],
                ['m', $itemNames['m'], 'From the system: the RFQs a reviewer rejected back to them. A Return for changes doesn\'t count.', $count($row['rejected']), false, null],
                ['n', $itemNames['n'], 'From the system: the RFQs that went over their Sourcing target.', $count($row['overdue']), false, null],
                ['o', $itemNames['o'], '(Total quotations completed − Overdue) − Expected RFQ to be completed = ('.$count($row['completed']).' − '.$count($row['overdue']).') − '.$count($row['expected']).'.',
                    $signed($row['targetExceeded']), false, null],
            ];

            // The rated items, by the rating structure's measure: letter => rating.
            $ratedItems = [
                'completedRate' => ['e' => $ratings['rateOfExpected'], 'f' => $ratings['rateOfReceived']],
                'callsPerDay' => ['g' => $ratings['callsPerDay']],
                'winRate' => ['i' => $ratings['winRate']],
                'completionHours' => ['j' => $ratings['average']],
            ];

            $tierFrom = 1;
            $expectedTiers = [];
            foreach (\App\Models\Setting::KPI_DAILY_RFQS as $upTo => $rfqs) {
                $expectedTiers[] = [$tierFrom === 1 ? "First {$upTo} working days" : "Working days {$tierFrom}–{$upTo}", $rfqs];
                $tierFrom = $upTo + 1;
            }
            $expectedTiers[] = ['After '.($tierFrom - 1).' working days', \App\Models\Setting::kpiSettledRate()];
            $expectedTiers[] = ['After completion of the probation period (permanent from, on their user page)', \App\Models\Setting::kpiPermanentRate()];
        @endphp

        @if (auth()->user()->canEditEvaluationFigures())
            @php $figuresFailed = $errors->getBag('evaluation')->any(); @endphp
            <div class="card mb-3 report-save">
                <div class="card-header d-flex align-items-center justify-content-between flex-wrap gap-2">
                    <span><i class="bi bi-pencil-square"></i> Figures entered by hand</span>
                    <span class="text-muted-soft small">Leave a box blank to use the system's figure</span>
                </div>
                <div class="card-body">
                    <form method="POST" action="{{ route('admin.reports.procurement-evaluation.update') }}" class="evaluation-figures" novalidate>
                        @csrf
                        @method('PUT')
                        <input type="hidden" name="person" value="{{ $person->id }}">
                        <input type="hidden" name="month" value="{{ $month }}">

                        @foreach ([
                            'working_days' => ['a', 'Working days', 'days', '1', $count($row['system']['days'])],
                            'calls_per_day' => ['g', 'Successful calls a day', 'callsPerDay', '0.01', number_format($row['system']['callsPerDay'], 2)],
                            'winning_quotations' => ['h', 'Winning quotations', 'won', '1', $count($row['system']['won'])],
                            'winning_rate' => ['i', 'Winning rate %', 'winRate', '0.01', number_format($row['system']['winRate'], 2)],
                            'unattended_calls' => ['k', 'Unattended calls', 'unattendedCalls', '1', $count($row['system']['unattendedCalls'])],
                        ] as $field => [$letter, $label, $key, $step, $systemFigure])
                            <div class="evaluation-figure">
                                <label for="evaluation-{{ $field }}" class="form-label small mb-1"><span class="evaluation-letter">{{ $letter }}</span> {{ $label }}</label>
                                <input type="number" name="{{ $field }}" id="evaluation-{{ $field }}" min="0" step="{{ $step }}"
                                       class="form-control form-control-sm @error($field, 'evaluation') is-invalid @enderror"
                                       value="{{ $figuresFailed ? old($field) : ($isEntered($key) ? $row[$key] : '') }}" placeholder="{{ $systemFigure }}">
                                @error($field, 'evaluation')
                                    <div class="invalid-feedback">{{ $message }}</div>
                                @enderror
                                <div class="form-text">System: {{ $systemFigure }}</div>
                            </div>
                        @endforeach

                        <div class="evaluation-figure evaluation-figure-save">
                            <button type="submit" class="btn btn-sm btn-primary"><i class="bi bi-check2"></i> Save figures</button>
                        </div>
                    </form>
                    @if ($errors->getBag('evaluation')->hasAny(['person', 'month']))
                        <div class="text-danger small mt-2">{{ $errors->getBag('evaluation')->first() }}</div>
                    @endif
                </div>
            </div>
        @endif

        <div class="card mb-3 evaluation-form" data-procurement-evaluation>
            <div class="card-body">
                <div class="evaluation-head">
                    <div>
                        <h2 class="evaluation-title">Procurement Evaluation Report</h2>
                        <div class="text-muted-soft">Procurement Department — Monthly Performance Evaluation Form</div>
                    </div>
                    @php
                        $canEditNumber = auth()->user()->canEditEvaluationFigures();
                        $numberFailed = $errors->getBag('evaluationNumber')->any();
                    @endphp
                    <div class="evaluation-number-wrap">
                        <div class="evaluation-number" data-evaluation-number>
                            <span>PE No.:</span> {{ $evaluation['number'] }}
                            @if ($canEditNumber)
                                <button type="button" class="btn btn-link p-0 ms-1 evaluation-number-edit report-save" title="Change the PE No."
                                        data-bs-toggle="collapse" data-bs-target="#evaluationNumberForm" aria-controls="evaluationNumberForm" aria-expanded="{{ $numberFailed ? 'true' : 'false' }}"><i class="bi bi-pencil"></i></button>
                            @endif
                        </div>
                        @if ($canEditNumber)
                            <form method="POST" action="{{ route('admin.reports.procurement-evaluation.number') }}" id="evaluationNumberForm"
                                  class="collapse report-save evaluation-number-form {{ $numberFailed ? 'show' : '' }}" novalidate>
                                @csrf
                                @method('PUT')
                                <input type="hidden" name="person" value="{{ $person->id }}">
                                <input type="hidden" name="month" value="{{ $month }}">
                                <label for="evaluation-number" class="form-label small mb-1">PE No.</label>
                                <div class="input-group input-group-sm">
                                    <input type="text" name="number" id="evaluation-number" maxlength="{{ \App\Models\ProcurementEvaluation::NUMBER_LENGTH }}"
                                           class="form-control @error('number', 'evaluationNumber') is-invalid @enderror"
                                           value="{{ $numberFailed ? old('number') : ($evaluation['numberGiven'] ? $evaluation['number'] : '') }}" placeholder="{{ $evaluation['defaultNumber'] }}">
                                    <button type="submit" class="btn btn-primary"><i class="bi bi-check2"></i> Save</button>
                                </div>
                                @if ($numberFailed)
                                    <div class="text-danger small mt-1">{{ $errors->getBag('evaluationNumber')->first() }}</div>
                                @endif
                                <div class="form-text">Leave it blank for the form's own: {{ $evaluation['defaultNumber'] }}.</div>
                            </form>
                        @endif
                    </div>
                </div>

                <table class="table table-bordered evaluation-details">
                    <tbody>
                        <tr>
                            <th>Employee Name</th>
                            <td>
                                {{ $person->name }}
                                @if ($person->isDeactivated())
                                    <span class="badge badge-soft-secondary ms-1">Deactivated</span>
                                @endif
                            </td>
                            <th>Employee ID No.</th>
                            <td>{{ $person->employee_number ?? '—' }}</td>
                        </tr>
                        <tr>
                            <th>Department</th>
                            <td>Procurement Department</td>
                            <th>Evaluation Period</th>
                            <td>{{ $monthLabel }}</td>
                        </tr>
                    </tbody>
                </table>

                @if ($month === $thisMonth)
                    <p class="small text-muted-soft mb-3"><i class="bi bi-info-circle"></i> {{ $monthLabel }} isn't over yet: the figures are to {{ $day($evaluation['lastDay']) }}.</p>
                @endif

                <h3 class="evaluation-section">1. RFQ Evaluation</h3>
                <table class="table table-bordered evaluation-items">
                    <thead>
                        <tr>
                            <th class="evaluation-letter-col">#</th>
                            <th>Evaluation Criteria</th>
                            <th class="evaluation-value-col">Value / Rating</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($items as [$letter, $criterion, $how, $value, $rating, $enteredKey])
                            <tr data-item="{{ $letter }}">
                                <td class="evaluation-letter-col fw-semibold">{{ $letter }}</td>
                                <td>
                                    <div class="fw-semibold">{{ $criterion }}</div>
                                    <div class="evaluation-how">{{ $how }}</div>
                                </td>
                                <td class="evaluation-value-col">
                                    <div class="evaluation-value">
                                        <button type="button" class="btn btn-link p-0 idle-breakdown-link evaluation-value-link" title="See what's behind it"
                                                data-evaluation-details-title="{{ $letter }}. {{ $criterion }}"
                                                data-evaluation-details="{{ route('admin.reports.procurement-evaluation.details', ['person' => $person->id, 'month' => $month, 'item' => $letter]) }}">{{ $value }}</button>
                                        @if ($enteredKey !== null && $isEntered($enteredKey))
                                            <span class="badge badge-soft-primary evaluation-entered" title="Entered by hand"><i class="bi bi-pencil"></i> Entered</span>
                                        @endif
                                    </div>
                                    @if ($rating !== false)
                                        @include('admin.reports.performance._evaluation_rating', ['level' => $rating])
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>

                <h3 class="evaluation-section">Performance Rating Structure</h3>
                <div class="table-responsive">
                    <table class="table table-bordered evaluation-structure">
                        <thead>
                            <tr>
                                <th>Rating</th>
                                @foreach (\App\EvaluationRatings::STRUCTURE as $measure)
                                    <th class="text-center">{{ $measure['label'] }} <span class="evaluation-structure-items">({{ implode(', ', $measure['items']) }})</span></th>
                                @endforeach
                            </tr>
                        </thead>
                        <tbody>
                            @foreach (\App\EvaluationRatings::LEVELS as $level => $levelName)
                                <tr>
                                    <th>@include('admin.reports.performance._evaluation_rating', ['level' => $level])</th>
                                    @foreach (\App\EvaluationRatings::STRUCTURE as $key => $measure)
                                        @php $reached = array_keys(array_filter($ratedItems[$key], fn (?int $rating) => $rating === $level)); @endphp
                                        <td @class(['text-center', 'evaluation-reached' => $reached !== []])>
                                            {{ $measure['bands'][$level] }}
                                            @foreach ($reached as $reachedLetter)
                                                <span class="evaluation-reached-item" title="{{ $person->name }}'s item {{ $reachedLetter }}">{{ $reachedLetter }}</span>
                                            @endforeach
                                        </td>
                                    @endforeach
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                <h3 class="evaluation-section">Approvals &amp; Sign-off</h3>
                <table class="table table-bordered evaluation-sign-off">
                    <thead>
                        <tr>
                            <th>Name</th>
                            <th>Designation</th>
                            <th class="evaluation-sign-col">Signature</th>
                            <th class="evaluation-date-col">Date</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr>
                            <td>{{ $person->name }}</td>
                            <td>{{ $signOff['designation'] }}</td>
                            <td></td>
                            <td></td>
                        </tr>
                        @foreach ($signOff['signers'] as $signer)
                            <tr>
                                <td>{{ $signer['name'] }}</td>
                                <td>{{ $signer['designation'] }}</td>
                                <td></td>
                                <td></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>

                <h3 class="evaluation-section">Reference Notes</h3>
                <p class="small fw-semibold mb-2">1) Expected RFQ to be completed (b), each working day</p>
                <table class="table table-bordered evaluation-reference">
                    <thead>
                        <tr>
                            <th>Employment Period</th>
                            <th class="text-center">Expected Number of RFQs</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($expectedTiers as [$period, $rfqs])
                            <tr>
                                <td>{{ $period }}</td>
                                <td class="text-center">{{ $rfqs }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
                <p class="small fw-semibold mb-1">2) Related to e, f, g, i and j</p>
                <p class="small text-muted-soft mb-0">These are rated with the Performance Rating Structure above. A figure between two bands takes the lower one: 90.5% is Low, 94.9% Neutral, and 25% Excellent. Any quotation won at all is at least Low.</p>
            </div>
        </div>

        <div class="modal fade" id="evaluationDetailsModal" tabindex="-1" aria-labelledby="evaluationDetailsTitle" aria-hidden="true">
            <div class="modal-dialog modal-xl modal-dialog-scrollable">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title" id="evaluationDetailsTitle"><i class="bi bi-list-check"></i> <span data-evaluation-details-heading>Details</span></h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body" data-evaluation-details-body></div>
                </div>
            </div>
        </div>
    @endif
@endsection
