{{--
    A document's fields, for the Upload and Edit popups (documents/index):
    title, description, the file — required on upload, else only to replace
    it — and the roles it's given to.

    Expects: $prefix (for the ids), $bag (the form's error bag), $roles (those
    that can have a guide — every role but Admin), $title, $description, $checkedRoles (role ids), $fileRequired,
    $extensions, $maxMegabytes. Optional: $currentFile (the file it has now).
--}}
<div class="mb-3">
    <label for="{{ $prefix }}-title" class="form-label">Title</label>
    <input type="text" name="title" id="{{ $prefix }}-title" maxlength="160" required
           class="form-control @error('title', $bag) is-invalid @enderror" value="{{ $title }}">
    @error('title', $bag)
        <div class="invalid-feedback">{{ $message }}</div>
    @enderror
</div>

<div class="mb-3">
    <label for="{{ $prefix }}-description" class="form-label">Description <span class="text-muted-soft small">(optional)</span></label>
    <textarea name="description" id="{{ $prefix }}-description" rows="2" maxlength="2000"
              class="form-control @error('description', $bag) is-invalid @enderror">{{ $description }}</textarea>
    @error('description', $bag)
        <div class="invalid-feedback">{{ $message }}</div>
    @enderror
</div>

<div class="mb-3">
    <label for="{{ $prefix }}-file" class="form-label">{{ $fileRequired ? 'File' : 'Replace the file' }} @unless ($fileRequired)<span class="text-muted-soft small">(optional)</span>@endunless</label>
    <input type="file" name="file" id="{{ $prefix }}-file" @if ($fileRequired) required @endif
           accept="{{ collect($extensions)->map(fn ($extension) => '.'.$extension)->join(',') }}"
           class="form-control @error('file', $bag) is-invalid @enderror">
    @error('file', $bag)
        <div class="invalid-feedback">{{ $message }}</div>
    @enderror
    <div class="form-text">
        @isset($currentFile)
            Now: {{ $currentFile }}.
        @endisset
        PDF, Word, Excel, PowerPoint, text, photos or MP4 video, up to {{ $maxMegabytes }} MB.
    </div>
</div>

<div>
    <div class="form-label mb-1">Give it to</div>
    <div class="d-flex flex-wrap gap-2">
        @foreach ($roles as $role)
            <div class="form-check form-check-inline me-2">
                <input class="form-check-input" type="checkbox" name="roles[]" value="{{ $role->id }}" id="{{ $prefix }}-role-{{ $role->id }}" @checked(in_array($role->id, $checkedRoles))>
                <label class="form-check-label small" for="{{ $prefix }}-role-{{ $role->id }}">{{ $role->name }}</label>
            </div>
        @endforeach
    </div>
    @if ($errors->getBag($bag)->has('roles') || $errors->getBag($bag)->has('roles.*'))
        <div class="small text-danger mt-1">{{ $errors->getBag($bag)->first('roles') ?: $errors->getBag($bag)->first('roles.*') }}</div>
    @endif
    <div class="form-text">It becomes the last step of each of these roles' guides — put the steps in order on Role guides. Any role but Admin.</div>
</div>
