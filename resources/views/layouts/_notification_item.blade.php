{{--
    One line of what's in someone's bell (User::bellItems()): an alert, or a
    conversation's latest message — where it leads, what it says, and when.
    Shared by the bell's menu (_notification_bell) and the full list
    (admin/notifications/index). live.js tells lines apart by their href and
    .notification-item-text, so keep both.

    Expects: $item.
--}}
<a href="{{ $item['url'] }}" @class(['notification-item', 'is-unread' => $item['unread'], 'is-message' => $item['kind'] === 'message'])>
    <i class="bi {{ $item['icon'] }} notification-item-icon" aria-hidden="true"></i>
    <span class="notification-item-body">
        <span class="notification-item-text">{{ $item['text'] }}</span>
        <span class="notification-item-time">
            {{ $item['at']->toBusinessTimezone()->format('M d, Y g:i A') }} &middot; {{ $item['note'] }}
        </span>
    </span>
</a>
