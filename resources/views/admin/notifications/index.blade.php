{{--
    Everything in someone's bell, on a page of its own — the bell's Show more
    (Admin\NotificationController::index()): their alerts, and their private
    messages, RFQ comments and group chats, one line per conversation, newest
    first, as the bell lists them (User::bellItems()), a step at a time.
    Looking at it reads nothing: each line opens on what it's about, which
    does.

    Expects: $items, $unread, $hasMore, $next (how many Show more shows).
--}}
@extends('layouts.app')

@section('title', 'Notifications')

@section('content')
    <div class="card notification-page">
        <div class="card-header d-flex align-items-center justify-content-between flex-wrap gap-2">
            <span>
                All notifications
                @if ($unread)
                    <span class="badge badge-soft-warning ms-1">{{ number_format($unread) }} unread</span>
                @endif
            </span>
            @if ($unread)
                <form method="POST" action="{{ route('admin.notifications.read-all') }}">
                    @csrf
                    <button type="submit" class="btn btn-sm btn-outline-secondary"><i class="bi bi-check2-all"></i> Mark all as read</button>
                </form>
            @endif
        </div>
        <div class="notification-page-items">
            @forelse ($items as $item)
                @include('layouts._notification_item', ['item' => $item])
            @empty
                <div class="notification-empty">No alerts or messages yet.</div>
            @endforelse
        </div>
        @if ($hasMore)
            <div class="card-footer text-center">
                <a href="{{ route('admin.notifications.index', ['show' => $next]) }}" class="btn btn-sm btn-outline-secondary">
                    <i class="bi bi-chevron-down"></i> Show more
                </a>
            </div>
        @endif
    </div>
@endsection
