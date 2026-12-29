<?php

namespace App\Notifications;

use App\Models\RfqRequest;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

/**
 * HBDs Operations (or Admin) answered a Sourcing member's request for more
 * RFQs (Admin\RfqRequestController::respond()): approved, for how many, or
 * declined, with their message. Sent to the member who asked. Kept in the
 * database: it's in their bell, pops up, and opens their RFQ Requests page.
 */
class RfqRequestAnswered extends Notification
{
    use Queueable;

    public function __construct(public RfqRequest $request) {}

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
     * @return array{rfq_request_id: int, status: string, approved_count: int|null, responded_by: int|null, message: string, url: string, icon: string, note: string}
     */
    public function toArray(object $notifiable): array
    {
        $request = $this->request;
        $by = $request->respondedBy?->name ?? 'HBDs Operations';
        $asked = trans_choice('1 more RFQ|:count more RFQs', $request->rfq_count, ['count' => $request->rfq_count]);
        $answer = $request->response !== null ? ' — '.Str::limit($request->response, 120) : '';

        return [
            'rfq_request_id' => $request->id,
            'status' => $request->status,
            'approved_count' => $request->approved_count,
            'responded_by' => $request->responded_by,
            'message' => $request->status === RfqRequest::APPROVED
                ? "{$by} approved your request for {$asked}: ".trans_choice('1 RFQ will be assigned to you|:count RFQs will be assigned to you', (int) $request->approved_count, ['count' => $request->approved_count]).$answer
                : "{$by} declined your request for {$asked}".$answer,
            'url' => route('admin.rfq-requests.index').'#rfq-request-'.$request->id,
            'icon' => $request->status === RfqRequest::APPROVED ? 'bi-check2-circle' : 'bi-x-circle',
            'note' => 'Your request for more RFQs',
        ];
    }
}
