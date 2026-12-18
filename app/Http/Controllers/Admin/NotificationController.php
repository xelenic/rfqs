<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\MessageGroup;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The alerts in the top bar's bell (layouts/_notification_bell.blade.php) —
 * the signed-in user's own database notifications, such as
 * App\Notifications\DataEntryIdle; the private messages listed with them
 * open on their conversation (MessageController). Nobody opens anyone
 * else's.
 */
class NotificationController extends Controller
{
    /**
     * How many lines the full list shows at first, and how many more each
     * Show more adds.
     */
    public const PAGE_STEP = 50;

    /**
     * The most lines the full list shows.
     */
    public const MOST = 1000;

    /**
     * Everything in their bell, on a page of its own — the bell's Show more:
     * the same lines, newest first (User::bellItems()), PAGE_STEP more each
     * time (?show=), up to MOST. Reads nothing (a GET under live updates must
     * not write): each line opens on what it's about.
     */
    public function index(Request $request): View
    {
        $shown = min(self::MOST, max(self::PAGE_STEP, (int) ceil($request->integer('show', self::PAGE_STEP) / self::PAGE_STEP) * self::PAGE_STEP));
        ['items' => $items, 'unread' => $unread] = $request->user()->bellItems($shown + 1);

        return view('admin.notifications.index', [
            'items' => $items->take($shown),
            'unread' => $unread,
            'hasMore' => $items->count() > $shown,
            'next' => min(self::MOST, $shown + self::PAGE_STEP),
        ]);
    }

    /**
     * Opens an alert: read now, and on to what it's about — where it says
     * (a part given to them in Data Entry: their list), or the idle Data
     * Entry person's conversation in Messages, to nudge them.
     */
    public function open(Request $request, string $notification): RedirectResponse
    {
        $alert = $request->user()->notifications()->findOrFail($notification);

        if ($alert->read_at === null) {
            $alert->markAsRead();
        }

        // Where it says to go (DataEntryAssigned), or the conversation with
        // whoever it's about (DataEntryIdle).
        if (isset($alert->data['url'])) {
            return redirect()->to($alert->data['url']);
        }

        $about = $alert->data['data_entry_user_id'] ?? null;

        return $about !== null
            ? redirect()->route('admin.messages.show', $about)
            : back();
    }

    /**
     * Marks everything in their bell read: their alerts, and the private
     * messages sent to them.
     */
    public function readAll(Request $request): RedirectResponse
    {
        $request->user()->unreadNotifications()->update(['read_at' => now()]);
        $request->user()->receivedMessages()->unread()->update(['read_at' => now()]);
        MessageGroup::markAllReadFor($request->user());

        return back();
    }
}
