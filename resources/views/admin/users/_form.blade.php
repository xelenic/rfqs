{{--
    $mode: 'create' | 'edit'. $idPrefix: unique DOM id/error-bag prefix so the
    two modals (create + edit) never collide, since both include this partial
    on the same page. Fields are populated client-side (admin.js) when opening
    the edit modal, or by old() — scoped to whichever modal actually failed
    validation — when redisplaying errors.
--}}
@php
    $showOld = old('user_id') ? $idPrefix === 'edit' : ($errors->create->any() && $idPrefix === 'create');
@endphp

<div class="row g-3">
    <div class="col-md-6">
        <label for="{{ $idPrefix }}-name" class="form-label">Full name</label>
        <input type="text" name="name" id="{{ $idPrefix }}-name" class="form-control @error('name', $idPrefix) is-invalid @enderror"
               value="{{ $showOld ? old('name') : '' }}" required>
        @error('name', $idPrefix)
            <div class="invalid-feedback">{{ $message }}</div>
        @enderror
    </div>

    <div class="col-md-6">
        <label for="{{ $idPrefix }}-email" class="form-label">Email address</label>
        <input type="email" name="email" id="{{ $idPrefix }}-email" class="form-control @error('email', $idPrefix) is-invalid @enderror"
               value="{{ $showOld ? old('email') : '' }}" required>
        @error('email', $idPrefix)
            <div class="invalid-feedback">{{ $message }}</div>
        @enderror
    </div>

    {{-- Their three-digit employee number: no two active people share one,
         but a deactivated person's is free to give again (UserController::employeeNumberRules()). --}}
    <div class="col-md-6">
        <label for="{{ $idPrefix }}-employee_number" class="form-label">Employee number <span class="text-muted-soft fw-normal">(optional)</span></label>
        <input type="text" name="employee_number" id="{{ $idPrefix }}-employee_number" class="form-control @error('employee_number', $idPrefix) is-invalid @enderror"
               value="{{ $showOld ? old('employee_number') : '' }}" inputmode="numeric" pattern="[0-9]{3}" maxlength="3" placeholder="e.g. 007"
               title="Exactly 3 digits" autocomplete="off">
        @error('employee_number', $idPrefix)
            <div class="invalid-feedback">{{ $message }}</div>
        @enderror
        <div class="form-text">Exactly 3 digits. A deactivated person's number can be given to someone new.</div>
    </div>

    {{-- The day they joined the company — what the Sourcing KPI report
         counts their tenure from (not when this account was made). --}}
    <div class="col-md-6">
        <label for="{{ $idPrefix }}-joined_on" class="form-label">Joined on <span class="text-muted-soft fw-normal">(optional)</span></label>
        <input type="date" name="joined_on" id="{{ $idPrefix }}-joined_on" class="form-control @error('joined_on', $idPrefix) is-invalid @enderror"
               value="{{ $showOld ? old('joined_on') : '' }}">
        @error('joined_on', $idPrefix)
            <div class="invalid-feedback">{{ $message }}</div>
        @enderror
        <div class="form-text">The day they started with the company. The Sourcing KPI report counts their daily RFQ target from it.</div>
    </div>

    {{-- The day their probation ended (users.permanent_on): from it the
         Sourcing KPI report and the Procurement Evaluation expect
         Setting::kpiPermanentRate() RFQs a day of them. --}}
    <div class="col-md-6">
        <label for="{{ $idPrefix }}-permanent_on" class="form-label">Permanent from <span class="text-muted-soft fw-normal">(optional)</span></label>
        <input type="date" name="permanent_on" id="{{ $idPrefix }}-permanent_on" class="form-control @error('permanent_on', $idPrefix) is-invalid @enderror"
               value="{{ $showOld ? old('permanent_on') : '' }}">
        @error('permanent_on', $idPrefix)
            <div class="invalid-feedback">{{ $message }}</div>
        @enderror
        <div class="form-text">The day their probation ended and they were made permanent. Leave it blank while they're on probation.</div>
    </div>

    {{-- A Sourcing member's expected RFQ count — the same figure as the
         Expected RFQ count card on their page (SourcingExpectedRfq), shown
         while Sourcing is ticked (admin.js, data-shown-for-roles). With
         users.sourcing-setup (UserController::saveExpectedRfqs()). --}}
    @can('users.sourcing-setup')
        @php
            $sourcingSlug = \App\Models\Role::slugFor('Sourcing');
            $showsExpected = $showOld && $roles->whereIn('name', (array) old('roles', []))->where('slug', $sourcingSlug)->isNotEmpty();
            $expectedOld = $showOld ? old('expected_rfqs') : null;
            $expectedOld = $expectedOld === null || $expectedOld === '' ? null : (int) $expectedOld;
        @endphp
        <div @class(['col-md-6', 'd-none' => ! $showsExpected]) data-shown-for-roles="{{ $sourcingSlug }}">
            <label for="{{ $idPrefix }}-expected_rfqs" class="form-label">Expected RFQs a working day <span class="text-muted-soft fw-normal">(optional)</span></label>
            <select name="expected_rfqs" id="{{ $idPrefix }}-expected_rfqs" class="form-select @error('expected_rfqs', $idPrefix) is-invalid @enderror">
                <option value="" @selected($expectedOld === null)>None</option>
                @foreach (range(0, max(\App\Models\SourcingDayFigure::EXPECTED_RFQS_CHOICES, $expectedOld ?? 0)) as $count)
                    <option value="{{ $count }}" @selected($expectedOld === $count)>{{ $count }}</option>
                @endforeach
            </select>
            @error('expected_rfqs', $idPrefix)
                <div class="invalid-feedback">{{ $message }}</div>
            @enderror
            <div class="form-text">For Sourcing: how many RFQs they're expected to hand in on a working day. The Sourcing Summary shows it for them. A change counts from today.</div>
        </div>
    @endcan

    {{-- A Business Development person's usual expected RFQs a month — the
         same figure as the Expected RFQs a month card on their page
         (BdExpectedRfqVersion), shown while Business Development is ticked.
         With reports.bd-expected-rfqs (UserController::saveBdExpectedRfqs()). --}}
    @if (auth()->user()->canSetBdExpectedRfqs())
        @php
            $bdSlug = \App\Models\Role::slugFor('Business Development');
            $showsMonthly = $showOld && $roles->whereIn('name', (array) old('roles', []))->where('slug', $bdSlug)->isNotEmpty();
        @endphp
        <div @class(['col-md-6', 'd-none' => ! $showsMonthly]) data-shown-for-roles="{{ $bdSlug }}">
            <label for="{{ $idPrefix }}-bd_expected_rfqs" class="form-label">Expected RFQs a month <span class="text-muted-soft fw-normal">(optional)</span></label>
            <input type="number" name="bd_expected_rfqs" id="{{ $idPrefix }}-bd_expected_rfqs" min="0" max="{{ \App\Models\BdExpectedRfq::MAX_EXPECTED }}" step="1" inputmode="numeric"
                   value="{{ $showOld ? old('bd_expected_rfqs') : '' }}"
                   class="form-control @error('bd_expected_rfqs', $idPrefix) is-invalid @enderror">
            @error('bd_expected_rfqs', $idPrefix)
                <div class="invalid-feedback">{{ $message }}</div>
            @enderror
            <div class="form-text">For Business Development: how many RFQs they're expected to close a month. It counts from this month on, every month, until it's changed.</div>
        </div>
    @endif

    @if ($mode === 'edit' && ! auth()->user()->can('users.set-password'))
        {{-- Only with users.set-password is someone's password set; anyone
             else sends a link (the envelope on the list). --}}
    @elseif ($mode === 'edit')
        <div class="col-md-6">
            <label for="{{ $idPrefix }}-password" class="form-label">
                Password <span class="text-muted-soft fw-normal">(leave blank to keep current)</span>
            </label>
            <input type="password" name="password" id="{{ $idPrefix }}-password" class="form-control @error('password', $idPrefix) is-invalid @enderror" autocomplete="new-password">
            @error('password', $idPrefix)
                <div class="invalid-feedback">{{ $message }}</div>
            @enderror
        </div>

        <div class="col-md-6">
            <label for="{{ $idPrefix }}-password_confirmation" class="form-label">Confirm password</label>
            <input type="password" name="password_confirmation" id="{{ $idPrefix }}-password_confirmation" class="form-control" autocomplete="new-password">
        </div>
    @else
        {{-- How a new account signs in: by default its person sets their own
             password from the email it sends; with users.set-password one can be set instead,
             and no email goes (Admin\UserController::store()). admin.js
             shows the password fields for that choice alone. --}}
        @php
            $canSetPassword = auth()->user()->can('users.set-password');
            $setsPassword = $canSetPassword && $showOld && old('sign_in') === 'password';
        @endphp
        @if ($canSetPassword)
            <div class="col-12">
                <label class="form-label d-block mb-2">How they'll sign in</label>
                <div class="d-flex flex-column flex-sm-row gap-2 js-sign-in-choice">
                    <label class="sign-in-option" for="{{ $idPrefix }}-sign-in-email">
                        <input class="form-check-input" type="radio" name="sign_in" id="{{ $idPrefix }}-sign-in-email" value="email_link" @checked(! $setsPassword)>
                        <span>
                            <span class="fw-semibold d-block"><i class="bi bi-envelope-check"></i> Email them a link</span>
                            <span class="small text-muted-soft">They set their own password.</span>
                        </span>
                    </label>
                    <label class="sign-in-option" for="{{ $idPrefix }}-sign-in-password">
                        <input class="form-check-input" type="radio" name="sign_in" id="{{ $idPrefix }}-sign-in-password" value="password" @checked($setsPassword)>
                        <span>
                            <span class="fw-semibold d-block"><i class="bi bi-key"></i> Set a password now</span>
                            <span class="small text-muted-soft">You give it to them — no email is sent.</span>
                        </span>
                    </label>
                </div>
                @error('sign_in', $idPrefix)
                    <div class="text-danger small mt-2">{{ $message }}</div>
                @enderror
            </div>
        @endif

        <div @class(['col-12 js-sign-in-email', 'd-none' => $setsPassword])>
            <div class="alert alert-info d-flex gap-2 align-items-start py-2 mb-0">
                <i class="bi bi-envelope-check mt-1"></i>
                <div class="small">They'll get an email at this address with a link to set their own password — it works for {{ \App\Notifications\AccountCreated::LINK_DAYS }} days.</div>
            </div>
        </div>

        @if ($canSetPassword)
            <div @class(['col-md-6 js-sign-in-password', 'd-none' => ! $setsPassword])>
                <label for="{{ $idPrefix }}-password" class="form-label">Password</label>
                <input type="password" name="password" id="{{ $idPrefix }}-password" class="form-control @error('password', $idPrefix) is-invalid @enderror"
                       autocomplete="new-password" minlength="8" @required($setsPassword) @disabled(! $setsPassword)>
                @error('password', $idPrefix)
                    <div class="invalid-feedback">{{ $message }}</div>
                @enderror
            </div>

            <div @class(['col-md-6 js-sign-in-password', 'd-none' => ! $setsPassword])>
                <label for="{{ $idPrefix }}-password_confirmation" class="form-label">Confirm password</label>
                <input type="password" name="password_confirmation" id="{{ $idPrefix }}-password_confirmation" class="form-control"
                       autocomplete="new-password" @required($setsPassword) @disabled(! $setsPassword)>
            </div>
        @endif
    @endif

    <div class="col-12">
        <label class="form-label d-block mb-2">Roles</label>

        @if ($roles->isEmpty())
            <p class="text-muted-soft mb-0">No roles have been created yet.</p>
        @else
            <div class="role-pick-grid">
                @foreach ($roles as $role)
                    @php
                        $checked = $showOld && in_array($role->name, old('roles', []));
                    @endphp
                    <label class="role-pick-card {{ $checked ? 'selected' : '' }}" for="{{ $idPrefix }}-role-{{ $role->id }}">
                        <input type="checkbox" class="role-pick-input" name="roles[]"
                               id="{{ $idPrefix }}-role-{{ $role->id }}"
                               value="{{ $role->name }}" data-role-slug="{{ $role->slug }}" {{ $checked ? 'checked' : '' }}>
                        <span class="role-pick-check"><i class="bi bi-check-circle-fill"></i></span>
                        <span class="role-pick-name">{{ $role->name }}</span>
                        @if ($role->description)
                            <span class="role-pick-desc">{{ str($role->description)->limit(60) }}</span>
                        @endif
                        @unless ($role->is_active)
                            <span class="role-pick-inactive">Inactive</span>
                        @endunless
                    </label>
                @endforeach
            </div>
            @if ($errors->getBag($idPrefix)->has('roles.*'))
                <div class="text-danger small mt-2">{{ $errors->getBag($idPrefix)->first('roles.*') }}</div>
            @endif
        @endif
    </div>

    {{-- The job categories they take on, as tags — for Sourcing and Data Entry
         (User::JOB_CATEGORY_TAG_ROLES): shown while one of those roles is
         ticked (admin.js, .js-job-category-tags); anyone else is saved with
         none (UserController::syncJobCategories()). Typing in the field
         drops down the categories that match (the JSON below); picking one
         adds it as a tag, a hidden job_categories[] id with an × to take it
         off (admin.js, .js-category-tag-picker). --}}
    @php
        $jobCategories ??= collect();
        $tagRoles = array_map(\App\Models\Role::slugFor(...), \App\Models\User::JOB_CATEGORY_TAG_ROLES);
        $pickedCategories = $showOld
            ? collect((array) old('job_categories', []))->map(fn ($id) => $jobCategories->firstWhere('id', (int) $id))->filter()->unique('id')
            : collect();
        $showsTags = $showOld && $roles->whereIn('name', (array) old('roles', []))->whereIn('slug', $tagRoles)->isNotEmpty();
    @endphp
    <div @class(['col-12 js-job-category-tags', 'd-none' => ! $showsTags]) data-tag-roles="{{ implode('|', $tagRoles) }}">
        <label class="form-label" for="{{ $idPrefix }}-category-search">Job categories <span class="text-muted-soft fw-normal">(the work they take on)</span></label>
        @if ($jobCategories->isEmpty())
            <p class="text-muted-soft small mb-0">No job categories yet — add them on Job Categories.</p>
        @else
            <div class="category-tag-picker js-category-tag-picker">
                <div class="form-control category-tag-box">
                    <span class="category-tag-chips js-category-tag-chips">
                        @foreach ($pickedCategories as $category)
                            <span class="category-tag-chip" data-category-id="{{ $category->id }}">
                                <i class="bi bi-tag"></i> {{ $category->name }}
                                <input type="hidden" name="job_categories[]" value="{{ $category->id }}">
                                <button type="button" class="category-tag-remove js-category-tag-remove" aria-label="Remove {{ $category->name }}"><i class="bi bi-x"></i></button>
                            </span>
                        @endforeach
                    </span>
                    <input type="text" class="category-tag-input js-category-tag-input" id="{{ $idPrefix }}-category-search"
                           placeholder="Type a category…" autocomplete="off" role="combobox" aria-autocomplete="list"
                           aria-expanded="false" aria-controls="{{ $idPrefix }}-category-options">
                </div>
                <div class="category-tag-menu js-category-tag-menu" id="{{ $idPrefix }}-category-options" role="listbox" hidden></div>
                <script type="application/json" class="js-category-tag-options">{!! json_encode($jobCategories->map(fn ($category) => ['id' => $category->id, 'name' => $category->name])->values(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!}</script>
            </div>
            <div class="form-text">For Sourcing and Data Entry — type a category's name and pick it to add it as a tag.</div>
            @if ($errors->getBag($idPrefix)->has('job_categories.*'))
                <div class="text-danger small mt-2">{{ $errors->getBag($idPrefix)->first('job_categories.*') }}</div>
            @endif
        @endif
    </div>
</div>
