<?php

namespace App\Models;

use Database\Factories\ProcurementEvaluationFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The figures of a Sourcing member's month ("Y-m") that the business enters
 * by hand on their Procurement Evaluation — the form asks for access to
 * enter items a, g, h, i and k (2026-12-24). Each one given takes the place
 * of the system's own on the evaluation and the Sourcing KPI report
 * (App\PerformanceReports::sourcingKpi()); one left blank (null) keeps the
 * system's. Entered with reports.evaluation-figures.
 *
 * month stays a plain "Y-m" string, compared as one.
 */
class ProcurementEvaluation extends Model
{
    /** @use HasFactory<ProcurementEvaluationFactory> */
    use HasFactory;

    /**
     * The figures entered by hand: column => [the form's letter, the KPI
     * report's key for it, what it is].
     *
     * @var array<string, array{0: string, 1: string, 2: string}>
     */
    public const FIGURES = [
        'working_days' => ['a', 'days', 'Number of working days for the month'],
        'calls_per_day' => ['g', 'callsPerDay', 'Average of successful calls made per day'],
        'winning_quotations' => ['h', 'won', 'Total winning quotations'],
        'winning_rate' => ['i', 'winRate', 'Quotation Winning Rate %'],
        'unattended_calls' => ['k', 'unattendedCalls', 'Unattended calls from suppliers'],
    ];

    /**
     * The form's items, a to o, as the business's Procurement Evaluation
     * Report names them: letter => criterion.
     *
     * @var array<string, string>
     */
    public const ITEMS = [
        'a' => 'Number of working days for the month',
        'b' => 'Expected RFQ to be completed',
        'c' => 'Total RFQ received',
        'd' => 'Total quotations completed',
        'e' => 'RFQ Completed Rate (Based on (b))',
        'f' => 'RFQ Completed Rate (Based on (c))',
        'g' => 'Average of successful calls made per day',
        'h' => 'Total winning quotations',
        'i' => 'Quotation Winning Rate',
        'j' => 'Average RFQ completion Time (Hours)',
        'k' => 'Unattended calls from suppliers',
        'l' => 'Total No of Item for Month',
        'm' => 'Total No of Rejected RFQs',
        'n' => 'Total No of Overdue RFQs',
        'o' => 'Target Exceeded RFQs',
    ];

    /**
     * The longest PE No. that can be given.
     */
    public const NUMBER_LENGTH = 40;

    protected $fillable = [
        'user_id',
        'month',
        'number',
        'working_days',
        'calls_per_day',
        'winning_quotations',
        'winning_rate',
        'unattended_calls',
        'updated_by',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'working_days' => 'integer',
            'calls_per_day' => 'float',
            'winning_quotations' => 'integer',
            'winning_rate' => 'float',
            'unattended_calls' => 'integer',
        ];
    }

    /**
     * Sets $userId's figures for $month, as $by. A month left with nothing
     * but blanks — no figure, no PE No. — isn't kept.
     *
     * @param  array<string, int|float|null>  $figures  FIGURES' columns
     */
    public static function record(int $userId, string $month, array $figures, User $by): void
    {
        static::keep(static::query()->firstOrNew(['user_id' => $userId, 'month' => $month])
            ->fill(array_intersect_key($figures, self::FIGURES)), $by);
    }

    /**
     * Gives $userId's evaluation for $month the PE No. $number, as $by — or,
     * with null, the form's own back (defaultNumber()).
     */
    public static function recordNumber(int $userId, string $month, ?string $number, User $by): void
    {
        static::keep(static::query()->firstOrNew(['user_id' => $userId, 'month' => $month])->fill(['number' => $number]), $by);
    }

    /**
     * The PE No. the form gives $userId's evaluation for $month ("Y-m") when
     * none was given by hand: PE-YYYYMM-person, the person's id to four places.
     */
    public static function defaultNumber(int $userId, string $month): string
    {
        return 'PE-'.str_replace('-', '', $month).'-'.str_pad((string) $userId, 4, '0', STR_PAD_LEFT);
    }

    /**
     * Saves $row as $by, or lets it go when nothing's left in it.
     */
    private static function keep(self $row, User $by): void
    {
        if ($row->hasFigures() || $row->number !== null) {
            $row->updated_by = $by->id;
            $row->save();
        } elseif ($row->exists) {
            $row->delete();
        }
    }

    /**
     * Whether any figure has been entered.
     */
    public function hasFigures(): bool
    {
        return collect(array_keys(self::FIGURES))->contains(fn (string $column) => $this->{$column} !== null);
    }

    /**
     * The figures entered, by the KPI report's key (FIGURES) — the blanks
     * left out.
     *
     * @return array<string, int|float>
     */
    public function entered(): array
    {
        return collect(self::FIGURES)
            ->mapWithKeys(fn (array $figure, string $column) => [$figure[1] => $this->{$column}])
            ->reject(fn (int|float|null $value) => $value === null)
            ->all();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
