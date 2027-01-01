<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\BdExpectedRfq;
use App\Models\BdExpectedRfqVersion;
use App\Models\ProcurementEvaluation;
use App\Models\Rfq;
use App\Models\Role;
use App\Models\Setting;
use App\Models\SourcingDayFigure;
use App\Models\User;
use App\PerformanceReports;
use App\Spreadsheet;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * The performance reports, for Admin, Senior Operations and HR Executive
 * (reports.performance), as the business specified them: Sourcing's
 * daily report (finalized, pending and waiting-for-customer RFQs, with their
 * items), Data Entry's daily report (RFQs completed, their items, the time
 * spent), Sourcing's monthly evaluation (RFQs received, quotations
 * completed, the average time to complete one, items) and the RFQ tracking
 * sheet, and the Sourcing Summary (one row a person, as the business's sheet
 * has it), and — since 2026-11-28 — Sourcing's monthly KPI report, which
 * downloads as an Excel workbook with live formulas, and — since 2026-12-04
 * — the Marketing report: the RFQs each Business Development person
 * created, and how many are completed. The GM Rejections report (since
 * 2026-12-08) is the General Manager's, Admin's and HR Executive's alone
 * (reports.gm-rejections). The Data Entry Rejections report (since
 * 2026-12-20) lists the errors Sourcing rejected back to Data Entry. The
 * Procurement Evaluation (since 2026-12-24) is one Sourcing member's month
 * as the business's evaluation form has it, rated, with the figures it asks
 * to enter by hand (reports.evaluation-figures). The person reports take
 * one person, several or everyone, and a day range or a month; each has its
 * totals at the bottom and sorts by name, date, RFQ count or item count. The
 * figures come from App\PerformanceReports.
 */
class PerformanceReportController extends Controller
{
    /**
     * How many RFQs the tracking sheet lists a page.
     */
    private const PER_PAGE = 50;

    /**
     * The most days an idle time's "how it's worked out" popup covers, a
     * summary card's dates included (gmOperationsIdleBreakdown()): a year.
     */
    public const IDLE_BREAKDOWN_DAYS = 366;

    /**
     * How the tracking sheet can be ordered.
     *
     * @var array<string, string>
     */
    public const TRACKING_SORTS = ['date' => 'Date', 'rfq' => 'RFQ number', 'wc' => 'WC number', 'priority' => 'Priority'];

    /**
     * Whether Sourcing has finalized the RFQs the tracking sheet lists
     * (?finalized=) — each part, as the sheet's column shows it.
     *
     * @var array<string, string>
     */
    public const TRACKING_FINALIZED = ['all' => 'Finalized or not', 'not_finalized' => 'Not finalized yet', 'finalized' => 'Finalized'];

    /**
     * The Sourcing KPI report's columns, after the person's name, as the
     * business's sheet has them: each one's letter code (row 1 of the
     * workbook; none for some) and heading (row 2). Their figures are
     * App\PerformanceReports::sourcingKpi()'s, by key.
     *
     * @var array<string, array{0: string, 1: string}>
     */
    public const KPI_COLUMNS = [
        'days' => ['a', 'Number of working days for the month'],
        'expected' => ['b', 'Expected RFQ to be completed'],
        'received' => ['c', 'Total RFQ received'],
        'completed' => ['d', 'Total quotations completed'],
        'rateOfExpected' => ['e', 'RFQ Completed Rate (Based on b) %'],
        'rateOfReceived' => ['f', 'RFQ Completed Rate (Based on c) %'],
        'average' => ['', 'Average RFQ completion Time'],
        'items' => ['', 'Total No of Items for Month'],
        'rejected' => ['', 'Number of rejected RFQs'],
        'overdue' => ['', 'Number of overdue RFQs'],
        'callsPerDay' => ['g', 'Average of successful calls made per day'],
        'won' => ['h', 'Total winning quotations'],
        'winRate' => ['i', 'Quotation Winning Rate %'],
        'unattendedCalls' => ['k', 'Unattended calls from suppliers'],
    ];

    /**
     * Sourcing's daily (and weekly) report — the Procurement Daily Report.
     */
    public function sourcingDaily(Request $request): View
    {
        $this->authorizeReports($request);

        $everyone = PerformanceReports::people('Sourcing');
        [$from, $to, $clamped] = $this->dayRange($request);
        $people = $this->chosen($request, $everyone);
        [$sort, $descending] = $this->sorting($request, PerformanceReports::SORTS, 'name');
        $report = (new PerformanceReports)->sourcingDaily($people, $from, $to);

        return view('admin.reports.performance.sourcing_daily', [
            'report' => ['rows' => PerformanceReports::sort($report['rows'], $sort, $descending, ['rfqs' => 'finalized', 'items' => 'finalized_items'])] + $report,
            'everyone' => $everyone,
            'chosen' => $people->pluck('id')->all(),
            'from' => $from,
            'to' => $to,
            'clamped' => $clamped,
            'sort' => $sort,
            'descending' => $descending,
        ]);
    }

    /**
     * The Sourcing Summary, day by day: a line for each day anyone's figures
     * were typed in (SourcingDayFigure), latest first, each opening that day's
     * sheet (sourcingSummary()).
     */
    public function sourcingSummaryDays(Request $request): View
    {
        $this->authorizeReports($request);

        $days = SourcingDayFigure::query()
            ->select('day')
            ->selectRaw('count(*) as people, sum(successful_calls) as successful_calls, sum(unanswered_calls) as unanswered_calls, sum(unattended_calls) as unattended_calls')
            ->groupBy('day')
            ->orderByDesc('day')
            ->paginate(SourcingDayFigureController::DAYS_PER_PAGE)
            ->withQueryString();

        return view('admin.reports.performance.sourcing_summary_days', [
            'days' => $days,
            'received' => (new PerformanceReports)->receivedOn($days->pluck('day')->all()),
            'expected' => (new PerformanceReports)->expectedOn($days->pluck('day')->all()),
            'canEditFigures' => $request->user()->canEditSourcingFigures(),
        ]);
    }

