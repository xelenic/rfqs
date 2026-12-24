<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AttendanceSheet;
use App\Models\ExtraWorkingHour;
use App\Models\Rfq;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Models\WorkingSchedule;
use App\Notifications\DataEntryIdle;
use App\RfqDataEraser;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator as ValidatorInstance;
use Illuminate\View\View;

/**
 * The Settings page. Everyone signed in has their own part of it — profile,
 * password, and the preferences for how the panel behaves for them — and the
 * Admin has the application-wide settings on top, the working week among
 * them. Each part is its own tab, form and action, with its own error bag, so
 * saving one never touches another — and lands back on its own tab.
 */
class SettingsController extends Controller
{
    /**
     * What an Admin types to clear every RFQ (clearRfqData()).
     */
    public const CLEAR_RFQ_DATA_PHRASE = 'DELETE ALL RFQS';

    /**
     * The roles that close RFQs — the ones a celebration preference means
     * anything to.
     */
    private const CLOSING_ROLES = ['Business Development', 'Admin'];

    public function edit(Request $request): View
    {
        $user = $request->user();
        $managesSettings = $user->can('settings.manage');

        return view('admin.settings.edit', [
            'user' => $user->load('roles'),
            'closesRfqs' => $user->hasAnyRole(self::CLOSING_ROLES),
            'hearsOfIdleDataEntry' => $user->receivesAlert(DataEntryIdle::ALERT),
            'isAdmin' => $user->hasRole('Admin'),
            'managesSettings' => $managesSettings,
            'clearsRfqData' => $user->can('rfqs.clear-data'),
            'companyName' => Setting::get('company_name'),
            'liveInterval' => Setting::liveIntervalSeconds(),
            'liveIntervalRange' => Setting::LIVE_INTERVAL_RANGE,
            'workingHours' => Setting::workingHours(),
            'timezone' => Setting::timezone(),
            'sourcingTargets' => Setting::sourcingTargets(),
            'dataEntryTargets' => Setting::dataEntryTargets(),
            'finalizeTargets' => Setting::finalizeTargets(),
            'gmAssistantTargets' => Setting::gmAssistantTargets(),
            'gmAssistantPerItem' => Setting::gmAssistantPerItem(),
            'dataEntryPerItem' => Setting::dataEntryPerItem(),
            // Person by person: their own time an item, for an Admin to set.
            'dataEntryPeople' => $managesSettings ? User::query()->holdingRole('Data Entry')->orderBy('name')->get() : collect(),
            'dataEntryPerItemPeople' => Setting::perItemPeople('data_entry'),
            'gmAssistantPeople' => $managesSettings ? User::query()->holdingRole('GMs Operations')->orderBy('name')->get() : collect(),
            'gmAssistantPerItemPeople' => Setting::perItemPeople('gm_assistant'),
            'dataEntryPerItemRange' => Setting::DATA_ENTRY_PER_ITEM_RANGE,
            'dataEntryIdleAlert' => Setting::dataEntryIdleAlert(),
            'gmAssistantIdleAlert' => Setting::gmAssistantIdleAlert(),
            'wcFormatRequired' => Setting::wcFormatRequired(),
            'rfqNumberStart' => Setting::rfqNumberStart(),
            'kpiSettledRate' => Setting::kpiSettledRate(),
            'kpiPermanentRate' => Setting::kpiPermanentRate(),
            'evaluationSignOff' => Setting::evaluationSignOff(),
            'holidays' => Setting::holidays(),
            'nextRfqNumber' => Rfq::nextRfqNumber(),
            'lastRfqSequence' => Rfq::lastRfqSequence(),
            'rfqDataCounts' => $user->can('rfqs.clear-data') ? RfqDataEraser::counts() : [],
            'extraHours' => $managesSettings
                ? ExtraWorkingHour::query()->current()->with('user.roles')->get()->sortBy(fn (ExtraWorkingHour $range) => [$range->user?->name, $range->start])->values()
                : collect(),
            'extraHoursPeople' => $managesSettings ? AttendanceSheet::people() : collect(),
            'dataEntryIdleMinutesRange' => Setting::DATA_ENTRY_IDLE_MINUTES_RANGE,
            'attendanceSince' => Setting::attendanceSince(),
            'halfDayOff' => Setting::halfDayOff(),
            'messageRules' => Setting::messageRoles(),
            'alertRoles' => Setting::alertRoles(),
            'roleAlerts' => Setting::ROLE_ALERTS,
            'allRoles' => $managesSettings ? Role::query()->orderBy('name')->get() : collect(),
            'managesWorkingHours' => $user->canManageWorkingHours(),
            'roleHours' => $user->canManageWorkingHours()
                ? WorkingSchedule::roleOrder()->map(fn (Role $role) => ['role' => $role, 'current' => WorkingSchedule::currentFor($role)])
                : collect(),
            'peopleHours' => $user->canManageWorkingHours()
                ? User::query()->whereHas('workingSchedules')->with('roles')->orderBy('name')->get()
                    ->map(fn (User $person) => ['user' => $person, 'current' => WorkingSchedule::currentFor($person)])
                    ->filter(fn (array $row) => $row['current'] !== null)
                    ->values()
                : collect(),
        ]);
    }

    /**
     * Your own name and email — only for those who keep people's details
     * (User::canChangeUserDetails()); everyone else's are kept for them.
     */
    public function updateProfile(Request $request): RedirectResponse
    {
        $user = $request->user();

        abort_unless($user->canChangeUserDetails(), 403, 'Your role can\'t change your name or email.');

        $validated = $request->validateWithBag('profile', [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
        ]);

        $user->update($validated);

        return $this->backToTab('profile', 'Profile updated.');
    }

