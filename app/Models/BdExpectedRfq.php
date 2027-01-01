<?php

namespace App\Models;

use Database\Factories\BdExpectedRfqFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A single month's ("Y-m") expected RFQs for a Business Development person,
 * in place of their usual count (BdExpectedRfqVersion) for that month only —
 * since 2027-01-02, at the user's request. Set on Reports → Marketing ·
 * Productivity (Admin\PerformanceReportController::
 * updateMarketingProductivity()), by whoever has reports.bd-expected-rfqs;
 * App\PerformanceReports::marketingProductivity() sets the month's count
 * against the RFQs they closed. No row is "use the usual count".
 */
class BdExpectedRfq extends Model
{
    /** @use HasFactory<BdExpectedRfqFactory> */
    use HasFactory;

    /**
     * The largest count a month can be given.
     */
    public const MAX_EXPECTED = 9999;

    protected $fillable = [
        'user_id',
        'month',
        'expected_rfqs',
        'set_by',
    ];

    protected function casts(): array
    {
        return [
            'expected_rfqs' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function setBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'set_by');
    }

    /**
     * Sets $userId's count for $month alone — null takes it away, back to
     * their usual count. Nothing is written when the count is already that,
     * so saving the report's form unchanged doesn't move live pages.
     */
    public static function put(int $userId, string $month, ?int $expected, ?int $setBy): void
    {
        $current = static::query()->where('user_id', $userId)->where('month', $month)->first();

        if ($expected === null) {
            $current?->delete();

            return;
        }

        if ($current?->expected_rfqs === $expected) {
            return;
        }

        static::query()->updateOrCreate(
            ['user_id' => $userId, 'month' => $month],
            ['expected_rfqs' => $expected, 'set_by' => $setBy],
        );
    }

    /**
     * The counts set for $userIds in $months, by user id then month; a month
     * with none set isn't there.
     *
     * @param  array<int, int>  $userIds
     * @param  array<int, string>  $months
     * @return array<int, array<string, int>>
     */
    public static function lookup(array $userIds, array $months): array
    {
        $counts = [];

        static::query()
            ->whereIn('user_id', $userIds)
            ->whereIn('month', $months)
            ->get(['user_id', 'month', 'expected_rfqs'])
            ->each(function (self $row) use (&$counts): void {
                $counts[$row->user_id][$row->month] = $row->expected_rfqs;
            });

        return $counts;
    }
}