    /**
     * The Sourcing Summary's sheet: one row a person over a day or a range, as the
     * business's sheet has it — what the workflow knows, and the supplier
     * calls and expected RFQs typed in by hand (SourcingDayFigure). On one
     * day, Senior Operations and Admin can change those right there
     * (SourcingDayFigureController::updateForDay()).
     */
    public function sourcingSummary(Request $request): View
    {
        $this->authorizeReports($request);

        $everyone = PerformanceReports::people('Sourcing');
        [$from, $to, $clamped] = $this->dayRange($request);
        $people = $this->chosen($request, $everyone);

        return view('admin.reports.performance.sourcing_summary', [
            // A deactivated account with nothing in the range shows only when picked.
            'report' => (new PerformanceReports)->sourcingSummary($people, $from, $to, keepDeactivated: $people->count() < $everyone->count()),
            'everyone' => $everyone,
            'chosen' => $people->pluck('id')->all(),
            'from' => $from,
            'to' => $to,
            'clamped' => $clamped,
            'canEditFigures' => $from === $to && $request->user()->canEditSourcingFigures(),
        ]);
    }

    /**
     * The Sourcing Summary's figures that open their RFQs in a popup, as
     * ?show= takes them: the list each is counted from
     * (PerformanceReports::sourcingSummaryRfqs()), and whether the figure is
     * the RFQs or their items.
     *
     * @var array<string, array{list: 'finalized'|'pending'|'customer', figure: 'rfqs'|'items'}>
     */
    public const SUMMARY_RFQ_FIGURES = [
        'finalized' => ['list' => 'finalized', 'figure' => 'rfqs'],
        'finalized_items' => ['list' => 'finalized', 'figure' => 'items'],
        'pending' => ['list' => 'pending', 'figure' => 'rfqs'],
        'pending_items' => ['list' => 'pending', 'figure' => 'items'],
        'customer' => ['list' => 'customer', 'figure' => 'rfqs'],
    ];

    /**
     * The RFQs behind one of the Sourcing Summary's figures — the popup
     * opened by clicking it (public/js/admin.js loads this into
     * #summaryRfqsModal): ?show= is the figure (SUMMARY_RFQ_FIGURES), over
     * the sheet's own dates (?from, ?to, the same range as the sheet), for
     * one person (?user) or, for the Total, everyone picked (?people[]). Each
     * RFQ with its status now. Anything else is a 404, so the popup never
     * shows a redirect.
     */
    public function sourcingSummaryRfqs(Request $request): View
    {
        $this->authorizeReports($request);

        $figure = self::SUMMARY_RFQ_FIGURES[(string) $request->query('show')] ?? null;
        $everyone = PerformanceReports::people('Sourcing');
        $person = $request->has('user') ? $everyone->firstWhere('id', (int) $request->query('user')) : null;

        abort_if($figure === null || ($request->has('user') && $person === null), 404);

        [$from, $to] = $this->dayRange($request);
        $people = $person !== null ? collect([$person]) : $this->chosen($request, $everyone);

        return view('admin.reports.performance._sourcing_summary_rfqs', [
            'rfqs' => (new PerformanceReports)->sourcingSummaryRfqs($people, $from, $to, $figure['list']),
            'list' => $figure['list'],
            'figure' => $figure['figure'],
            'person' => $person,
            'from' => $from,
            'to' => $to,
        ]);
    }

    /**
     * Data Entry's daily report.
     */
    public function dataEntryDaily(Request $request): View
    {
        $this->authorizeReports($request);

        $everyone = PerformanceReports::people('Data Entry');
        [$from, $to, $clamped] = $this->dayRange($request);
        $people = $this->chosen($request, $everyone);
        [$sort, $descending] = $this->sorting($request, PerformanceReports::SORTS, 'name');
        $report = (new PerformanceReports)->dataEntryDaily($people, $from, $to);

        return view('admin.reports.performance.data_entry_daily', [
            'report' => ['rows' => PerformanceReports::sort($report['rows'], $sort, $descending, ['rfqs' => 'completed', 'items' => 'items'])] + $report,
            'everyone' => $everyone,
            'chosen' => $people->pluck('id')->all(),
            'from' => $from,
            'to' => $to,
            'clamped' => $clamped,
            'sort' => $sort,
            'descending' => $descending,
        ]);
    }

    /**
     * The Data Entry Rejections report
     * (App\PerformanceReports::dataEntryRejections()): the parts Sourcing
     * rejected to Data Entry for an error in the range — this month so far by
     * default, any length — narrowed to whoever in Data Entry is picked.
     */
    public function dataEntryRejections(Request $request): View
    {
        $this->authorizeReports($request);

        $everyone = PerformanceReports::people('Data Entry');
        $people = $this->chosen($request, $everyone);
        [$from, $to] = $this->dayRange($request, capped: false, defaultFrom: CarbonImmutable::parse(Setting::today())->startOfMonth()->toDateString());

        return view('admin.reports.performance.data_entry_rejections', [
            // Nobody picked is everyone's, whoever entered them — someone who's left the role too.
            'report' => (new PerformanceReports)->dataEntryRejections($request->user(), $from, $to, $people->count() < $everyone->count() ? $people->pluck('id')->all() : null),
            'everyone' => $everyone,
            'chosen' => $people->pluck('id')->all(),
            'from' => $from,
            'to' => $to,
        ]);
    }

    /**
     * Sourcing's monthly performance evaluation.
     */
    public function sourcingMonthly(Request $request): View
    {
        $this->authorizeReports($request);

        $everyone = PerformanceReports::people('Sourcing');
        [$month, $thisMonth] = $this->month($request);
        $people = $this->chosen($request, $everyone);
        [$sort, $descending] = $this->sorting($request, ['name' => 'Name', 'rfqs' => 'RFQ count', 'items' => 'Item count'], 'name');
        $report = (new PerformanceReports)->sourcingMonthly($people, $month);

        return view('admin.reports.performance.sourcing_monthly', [
            'report' => ['rows' => PerformanceReports::sort($report['rows'], $sort, $descending, ['rfqs' => 'received', 'items' => 'items'])] + $report,
            'everyone' => $everyone,
            'chosen' => $people->pluck('id')->all(),
            'month' => $month,
            'monthLabel' => CarbonImmutable::parse("{$month}-01")->format('F Y'),
            'thisMonth' => $thisMonth,
            'sort' => $sort,
            'descending' => $descending,
        ]);
    }

