<?php

namespace App\Models;

use Database\Factories\RfqRequestFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A Sourcing member's request for more RFQs, when they haven't enough, and
 * HBDs Operations' answer — since 2026-12-29, at the user's request
 * (Admin\RfqRequestController). They ask for a number of RFQs, saying why if
 * they like; how many parts they still had to work on is kept with it
 * (pending_when_asked). It's answered once: approved (for approved_count
 * RFQs) or declined, with a message, and the member is told
 * (RfqRequestAnswered). Until then they can withdraw it, and they have one
 * waiting at a time.
 *
 * Approving doesn't assign anything: HBDs Operations assign the RFQs as
 * they always do.
 */
class RfqRequest extends Model
{
    /** @use HasFactory<RfqRequestFactory> */
    use HasFactory;

    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const DECLINED = 'declined';

    public const WITHDRAWN = 'withdrawn';

    /**
     * Each status as the pages show it, and its badge.
     *
     * @var array<string, array{label: string, badge: string}>
     */
    public const STATUSES = [
        self::PENDING => ['label' => 'Waiting for an answer', 'badge' => 'badge-soft-warning'],
        self::APPROVED => ['label' => 'Approved', 'badge' => 'badge-soft-success'],
        self::DECLINED => ['label' => 'Declined', 'badge' => 'badge-soft-danger'],
        self::WITHDRAWN => ['label' => 'Withdrawn', 'badge' => 'badge-soft-secondary'],
    ];

    /**
     * The most RFQs one request asks for, or an answer approves.
     */
    public const MAX_RFQS = 50;

    /**
     * The longest reason, or answer, in characters.
     */
    public const MAX_TEXT = 1000;

    protected $fillable = [
        'user_id',
        'rfq_count',
        'reason',
        'pending_when_asked',
        'status',
        'approved_count',
        'response',
        'responded_by',
        'responded_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'rfq_count' => 'integer',
            'pending_when_asked' => 'integer',
            'approved_count' => 'integer',
            'responded_at' => 'datetime',
        ];
    }

    /**
     * Who asked.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Who answered.
     *
     * @return BelongsTo<User, $this>
     */
    public function respondedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responded_by');
    }

    /**
     * The requests still waiting for an answer.
     *
     * @param  Builder<RfqRequest>  $query
     */
    public function scopeWaiting(Builder $query): void
    {
        $query->where('status', self::PENDING);
    }

    /**
     * How many requests are waiting for an answer — the count on the
     * sidebar's RFQ Requests link for those who answer them.
     */
    public static function waitingCount(): int
    {
        return self::query()->waiting()->count();
    }

    /**
     * $user's request still waiting for an answer, if they have one.
     */
    public static function waitingFrom(User $user): ?self
    {
        return self::query()->waiting()->where('user_id', $user->id)->latest('id')->first();
    }

    public function isWaiting(): bool
    {
        return $this->status === self::PENDING;
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status]['label'] ?? ucfirst($this->status);
    }

    public function statusBadgeClass(): string
    {
        return self::STATUSES[$this->status]['badge'] ?? 'badge-soft-secondary';
    }
}
