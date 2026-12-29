<?php

namespace App\Notifications;

use App\Models\RfqRequest;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

/**
 * A Sourcing member asked for more RFQs (Admin\RfqRequestController::store()).
 * Sent to the roles it's switched on for on Settings → Notifications
 * (Setting::alertRoles()) — HBDs Operations, with its trainees
 * (RECIPIENT_ROLES), to begin with — who can answer it. Kept in the database:
 * it's in their bell, and opens the RFQ Requests page.
 */
class RfqRequestSubmitted extends Notification
{
    use Queueable;

    /**
     * Its key on Settings → Notifications (Setting::ROLE_ALERTS).
     */
    public const ALERT = 'rfq_request_submitted';

    /**
     * Who's told until an Admin changes it on Settings → Notifications.
     */
    public const RECIPIENT_ROLES = ['HBDs Operations'];

    public function __construct(public RfqRequest $request) {}

    /**
     * The active people holding a role it's switched on for
     * (User::scopeReceivingAlert()) who can answer it — never the one who
     * asked.
     *
     * @return Collection<int, User>
     */
    public static function recipients(User $askedBy): Collection
    {
        return User::query()->receivingAlert(self::ALERT)->whereKeyNot($askedBy->id)->get()
            ->filter(fn (User $user) => $user->canAnswerRfqRequests())
            ->values();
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
     * @return array{rfq_request_id: int, asked_by: int, rfq_count: int, message: string, url: string, icon: string, note: string}
     */
    public function toArray(object $notifiable): array
    {
        $reason = $this->request->reason !== null ? ': '.Str::limit($this->request->reason, 120) : '';

        return [
            'rfq_request_id' => $this->request->id,
            'asked_by' => $this->request->user_id,
            'rfq_count' => $this->request->rfq_count,
            'message' => "{$this->request->user->name} asked for ".trans_choice('1 more RFQ|:count more RFQs', $this->request->rfq_count, ['count' => $this->request->rfq_count]).$reason,
            'url' => route('admin.rfq-requests.index').'#rfq-request-'.$this->request->id,
            'icon' => 'bi-inbox',
            'note' => 'Request for more RFQs',
        ];
    }
}