    /**
     * Sourcing's monthly KPI report (App\PerformanceReports::sourcingKpi()):
     * one row a person for the month picked — this month's so far — with the
     * total, as the business's sheet has it (KPI_COLUMNS).
     */
    public function sourcingKpi(Request $request): View
    {
        $this->authorizeReports($request);

        $everyone = PerformanceReports::people('Sourcing');
        [$month, $thisMonth] = $this->month($request);
        $people = $this->chosen($request, $everyone);

        return view('admin.reports.performance.sourcing_kpi', [
            // A deactivated account with nothing in the month shows only when picked.
            'report' => (new PerformanceReports)->sourcingKpi($people, $month, keepDeactivated: $people->count() < $everyone->count()),
            'everyone' => $everyone,
            'chosen' => $people->pluck('id')->all(),
            'month' => $month,
            'monthLabel' => CarbonImmutable::parse("{$month}-01")->format('F Y'),
            'thisMonth' => $thisMonth,
        ]);
    }

    /**
     * The Sourcing KPI report as an Excel workbook: the letter codes in row
     * 1, the headings in row 2, a row a person, and the total — the
     * completed and winning rates (Cols E, F and M) as live formulas,
     * guarded against dividing by 0, and the total's counts as sums.
     */
    public function sourcingKpiExport(Request $request): BinaryFileResponse
    {
        $this->authorizeReports($request);

        $everyone = PerformanceReports::people('Sourcing');
        [$month] = $this->month($request);
        $people = $this->chosen($request, $everyone);
        $report = (new PerformanceReports)->sourcingKpi($people, $month, keepDeactivated: $people->count() < $everyone->count());

        return response()->download(
            Spreadsheet::xlsx($this->kpiSheet($report), "Sourcing KPI {$month}", [28, ...array_fill(0, count(self::KPI_COLUMNS), 16)], boldRows: [0, 1, $report['rows']->count() + 2]),
            "sourcing-kpi-{$month}.xlsx",
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
        )->deleteFileAfterSend();
    }

    /**
     * One Sourcing member's Procurement Evaluation for the month picked
     * (App\PerformanceReports::procurementEvaluation()) — the business's
     * Procurement Evaluation Report, to print and sign. The person picked
     * (person), else the first in Sourcing who isn't deactivated.
     */
    public function procurementEvaluation(Request $request): View
    {
        $this->authorizeReports($request);

        $everyone = PerformanceReports::people('Sourcing');
        [$month, $thisMonth] = $this->month($request);
        $person = $everyone->firstWhere('id', (int) $request->query('person'))
            ?? $everyone->first(fn (User $member) => ! $member->isDeactivated())
            ?? $everyone->first();

        return view('admin.reports.performance.procurement_evaluation', [
            'evaluation' => $person === null ? null : (new PerformanceReports)->procurementEvaluation($person, $month),
            'person' => $person,
            'everyone' => $everyone,
            'month' => $month,
            'monthLabel' => CarbonImmutable::parse("{$month}-01")->format('F Y'),
            'thisMonth' => $thisMonth,
            'signOff' => Setting::evaluationSignOff(),
        ]);
    }

    /**
     * What's behind one value of a Sourcing member's Procurement Evaluation —
     * the popup opened by clicking it (public/js/admin.js loads this into
     * #evaluationDetailsModal), since 2026-12-30 at the user's request:
     * ?item= is the form's letter (ProcurementEvaluation::ITEMS), for
     * ?person in the ?month (PerformanceReports::procurementEvaluationDetails()).
     * The days behind a, b, g and k; the RFQs behind the rest, one line an
     * RFQ with its parts in the figure and where each is now. Anything else
     * is a 404, so the popup never shows a redirect.
     */
    public function procurementEvaluationDetails(Request $request): View
    {
        $this->authorizeReports($request);

        $item = (string) $request->query('item');
        $person = PerformanceReports::people('Sourcing')->firstWhere('id', (int) $request->query('person'));
        [$month, $thisMonth] = $this->month($request);

        abort_if(! array_key_exists($item, ProcurementEvaluation::ITEMS) || $person === null || $month !== $request->query('month'), 404);

        $reports = new PerformanceReports;
        $details = $reports->procurementEvaluationDetails($person, $month);

        return view('admin.reports.performance._evaluation_details', [
            'item' => $item,
            'evaluation' => $reports->procurementEvaluation($person, $month),
            'days' => $details['days'],
            'rows' => self::evaluationRows($item, $details),
            'person' => $person,
            'month' => $month,
            'monthLabel' => CarbonImmutable::parse("{$month}-01")->format('F Y'),
            'thisMonth' => $thisMonth,
        ]);
    }

    /**
     * The RFQs behind one of the evaluation's values (procurementEvaluation
     * Details()): the parts in it — received in the month (c, l), finalized
     * (d, e, j), either (f), won (h), finalized or won (i), rejected (m),
     * over target (n), finalized or over target (o) — one row an RFQ, each
     * with its parts, in the order of what put them in it (received,
     * finalized, approved…). None for the days' items.
     *
     * @param  array{parts: Collection<int, array<string, mixed>>, rfqs: Collection<int, Rfq>}  $details
     * @return Collection<int, array{rfq: Rfq, items: int, parts: Collection<int, array<string, mixed>>}>
     */
    private static function evaluationRows(string $item, array $details): Collection
    {
        $in = match ($item) {
            'c', 'l' => fn (array $part) => $part['received'] !== null,
            'd', 'e', 'j' => fn (array $part) => $part['finalized'] !== null,
            'f' => fn (array $part) => $part['received'] !== null || $part['finalized'] !== null,
            'h' => fn (array $part) => $part['won'] !== null,
            'i' => fn (array $part) => $part['finalized'] !== null || $part['won'] !== null,
            'm' => fn (array $part) => $part['rejections'] !== [],
            'n' => fn (array $part) => $part['overdue'] !== null,
            'o' => fn (array $part) => $part['finalized'] !== null || $part['overdue'] !== null,
            default => fn () => false,
        };
        // In the order of what put each part in the figure.
        $when = fn (array $part): int => (match ($item) {
            'd', 'e', 'j', 'o' => $part['finalized'] ?? $part['overdue']['at'] ?? null,
            'h', 'i' => $part['won'] ?? $part['finalized'] ?? null,
            'm' => $part['rejections'][0]['at'] ?? null,
            'n' => $part['overdue']['at'] ?? null,
            default => $part['received'] ?? $part['finalized'] ?? null,
        } ?? now())->getTimestamp();

        return $details['parts']
            ->filter($in)
            ->filter(fn (array $part) => $details['rfqs']->has($part['rfq_id']))
            ->groupBy('rfq_id')
            ->map(fn (Collection $parts, int $rfqId) => [
                'rfq' => $details['rfqs']->get($rfqId),
                'items' => (int) $details['rfqs']->get($rfqId)->number_of_items,
                'parts' => $parts->sortBy('part')->values(),
                'at' => $parts->min($when),
            ])
            ->sortBy([['at', 'asc'], fn (array $a, array $b) => strnatcmp((string) $a['rfq']->rfq_number, (string) $b['rfq']->rfq_number)])
            ->values();
    }

