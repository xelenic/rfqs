<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Rfq;
use App\Models\Setting;
use App\Models\User;
use App\PerformanceReports;
use App\Spreadsheet;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * A Sourcing member's Daily RFQ Report, since 2026-12-29 at the user's
 * request: for each day they pick (today by default), the RFQs they
 * received, completed, let go overdue and had rejected back — their own,
 * from App\PerformanceReports::sourcingDayReport() — on the page or as an
 * Excel workbook.
 */
class SourcingReportController extends Controller
{
    /**
     * The figures, in order: key => [the column's heading, its total's
     * label, how it's counted].
     *
     * @var array<string, array{0: string, 1: string, 2: string}>
     */
    public const FIGURES = [
        'received' => ['RFQs received', 'Received', 'Reached you: when you first started on a part, or when it was given to you.'],
        'completed' => ['RFQs completed', 'Completed', 'You finalized a part of it. A part sent back to you since counts again when you finalize it again.'],
        'overdue' => ['Overdue RFQs', 'Overdue', 'Your Sourcing time on a part went over its target. Counted the day you finished it, or today while it\'s still with you.'],
        'rejected' => ['Rejected RFQs', 'Rejected', 'A reviewer rejected a part back to you (not a Return for changes).'],
    ];

    public function index(Request $request): View
    {
        $user = $this->member($request);
        [$from, $to, $clamped] = $this->dayRange($request);
        $report = (new PerformanceReports)->sourcingDayReport($user, $from, $to);

        return view('admin.sourcing_report.index', [
            'report' => $report,
            'numbers' => $this->rfqNumbers($report),
            'from' => $from,
            'to' => $to,
            'clamped' => $clamped,
        ]);
    }

    /**
     * The same report as an Excel workbook: a heading row with whose it is
     * and the dates, the columns, a row a day, and the total — each figure's
     * RFQ numbers beside the counts.
     */
    public function export(Request $request): BinaryFileResponse
    {
        $user = $this->member($request);
        [$from, $to] = $this->dayRange($request);
        $report = (new PerformanceReports)->sourcingDayReport($user, $from, $to);
        $numbers = $this->rfqNumbers($report);
        $listed = fn (Collection $ids) => $ids->map(fn (int $id) => $numbers[$id] ?? null)->filter()->implode(', ');
        $line = fn (string $label, array $figures) => [
            $label,
            ...array_map(fn (string $key) => $figures[$key], array_keys(self::FIGURES)),
            ...array_map(fn (string $key) => $listed($figures['ids'][$key]), array_keys(self::FIGURES)),
        ];
        $dates = $from === $to ? $this->dayLabel($from) : $this->dayLabel($from).' to '.$this->dayLabel($to);

        $rows = [
            ["Daily RFQ Report · {$user->name} · {$dates}"],
            ['Date', ...array_column(self::FIGURES, 0), ...array_map(fn (string $heading) => "{$heading} (RFQ numbers)", array_column(self::FIGURES, 0))],
            ...$report['days']->map(fn (array $day) => $line($this->dayLabel($day['date']), $day))->all(),
            $line('Total', $report['total']),
        ];

        return response()->download(
            Spreadsheet::xlsx($rows, 'Daily RFQ Report', [16, 14, 14, 14, 14, 36, 36, 36, 36], boldRows: [0, 1, count($rows) - 1]),
            'daily-rfq-report-'.Str::slug($user->name)."-{$from}-to-{$to}.xlsx",
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
        )->deleteFileAfterSend();
    }

    /**
     * The signed-in Sourcing member — the report is only ever their own.
     */
    private function member(Request $request): User
    {
        abort_unless($request->user()->hasRole('Sourcing'), 403, 'Only someone in Sourcing has a Daily RFQ Report of their own.');

        return $request->user();
    }

    /**
     * The days asked for ("Y-m-d"): today by default, never later than
     * today, and — if more than PerformanceReports::MAX_DAYS were asked
     * for — the last that many, with whether it was cut short.
     *
     * @return array{0: string, 1: string, 2: bool}
     */
    private function dayRange(Request $request): array
    {
        $today = Setting::today();
        $isDate = fn (mixed $value) => is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1;

        $to = $isDate($request->query('to')) ? min($request->query('to'), $today) : $today;
        $from = $isDate($request->query('from')) ? min($request->query('from'), $to) : $to;
        $earliest = CarbonImmutable::parse($to)->subDays(PerformanceReports::MAX_DAYS - 1)->toDateString();

        return $from < $earliest ? [$earliest, $to, true] : [$from, $to, false];
    }

    /**
     * Every RFQ in the report, id => its number.
     *
     * @param  array{total: array{ids: array<string, Collection<int, int>>}}  $report
     * @return array<int, string>
     */
    private function rfqNumbers(array $report): array
    {
        $ids = collect($report['total']['ids'])->flatten()->unique()->values();

        return $ids->isEmpty() ? [] : Rfq::query()->whereKey($ids)->pluck('rfq_number', 'id')->all();
    }

    private function dayLabel(string $day): string
    {
        return CarbonImmutable::parse($day)->format('d-m-Y');
    }
}
