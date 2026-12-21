<?php

namespace App\Notifications;

use App\Models\Rfq;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

/**
 * Data Entry paused a part they'd started (Rfq::pauseDataEntryPart()), saying
 * why and, if any, the document it's waiting on. Sent from
 * RfqController::pauseDataEntry() to the roles it's switched on for on
 * Settings → Notifications (Setting::alertRoles()) — Senior Operations and
 * the General Manager (RECIPIENT_ROLES) to begin with. Kept in the database: it's in their bell,
 * and opens the RFQ.
 */
class DataEntryPaused extends Notification
{
    use Queueable;

    /**
     * How it reads on the RFQ's timeline (Rfq::sentAlerts()), and its tone.
     */
    public const TIMELINE_TITLE = 'Data Entry paused — alert sent';

    public const TIMELINE_TONE = 'info';

    /**
     * Its key on Settings → Notifications (Setting::ROLE_ALERTS).
     */
    public const ALERT = 'data_entry_paused';

    /**
     * Who's told of a pause until an Admin changes it on Settings →
     * Notifications.
     */
    public const RECIPIENT_ROLES = ['HBDs Operations', 'General Manager'];

    public function __construct(
        public Rfq $rfq,
        public int $part,
        public User $pausedBy,
        public string $reason,
        public ?string $reference = null,
    ) {}

    /**
     * The active people holding a role it's switched on for
     * (User::scopeReceivingAlert()).
     *
     * @return Collection<int, User>
     */
    public static function recipients(): Collection
    {
        return User::query()->receivingAlert(self::ALERT)->get();
    }

    /**
     * Get the notification's delivery channels.
     *
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /**
     * Get the array representation of the notification.
     *
     * @return array{rfq_id: int, part: int, paused_by: int, reason: string, reference: string|null, message: string, url: string, icon: string, note: string}
     */
    public function toArray(object $notifiable): array
    {
        $reference = $this->reference !== null ? " (Ref {$this->reference})" : '';

        return [
            'rfq_id' => $this->rfq->id,
            'part' => $this->part,
            'paused_by' => $this->pausedBy->id,
            'reason' => $this->reason,
            'reference' => $this->reference,
            'message' => "{$this->pausedBy->name} paused {$this->rfq->partNumberLabel($this->part)}: ".Str::limit($this->reason, 120).$reference." — {$this->rfq->subject}",
            'url' => route('admin.rfqs.show', $this->rfq),
            'icon' => 'bi-pause-circle',
            'note' => 'Data Entry paused',
        ];
    }
}
