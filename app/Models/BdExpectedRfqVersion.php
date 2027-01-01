<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\BdExpectedRfqVersionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A Business Development person's usual expected RFQs a month, from
 * starts_month ("Y-m") on until the next version — since 2027-01-02, at the
 * user's request. Set on the Add/Edit user form or their user page
 * (Admin\UserController), by whoever has reports.bd-expected-rfqs. A change
 * counts from this month on, so past months keep the count they had; null
 * is "none from then on". A single month can still be given a count of its
 * own on Reports → Marketing · Productivity (BdExpectedRfq), which wins over
 * this for that month (PerformanceReports::marketingProductivity()).
 */
class BdExpectedRfqVersion extends Model
{
    /** @use HasFactory<BdExpectedRfqVersionFactory> */
    use HasFactory;

    protected $fillable = [
        'user_id',
        'expected_rfqs',
        'starts_month',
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
     * This month, "Y-m", in Setting::timezone().
     */
    public static function thisMonth(): string
    {
        return CarbonImmutable::now(Setting::timezone())->format('Y-m');
    }

    /**
     * Sets $userId's usual count from this month on — changing this month's
     * version in place if there's one. Nothing is written when it's already
     * the count in effect, nor for a first "none".
     */
    public static function setFor(int $userId, ?int $expected, ?int $setBy): void
    {
        $month = self::thisMonth();

        if (self::lookup([$userId], [$month])[$userId][$month] === $expected) {
            return;
        }

        static::query()->updateOrCreate(
            ['user_id' => $userId, 'starts_month' => $month],
            ['expected_rfqs' => $expected, 'set_by' => $setBy],
        );
    }

    /**
     * The usual count in effect for each of $userIds in each of $months —
     * the latest version starting that month or before; null with none.
     *
     * @param  array<int, int>  $userIds
     * @param  array<int, string>  $months
     * @return array<int, array<string, ?int>>
     */
    public static function lookup(array $userIds, array $months): array
    {
        $versions = $months === [] ? collect() : static::query()
            ->whereIn('user_id', $userIds)
            ->where('starts_month', '<=', max($months))
            ->orderBy('starts_month')
            ->get(['user_id', 'starts_month', 'expected_rfqs'])
            ->groupBy('user_id');

        $counts = [];

        foreach ($userIds as $userId) {
            foreach ($months as $month) {
                $counts[$userId][$month] = $versions->get($userId, collect())
                    ->last(fn (self $version) => $version->starts_month <= $month)
                    ?->expected_rfqs;
            }
        }

        return $counts;
    }

    /**
     * Each of $userIds' usual count this month; null with none.
     *
     * @param  array<int, int>  $userIds
     * @return array<int, ?int>
     */
    public static function currentFor(array $userIds): array
    {
        $month = self::thisMonth();

        return array_map(fn (array $months) => $months[$month], self::lookup($userIds, [$month]));
    }
}
