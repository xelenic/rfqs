<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Notifications\DataEntryIdle;
use App\Notifications\GmAssistantIdle;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\Permission\Contracts\Role as RoleContract;
use Spatie\Permission\Traits\HasRoles;

#[Fillable(['name', 'email', 'employee_number', 'joined_on', 'permanent_on', 'password'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, HasRoles, Notifiable {
        HasRoles::hasRole as spatieHasRole;
        HasRoles::hasAllRoles as spatieHasAllRoles;
    }

    /**
     * What a preference is until the person changes it on their Settings page.
     *
     * @var array<string, bool>
     */
    public const PREFERENCE_DEFAULTS = [
        'live_updates' => true,
        'celebrations' => true,
        'data_entry_idle_alerts' => true,
        'theme' => 'light',
    ];

    /**
     * The themes the panel comes in — see the theme preference, and admin.css.
     *
     * @var array<string, string>
     */
    public const THEMES = ['light' => 'Light', 'dark' => 'Dark'];

    /**
     * Where profile photos are kept — the private disk, served only through
     * UserPhotoController::show() — and what one can be: a photo (no SVG, it
     * can carry script) of up to AVATAR_MAX_KILOBYTES. The browser squares
     * and shrinks it before it's sent (admin.js), so most are small.
     */
    public const AVATAR_DISK = 'local';

    /**
     * @var array<int, string>
     */
    public const AVATAR_EXTENSIONS = ['jpg', 'jpeg', 'png', 'webp', 'gif'];

    public const AVATAR_MAX_KILOBYTES = 5120;

    protected static function booted(): void
    {
        // Their photo goes with them.
        static::deleted(function (self $user) {
            if ($user->avatar_path !== null) {
                Storage::disk(self::AVATAR_DISK)->delete($user->avatar_path);
            }
        });
    }

    /**
     * Where their profile photo is shown from — a new address each time it
     * changes, so a browser never keeps showing the old one. Null without one.
     */
    public function avatarUrl(): ?string
    {
        return $this->avatar_path === null
            ? null
            : route('admin.users.photo', ['user' => $this->id, 'v' => substr(sha1($this->avatar_path), 0, 10)]);
    }

    /**
     * The letter that stands in for them without a photo.
     */
    public function initial(): string
    {
        return strtoupper(substr($this->name ?? '?', 0, 1));
    }

    /**
     * Whether this person can change $person's photo: their own, always;
     * someone else's only as one who changes people's details
     * (canChangeUserDetails(), with users.edit) — and an Admin's only as an
     * Admin.
     */
    public function canChangePhotoOf(self $person): bool
    {
        return $this->is($person)
            || ($this->canChangeUserDetails() && $this->can('users.edit') && ($this->hasRole('Admin') || ! $person->hasRole('Admin')));
    }

    /**
     * The panel's theme for this person — one of THEMES.
     */
    public function theme(): string
    {
        $theme = $this->preference('theme');

        return array_key_exists($theme, self::THEMES) ? $theme : self::PREFERENCE_DEFAULTS['theme'];
    }

    /**
     * The roles whose people are tagged with the job categories they take on
     * (jobCategories()) — asked as they're added or edited on the Users page.
     *
     * @var array<int, string>
     */
    public const JOB_CATEGORY_TAG_ROLES = ['Sourcing', 'Data Entry'];

    /**
     * Roles that have another role's access, by slug (App\Models\Role):
     * holding the key counts as holding the value in hasRole()/hasAnyRole(),
     * holdingRole()/holdingAnyRole() and so roleMembers(). Since 2026-11-05,
     * an Operation Assistant Trainee works exactly as HBDs Operations.
     *
     * @var array<string, string>
     */
    public const ROLE_STAND_INS = ['operation-assistant-trainee' => 'hbds-operations'];

    /**
     * Who has written to this person themselves — peopleWhoWroteToMe(),
     * looked up once a request.
     *
     * @var array<int, int>|null
     */
    protected ?array $peopleWhoWroteToMe = null;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'preferences' => 'array',
            'deactivated_at' => 'datetime',
            'joined_on' => 'immutable_date',
            'permanent_on' => 'immutable_date',
        ];
    }

    /**
     * Whether an Admin has deactivated the account: it can't sign in (and is
     * signed out of any session it had — EnsureAccountIsActive), and it's
     * left out of every list people are picked from (scopeActive(),
     * scopeHoldingRole()) — but its name stays on everything it did.
     */
    public function isDeactivated(): bool
    {
        return $this->deactivated_at !== null;
    }

    /**
     * Who deactivated the account.
     */
    public function deactivatedBy(): BelongsTo
    {
        return $this->belongsTo(self::class, 'deactivated_by');
    }

    /**
     * Narrows to the accounts that haven't been deactivated.
     *
     * @param  Builder<User>  $query
     */
    public function scopeActive(Builder $query): void
    {
        $query->whereNull('users.deactivated_at');
    }

    /**
     * One of the person's Settings-page choices, or its default if they've
     * never changed it. See PREFERENCE_DEFAULTS.
     */
    public function preference(string $key): mixed
    {
        return $this->preferences[$key] ?? self::PREFERENCE_DEFAULTS[$key] ?? null;
    }

    /**
     * Whether this person changes people's details — a name, an email —
     * their own on Settings → Profile, and others' on the Users page (with
     * users.edit). Everyone else's are kept for them. Admin's and HR
     * Executive's to begin with (App\Permissions).
     */
    public function canChangeUserDetails(): bool
    {
        return $this->can('users.change-details');
    }

    /**
     * Whether this person sees only the RFQs they created (since 2026-10-15):
     * someone whose one part in the workflow is Business Development — their
     * lists, Closed included, their dashboard, the WC search, and each RFQ's
     * own page and actions (Rfq::isVisibleTo(), EnsureRfqIsVisible). Holding
     * any other workflow role, or Admin, they see what that role does.
     */
    public function seesOnlyOwnRfqs(): bool
    {
        return $this->hasRole('Business Development')
            && ! $this->hasAnyRole(['Admin', ...array_diff(Rfq::WORKFLOW_ROLES, ['Business Development'])]);
    }

    /**
     * Whether this person sees only the RFQs Sourcing gave them (since
     * 2026-10-15): someone whose one part in the workflow is Data Entry —
     * every list, Closed included, the WC search, and each RFQ's own page and
     * actions (Rfq::scopeVisibleTo(), Rfq::isVisibleTo(), EnsureRfqIsVisible).
     * Holding any other workflow role, or Admin, they see what that role does.
     */
    public function seesOnlyAssignedRfqs(): bool
    {
        return $this->hasRole('Data Entry')
            && ! $this->hasAnyRole(['Admin', ...array_diff(Rfq::WORKFLOW_ROLES, ['Data Entry'])]);
    }

    /**
     * Whether this person's RFQ timeline is Sourcing's and Data Entry's alone
     * (since 2026-10-20, Rfq::activityTimelineFor()): someone in Sourcing or
     * Data Entry — or both — holding no other workflow role, nor Admin or HR
     * Executive. Everyone else sees the whole timeline.
     */
    public function seesOnlySourcingAndDataEntryTimeline(): bool
    {
        $roles = $this->roleSlugs();

        return $roles->intersect(['sourcing', 'data-entry'])->isNotEmpty()
            && $roles->diff(['sourcing', 'data-entry'])->isEmpty();
    }

    /**
     * Whether this person holds Sourcing or Data Entry — whose actions a
     * Sourcing or Data Entry viewer's timeline shows (Rfq::activityTimelineFor()).
     */
    public function isSourcingOrDataEntry(): bool
    {
        return $this->roleSlugs()->intersect(['sourcing', 'data-entry'])->isNotEmpty();
    }

    /**
     * The slugs of the roles this person holds (App\Models\Role) — what the
     * code knows them by, whatever they're called now.
     *
     * @return SupportCollection<int, string>
     */
    public function roleSlugs(): SupportCollection
    {
        return $this->roles->pluck('slug');
    }

    /**
     * Those of $roles (as the code names them) this person holds, in the
     * order given — by slug, so under any name. Stand-ins (ROLE_STAND_INS)
     * don't count.
     *
     * @param  array<int, string>  $roles
     * @return SupportCollection<int, string>
     */
    public function rolesAmong(array $roles): SupportCollection
    {
        $mine = $this->roleSlugs();

        return collect($roles)->filter(fn (string $role) => $mine->contains(Role::slugFor($role)))->values();
    }

    /**
     * What those of $roles this person holds are called now (rolesAmong()),
     * for showing — in the order given.
     *
     * @param  array<int, string>  $roles
     * @return SupportCollection<int, string>
     */
    public function roleNamesAmong(array $roles): SupportCollection
    {
        $slugs = array_map(Role::slugFor(...), $roles);

        return $this->roles
            ->filter(fn (Role $role) => in_array($role->slug, $slugs, true))
            ->sortBy(fn (Role $role) => array_search($role->slug, $slugs, true))
            ->pluck('name')
            ->values();
    }

    /**
     * Whether this person sees every RFQ — not just their own
     * (seesOnlyOwnRfqs()) or what was given them (seesOnlyAssignedRfqs()).
     */
    public function seesEveryRfq(): bool
    {
        return ! $this->seesOnlyOwnRfqs() && ! $this->seesOnlyAssignedRfqs();
    }

    /**
     * Whose RFQs this person sees, as the creator to narrow a query to
     * (Rfq::scopeCreatedBy()) — theirs, if they see only their own
     * (seesOnlyOwnRfqs()); null, everyone's.
     */
    public function ownRfqsOnlyId(): ?int
    {
        return $this->seesOnlyOwnRfqs() ? $this->id : null;
    }

    /**
     * Whether this person gives a role, or one person, working hours of
     * their own (WorkingSchedule) — on Settings → Role Hours and on a
     * person's page. The company's working hours are Application settings'.
     */
    public function canManageWorkingHours(): bool
    {
        return $this->can('working-hours.manage');
    }

    /**
     * Whether this person sees the Time Spent report.
     */
    public function canViewTimeSpentReport(): bool
    {
        return $this->can('reports.time-spent');
    }

    /**
     * The roles this person may start a private message with, by their roles'
     * rules on Settings → Messaging (Setting::messageRoles()) — all of their
     * roles' allowed roles together — or null for anyone: an Admin always,
     * and anyone holding a role (or no role) that isn't limited. By slug.
     *
     * @return array<int, string>|null
     */
    public function messageableRoles(): ?array
    {
        $rules = Setting::messageRoles();
        $mine = $this->roleSlugs();

        if ($mine->isEmpty() || $mine->contains('admin') || $mine->contains(fn (string $role) => ! array_key_exists($role, $rules))) {
            return null;
        }

        return $mine->flatMap(fn (string $role) => $rules[$role])->unique()->sort()->values()->all();
    }

    /**
     * Whether this person may send $recipient a private message: their roles
     * allow one of $recipient's (messageableRoles()), or $recipient has
     * written to them themselves — which can always be answered.
     */
    public function canMessage(User $recipient): bool
    {
        $allowed = $this->messageableRoles();

        return $allowed === null
            || $recipient->roleSlugs()->intersect($allowed)->isNotEmpty()
            || in_array($recipient->id, $this->peopleWhoWroteToMe(), true);
    }

    /**
     * Who this person may message, as they'd be told it — "As Sourcing, you
     * can message Admin, Data Entry and Senior Operations." — or null when
     * they may message anyone.
     */
    public function messagingLimitText(): ?string
    {
        $allowed = $this->messageableRoles();

        if ($allowed === null) {
            return null;
        }

        $as = 'As '.$this->roles->pluck('name')->sort()->join(', ', ' and ').', you can ';
        // The roles allowed, by what they're called now.
        $names = Role::query()->whereIn('slug', $allowed)->pluck('name')->sort()->values();

        return $allowed === []
            ? $as.'only answer those who write to you.'
            : $as.'message '.$names->join(', ', ' and ').' — and answer anyone who writes to you.';
    }

    /**
     * Who has written to this person in Messages themselves — not a task,
     * mention or comment message sent for them — looked up once.
     *
     * @return array<int, int>
     */
    public function peopleWhoWroteToMe(): array
    {
        return $this->peopleWhoWroteToMe ??= $this->receivedMessages()
            ->whereNull('rfq_id')
            ->whereNull('rfq_comment_id')
            ->distinct()
            ->pluck('sender_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * Whether this person adds, edits and deletes the job categories
     * (Admin\JobCategoryController) — the list Senior Operations picks from
     * in the Assign Sourcing wizard.
     */
    public function canManageJobCategories(): bool
    {
        return $this->can('job-categories.manage');
    }

    /**
     * Whether this person sees the performance reports
     * (Admin\PerformanceReportController): Sourcing's daily, summary and
     * monthly reports, Data Entry's daily and rejections reports and the RFQ
     * tracking sheet.
     */
    public function canViewPerformanceReports(): bool
    {
        return $this->can('reports.performance');
    }

    /**
     * Whether this person sees the GM Rejections report — the RFQs the
     * General Manager rejected back to GMs Operations. The General Manager's,
     * Admin's and HR Executive's alone to begin with, as the user asked
     * (2026-12-08).
     */
    public function canViewGmRejections(): bool
    {
        return $this->can('reports.gm-rejections');
    }

    /**
     * Whether this person sees GMs Operations' idle time report. Admin's, the
     * General Manager's and HR Executive's to begin with, as the user asked
     * (2026-12-16).
     */
    public function canViewGmOperationsIdle(): bool
    {
        return $this->can('reports.gm-operations-idle');
    }

    /**
     * Whether this person sets expected RFQs and corrects supplier calls on
     * the Sourcing Summary report (SourcingDayFigure). Others who see the
     * report only see it.
     */
    public function canEditSourcingFigures(): bool
    {
        return $this->can('reports.sourcing-figures');
    }

    /**
     * Whether this person enters a Sourcing member's month figures by hand
     * on their Procurement Evaluation (App\Models\ProcurementEvaluation) —
     * Admin, Senior Operations, Operation Assistant Trainee and HR Executive
     * to begin with.
     */
    public function canEditEvaluationFigures(): bool
    {
        return $this->can('reports.evaluation-figures');
    }

    /**
     * Whether this person sets each Business Development person's expected
     * RFQs for a month (App\Models\BdExpectedRfq), on Reports → Marketing ·
     * Productivity — Admin, to begin with.
     */
    public function canSetBdExpectedRfqs(): bool
    {
        return $this->can('reports.bd-expected-rfqs');
    }

    /**
     * Whether this person has "All RFQs" in their sidebar — the RFQ list
     * with no status or role asked for: every RFQ, whatever its status or
     * where it is. They open RFQs as anyone does (rfqs.view).
     */
    public function canListAllRfqs(): bool
    {
        return $this->can('rfqs.list-all') && $this->can('rfqs.view');
    }

    /**
     * Whether this person fills in and submits the daily attendance sheet
     * (AttendanceSheet).
     */
    public function canManageAttendance(): bool
    {
        return $this->can('attendance.keep');
    }

    /**
     * Whether this person reviews submitted attendance sheets — approves
     * them, or returns them to be corrected.
     */
    public function canApproveAttendance(): bool
    {
        return $this->can('attendance.approve');
    }

    /**
     * Whether this person sees the attendance page — to keep the sheets, or
     * to review them.
     */
    public function canViewAttendance(): bool
    {
        return $this->canManageAttendance() || $this->canApproveAttendance();
    }

    /**
     * Whether this person can put an RFQ on hold, cancel it, or set it going
     * again (Rfq::changeStatus()) — Senior Operations' and Admin's to begin
     * with.
     */
    public function canChangeRfqStatus(): bool
    {
        return $this->can('rfqs.change-status');
    }

    /**
     * Whether this person changes an RFQ's priority level when they edit it
     * (RfqController::update()). Since 2026-11-05, at the user's request, an
     * Operation Assistant Trainee doesn't, though they otherwise edit as HBDs
     * Operations (ROLE_STAND_INS): their role hasn't the permission, unlike
     * Admin's, HBDs Operations' and Business Development's.
     */
    public function canChangeRfqPriority(): bool
    {
        return $this->can('rfqs.change-priority');
    }

    /**
     * Whether this person has the Critical monitor in their top bar
     * (DashboardController::critical()) — what's overdue, idle or urgent
     * across the operation: Admin's and Senior Operations', who run it, to
     * begin with.
     */
    public function canSeeCriticalMonitor(): bool
    {
        return $this->can('rfqs.critical-monitor');
    }

    /**
     * Whether this person uploads the Documentation page's documents and
     * gives them to roles (Admin\DocumentController) — Admin's to begin with.
     */
    public function canManageDocuments(): bool
    {
        return $this->can('documents.manage');
    }

    /**
     * Whether this person asks HBDs Operations for more RFQs
     * (Admin\RfqRequestController) — Sourcing's to begin with.
     */
    public function canAskForRfqs(): bool
    {
        return $this->can('rfq-requests.create');
    }

    /**
     * Whether this person sees Sourcing's requests for more RFQs and answers
     * them — HBDs Operations' (and its trainees') and Admin's to begin with.
     */
    public function canAnswerRfqRequests(): bool
    {
        return $this->can('rfq-requests.respond');
    }

    /**
     * Whether the Documentation page is in their sidebar: they manage the
     * documents, or one is given to one of their roles.
     */
    public function seesDocumentation(): bool
    {
        return $this->canManageDocuments() || Document::query()->assignedTo($this)->exists();
    }

    /**
     * How many of the documents given to their roles they haven't marked
     * read — the count on the sidebar's Documentation link.
     */
    public function unreadDocumentCount(): int
    {
        return Document::query()->assignedTo($this)->unreadBy($this)->count();
    }

    /**
     * Whether this person can send a Sourcing part, still with Sourcing, back
     * to Senior Operations to assign again (RfqController::returnSeniorOps())
     * — on the member's behalf; Admin's alone to begin with. Sourcing's own
     * Return to Senior Operations button was taken away on 2026-10-12.
     */
    public function canSendSourcingPartsBackToSeniorOps(): bool
    {
        return $this->can('rfqs.return-to-senior-ops');
    }

    /**
     * RFQs this user (typically a Sourcing team member) is assigned to.
     */
    public function assignedRfqs(): BelongsToMany
    {
        return $this->belongsToMany(Rfq::class)->withTimestamps();
    }

    /**
     * Their own working time on top of everyone's working hours — see
     * ExtraWorkingHour.
     */
    public function extraWorkingHours(): HasMany
    {
        return $this->hasMany(ExtraWorkingHour::class)->orderBy('start');
    }

    /**
     * A Sourcing member's usual person in Data Entry, set by an Admin on their
     * page — whom their "Assign to Data Entry" picks to begin with. They can
     * still pick someone else, or anyone there.
     */
    public function defaultDataEntryUser(): BelongsTo
    {
        return $this->belongsTo(self::class, 'default_data_entry_user_id');
    }

    /**
     * The Sourcing members whose usual person in Data Entry this is.
     */
    public function defaultForSourcing(): HasMany
    {
        return $this->hasMany(self::class, 'default_data_entry_user_id');
    }

    /**
     * Their own working weeks, every version (WorkingSchedule) — read the one
     * counting through WorkingSchedule::currentFor().
     */
    public function workingSchedules(): HasMany
    {
        return $this->hasMany(WorkingSchedule::class);
    }

    /**
     * What the top bar's bell lists for them (layouts/_notification_bell),
     * newest first, up to $limit: their alerts (database notifications, such
     * as DataEntryIdle), the private messages sent to them — one line per
     * person, their latest message, saying how many are unread — the RFQ
     * comments sent to them, one line per RFQ (not one per person who
     * commented: PrivateMessage::personalFor() / onReadableRfqsFor()), and
     * their group chats (MessageGroup), one line each, likewise. And how many
     * of them all are unread, for its count.
     *
     * @return array{items: SupportCollection<int, array{kind: string, at: CarbonInterface, unread: bool, url: string, icon: string, text: string, note: string}>, unread: int}
     */
    public function bellItems(int $limit = 8): array
    {
        $alerts = $this->notifications()->latest()->limit($limit)->get()
            ->map(fn ($alert) => [
                'kind' => 'alert',
                'at' => $alert->created_at,
                'unread' => $alert->read_at === null,
                'url' => route('admin.notifications.open', $alert->id),
                // An idle alert (DataEntryIdle) says nothing of these; others say their own.
                'icon' => $alert->data['icon'] ?? 'bi-hourglass-bottom',
                'text' => $alert->data['message'] ?? 'Alert',
                'note' => $alert->data['note'] ?? 'message them',
            ]);

        $unreadBySender = $this->receivedMessages()->unread()->personalFor($this)->groupBy('sender_id')->selectRaw('sender_id, count(*) as total')->pluck('total', 'sender_id');

        $latestFromEach = PrivateMessage::query()
            ->whereIn('id', $this->receivedMessages()->personalFor($this)->groupBy('sender_id')->selectRaw('max(id)'))
            ->with('sender')
            ->latest('id')
            ->limit($limit)
            ->get();

        $messages = $latestFromEach
            ->filter(fn (PrivateMessage $message) => $message->sender !== null)
            ->map(function (PrivateMessage $message) use ($unreadBySender) {
                $unread = (int) ($unreadBySender[$message->sender_id] ?? 0);

                return [
                    'kind' => 'message',
                    'at' => $message->created_at,
                    'unread' => $unread > 0,
                    'url' => route('admin.messages.show', $message->sender),
                    'icon' => 'bi-chat-dots',
                    'text' => $message->sender->name.': '.Str::limit($message->body, 80),
                    'note' => match (true) {
                        $unread > 1 => "{$unread} new messages",
                        $unread === 1 => 'new message',
                        default => 'message',
                    },
                ];
            });

        $unreadByRfq = PrivateMessage::unreadCommentsByRfq($this);

        $comments = PrivateMessage::query()
            ->whereIn('id', $this->receivedMessages()->onReadableRfqsFor($this)
                ->join('rfq_comments', 'rfq_comments.id', '=', 'private_messages.rfq_comment_id')
                ->groupBy('rfq_comments.rfq_id')
                ->selectRaw('max(private_messages.id)'))
            ->with(['sender', 'rfqComment'])
            ->latest('id')
            ->limit($limit)
            ->get()
            ->filter(fn (PrivateMessage $message) => $message->rfqComment !== null)
            ->map(function (PrivateMessage $message) use ($unreadByRfq) {
                $unread = (int) ($unreadByRfq[$message->rfqComment->rfq_id] ?? 0);

                return [
                    'kind' => 'message',
                    'at' => $message->created_at,
                    'unread' => $unread > 0,
                    'url' => route('admin.messages.rfq', $message->rfqComment->rfq_id),
                    'icon' => 'bi-chat-square-text',
                    'text' => ($message->sender?->name ?? 'Someone').': '.Str::limit($message->body, 80),
                    'note' => match (true) {
                        $unread > 1 => "{$unread} new comments",
                        $unread === 1 => 'new comment',
                        default => 'comment',
                    },
                ];
            });

        $unreadByGroup = MessageGroup::unreadCountsFor($this);

        $groups = GroupMessage::query()
            ->whereIn('id', GroupMessage::query()->whereIn('message_group_id', $this->messageGroups()->select('message_groups.id'))->groupBy('message_group_id')->selectRaw('max(id)'))
            ->with(['group', 'sender'])
            ->latest('id')
            ->limit($limit)
            ->get()
            ->map(function (GroupMessage $message) use ($unreadByGroup) {
                $unread = (int) ($unreadByGroup[$message->message_group_id] ?? 0);
                $who = $message->user_id === $this->id ? 'You' : ($message->sender?->name ?? 'Someone');

                return [
                    'kind' => 'message',
                    'at' => $message->created_at,
                    'unread' => $unread > 0,
                    'url' => route('admin.messages.group', $message->message_group_id),
                    'icon' => 'bi-people',
                    'text' => $message->group->name.' · '.$who.': '.Str::limit($message->body, 70),
                    'note' => match (true) {
                        $unread > 1 => "{$unread} new in the group",
                        $unread === 1 => 'new in the group',
                        default => 'group',
                    },
                ];
            });

        return [
            'items' => $alerts->concat($messages)->concat($comments)->concat($groups)->sortByDesc('at')->take($limit)->values(),
            'unread' => $this->unreadNotifications()->count() + (int) $unreadBySender->sum() + (int) $unreadByRfq->sum() + (int) $unreadByGroup->sum(),
        ];
    }

    /**
     * How many messages are unread for them — private ones sent to them and
     * those in their group chats — what the sidebar's Messages counts.
     */
    public function unreadMessageCount(): int
    {
        return $this->receivedMessages()->unread()->count() + (int) MessageGroup::unreadCountsFor($this)->sum();
    }

    /**
     * The job categories they take on — their tags, for someone in Sourcing
     * or Data Entry (JOB_CATEGORY_TAG_ROLES).
     */
    public function jobCategories(): BelongsToMany
    {
        return $this->belongsToMany(JobCategory::class)->withTimestamps()->orderBy('name');
    }

    /**
     * Whether they're tagged with job categories — someone in Sourcing or
     * Data Entry (JOB_CATEGORY_TAG_ROLES).
     */
    public function takesJobCategoryTags(): bool
    {
        return $this->hasAnyRole(self::JOB_CATEGORY_TAG_ROLES);
    }

    /**
     * The group chats they're in (MessageGroup), each with the last message
     * they've read.
     */
    public function messageGroups(): BelongsToMany
    {
        return $this->belongsToMany(MessageGroup::class)->withPivot('last_read_message_id')->withTimestamps();
    }

    /**
     * Private messages sent to this user — the unread ones are the count on
     * their Messages link.
     */
    public function receivedMessages(): HasMany
    {
        return $this->hasMany(PrivateMessage::class, 'recipient_id');
    }

    /**
     * Private messages this user has sent.
     */
    public function sentMessages(): HasMany
    {
        return $this->hasMany(PrivateMessage::class, 'sender_id');
    }

    /**
     * Where this Data Entry person stands against the idle alert
     * (Setting::dataEntryIdleAlert()) at $now: idle since the latest of the
     * start of today, when they last had a part running, and when the oldest
     * part waiting for them came in — given to them, or to anyone in Data
     * Entry (Rfq::dataEntryWaitingSince()) —
     * that many of their working seconds (own extra hours included), less
     * the time they're off on a half day (Attendance::timeOff()) —
     * and when Senior Operations was told about it, if they have been
     * (DataEntryIdle, sent by App\Console\Commands\AlertIdleDataEntry).
     * Null when it doesn't apply: the alert's off, nothing's waiting, they've
     * a part running (RfqStep::runningDataEntryOf()), or today's attendance
     * sheet has them on leave.
     *
     * @return array{idle_from: CarbonImmutable, idle_seconds: int, alert_after: int, waiting: int, time_off: array{start: string, end: string}|null, alerted_at: ?CarbonImmutable}|null
     */
    public function dataEntryIdleness(?CarbonInterface $now = null): ?array
    {
        // Only what's theirs to start: given to them, or to anyone in Data Entry.
        return $this->idlenessAt('data_entry', Setting::dataEntryIdleAlert(), Rfq::dataEntryWaitingSince($this->id),
            RfqStep::runningDataEntryOf($this) !== null, DataEntryIdle::class, 'data_entry_user_id', $now);
    }

    /**
     * Where this GM Assistant person stands against their idle alert
     * (Setting::gmAssistantIdleAlert()) at $now — the same as
     * dataEntryIdleness(), with the parts waiting for GM Assistant to start
     * (Rfq::gmAssistantWaitingSince()), their running part
     * (RfqStep::runningGmAssistantOf()) and the alerts about them
     * (GmAssistantIdle, sent by App\Console\Commands\AlertIdleGmAssistant).
     *
     * @return array{idle_from: CarbonImmutable, idle_seconds: int, alert_after: int, waiting: int, time_off: array{start: string, end: string}|null, alerted_at: ?CarbonImmutable}|null
     */
    public function gmAssistantIdleness(?CarbonInterface $now = null): ?array
    {
        return $this->idlenessAt('gm_assistant', Setting::gmAssistantIdleAlert(), Rfq::gmAssistantWaitingSince(),
            RfqStep::runningGmAssistantOf($this) !== null, GmAssistantIdle::class, 'gm_assistant_user_id', $now);
    }

    /**
     * Idleness at $step against $alert (dataEntryIdleness(), gmAssistantIdleness()):
     * null when the alert's off, nothing's $waiting, they've a part $running,
     * or today's sheet has them on leave; otherwise idle since the latest of
     * the start of today, when they last had a part running at $step, and when
     * the oldest waiting part came in — in their working seconds less a half
     * day's time off — and when they were last alerted about ($alertType,
     * naming them under $alertKey) since they were free.
     *
     * @param  array{enabled: bool, minutes: int}  $alert
     * @param  SupportCollection<int, CarbonImmutable>  $waiting
     * @return array{idle_from: CarbonImmutable, idle_seconds: int, alert_after: int, waiting: int, time_off: array{start: string, end: string}|null, alerted_at: ?CarbonImmutable}|null
     */
    private function idlenessAt(string $step, array $alert, SupportCollection $waiting, bool $running, string $alertType, string $alertKey, ?CarbonInterface $now): ?array
    {
        if (! $alert['enabled'] || $waiting->isEmpty() || $running) {
            return null;
        }

        $now = CarbonImmutable::instance($now ?? now());
        $local = $now->setTimezone(Setting::timezone());
        $mark = Attendance::markOn($this->id, $local->toDateString());

        if ($mark?->status === Attendance::ABSENT) {
            return null;
        }

        $timeOff = $mark?->timeOff();
        $lastRunning = RfqStep::query()->where('step', $step)->where('worked_by', $this->id)->max('ended_at');
        $startOfToday = $local->startOfDay()->setTimezone($now->getTimezone());
        $freeSince = $lastRunning !== null ? max($startOfToday, CarbonImmutable::parse($lastRunning)) : $startOfToday;
        $idleFrom = max($freeSince, $waiting->min());
        $alertedAt = DatabaseNotification::query()
            ->where('type', $alertType)
            ->where("data->{$alertKey}", $this->id)
            ->where('created_at', '>=', $freeSince)
            ->min('created_at');

        return [
            'idle_from' => $idleFrom,
            'idle_seconds' => (int) collect(Setting::workingSecondsWithHalfDaysOff($idleFrom, $now, $this->id))
                ->map(fn (array $day, string $date) => $day['all'] - ($timeOff !== null ? Setting::workingSecondsInTimeOff($idleFrom, $now, $date, $timeOff, $this->id) : 0))
                ->sum(),
            'alert_after' => $alert['minutes'] * 60,
            'waiting' => $waiting->count(),
            'time_off' => $timeOff,
            'alerted_at' => $alertedAt !== null ? CarbonImmutable::parse($alertedAt) : null,
        ];
    }

    /**
     * Narrows to the people who hold a role — and can work: not deactivated
     * (isDeactivated()). Unlike Spatie's role() it never throws for a role
     * that doesn't exist — there's just nobody in it.
     *
     * @param  Builder<User>  $query
     */
    public function scopeHoldingRole(Builder $query, string $role): void
    {
        $query->active()->whereHas('roles', fn (Builder $roles) => $roles->whereIn('slug', self::slugsCountingAs($role)));
    }

    /**
     * Narrows to the people who hold any of $roles and can work — as
     * holdingRole(), for several roles at once.
     *
     * @param  Builder<User>  $query
     * @param  array<int, string>  $roles
     */
    public function scopeHoldingAnyRole(Builder $query, array $roles): void
    {
        $query->active()->whereHas('roles', fn (Builder $named) => $named->whereIn('slug', collect($roles)->flatMap(fn (string $role) => self::slugsCountingAs($role))->unique()->all()));
    }

    /**
     * Narrows to the people who can work and hold a role $alert (a key of
     * Setting::ROLE_ALERTS) is switched on for, on Settings → Notifications
     * (Setting::alertRoles()) — who it's sent to.
     *
     * @param  Builder<User>  $query
     */
    public function scopeReceivingAlert(Builder $query, string $alert): void
    {
        $query->active()->whereHas('roles', fn (Builder $roles) => $roles->whereIn('slug', Setting::alertRolesFor($alert)));
    }

    /**
     * Whether $alert (a key of Setting::ROLE_ALERTS) is switched on for one
     * of this person's roles — see scopeReceivingAlert().
     */
    public function receivesAlert(string $alert): bool
    {
        return $this->roleSlugs()->intersect(Setting::alertRolesFor($alert))->isNotEmpty();
    }

    /**
     * The slug of $role (as the code names it, App\Models\Role::slugFor())
     * and of the roles that stand in for it (ROLE_STAND_INS) — holding any of
     * them counts as holding $role.
     *
     * @return array<int, string>
     */
    public static function slugsCountingAs(string $role): array
    {
        $slug = Role::slugFor($role);

        return [$slug, ...array_keys(self::ROLE_STAND_INS, $slug, true)];
    }

    /**
     * Spatie's hasRole() (and so hasAnyRole(), Blade's role checks and the
     * role middleware), by slug: asked about a role by the name the code
     * knows it by, or its slug, it's whatever the role is called now. Holding
     * a role that stands in for it (ROLE_STAND_INS) counts too. An array, or
     * "A|B", is any of them. A Role, an id or a Collection go to Spatie.
     *
     * @param  string|int|array<int, mixed>|RoleContract|SupportCollection<int, mixed>|\BackedEnum  $roles
     */
    public function hasRole($roles, ?string $guard = null): bool
    {
        if (is_string($roles) && str_contains($roles, '|')) {
            $roles = explode('|', $roles);
        }

        if (is_array($roles)) {
            return collect($roles)->contains(fn (mixed $role) => $this->hasRole($role, $guard));
        }

        if (! is_string($roles)) {
            return $this->spatieHasRole($roles, $guard);
        }

        $this->loadMissing('roles');

        return ($guard === null ? $this->roles : $this->roles->where('guard_name', $guard))
            ->pluck('slug')
            ->intersect(self::slugsCountingAs($roles))
            ->isNotEmpty();
    }

    /**
     * Whether this person holds every one of $roles — by slug, as hasRole().
     *
     * @param  string|array<int, mixed>|RoleContract|SupportCollection<int, mixed>|\BackedEnum  $roles
     */
    public function hasAllRoles($roles, ?string $guard = null): bool
    {
        if (is_string($roles)) {
            $roles = explode('|', $roles);
        }

        return is_array($roles)
            ? collect($roles)->every(fn (mixed $role) => $this->hasRole($role, $guard))
            : $this->spatieHasAllRoles($roles, $guard);
    }

    /**
     * The people who hold a role, by name — for the "Done by" pickers on
     * Admin's forms. Looked up once per request per role, since a page can
     * carry one on every row. See RfqController::doneBy().
     *
     * @return Collection<int, User>
     */
    public static function roleMembers(string $role): Collection
    {
        $request = request();
        $key = "role_members.{$role}";

        if (! $request->attributes->has($key)) {
            $request->attributes->set($key, static::holdingRole($role)->orderBy('name')->get(['id', 'name']));
        }

        return $request->attributes->get($key);
    }

    /**
     * Adds pending_rfqs_count/completed_rfqs_count to each user — their own
     * Sourcing workload: what they haven't finalized yet, and what they've
     * completed their part of (so one with Data Entry, or back with them to
     * finalize, is in both).
     * Used by the Assign Sourcing modal so whoever's assigning can see who's
     * already stretched thin. See Rfq::completeSourcingPartFor(). Pending
     * leaves out what's on hold or cancelled, the whole RFQ or just their
     * part, and counts an RFQ once however many of its parts are theirs —
     * the Sourcing Summary's No of Pending RFQ (PerformanceReports::
     * sourcingDaily()) as it is now, since 2026-12-28, at the user's request.
     */
    public function scopeWithSourcingWorkloadCounts(Builder $query): void
    {
        $query->withCount([
            'assignedRfqs as pending_rfqs_count' => fn (Builder $q) => $q->select(DB::raw('count(distinct rfqs.id)'))
                ->whereNull('rfq_user.finalized_at')
                ->where('rfqs.status', 'Pending')
                ->tap(RfqAssignment::whereActive(...)),
            'assignedRfqs as completed_rfqs_count' => fn (Builder $q) => $q->whereNotNull('rfq_user.completed_at'),
        ]);
    }
}