    /**
     * Saves the figures of a Sourcing member's month that the evaluation
     * form asks to enter by hand (ProcurementEvaluation::FIGURES) — with
     * reports.evaluation-figures. A figure left blank goes back to the
     * system's own.
     */
    public function updateProcurementEvaluation(Request $request): RedirectResponse
    {
        abort_unless($request->user()->canEditEvaluationFigures(), 403, 'Your role can\'t enter the evaluation\'s figures.');

        [, $thisMonth] = $this->month($request);

        $validated = $request->validateWithBag('evaluation', [
            'person' => ['required', 'integer', Rule::in(PerformanceReports::people('Sourcing')->pluck('id'))],
            'month' => ['required', 'string', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/', function (string $attribute, mixed $value, Closure $fail) use ($thisMonth): void {
                if ($value > $thisMonth) {
                    $fail('Pick this month or an earlier one.');
                }
            }],
            'working_days' => ['nullable', 'integer', 'between:0,31'],
            'calls_per_day' => ['nullable', 'numeric', 'between:0,99999.99', 'decimal:0,2'],
            'winning_quotations' => ['nullable', 'integer', 'between:0,100000'],
            'winning_rate' => ['nullable', 'numeric', 'between:0,100', 'decimal:0,2'],
            'unattended_calls' => ['nullable', 'integer', 'between:0,100000'],
        ], [
            'person.in' => 'Pick someone in Sourcing.',
            'month.regex' => 'Pick a month.',
            'working_days.between' => 'Give from 0 to 31 days.',
            'decimal' => 'Give it to no more than 2 decimal places.',
            'integer' => 'Give a whole number.',
            'numeric' => 'Give a number.',
        ]);

        ProcurementEvaluation::record((int) $validated['person'], $validated['month'], [
            'working_days' => $validated['working_days'] ?? null,
            'calls_per_day' => $validated['calls_per_day'] ?? null,
            'winning_quotations' => $validated['winning_quotations'] ?? null,
            'winning_rate' => $validated['winning_rate'] ?? null,
            'unattended_calls' => $validated['unattended_calls'] ?? null,
        ], $request->user());

