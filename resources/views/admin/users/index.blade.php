@extends('layouts.app')

@section('title', 'Users')

@section('content')
    <div class="card">
        <div class="card-header d-flex align-items-center justify-content-between flex-wrap gap-2">
            {{-- Search, and narrow by state, employee number or role; sort by
                 name, employee number or role either way (UserController::SORTS)
                 — here, or by a column's heading. --}}
            <form method="GET" class="d-flex flex-wrap align-items-center gap-2 user-filters">
                <input type="search" name="search" value="{{ $search }}" class="form-control form-control-sm" placeholder="Search name, email or employee no." aria-label="Search" style="min-width:220px;">
                <input type="text" name="employee_number" value="{{ $employeeNumber }}" class="form-control form-control-sm" placeholder="Employee no."
                       aria-label="Employee number starts with" inputmode="numeric" pattern="[0-9]{1,3}" maxlength="3" style="width:120px;">
                <select name="role" class="form-select form-select-sm w-auto" aria-label="Role" onchange="this.form.submit()">
                    <option value="">All roles</option>
                    @foreach ($filterRoles as $role)
                        <option value="{{ $role->id }}" @selected($roleId === $role->id)>{{ $role->name }}</option>
                    @endforeach
                </select>
                {{-- Everyone, or just the active or the deactivated accounts. --}}
                <select name="state" class="form-select form-select-sm w-auto" aria-label="Show" onchange="this.form.submit()">
                    <option value="" @selected($state === null)>Everyone</option>
                    <option value="active" @selected($state === 'active')>Active</option>
                    <option value="deactivated" @selected($state === 'deactivated')>Deactivated{{ $deactivatedCount ? " ({$deactivatedCount})" : '' }}</option>
                </select>
                <select name="sort" class="form-select form-select-sm w-auto" aria-label="Sort by" onchange="this.form.submit()">
                    <option value="" @selected($sort === null)>Sort: Newest first</option>
                    @foreach (\App\Http\Controllers\Admin\UserController::SORTS as $key => $label)
                        <option value="{{ $key }}" @selected($sort === $key)>Sort: {{ $label }}</option>
                    @endforeach
                </select>
                <select name="dir" class="form-select form-select-sm w-auto" aria-label="Order" onchange="this.form.submit()" @disabled($sort === null)>
                    <option value="asc" @selected(! $descending)>{{ in_array($sort, ['name', 'role'], true) ? 'A–Z' : 'Ascending' }}</option>
                    <option value="desc" @selected($descending)>{{ in_array($sort, ['name', 'role'], true) ? 'Z–A' : 'Descending' }}</option>
                </select>
                <button class="btn btn-sm btn-outline-secondary" type="submit" aria-label="Apply"><i class="bi bi-search"></i></button>
                @if ($search !== '' || $employeeNumber !== '' || $roleId || $state || $sort)
                    <a href="{{ route('admin.users.index') }}" class="btn btn-sm btn-link text-decoration-none">Clear</a>
                @endif
            </form>

            @can('users.create')
                <button type="button" class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#createUserModal">
                    <i class="bi bi-plus-lg"></i> Add user
                </button>
            @endcan
        </div>

        <div class="table-responsive">
            <table class="table table-hover mb-0">
                <thead>
                    <tr>
                        @include('admin.reports.performance._sort_th', ['key' => 'name', 'label' => 'Name'])
                        @include('admin.reports.performance._sort_th', ['key' => 'employee_number', 'label' => 'Employee no.'])
                        <th>Email</th>
                        @include('admin.reports.performance._sort_th', ['key' => 'role', 'label' => 'Roles'])
                        <th>Joined</th>
                        <th class="text-end">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($users as $user)
                        @php
                            // Sourcing, Data Entry and GM Assistant: their time is tracked,
                            // so they can have extra hours (ExtraWorkingHour) — Admin sets them.
                            $hasTrackedTime = $user->rolesAmong(array_keys(\App\Models\RfqStep::ROLE_STEPS))->isNotEmpty();
                        @endphp
                        <tr @class(['is-deactivated' => $user->isDeactivated()])>
                            <td class="fw-semibold">
                                <a href="{{ route('admin.users.show', $user) }}" class="user-name-link">{{ $user->name }}</a>
                                @if ($user->isDeactivated())
                                    <span class="badge badge-soft-danger ms-1" title="Deactivated {{ $user->deactivated_at->toBusinessTimezone()->format('M d, Y g:i A') }} — they can't sign in">
                                        <i class="bi bi-slash-circle"></i> Deactivated
                                    </span>
                                @endif
                                @if ($hasTrackedTime && $user->extraWorkingHours->isNotEmpty())
                                    <div class="d-flex flex-wrap gap-1 mt-1">
                                        @foreach ($user->extraWorkingHours as $range)
                                            <span class="badge badge-soft-info fw-normal" title="Extra hours, counting from {{ $range->starts_on->format('M d, Y') }}">
                                                <i class="bi bi-moon-stars"></i> {{ $range->daysLabel() }} {{ $range->start }}–{{ $range->end }}
                                            </span>
                                        @endforeach
                                    </div>
                                @endif
                            </td>
                            <td>
                                @if ($user->employee_number)
                                    {{ $user->employee_number }}
                                @else
                                    <span class="text-muted-soft">—</span>
                                @endif
                            </td>
                            <td>{{ $user->email }}</td>
                            <td>
                                @forelse ($user->roles as $role)
                                    <span class="badge badge-soft-primary">{{ $role->name }}</span>
                                @empty
                                    <span class="badge badge-soft-secondary">No role</span>
                                @endforelse
                                {{-- The job categories they take on (Sourcing, Data Entry). --}}
                                @if ($user->jobCategories->isNotEmpty())
                                    <div class="job-category-tag-list mt-1" data-job-categories="{{ $user->id }}">
                                        @foreach ($user->jobCategories as $category)
                                            <span class="badge badge-soft-secondary fw-normal"><i class="bi bi-tag"></i> {{ $category->name }}</span>
                                        @endforeach
                                    </div>
                                @endif
                            </td>
                            <td class="text-muted-soft">{{ $user->created_at->toBusinessTimezone()->format('M d, Y') }}</td>
                            <td class="text-end">
                                {{-- Everything to do with them, in one menu. Only an Admin touches
                                     an Admin's account (UserController). Fixed, so the table's
                                     scrolling doesn't cut it off. --}}
                                @php $canManage = auth()->user()->hasRole('Admin') || ! $user->hasRole('Admin'); @endphp
                                <div class="dropdown user-options">
                                    <button class="btn btn-sm btn-outline-secondary dropdown-toggle" type="button" data-bs-toggle="dropdown"
                                            data-bs-popper-config='{"strategy":"fixed"}' aria-expanded="false" aria-label="Options for {{ $user->name }}">
                                        <i class="bi bi-three-dots"></i> Options
                                    </button>
                                    <ul class="dropdown-menu dropdown-menu-end shadow-sm">
                                        <li><h6 class="dropdown-header">{{ $user->name }}</h6></li>
                                        <li>
                                            <a class="dropdown-item" href="{{ route('admin.users.show', $user) }}">
                                                <i class="bi bi-eye"></i> View details
                                            </a>
                                        </li>
                                        @if ($canManage && auth()->user()->can('users.edit'))
                                            <li>
                                                <button type="button" class="dropdown-item js-edit-user"
                                                        data-bs-toggle="modal" data-bs-target="#editUserModal"
                                                        data-action="{{ route('admin.users.update', $user) }}"
                                                        data-id="{{ $user->id }}"
                                                        data-name="{{ $user->name }}"
                                                        data-email="{{ $user->email }}"
                                                        data-employee-number="{{ $user->employee_number }}"
                            data-joined-on="{{ $user->joined_on?->toDateString() }}"
                            data-permanent-on="{{ $user->permanent_on?->toDateString() }}"
                            data-expected-rfqs="{{ $expectedRfqs[$user->id] ?? '' }}"
                            data-bd-expected-rfqs="{{ $bdExpectedRfqs[$user->id] ?? '' }}"
                                                        data-roles="{{ $user->roles->pluck('name')->join(',') }}"
                            data-categories="{{ $user->jobCategories->pluck('id')->join(',') }}">
                                                    <i class="bi bi-pencil"></i> Edit
                                                </button>
                                            </li>
                                        @endif
                                        @if ($hasTrackedTime && auth()->user()->can('settings.manage'))
                                            <li>
                                                <button type="button" class="dropdown-item" data-bs-toggle="modal" data-bs-target="#extraHoursModal-{{ $user->id }}">
                                                    <i class="bi bi-moon-stars"></i> Extra hours
                                                </button>
                                            </li>
                                        @endif
                                        {{-- A fresh set-password email — for a link that expired or went astray. --}}
                                        @if ($canManage && auth()->user()->can('users.create') && ! $user->isDeactivated())
                                            <li>
                                                <form action="{{ route('admin.users.password-link', $user) }}" method="POST"
                                                      data-confirm="Email {{ $user->name }} a link to set their password? Any link sent before stops working.">
                                                    @csrf
                                                    <button type="submit" class="dropdown-item">
                                                        <i class="bi bi-envelope"></i> Send password link
                                                    </button>
                                                </form>
                                            </li>
                                        @endif
                                        {{-- An Admin signing in as them (App\Impersonation) — not as another Admin. --}}
                                        @if (\App\Impersonation::canStart(auth()->user(), $user))
                                            <li>
                                                <form action="{{ route('admin.users.impersonate', $user) }}" method="POST"
                                                      data-confirm="Sign in as {{ $user->name }}? You'll see the panel as they do, and whatever you do is done as them. Use &quot;Back to your account&quot; at the top to return.">
                                                    @csrf
                                                    <button type="submit" class="dropdown-item">
                                                        <i class="bi bi-incognito"></i> Log in as {{ $user->name }}
                                                    </button>
                                                </form>
                                            </li>
                                        @endif
                                        {{-- Deactivating keeps the account and its history; nobody signs in with it. --}}
                                        @if (auth()->user()->can('users.deactivate') && ! auth()->user()->is($user))
                                            <li>@include('admin.users._deactivate_button', ['user' => $user, 'asMenuItem' => true])</li>
                                        @endif
                                        @can('users.delete')
                                            <li><hr class="dropdown-divider"></li>
                                            <li>
                                                <form action="{{ route('admin.users.destroy', $user) }}" method="POST" data-confirm="Delete this user?">
                                                    @csrf
                                                    @method('DELETE')
                                                    <button type="submit" class="dropdown-item text-danger">
                                                        <i class="bi bi-trash"></i> Delete
                                                    </button>
                                                </form>
                                            </li>
                                        @endcan
                                    </ul>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="text-center text-muted-soft py-4">No users found.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if ($users->hasPages())
            <div class="card-footer bg-white">
                {{ $users->links() }}
            </div>
        @endif
    </div>

    {{-- Add user modal --}}
    <div class="modal fade" id="createUserModal" tabindex="-1" aria-labelledby="createUserModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-centered">
            <div class="modal-content">
                <form method="POST" action="{{ route('admin.users.store') }}">
                    @csrf
                    <div class="modal-header">
                        <h5 class="modal-title" id="createUserModalLabel">Add user</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        @include('admin.users._form', ['mode' => 'create', 'idPrefix' => 'create', 'roles' => $roles])
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                        @php $createSetsPassword = $errors->create->any() && old('sign_in') === 'password' && auth()->user()->can('users.set-password'); @endphp
                        <button type="submit" class="btn btn-primary js-sign-in-submit">
                            <span class="js-sign-in-email-label @if ($createSetsPassword) d-none @endif"><i class="bi bi-envelope-check"></i> Create and email them</span>
                            <span class="js-sign-in-password-label @unless ($createSetsPassword) d-none @endunless"><i class="bi bi-person-plus"></i> Create user</span>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    {{-- Edit user modal (shared — populated via JS per row, see public/js/admin.js) --}}
    @include('admin.users._edit_modal')

    {{-- Each tracked person's Extra hours window — with settings.manage. --}}
    @if (auth()->user()->can('settings.manage'))
        @foreach ($users as $user)
            @if ($user->rolesAmong(array_keys(\App\Models\RfqStep::ROLE_STEPS))->isNotEmpty())
                @include('admin.users._extra_hours_modal', ['user' => $user])
            @endif
        @endforeach
    @endif

    {{-- Extra hours that didn't go in: their window open again, as it was sent. --}}
    @if ($errors->extra_hours->any() && old('return_to') === 'users')
        @push('scripts')
            <script>
                document.addEventListener('DOMContentLoaded', function () {
                    var modalEl = document.getElementById(@json('extraHoursModal-'.old('user_id')));
                    if (modalEl) {
                        bootstrap.Modal.getOrCreateInstance(modalEl).show();
                    }
                });
            </script>
        @endpush
    @endif

    @if ($errors->create->any() || $errors->edit->any())
        @push('scripts')
            <script>
                document.addEventListener('DOMContentLoaded', function () {
                    var modalId = @json(old('user_id') ? 'editUserModal' : 'createUserModal');
                    var modalEl = document.getElementById(modalId);
                    if (modalEl) {
                        bootstrap.Modal.getOrCreateInstance(modalEl).show();
                    }
                });
            </script>
        @endpush
    @endif
@endsection