    public function updatePassword(Request $request): RedirectResponse
    {
        $validated = $request->validateWithBag('password', [
            'current_password' => ['required', 'current_password'],
            'password' => ['required', 'string', 'min:8', 'confirmed', 'different:current_password'],
        ], [
            'current_password.current_password' => 'That isn\'t your current password.',
            'password.different' => 'Choose a password you haven\'t been using.',
        ]);

        $request->user()->update(['password' => $validated['password']]);

        return $this->backToTab('password', 'Password changed.');
    }

    public function updatePreferences(Request $request): RedirectResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'theme' => ['nullable', Rule::in(array_keys(User::THEMES))],
        ]);

        $preferences = $user->preferences ?? [];
        $preferences['live_updates'] = $request->boolean('live_updates');

        if (isset($validated['theme'])) {
            $preferences['theme'] = $validated['theme'];
        }

        // Only offered to the people who close RFQs — leave everyone else's be.
        if ($user->hasAnyRole(self::CLOSING_ROLES)) {
            $preferences['celebrations'] = $request->boolean('celebrations');
        }

        // Only offered to those the Data Entry idle alert goes to.
        if ($user->receivesAlert(DataEntryIdle::ALERT)) {
            $preferences['data_entry_idle_alerts'] = $request->boolean('data_entry_idle_alerts');
        }

        $user->preferences = $preferences;
        $user->save();

        return $this->backToTab('preferences', 'Preferences saved.');
    }

    public function updateApplication(Request $request): RedirectResponse
    {
        abort_unless($request->user()->can('settings.manage'), 403, 'Your role can\'t change the application settings.');

        [$fewest, $most] = Setting::LIVE_INTERVAL_RANGE;

        $validated = $request->validateWithBag('application', [
            'company_name' => ['nullable', 'string', 'max:80'],
            'live_interval' => ['required', 'integer', "between:{$fewest},{$most}"],
        ], [
            'live_interval.between' => "Choose between {$fewest} and {$most} seconds.",
        ]);

        Setting::put('company_name', $validated['company_name'] ?? null);
        Setting::put('live_interval', (string) $validated['live_interval']);

        return $this->backToTab('application', 'Application settings saved.');
    }

    /**
     * The working week: for each day, whether it's worked, its working hours
     * and its lunch — both ends of lunch or neither, inside the working hours.
     * A day switched off isn't checked and keeps the times it had, so turning
     * it back on brings them back. With them, the time zone they're in, and
     * the day from which a person's time only counts on a day the attendance
     * sheet has them present (empty: it counts straight away). See
     * Setting::workingHours(), timezone() and attendanceSince().
     */
    public function updateWorkingHours(Request $request): RedirectResponse
    {
        abort_unless($request->user()->can('settings.manage'), 403, 'Your role can\'t change the working hours.');

        $validated = $this->validatedWeek($request, 'working_hours', [
            'timezone' => ['required', 'timezone:all'],
            'attendance_since' => ['nullable', 'date_format:Y-m-d'],
        ], ['timezone' => 'the time zone', 'attendance_since' => 'the day attendance starts']);

        Setting::putWorkingHours($this->weekWith(Setting::workingHours(), $validated['days']));
        Setting::put('timezone', $validated['timezone']);
        Setting::put('attendance_since', $validated['attendance_since'] ?? null);

        return $this->backToTab('working-hours', 'Working hours saved.');
    }

    /**
     * A role's own working week, in place of the company's — the same days,
     * hours and lunches, checked the same way — from today on: its people's
     * time counts in it unless they have their own. Days before keep the
     * hours they had. With working-hours.manage (User::canManageWorkingHours()). See
     * WorkingSchedule.
     */
    public function updateRoleHours(Request $request, Role $role): RedirectResponse
    {
        abort_unless($request->user()->canManageWorkingHours(), 403, 'Your role can\'t change a role\'s working hours.');

        $validated = $this->validatedWeek($request, 'role_hours');
        $base = WorkingSchedule::currentFor($role)?->week ?? Setting::workingHours();

        WorkingSchedule::putFor($role, $this->weekWith(Setting::weekFrom($base), $validated['days']), $request->user());

        return $this->backToTab('role-hours', "{$role->name} works its own hours from today — days before keep the hours they had.");
    }

    /**
     * Puts a role back on the company's working hours from today. Days before
     * keep the hours they had.
     */
    public function destroyRoleHours(Request $request, Role $role): RedirectResponse
    {
        abort_unless($request->user()->canManageWorkingHours(), 403, 'Your role can\'t change a role\'s working hours.');
        abort_unless(WorkingSchedule::endFor($role), 404);

        return $this->backToTab('role-hours', "{$role->name} works the company's working hours again from today.");
    }

    /**
     * One person's own working week, in place of their role's or the
     * company's, from today on. Days before keep the hours they had. Set from
     * their page, and back to it, by an Admin or HR Executive
     * (User::canManageWorkingHours()). See WorkingSchedule.
     */
    public function updateUserHours(Request $request, User $user): RedirectResponse
    {
        abort_unless($request->user()->canManageWorkingHours(), 403, 'Your role can\'t change someone\'s working hours.');

        $validated = $this->validatedWeek($request, 'user_hours');
        $base = Setting::weekOn(Setting::today(), $user->id);

        WorkingSchedule::putFor($user, $this->weekWith($base, $validated['days']), $request->user());

        return redirect()->route('admin.users.show', ['user' => $user, 'tab' => 'working-hours'])
            ->with('status', "{$user->name} works their own hours from today — days before keep the hours they had.");
    }

    /**
     * Puts someone back on their role's hours, or the company's, from today.
     * Days before keep the hours they had.
     */
    public function destroyUserHours(Request $request, User $user): RedirectResponse
    {
        abort_unless($request->user()->canManageWorkingHours(), 403, 'Your role can\'t change someone\'s working hours.');
        abort_unless(WorkingSchedule::endFor($user), 404);

        return redirect()->route('admin.users.show', ['user' => $user, 'tab' => 'working-hours'])
            ->with('status', "{$user->name}'s own hours are taken away from today — their time counts in their role's or the company's hours again.");
    }

    /**
     * A working week sent from one of its forms (admin.settings._week_table):
     * for each day, whether it's worked, its working hours and its lunch —
     * both ends of lunch or neither, inside the working hours. A day switched
     * off isn't checked. Validated into error bag $bag, with $rules on top.
     *
     * @param  array<string, mixed>  $rules
     * @param  array<string, string>  $attributes
     * @return array<string, mixed>
     */
    private function validatedWeek(Request $request, string $bag, array $rules = [], array $attributes = []): array
    {
        foreach (Setting::WEEKDAYS as $day) {
            $dayName = ucfirst($day);
            $onlyIfWorked = "exclude_unless:days.{$day}.working,1";

            $rules["days.{$day}.working"] = ['required', 'boolean'];
            $rules["days.{$day}.start"] = [$onlyIfWorked, 'required', 'date_format:H:i'];
            $rules["days.{$day}.end"] = [$onlyIfWorked, 'required', 'date_format:H:i'];
            $rules["days.{$day}.lunch_start"] = [$onlyIfWorked, 'nullable', 'date_format:H:i'];
            $rules["days.{$day}.lunch_end"] = [$onlyIfWorked, 'nullable', 'date_format:H:i'];

            $attributes["days.{$day}.start"] = "{$dayName}'s start";
            $attributes["days.{$day}.end"] = "{$dayName}'s finish";
            $attributes["days.{$day}.lunch_start"] = "{$dayName}'s lunch start";
            $attributes["days.{$day}.lunch_end"] = "{$dayName}'s lunch end";
        }

        return Validator::make($request->all(), $rules, [
            'required' => 'Give :attribute.',
            'date_format' => ':attribute has to be a time, like 08:30.',
            'timezone' => 'Choose a time zone from the list.',
        ], $attributes)->after(fn (ValidatorInstance $validator) => $this->checkWorkingDays($validator))
            ->validateWithBag($bag);
    }

    /**
     * $week with the days sent (validatedWeek()) put in: whether each is
     * worked, and the times of a day that is. A day switched off keeps the
     * times it had, so switching it back on brings them back.
     *
     * @param  array<string, array{working: bool, start: string, end: string, lunch_start: ?string, lunch_end: ?string}>  $week
     * @param  array<string, array<string, mixed>>  $days
     * @return array<string, array{working: bool, start: string, end: string, lunch_start: ?string, lunch_end: ?string}>
     */
    private function weekWith(array $week, array $days): array
    {
        foreach (Setting::WEEKDAYS as $day) {
            $given = $days[$day];
            $week[$day]['working'] = (bool) $given['working'];

            if ($week[$day]['working']) {
                $week[$day]['start'] = $given['start'];
                $week[$day]['end'] = $given['end'];
                $week[$day]['lunch_start'] = $given['lunch_start'] ?? null;
                $week[$day]['lunch_end'] = $given['lunch_end'] ?? null;
            }
        }

        return $week;
    }

    /**
     * How long Sourcing has to complete a part of each priority, in working
     * hours — given in hours (quarters allowed), kept in minutes. What the
     * countdown on their Pending list runs from. See
     * Setting::sourcingTargets().
     */
    public function updateSourcingTargets(Request $request): RedirectResponse
    {
        abort_unless($request->user()->can('settings.manage'), 403, 'Your role can\'t change the Sourcing targets.');

        Setting::put('sourcing_targets', json_encode($this->validatedTargets($request, 'sourcing_targets', Setting::DEFAULT_SOURCING_TARGETS)));

        return $this->backToTab('sourcing-targets', 'Sourcing targets saved.');
    }

    /**
     * How long Data Entry has to send a part of each priority to finalize,
     * from their Start, in working hours — given in hours (quarters
     * allowed), kept in minutes. What the countdown on their list runs from.
     * See Setting::dataEntryTargets().
     */
    public function updateDataEntryTargets(Request $request): RedirectResponse
    {
        abort_unless($request->user()->can('settings.manage'), 403, 'Your role can\'t change the Data Entry targets.');

        Setting::put('data_entry_targets', json_encode($this->validatedTargets($request, 'data_entry_targets', Setting::DEFAULT_DATA_ENTRY_TARGETS)));

        return $this->backToTab('data-entry-targets', 'Data Entry targets saved.');
    }

    /**
     * How long Sourcing has to finalize a part of each priority once Data
     * Entry sends it to them, in working hours — given in hours (quarters
     * allowed), kept in minutes. What the countdown on their list runs from
     * then. See Setting::finalizeTargets().
     */
    public function updateFinalizeTargets(Request $request): RedirectResponse
    {
        abort_unless($request->user()->can('settings.manage'), 403, 'Your role can\'t change the Finalize targets.');

        Setting::put('finalize_targets', json_encode($this->validatedTargets($request, 'finalize_targets', Setting::DEFAULT_FINALIZE_TARGETS)));

        return $this->backToTab('finalize-targets', 'Finalize targets saved.');
    }

    /**
     * How long GM Assistant has to submit a part of each priority to the
     * General Manager once the Head of Business Development has approved it,
     * in working hours — given in hours (quarters allowed), kept in minutes.
     * What the countdown on their list runs from. See
     * Setting::gmAssistantTargets().
     */
    public function updateGmAssistantTargets(Request $request): RedirectResponse
    {
        abort_unless($request->user()->can('settings.manage'), 403, 'Your role can\'t change the GM Assistant targets.');

        Setting::put('gm_assistant_targets', json_encode($this->validatedTargets($request, 'gm_assistant_targets', Setting::DEFAULT_GM_ASSISTANT_TARGETS)));

        return $this->backToTab('gm-assistant-targets', 'GM Assistant targets saved.');
    }

    /**
     * Whether GM Assistant's target is worked out per line item — the working
     * time a line item takes, given in minutes (to the half minute), kept in
     * seconds — times a part's line items, rather than by priority. See
     * Setting::gmAssistantPerItem() and Rfq::gmAssistantTargetSeconds().
     */
    public function updateGmAssistantPerItem(Request $request): RedirectResponse
    {
        abort_unless($request->user()->can('settings.manage'), 403, 'Your role can\'t change the GM Assistant targets.');

        [$fewest, $most] = array_map(fn (int $seconds) => $seconds / 60, Setting::DATA_ENTRY_PER_ITEM_RANGE);

        $validated = $request->validateWithBag('gm_assistant_per_item', [
            'enabled' => ['boolean'],
            'minutes' => ['required', 'numeric', "between:{$fewest},{$most}", 'multiple_of:0.5'],
        ], [
            'minutes.required' => 'Give the minutes a line item takes.',
            'minutes.numeric' => 'Give the minutes a line item takes, like 1 or 1.5.',
            'minutes.between' => "Keep it between {$fewest} and {$most} minutes a line item.",
            'minutes.multiple_of' => 'Give it to the half minute, like 1.5.',
        ]);

        Setting::putGmAssistantPerItem([
            'enabled' => $request->boolean('enabled'),
            'seconds' => (int) round($validated['minutes'] * 60),
        ]);

        return $this->backToTab('gm-assistant-targets', $request->boolean('enabled')
            ? 'GM Assistant\'s target is now worked out per line item.'
            : 'GM Assistant\'s target is back to its priority\'s.');
    }

    /**
     * Whether Data Entry's target is worked out per item — the working time
     * an item takes, given in minutes (to the half minute), kept in seconds —
     * times a part's items, rather than by priority. See
     * Setting::dataEntryPerItem() and Rfq::dataEntryTargetSeconds().
     */
    public function updateDataEntryPerItem(Request $request): RedirectResponse
    {
        abort_unless($request->user()->can('settings.manage'), 403, 'Your role can\'t change the Data Entry targets.');

        [$fewest, $most] = array_map(fn (int $seconds) => $seconds / 60, Setting::DATA_ENTRY_PER_ITEM_RANGE);

        $validated = $request->validateWithBag('data_entry_per_item', [
            'enabled' => ['boolean'],
            'minutes' => ['required', 'numeric', "between:{$fewest},{$most}", 'multiple_of:0.5'],
        ], [
            'minutes.required' => 'Give the minutes an item takes.',
            'minutes.numeric' => 'Give the minutes an item takes, like 2 or 1.5.',
            'minutes.between' => "Keep it between {$fewest} and {$most} minutes an item.",
            'minutes.multiple_of' => 'Give it to the half minute, like 2.5.',
        ]);

        Setting::putDataEntryPerItem([
            'enabled' => $request->boolean('enabled'),
            'seconds' => (int) round($validated['minutes'] * 60),
        ]);

        return $this->backToTab('data-entry-targets', $request->boolean('enabled')
            ? 'Saved — line items to add times the time per item, and parts without line items worked out per item too.'
            : 'Saved — line items to add times the time per item; parts without line items keep their priority\'s target.');
    }

    /**
     * Data Entry people's own time per item — see savePerItemPeople().
     */
    public function updateDataEntryPerItemPeople(Request $request): RedirectResponse
    {
        return $this->savePerItemPeople($request, 'data_entry', 'Data Entry', 'data-entry-targets');
    }

    /**
     * GM Assistant people's own time per line item — see savePerItemPeople().
     */
    public function updateGmAssistantPerItemPeople(Request $request): RedirectResponse
    {
        return $this->savePerItemPeople($request, 'gm_assistant', 'GMs Operations', 'gm-assistant-targets');
    }

    /**
     * The people in $role who take their own time an item rather than the
     * company's — people[user id] in minutes (to the half minute), kept in
     * seconds; left empty, the company's. Only for those in $role; anyone
     * else sent is ignored. See Setting::perItemPeople(). With settings.manage.
     */
    private function savePerItemPeople(Request $request, string $step, string $role, string $tab): RedirectResponse
    {
        abort_unless($request->user()->can('settings.manage'), 403, "Your role can't change {$role}'s times.");

        [$fewest, $most] = array_map(fn (int $seconds) => $seconds / 60, Setting::DATA_ENTRY_PER_ITEM_RANGE);

        $validated = $request->validateWithBag("{$step}_per_item_people", [
            'people' => ['array'],
            'people.*' => ['nullable', 'numeric', "between:{$fewest},{$most}", 'multiple_of:0.5'],
        ], [
            'people.*.numeric' => 'Give the minutes an item takes, like 2 or 1.5.',
            'people.*.between' => "Keep each person's time between {$fewest} and {$most} minutes an item.",
            'people.*.multiple_of' => 'Give it to the half minute, like 2.5.',
        ]);

        $inRole = User::query()->holdingRole($role)->pluck('id')->all();

        $people = collect($validated['people'] ?? [])
            ->filter(fn ($minutes, $userId) => $minutes !== null && $minutes !== '' && in_array((int) $userId, $inRole, true))
            ->mapWithKeys(fn ($minutes, $userId) => [(int) $userId => (int) round($minutes * 60)])
            ->all();

        Setting::putPerItemPeople($step, $people);

        return $this->backToTab($tab, $people === []
            ? "Saved — everyone in {$role} takes the time per item above."
            : 'Saved — '.count($people).' '.(count($people) === 1 ? 'person takes their' : 'people take their').' own time per item.');
    }

    /**
     * Whether Senior Operations is alerted when someone in Data Entry hasn't
     * started anything for a while, and after how many working minutes. See
     * Setting::dataEntryIdleAlert() and App\Console\Commands\AlertIdleDataEntry.
     */
    public function updateIdleAlert(Request $request): RedirectResponse
    {
        abort_unless($request->user()->can('settings.manage'), 403, 'Your role can\'t change the idle alert.');

        [$fewest, $most] = Setting::DATA_ENTRY_IDLE_MINUTES_RANGE;

        $validated = $request->validateWithBag('idle_alert', [
            'enabled' => ['boolean'],
            'minutes' => ['required', 'integer', "between:{$fewest},{$most}"],
        ], [
            'minutes.required' => 'Give how many minutes.',
            'minutes.integer' => 'Give the minutes as a whole number, like 10.',
            'minutes.between' => "Keep it between {$fewest} and {$most} minutes.",
        ]);

        Setting::putDataEntryIdleAlert([
            'enabled' => $request->boolean('enabled'),
            'minutes' => (int) $validated['minutes'],
        ]);

        return $this->backToTab('idle-alert', 'Idle alert saved.');
    }

    /**
     * Whether Senior Operations is alerted when someone in GM Assistant hasn't
     * started anything for a while, and after how many working minutes — as
     * for Data Entry (updateIdleAlert()). See Setting::gmAssistantIdleAlert()
     * and App\Console\Commands\AlertIdleGmAssistant.
     */
    public function updateGmAssistantIdleAlert(Request $request): RedirectResponse
    {
        abort_unless($request->user()->can('settings.manage'), 403, 'Your role can\'t change the idle alert.');

        [$fewest, $most] = Setting::DATA_ENTRY_IDLE_MINUTES_RANGE;

        $validated = $request->validateWithBag('gm_assistant_idle_alert', [
            'enabled' => ['boolean'],
            'minutes' => ['required', 'integer', "between:{$fewest},{$most}"],
        ], [
            'minutes.required' => 'Give how many minutes.',
            'minutes.integer' => 'Give the minutes as a whole number, like 10.',
            'minutes.between' => "Keep it between {$fewest} and {$most} minutes.",
        ]);

        Setting::putGmAssistantIdleAlert([
            'enabled' => $request->boolean('enabled'),
            'minutes' => (int) $validated['minutes'],
        ]);

        return $this->backToTab('idle-alert', 'GM Assistant idle alert saved.');
    }

    /**
     * Who each role may start a private message with — limits[role id]:
     * limited (else anyone) and roles[] (the role ids it may write to) — see
     * Setting::messageRoles(). Admin is never limited. With settings.manage.
     */
    public function updateMessageRoles(Request $request): RedirectResponse
    {
        abort_unless($request->user()->can('settings.manage'), 403, 'Your role can\'t change who can message whom.');

        $roles = Role::query()->orderBy('name')->pluck('slug', 'id');

        $validated = $request->validateWithBag('message_roles', [
            'limits' => ['array'],
            'limits.*.limited' => ['boolean'],
            'limits.*.roles' => ['array'],
            'limits.*.roles.*' => ['integer', Rule::in($roles->keys()->all())],
        ]);

        $rules = [];

        // By slug, so renaming a role keeps its rules.
        foreach ($roles as $id => $slug) {
            $limit = $validated['limits'][$id] ?? [];

            // Admin can always message anyone.
            if ($slug === 'admin' || ! filter_var($limit['limited'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                continue;
            }

            $rules[$slug] = collect($limit['roles'] ?? [])->map(fn ($roleId) => $roles[(int) $roleId])->unique()->sort()->values()->all();
        }

        Setting::putMessageRoles($rules);

        return $this->backToTab('messaging', $rules === [] ? 'Messaging saved — every role can message anyone.' : 'Messaging saved.');
    }

    /**
     * Which roles each alert goes to — alerts[alert key][] (the role ids it's
     * switched on for; none ticked: none) — see Setting::alertRoles(). With
     * settings.manage.
     */
    public function updateAlertRoles(Request $request): RedirectResponse
    {
        abort_unless($request->user()->can('settings.manage'), 403, 'Your role can\'t change who gets which notifications.');

        $roles = Role::query()->pluck('slug', 'id');

        $validated = $request->validateWithBag('alert_roles', [
            'alerts' => ['array'],
            'alerts.*' => ['array'],
            'alerts.*.*' => ['integer', Rule::in($roles->keys()->all())],
        ]);

        // By slug, so renaming a role keeps its alerts.
        Setting::putAlertRoles(collect(Setting::ROLE_ALERTS)->map(
            fn (array $alert, string $key) => collect($validated['alerts'][$key] ?? [])->map(fn ($roleId) => $roles[(int) $roleId])->unique()->sort()->values()->all()
        )->all());

        return $this->backToTab('notifications', 'Notifications saved.');
    }

    /**
     * Whether a new RFQ's WC number has to be in the WC0000 format — and a
     * changed one. See Setting::wcFormatRequired().
     */
    public function updateWcValidation(Request $request): RedirectResponse
    {
        abort_unless($request->user()->can('settings.manage'), 403, 'Your role can\'t change the WC validation.');

        Setting::put('wc_format_required', $request->boolean('enabled') ? '1' : null);

        return $this->backToTab('wc-validation', $request->boolean('enabled') ? 'WC validation turned on.' : 'WC validation turned off.');
    }

    /**
     * Where new RFQ numbers start from — typed as RFQ1670 or just 1670; the
     * next RFQ is given it and they count on from there, never reusing a
     * number already given (Rfq::nextRfqNumber()). With settings.manage.
     */
    public function updateRfqNumbers(Request $request): RedirectResponse
    {
        abort_unless($request->user()->can('settings.manage'), 403, 'Your role can\'t change where RFQ numbers start.');

        [$lowest, $highest] = Setting::RFQ_NUMBER_START_RANGE;
        $prefix = Rfq::RFQ_NUMBER_PREFIX;

        $validated = $request->validateWithBag('rfq_numbers', [
            'start' => [
                'required', 'string', 'regex:/^('.$prefix.')?\d+$/i',
                function (string $attribute, string $value, Closure $fail) use ($lowest, $highest, $prefix) {
                    $number = (int) preg_replace('/\D/', '', $value);

                    if ($number < $lowest || $number > $highest) {
                        $fail("Give a number from {$prefix}".str_pad((string) $lowest, Rfq::RFQ_NUMBER_DIGITS, '0', STR_PAD_LEFT)." to {$prefix}{$highest}.");
                    }
                },
            ],
        ], [
            'start.required' => "Give the RFQ number to start from, like {$prefix}1670.",
            'start.regex' => "Give it as {$prefix} and a number, like {$prefix}1670 — or just 1670.",
        ]);

        $start = (int) preg_replace('/\D/', '', $validated['start']);
        Setting::putRfqNumberStart($start);
        $next = Rfq::nextRfqNumber();

        return $this->backToTab('rfq-numbers', $next === Rfq::formatRfqNumber($start)
            ? "New RFQs start from {$next}."
            : 'Saved — but '.Rfq::formatRfqNumber(Rfq::lastRfqSequence())." is already taken, so the next RFQ will be {$next}.");
    }

    /**
     * Settings → Monthly KPI: the RFQs a day expected of a Sourcing member
     * past their first 60 working days (Setting::kpiSettledRate()) — and of
     * anyone whose join date isn't given — and, since 2026-12-24, from the
     * day they're made permanent (Setting::kpiPermanentRate()), on the
     * Sourcing KPI report and the Procurement Evaluation.
     */
    public function updateKpi(Request $request): RedirectResponse
    {
        abort_unless($request->user()->can('settings.manage'), 403, 'Your role can\'t change the KPI targets.');

        [$fewest, $most] = Setting::KPI_SETTLED_RATE_RANGE;

        $validated = $request->validateWithBag('kpi', [
            'settled_rate' => ['required', 'integer', "between:{$fewest},{$most}"],
            // A page opened before it was on the form doesn't send it: that keeps what's set.
            'permanent_rate' => ['sometimes', 'required', 'integer', "between:{$fewest},{$most}"],
        ], [
            '*.required' => 'Give how many RFQs a day.',
            '*.integer' => 'Give a whole number of RFQs.',
            '*.between' => "Give a number from {$fewest} to {$most}.",
        ]);

        Setting::putKpiSettledRate((int) $validated['settled_rate']);

        if (array_key_exists('permanent_rate', $validated)) {
            Setting::putKpiPermanentRate((int) $validated['permanent_rate']);
        }

        $aDay = fn (int $rfqs) => trans_choice('1 RFQ a day is|:count RFQs a day are', $rfqs, ['count' => $rfqs]);

        return $this->backToTab('kpi', 'Saved — from their 61st working day, '.$aDay((int) $validated['settled_rate']).' expected, and once they\'re permanent, '.$aDay(Setting::kpiPermanentRate()).'.');
    }

    /**
     * Settings → Monthly KPI: who signs the Procurement Evaluation
     * (Setting::evaluationSignOff()) — the evaluated member's designation,
     * and the name and designation of each person who signs after them.
     * A signer's row left blank is dropped.
     */
    public function updateEvaluationSignOff(Request $request): RedirectResponse
    {
        abort_unless($request->user()->can('settings.manage'), 403, 'Your role can\'t change who signs the evaluation.');

        $max = Setting::EVALUATION_SIGN_OFF_MAX;

        $validated = $request->validateWithBag('signOff', [
            'designation' => ['required', 'string', "max:{$max}"],
            'signers' => ['array', 'max:4'],
            'signers.*.name' => ['nullable', 'required_with:signers.*.designation', 'string', "max:{$max}"],
            'signers.*.designation' => ['nullable', 'required_with:signers.*.name', 'string', "max:{$max}"],
        ], [
            'designation.required' => 'Give the employee\'s designation.',
            'signers.*.name.required_with' => 'Give the name of who signs as this.',
            'signers.*.designation.required_with' => 'Give their designation.',
            'max' => "Keep it to {$max} characters.",
            'signers.max' => 'Give no more than 4 people.',
        ]);

        Setting::putEvaluationSignOff([
            'designation' => trim($validated['designation']),
            'signers' => collect($validated['signers'] ?? [])
                ->filter(fn (array $signer) => filled($signer['name'] ?? null))
                ->map(fn (array $signer) => ['name' => trim($signer['name']), 'designation' => trim($signer['designation'])])
                ->values()
                ->all(),
        ]);

        return $this->backToTab('kpi', 'Saved — the Procurement Evaluation is signed by them now.');
    }

    /**
     * Adds a company holiday (Setting::holidays()) — or renames one already
     * there. It's a day off for everyone wherever time is counted.
     */
    public function storeHoliday(Request $request): RedirectResponse
    {
        abort_unless($request->user()->can('settings.manage'), 403, 'Your role can\'t change the holidays.');

        $validated = $request->validateWithBag('holidays', [
            'day' => ['required', 'date_format:Y-m-d'],
            'name' => ['nullable', 'string', 'max:80'],
        ], [
            'day.required' => 'Pick the day.',
            'day.date_format' => 'Pick the day from the calendar.',
        ]);

        $holidays = Setting::holidays();
        $holidays[$validated['day']] = trim((string) ($validated['name'] ?? ''));
        Setting::putHolidays($holidays);

        return $this->backToTab('kpi', CarbonImmutable::parse($validated['day'])->format('M d, Y').' is a holiday now.');
    }

    /**
     * Takes a day off the company holidays.
     */
    public function destroyHoliday(Request $request, string $day): RedirectResponse
    {
        abort_unless($request->user()->can('settings.manage'), 403, 'Your role can\'t change the holidays.');

        $holidays = Setting::holidays();
        abort_unless(array_key_exists($day, $holidays), 404);

        unset($holidays[$day]);
        Setting::putHolidays($holidays);

        return $this->backToTab('kpi', CarbonImmutable::parse($day)->format('M d, Y').' isn\'t a holiday any more.');
    }

    /**
     * Settings → Danger Zone: deletes every RFQ and everything with it —
     * parts, comments and their files, returns, steps (App\RfqDataEraser) —
     * for good. With rfqs.clear-data, typing CLEAR_RFQ_DATA_PHRASE and their own
     * password; logged with who and how much.
     */
    public function clearRfqData(Request $request): RedirectResponse
    {
        abort_unless($request->user()->can('rfqs.clear-data'), 403, 'Your role can\'t clear the RFQ data.');

        $request->validateWithBag('danger_zone', [
            'confirmation' => ['required', 'string', Rule::in([self::CLEAR_RFQ_DATA_PHRASE])],
            'password' => ['required', 'current_password'],
        ], [
            'confirmation.required' => 'Type '.self::CLEAR_RFQ_DATA_PHRASE.' to confirm.',
            'confirmation.in' => 'Type '.self::CLEAR_RFQ_DATA_PHRASE.' exactly — in capitals — to confirm.',
            'password.required' => 'Enter your password to confirm.',
            'password.current_password' => 'That isn\'t your password.',
        ]);

        $counts = RfqDataEraser::clear();

        Log::warning('An Admin cleared all RFQ data.', [
            'admin_id' => $request->user()->id,
            'admin' => $request->user()->email,
            'rows' => $counts,
            'ip' => $request->ip(),
        ]);

        $rfqs = $counts['rfqs'] ?? 0;

        return $this->backToTab('danger-zone', trans_choice('Cleared 1 RFQ and everything with it.|Cleared :count RFQs and everything with them.', $rfqs, ['count' => number_format($rfqs)])
            .' The next RFQ will be '.Rfq::nextRfqNumber().'.');
    }

    /**
     * Adds a range of someone's own working time on top of everyone's
     * working hours — on the days picked, from one time to a later one that
     * day, counting from the day given (today, or earlier for time already
     * worked that way). For the people whose time is tracked
     * (AttendanceSheet::people()). Refused when it overlaps one of theirs
     * that still counts: the two would count as one longer range. See
     * ExtraWorkingHour.
     */
    public function storeExtraHours(Request $request): RedirectResponse
    {
        abort_unless($request->user()->can('settings.manage'), 403, 'Your role can\'t change anyone\'s working hours.');

        $validated = $request->validateWithBag('extra_hours', [
            'user_id' => ['required', 'integer', Rule::in(AttendanceSheet::people()->pluck('id'))],
            'days' => ['required', 'array', 'min:1'],
            'days.*' => ['string', Rule::in(Setting::WEEKDAYS)],
            'start' => ['required', 'date_format:H:i'],
            'end' => ['required', 'date_format:H:i', 'after:start'],
            'starts_on' => ['required', 'date_format:Y-m-d'],
        ], [
            'user_id.required' => 'Pick who it\'s for.',
            'user_id.in' => 'Extra hours are for Sourcing, Data Entry and GM Assistant people.',
            'days.required' => 'Pick at least one day.',
            'start.required' => 'Give the time it starts.',
            'end.required' => 'Give the time it ends.',
            'start.date_format' => 'Give a time like 19:00.',
            'end.date_format' => 'Give a time like 20:00.',
            'end.after' => 'It has to end after it starts, the same day — one that runs past midnight is two ranges.',
            'starts_on.required' => 'Give the day it counts from.',
            'starts_on.date_format' => 'Give the day it counts from, like 2026-10-12.',
        ]);

        $overlapping = ExtraWorkingHour::query()->current()
            ->where('user_id', (int) $validated['user_id'])
            ->overlapping($validated['days'], $validated['start'], $validated['end'])
            ->with('user')
            ->orderBy('start')
            ->first();

        if ($overlapping !== null) {
            throw ValidationException::withMessages([
                'start' => "{$overlapping->user->name} already has extra hours then: {$overlapping->daysLabel()}, {$overlapping->start}–{$overlapping->end}. Remove those first, or pick hours that don't overlap.",
            ])->errorBag('extra_hours');
        }

        $range = ExtraWorkingHour::query()->create([
            'user_id' => (int) $validated['user_id'],
            'days' => array_values(array_intersect(Setting::WEEKDAYS, $validated['days'])),
            'start' => $validated['start'],
            'end' => $validated['end'],
            'starts_on' => $validated['starts_on'],
            'created_by' => $request->user()->id,
        ]);

        return $this->backToExtraHours($request, "Extra hours added for {$range->user->name}: {$range->daysLabel()}, {$range->start}–{$range->end}.");
    }

    /**
     * Takes away one of someone's extra ranges from now on: ended, not
     * deleted, so the time it counted until now stays counted.
     */
    public function destroyExtraHours(Request $request, ExtraWorkingHour $extraHours): RedirectResponse
    {
        abort_unless($request->user()->can('settings.manage'), 403, 'Your role can\'t change anyone\'s working hours.');
        abort_if($extraHours->ended_at !== null, 404);

        $extraHours->update(['ended_at' => now()]);

        return $this->backToExtraHours($request, "Extra hours removed for {$extraHours->user->name} — from now on; time already worked in them still counts.");
    }

    /**
     * Back to where extra hours were changed from: the Users page (return_to
     * "users"), just as it was, or Settings → Extra Hours.
     */
    private function backToExtraHours(Request $request, string $status): RedirectResponse
    {
        return $request->input('return_to') === 'users'
            ? back()->with('status', $status)
            : $this->backToTab('extra-hours', $status);
    }

    /**
     * The targets[] sent — one per priority in $defaults, in hours, to the
     * quarter hour, within Setting::TARGET_RANGE — validated into error bag
     * $bag, and turned into minutes.
     *
     * @param  array<string, int>  $defaults
     * @return array<string, int>
     */
    private function validatedTargets(Request $request, string $bag, array $defaults): array
    {
        [$fewest, $most] = array_map(fn (int $minutes) => $minutes / 60, Setting::TARGET_RANGE);
        $rules = [];
        $attributes = [];

        foreach (array_keys($defaults) as $priority) {
            $rules["targets.{$priority}"] = ['required', 'numeric', "between:{$fewest},{$most}", 'multiple_of:0.25'];
            $attributes["targets.{$priority}"] = "the {$priority} target";
        }

        $validated = $request->validateWithBag($bag, $rules, [
            'required' => 'Give :attribute.',
            'numeric' => 'Give :attribute in hours, like 4 or 1.5.',
            'between' => "Keep :attribute between {$fewest} and {$most} hours.",
            'multiple_of' => 'Give :attribute to the quarter hour, like 1.25.',
        ], $attributes);

        return collect($validated['targets'])
            ->map(fn ($hours) => (int) round($hours * 60))
            ->all();
    }

    /**
     * The time a half day off takes: the morning off and the afternoon off,
     * each from a time to a later one. On a half day the attendance sheet has
     * someone off one of them, the time that falls in it doesn't count. See
     * Setting::halfDayOff().
     */
    public function updateHalfDay(Request $request): RedirectResponse
    {
        abort_unless($request->user()->can('settings.manage'), 403, 'Your role can\'t change the half day.');

        $rules = [];
        $attributes = [];

        foreach (['morning' => 'the morning off', 'afternoon' => 'the afternoon off'] as $half => $name) {
            $rules["halves.{$half}.start"] = ['required', 'date_format:H:i'];
            $rules["halves.{$half}.end"] = ['required', 'date_format:H:i'];
            $attributes["halves.{$half}.start"] = "when {$name} starts";
            $attributes["halves.{$half}.end"] = "when {$name} ends";
        }

        $validated = Validator::make($request->all(), $rules, [
            'required' => 'Give :attribute.',
            'date_format' => 'Give :attribute as a time, like 08:30.',
        ], $attributes)->after(function (ValidatorInstance $validator) {
            foreach (['morning' => 'The morning off', 'afternoon' => 'The afternoon off'] as $half => $name) {
                $times = $validator->getData()['halves'][$half] ?? [];

                // Zero-padded "HH:MM" (date_format:H:i) compares in time order as a string.
                if (! $validator->errors()->hasAny(["halves.{$half}.start", "halves.{$half}.end"]) && $times['end'] <= $times['start']) {
                    $validator->errors()->add("halves.{$half}.end", "{$name} has to end after it starts.");
                }
            }
        })->validateWithBag('half_day');

        Setting::putHalfDayOff(collect($validated['halves'])
            ->map(fn (array $times) => ['start' => $times['start'], 'end' => $times['end']])
            ->all());

        return $this->backToTab('half-day', 'Half day saved.');
    }

    /**
     * What a working day's times have to make sense together as: finishing
     * after it starts, and a lunch given whole (or not at all) that ends after
     * it starts and sits inside the working hours. Only checked where each
     * time is well-formed — a malformed one already has its own error.
     */
    private function checkWorkingDays(ValidatorInstance $validator): void
    {
        foreach (Setting::WEEKDAYS as $day) {
            $times = $validator->getData()['days'][$day] ?? [];
            $dayName = ucfirst($day);
            $key = fn (string $field) => "days.{$day}.{$field}";

            if (! filter_var($times['working'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                continue;
            }

            if (collect(['start', 'end', 'lunch_start', 'lunch_end'])->contains(fn (string $field) => $validator->errors()->has($key($field)))) {
                continue;
            }

            [$start, $end] = [$times['start'], $times['end']];
            [$lunchStart, $lunchEnd] = [$times['lunch_start'] ?? null, $times['lunch_end'] ?? null];

            // Zero-padded "HH:MM" (date_format:H:i) compares in time order as a string.
            if ($end <= $start) {
                $validator->errors()->add($key('end'), "{$dayName} has to finish after it starts.");

                continue;
            }

            if (filled($lunchStart) !== filled($lunchEnd)) {
                $validator->errors()->add($key(filled($lunchStart) ? 'lunch_end' : 'lunch_start'), "Give both ends of {$dayName}'s lunch, or neither.");
            } elseif (filled($lunchStart) && $lunchEnd <= $lunchStart) {
                $validator->errors()->add($key('lunch_end'), "{$dayName}'s lunch has to end after it starts.");
            } elseif (filled($lunchStart) && ($lunchStart < $start || $lunchEnd > $end)) {
                $validator->errors()->add($key('lunch_start'), "{$dayName}'s lunch has to fall within its working hours.");
            }
        }
    }

    /**
     * Back to the Settings page, on the tab the form was saved from, with a
     * word that it was.
     */
    private function backToTab(string $tab, string $status): RedirectResponse
    {
        return redirect()->route('admin.settings.edit')->with([
            'status' => $status,
            'settings_tab' => $tab,
        ]);
    }
}