        return redirect()
            ->route('admin.reports.procurement-evaluation', ['person' => $validated['person'], 'month' => $validated['month']])
            ->with('status', 'Saved — the evaluation and the Sourcing KPI report use the figures entered.');
    }

    /**
     * Gives a Sourcing member's Procurement Evaluation for a month its PE No.
     * by hand — with reports.evaluation-figures, since 2026-12-30 at the
     * user's request. Left blank, the form's own comes back
     * (ProcurementEvaluation::defaultNumber()). No two evaluations share one:
     * not another's given number, nor another's own.
     */
    public function updateProcurementEvaluationNumber(Request $request): RedirectResponse
    {
        abort_unless($request->user()->canEditEvaluationFigures(), 403, 'Your role can\'t change the evaluation\'s number.');

        [, $thisMonth] = $this->month($request);
        $request->merge(['number' => is_string($request->input('number')) ? trim($request->input('number')) : $request->input('number')]);

        $validated = $request->validateWithBag('evaluationNumber', [
            'person' => ['required', 'integer', Rule::in(PerformanceReports::people('Sourcing')->pluck('id'))],
            'month' => ['required', 'string', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/', function (string $attribute, mixed $value, Closure $fail) use ($thisMonth): void {
                if ($value > $thisMonth) {
                    $fail('Pick this month or an earlier one.');
                }
            }],
            'number' => ['nullable', 'string', 'max:'.ProcurementEvaluation::NUMBER_LENGTH, 'regex:/^[A-Za-z0-9][A-Za-z0-9\-\/_. ]*$/'],
        ], [
            'person.in' => 'Pick someone in Sourcing.',
            'month.regex' => 'Pick a month.',
            'number.max' => 'Keep the PE No. to '.ProcurementEvaluation::NUMBER_LENGTH.' characters.',
            'number.regex' => 'Use letters, numbers, spaces and - / _ . only.',
        ]);

        $person = (int) $validated['person'];
        $month = $validated['month'];
        $number = $validated['number'] ?? null;

        // The form's own number for this evaluation is the same as leaving it blank.
        if ($number !== null && strcasecmp($number, ProcurementEvaluation::defaultNumber($person, $month)) === 0) {
            $number = null;
        }

        if ($number !== null) {
            $isTaken = ProcurementEvaluation::query()
                ->where('number', $number)
                ->where(fn (Builder $other) => $other->where('user_id', '!=', $person)->orWhere('month', '!=', $month))
                ->exists();

            if ($isTaken) {
                return back()->withInput()->withErrors(['number' => 'Another evaluation has that PE No. already.'], 'evaluationNumber');
            }

            // This one's own was made blank above, so this pattern is another's own.
            if (preg_match('/^PE-\d{6}-\d{4}$/i', $number) === 1) {
                return back()->withInput()->withErrors(['number' => 'That\'s the PE No. the form gives another evaluation. Pick a different one.'], 'evaluationNumber');
            }
        }

        ProcurementEvaluation::recordNumber($person, $month, $number, $request->user());

        return redirect()
            ->route('admin.reports.procurement-evaluation', ['person' => $person, 'month' => $month])
            ->with('status', $number === null ? 'The evaluation has its own PE No. again.' : "Saved — the evaluation's PE No. is {$number}.");
    }

    /**
     * The Sourcing KPI workbook's rows (sourcingKpiExport()): codes, headings,
     * a row a person from row 3, and the total.
     *
     * @param  array{rows: Collection<int, array<string, mixed>>, total: array<string, mixed>}  $report
     * @return array<int, array<int, mixed>>
     */
    private function kpiSheet(array $report): array
    {
        $letters = collect(array_keys(self::KPI_COLUMNS))->mapWithKeys(fn (string $key, int $index) => [$key => chr(ord('B') + $index)]);
        $first = 3;
        $last = $first + $report['rows']->count() - 1;

        // A rate as Excel works it out: $of as a percentage of $whole, 0 when there's nothing to divide by.
        $rate = fn (string $of, string $whole, int $row, float $value) => [
            'formula' => "IF({$letters[$whole]}{$row}=0,0,ROUND({$letters[$of]}{$row}/{$letters[$whole]}{$row}*100,2))",
            'value' => $value,
        ];

        $cells = function (array $figures, int $row, ?string $name) use ($letters, $rate, $first, $last): array {
            $sum = fn (string $key) => $name === null && $last >= $first
                ? ['formula' => "SUM({$letters[$key]}{$first}:{$letters[$key]}{$last})", 'value' => $figures[$key]]
                : $figures[$key];

            return [
                $name ?? 'Total',
                $sum('days'),
                $sum('expected'),
                $sum('received'),
                $sum('completed'),
                $rate('completed', 'expected', $row, $figures['rateOfExpected']),
                $rate('completed', 'received', $row, $figures['rateOfReceived']),
                ['seconds' => $figures['average']],
                $sum('items'),
                $sum('rejected'),
                $sum('overdue'),
                $figures['callsPerDay'],
                $sum('won'),
                // A winning rate entered on the evaluation is written as it is, not worked out.
                in_array('winRate', $figures['entered'] ?? [], true) ? $figures['winRate'] : $rate('won', 'completed', $row, $figures['winRate']),
                $sum('unattendedCalls'),
            ];
        };

        return [
            ['', ...array_column(self::KPI_COLUMNS, 0)],
            ['Employee', ...array_column(self::KPI_COLUMNS, 1)],
            ...$report['rows']->values()->map(fn (array $row, int $index) => $cells($row, $first + $index, $row['user']->name))->all(),
            $cells($report['total'], $last + 1, null),
        ];
    }

    /**
     * The Marketing report (App\PerformanceReports::marketing()): for each
     * person in Business Development picked, the RFQs they created in the
     * range — this month so far by default, any length — and how many of
     * those are completed, still open or cancelled.
     */
    public function marketing(Request $request): View
    {
        $this->authorizeReports($request);

        $everyone = PerformanceReports::people('Business Development');
        [$from, $to] = $this->dayRange($request, capped: false, defaultFrom: CarbonImmutable::parse(Setting::today())->startOfMonth()->toDateString());
        $people = $this->chosen($request, $everyone);
        [$sort, $descending] = $this->sorting($request, ['name' => 'Name', 'rfqs' => 'RFQ count', 'completed' => 'Completed'], 'name');
        $report = (new PerformanceReports)->marketing($people, $from, $to, keepDeactivated: $people->count() < $everyone->count());

        // By name; or by a count, people with the same count by name.
        $rows = $report['rows']->sort(function (array $one, array $other) use ($sort, $descending): int {
            $byName = strcasecmp($one['user']->name, $other['user']->name);
            $byCount = match ($sort) {
                'rfqs' => $one['total'] <=> $other['total'],
                'completed' => $one['completed'] <=> $other['completed'],
                default => 0,
            };

            if ($sort === 'name') {
                return $descending ? -$byName : $byName;
            }

            return ($descending ? -$byCount : $byCount) ?: $byName;
        })->values();

        return view('admin.reports.performance.marketing', [
            'report' => ['rows' => $rows] + $report,
            'everyone' => $everyone,
            'chosen' => $people->pluck('id')->all(),
            'from' => $from,
            'to' => $to,
            'sort' => $sort,
            'descending' => $descending,
        ]);
    }

    /**
     * The most months ahead Business Development's expected RFQs can be set.
     */
    private const PRODUCTIVITY_MONTHS_AHEAD = 12;

    /**
     * Marketing · Productivity (App\PerformanceReports::marketingProductivity()):
     * for a month — this one by default, or up to a year ahead — each
     * Business Development person's expected RFQs against the RFQs they
     * closed in it. Since 2027-01-02, at the user's request. The expected
     * count is the person's usual one (BdExpectedRfqVersion, from their user
     * page) unless the month was given its own here (BdExpectedRfq,
     * updateMarketingProductivity(), with reports.bd-expected-rfqs). Someone
     * deactivated with neither a count nor an RFQ closed is left out.
     */
    public function marketingProductivity(Request $request): View
    {
        $this->authorizeReports($request);

        [$month, $thisMonth, $latest] = $this->productivityMonth((string) $request->query('month'));
        $people = PerformanceReports::people('Business Development');
        $ids = $people->pluck('id')->all();
        $figures = (new PerformanceReports)->marketingProductivity($people, [$month]);
        $monthOnly = BdExpectedRfq::lookup($ids, [$month]);
        $usual = BdExpectedRfqVersion::lookup($ids, [$month]);

        $rows = $people
            ->map(fn (User $person): array => [
                'user' => $person,
                'monthOnly' => $monthOnly[$person->id][$month] ?? null,
                'usual' => $usual[$person->id][$month] ?? null,
            ] + $figures[$person->id][$month])
            ->reject(fn (array $row) => $row['user']->isDeactivated() && $row['expected'] === null && $row['closed'] === 0)
            ->values();

        return view('admin.reports.performance.marketing_productivity', [
            'rows' => $rows,
            'total' => PerformanceReports::productivityTotal($rows->all()),
            'month' => $month,
            'thisMonth' => $thisMonth,
            'latest' => $latest,
            'canSet' => $request->user()->canSetBdExpectedRfqs(),
        ]);
    }

    /**
     * Gives Business Development people a count for one month alone
     * (BdExpectedRfq) from Marketing · Productivity — with
     * reports.bd-expected-rfqs. A blank, or the person's usual count, takes
     * the month's own away, so the usual count (BdExpectedRfqVersion) counts
     * again; only people in Business Development are saved, and a count that
     * didn't change isn't written again.
     */
    public function updateMarketingProductivity(Request $request): RedirectResponse
    {
        abort_unless($request->user()->canSetBdExpectedRfqs(), 403, 'Your role can\'t set Business Development\'s expected RFQs.');

        [, , $latest] = $this->productivityMonth('');

        $validated = $request->validateWithBag('productivity', [
            'month' => ['required', 'string', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/', function (string $attribute, mixed $value, Closure $fail) use ($latest): void {
                if ($value > $latest) {
                    $fail('Pick a month no more than a year ahead.');
                }
            }],
            'expected' => ['array'],
            'expected.*' => ['nullable', 'integer', 'min:0', 'max:'.BdExpectedRfq::MAX_EXPECTED],
        ], [
            'month.regex' => 'Pick a month.',
            'expected.*.integer' => 'Give a whole number.',
            'expected.*.min' => 'Give 0 or more.',
            'expected.*.max' => 'Give no more than '.number_format(BdExpectedRfq::MAX_EXPECTED).'.',
        ]);

        $month = $validated['month'];
        $given = $validated['expected'] ?? [];
        $people = PerformanceReports::people('Business Development')->filter(fn (User $person) => array_key_exists($person->id, $given));
        $usual = BdExpectedRfqVersion::lookup($people->pluck('id')->all(), [$month]);

        foreach ($people as $person) {
            $count = $given[$person->id] === null ? null : (int) $given[$person->id];
            BdExpectedRfq::put($person->id, $month, $count === $usual[$person->id][$month] ? null : $count, $request->user()->id);
        }

        return redirect()
            ->route('admin.reports.marketing-productivity', ['month' => $month])
            ->with('status', 'Expected RFQs for '.CarbonImmutable::parse($month.'-01')->format('F Y').' saved.');
    }

    /**
     * The month Marketing · Productivity shows: $asked ("Y-m") when it's no
     * more than PRODUCTIVITY_MONTHS_AHEAD from now, else this month — with
     * this month and the latest that can be picked.
     *
     * @return array{0: string, 1: string, 2: string}
     */
    private function productivityMonth(string $asked): array
    {
        $now = CarbonImmutable::now(Setting::timezone());
        $thisMonth = $now->format('Y-m');
        $latest = $now->startOfMonth()->addMonthsNoOverflow(self::PRODUCTIVITY_MONTHS_AHEAD)->format('Y-m');

        return [preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $asked) && $asked <= $latest ? $asked : $thisMonth, $thisMonth, $latest];
    }

    /**
     * The GM Rejections report (App\PerformanceReports::gmRejections()): the
     * RFQs the General Manager rejected back to GMs Operations in the range —
     * this month so far by default, any length — narrowed to whoever in GMs
     * Operations is picked. For the General Manager, Admin and HR
     * Executive (User::canViewGmRejections()), not everyone with the others.
     */
    public function gmRejections(Request $request): View
    {
        abort_unless($request->user()->canViewGmRejections(), 403, 'Your role can\'t see the GM rejections report.');

        $everyone = PerformanceReports::people('GMs Operations');
        $people = $this->chosen($request, $everyone);
        [$from, $to] = $this->dayRange($request, capped: false, defaultFrom: CarbonImmutable::parse(Setting::today())->startOfMonth()->toDateString());

        return view('admin.reports.performance.gm_rejections', [
            // Nobody picked is everyone's, whoever submitted them — someone who's left the role too.
            'report' => (new PerformanceReports)->gmRejections($request->user(), $from, $to, $people->count() < $everyone->count() ? $people->pluck('id')->all() : null),
            'everyone' => $everyone,
            'chosen' => $people->pluck('id')->all(),
            'from' => $from,
            'to' => $to,
            'operationsName' => Role::findBySlug('GMs Operations')->name ?? 'GMs Operations',
            'managerName' => Role::findBySlug('General Manager')->name ?? 'General Manager',
        ]);
    }

    /**
     * GMs Operations' idle time report (PerformanceReports::gmOperationsIdleTime()):
     * a day, a week, a month or any dates — this month so far by default —
     * by day, week or month (?by=), narrowed to whoever in GMs Operations is
     * picked; a single day also lists its stretches, worked and idle. For
     * Admin, the General Manager and HR Executive (User::canViewGmOperationsIdle()).
     */
    public function gmOperationsIdle(Request $request): View
    {
        abort_unless($request->user()->canViewGmOperationsIdle(), 403, 'Your role can\'t see the GMs Operations idle time report.');

        $everyone = PerformanceReports::people('GMs Operations');
        $people = $this->chosen($request, $everyone);
        [$from, $to] = $this->dayRange($request, capped: false, defaultFrom: CarbonImmutable::parse(Setting::today())->startOfMonth()->toDateString());
        $by = array_key_exists((string) $request->query('by'), PerformanceReports::IDLE_GROUPINGS) ? (string) $request->query('by') : 'day';

        return view('admin.reports.performance.gm_operations_idle', [
            'report' => (new PerformanceReports)->gmOperationsIdleTime($people, $from, $to, $by),
            'everyone' => $everyone,
            'chosen' => $people->pluck('id')->all(),
            'from' => $from,
            'to' => $to,
            'by' => $by,
            'operationsName' => Role::findBySlug('GMs Operations')->name ?? 'GMs Operations',
        ]);
    }

    /**
     * How one row's idle time on the idle time report is worked out — the
     * popup opened by clicking it (public/js/admin.js loads this into
     * #idleBreakdownModal): for one person in GMs Operations (?user) and
     * the row's dates (?from, ?to; at most IDLE_BREAKDOWN_DAYS, none after
     * today), a single day's working hours, stretches worked and idle in
     * order, and the RFQs that waited; or, for a week or a month, each day's
     * figures, a day opening its own. With ?show=waiting it's idle with
     * work waiting instead: when parts waited in working hours, less the
     * time they had a part started. With ?show=rfq&rfq=…&part=… it's that
     * part's "Idle while it waited" over the report's dates, however many
     * (PerformanceReports::gmOperationsWaitedPart()). ?back_from and ?back_to are the week
     * or month a day was opened from, for its Back button. A summary card
     * asks with ?people[] instead of ?user when it covers several people:
     * then it's each person's figures (_idle_team_breakdown), a person
     * opening their own, with ?back_people[] for their Back button.
     * Anything else is a 404, so the popup never shows a redirect.
     */
    public function gmOperationsIdleBreakdown(Request $request): View
    {
        abort_unless($request->user()->canViewGmOperationsIdle(), 403, 'Your role can\'t see the GMs Operations idle time report.');

        $isDate = fn (mixed $value) => is_string($value) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $pieces) === 1 && checkdate((int) $pieces[2], (int) $pieces[3], (int) $pieces[1]);
        $from = $request->query('from');
        $to = $request->query('to');
        $everyone = PerformanceReports::people('GMs Operations');
        $ids = fn (mixed $list) => collect(is_array($list) ? $list : [])->map(fn (mixed $id) => (int) $id)->filter()->unique()->all();
        $team = $request->has('user') ? collect() : $everyone->whereIn('id', $ids($request->query('people')))->values();
        $person = $request->has('user') ? $everyone->firstWhere('id', (int) $request->query('user')) : ($team->count() === 1 ? $team->first() : null);
        $show = in_array($request->query('show'), ['waiting', 'rfq'], true) ? $request->query('show') : 'idle';
        $operationsName = Role::findBySlug('GMs Operations')->name ?? 'GMs Operations';

        abort_unless(($person !== null || $team->count() > 1) && $isDate($from) && $isDate($to) && $from <= $to && $from <= Setting::today(), 404);
        abort_if($person === null && $show === 'rfq', 404);

        // One RFQ's wait: over the report's own dates, however many, since it only looks at the days it waited.
        if ($show === 'rfq') {
            $rfqId = filter_var($request->query('rfq'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $part = filter_var($request->query('part'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $wait = $rfqId !== false && $part !== false ? (new PerformanceReports)->gmOperationsWaitedPart($person, $from, min($to, Setting::today()), $rfqId, $part) : null;

            abort_if($wait === null, 404);

            return view('admin.reports.performance._idle_breakdown', [
                'person' => $person,
                'from' => $from,
                'to' => min($to, Setting::today()),
                'days' => collect(),
                'total' => [],
                'waited' => collect(),
                'back' => null,
                'backPeople' => null,
                'show' => 'rfq',
                'wait' => $wait,
                'operationsName' => $operationsName,
            ]);
        }

        abort_if(CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to)) >= self::IDLE_BREAKDOWN_DAYS, 404);

        // Several people: each one's figures, a person opening their own.
        if ($person === null) {
            $report = (new PerformanceReports)->gmOperationsIdleTime($team, $from, $to);

            return view('admin.reports.performance._idle_team_breakdown', [
                'from' => $from,
                'to' => min($to, Setting::today()),
                'rows' => $report['people'],
                'total' => $report['total'],
                'show' => $show,
                'operationsName' => $operationsName,
            ]);
        }

        $back = $isDate($request->query('back_from')) && $isDate($request->query('back_to')) && $request->query('back_from') < $request->query('back_to')
            ? ['from' => $request->query('back_from'), 'to' => $request->query('back_to')]
            : null;
        $backPeople = $everyone->whereIn('id', $ids($request->query('back_people')))->pluck('id')->values()->all();
        $report = (new PerformanceReports)->gmOperationsIdleTime(collect([$person]), $from, $to);

        return view('admin.reports.performance._idle_breakdown', [
            'person' => $person,
            'from' => $from,
            'to' => min($to, Setting::today()),
            'days' => $report['days']->get($person->id, collect()),
            'total' => $report['total'],
            'waited' => $report['waited'],
            'back' => $back,
            'backPeople' => count($backPeople) > 1 ? $backPeople : null,
            'show' => $show,
            'operationsName' => $operationsName,
        ]);
    }

    /**
     * The RFQ tracking sheet: every RFQ, by when it came in, with who in
     * Sourcing finalized it and whether it's open or closed — filtered by
     * date, RFQ number, WC number, priority, Sourcing member, status, and
     * whether Sourcing has finalized it (TRACKING_FINALIZED): not yet — a
     * part not cancelled still to finalize, or none assigned — or every part
     * still going finalized. With a Sourcing member, it's their parts that
     * are asked about.
     */
    public function rfqTracking(Request $request): View
    {
        $this->authorizeReports($request);

        $zone = Setting::timezone();
        $isDate = fn (mixed $value) => is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1;
        $filters = [
            'from' => $isDate($request->query('from')) ? $request->query('from') : null,
            'to' => $isDate($request->query('to')) ? $request->query('to') : null,
            'rfq' => $request->string('rfq')->trim()->toString(),
            'wc' => $request->string('wc')->trim()->toString(),
            'priority' => array_values(array_intersect((array) $request->query('priority', []), Rfq::PRIORITIES)),
            'person' => $request->integer('person') ?: null,
            'status' => in_array($request->query('status'), ['open', 'closed'], true) ? $request->query('status') : 'all',
            'finalized' => array_key_exists((string) $request->query('finalized'), self::TRACKING_FINALIZED) ? (string) $request->query('finalized') : 'all',
        ];

        // Finalized by Sourcing or not, as All RFQs asks it too — the chosen member's parts, if one is.
        $notFinalized = fn (Builder $query) => $query->notFinalizedBySourcing($filters['person']);
        $finalized = fn (Builder $query) => $query->finalizedBySourcing($filters['person']);
        [$sort, $descending] = $this->sorting($request, self::TRACKING_SORTS, 'date', true);

        $query = Rfq::query()
            ->visibleTo($request->user())
            ->when($filters['from'], fn (Builder $query, string $from) => $query->where('rfqs.created_at', '>=', CarbonImmutable::parse($from, $zone)->startOfDay()->setTimezone(config('app.timezone'))))
            ->when($filters['to'], fn (Builder $query, string $to) => $query->where('rfqs.created_at', '<=', CarbonImmutable::parse($to, $zone)->endOfDay()->setTimezone(config('app.timezone'))))
            ->when($filters['rfq'] !== '', fn (Builder $query) => $query->where('rfqs.rfq_number', 'like', "%{$filters['rfq']}%"))
            ->when($filters['wc'] !== '', fn (Builder $query) => $query->where('rfqs.wc_number', 'like', "%{$filters['wc']}%"))
            ->when($filters['priority'] !== [], fn (Builder $query) => $query->whereIn('rfqs.priority_level', $filters['priority']))
            ->when($filters['person'], fn (Builder $query, int $person) => $query->whereHas('assignees', fn (Builder $parts) => $parts
                ->where(fn (Builder $held) => $held->where('rfq_user.user_id', $person)->orWhere('rfq_user.finalized_by', $person))))
            ->when($filters['status'] === 'closed', fn (Builder $query) => $query->where('rfqs.status', 'Completed'))
            ->when($filters['status'] === 'open', fn (Builder $query) => $query->where('rfqs.status', '!=', 'Completed'))
            ->when($filters['finalized'] === 'not_finalized', $notFinalized)
            ->when($filters['finalized'] === 'finalized', $finalized);

        $summary = [
            'rfqs' => (clone $query)->count(),
            'closed' => (clone $query)->where('rfqs.status', 'Completed')->count(),
            'not_finalized' => (clone $query)->tap($notFinalized)->count(),
            'items' => (int) (clone $query)->sum('rfqs.number_of_items'),
        ];

        $direction = $descending ? 'desc' : 'asc';
        match ($sort) {
            'rfq' => $query->orderBy('rfqs.rfq_number', $direction),
            'wc' => $query->orderBy('rfqs.wc_number', $direction),
            'priority' => $query->orderByRaw(Rfq::priorityOrderSql('rfqs.priority_level').' '.$direction),
            default => $query->orderBy('rfqs.created_at', $direction),
        };

        $rfqs = $query->orderBy('rfqs.id', $direction)->with('assignees')->paginate(self::PER_PAGE)->withQueryString();
        $finalizers = User::query()
            ->whereIn('id', $rfqs->getCollection()->flatMap(fn (Rfq $rfq) => $rfq->assignees
                ->filter(fn ($assignee) => $assignee->pivot->finalized_at !== null)
                ->map(fn ($assignee) => $assignee->pivot->finalized_by ?? $assignee->id))->unique())
            ->pluck('name', 'id');

        return view('admin.reports.performance.rfq_tracking', [
            'rfqs' => $rfqs,
            'finalizers' => $finalizers,
            'waitingOnCustomer' => (new PerformanceReports)->waitingOnCustomer($rfqs->getCollection()->pluck('id')->all()),
            'summary' => $summary,
            'filters' => $filters,
            'sourcing' => PerformanceReports::people('Sourcing'),
            'sort' => $sort,
            'descending' => $descending,
        ]);
    }

    /**
     * Only Admin, Senior Operations and HR Executive see these reports
     * (User::canViewPerformanceReports()).
     */
    private function authorizeReports(Request $request): void
    {
        abort_unless($request->user()->canViewPerformanceReports(), 403, 'Your role can\'t see the performance reports.');
    }

    /**
     * The days a report covers: from and to ("Y-m-d") as asked — from today,
     * or $defaultFrom, to today by default — to no later than today; and, if
     * $capped and more than PerformanceReports::MAX_DAYS were asked for, the
     * last that many, with whether it was cut short.
     *
     * @return array{0: string, 1: string, 2: bool}
     */
    private function dayRange(Request $request, bool $capped = true, ?string $defaultFrom = null): array
    {
        $today = Setting::today();
        $isDate = fn (mixed $value) => is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1;

        $to = $isDate($request->query('to')) ? min($request->query('to'), $today) : $today;
        $from = $isDate($request->query('from')) ? min($request->query('from'), $to) : min($defaultFrom ?? $to, $to);
        $earliest = CarbonImmutable::parse($to)->subDays(PerformanceReports::MAX_DAYS - 1)->toDateString();

        return $capped && $from < $earliest ? [$earliest, $to, true] : [$from, $to, false];
    }

    /**
     * The month a monthly report covers ("Y-m"), as asked — this month by
     * default, and never a later one — with this month.
     *
     * @return array{0: string, 1: string}
     */
    private function month(Request $request): array
    {
        $thisMonth = CarbonImmutable::now(Setting::timezone())->format('Y-m');
        $asked = (string) $request->query('month');

        return [preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $asked) && $asked <= $thisMonth ? $asked : $thisMonth, $thisMonth];
    }

    /**
     * Of $everyone, the people picked (people[]) — everyone when nobody is.
     *
     * @param  Collection<int, User>  $everyone
     * @return Collection<int, User>
     */
    private function chosen(Request $request, Collection $everyone): Collection
    {
        $ids = collect((array) $request->query('people', []))->map(fn (mixed $id) => (int) $id)->filter()->all();
        $picked = $everyone->whereIn('id', $ids)->values();

        return $picked->isEmpty() ? $everyone : $picked;
    }

    /**
     * The order asked for (sort, one of $sorts' keys; dir asc or desc), or
     * $default — descending by default if $descendingByDefault.
     *
     * @param  array<string, string>  $sorts
     * @return array{0: string, 1: bool}
     */
    private function sorting(Request $request, array $sorts, string $default, bool $descendingByDefault = false): array
    {
        $sort = array_key_exists((string) $request->query('sort'), $sorts) ? $request->query('sort') : $default;
        $direction = $request->query('dir');

        return [$sort, in_array($direction, ['asc', 'desc'], true) ? $direction === 'desc' : $descendingByDefault];
    }
}
