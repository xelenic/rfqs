<?php

namespace App\Models;

use App\DocumentGuides;
use Database\Factories\DocumentFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Number;

/**
 * A document on the Documentation page (Admin\DocumentController), since
 * 2026-12-21 at the user's request: uploaded by whoever has documents.manage
 * (Admin to begin with) and given to roles other than Admin (document_role),
 * as a step of each one's guide (App\DocumentGuides, since 2026-12-22).
 * Everyone holding one of its roles finds it in their guide, opens it once
 * the steps before it are read, and marks it read once they've been through
 * it (DocumentRead). The file is kept on
 * the private disk (DISK) and only served through the page, to those it's
 * for and its managers.
 *
 * @property int $id
 * @property string $title
 * @property string|null $description
 * @property string $path
 * @property string $original_name
 * @property string|null $mime_type
 * @property int $size
 */
class Document extends Model
{
    /** @use HasFactory<DocumentFactory> */
    use HasFactory;

    /**
     * Where the files are kept — never public.
     */
    public const DISK = 'local';

    /**
     * The folder on DISK.
     */
    public const DIRECTORY = 'documents';

    /**
     * What can be uploaded: documents, spreadsheets, slides, text, photos
     * and video — nothing a browser runs as a page or script (no HTML, no
     * SVG).
     *
     * @var array<int, string>
     */
    public const EXTENSIONS = ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'csv', 'ppt', 'pptx', 'txt', 'jpg', 'jpeg', 'png', 'gif', 'webp', 'mp4'];

    /**
     * The largest file, in kilobytes (50 MB).
     */
    public const MAX_KILOBYTES = 51200;

    /**
     * The types a browser shows in place on the document's page; anything
     * else is downloaded.
     *
     * @var array<int, string>
     */
    private const SHOWN_IN_PLACE = ['application/pdf', 'image/jpeg', 'image/png', 'image/gif', 'image/webp', 'video/mp4', 'text/plain'];

    protected $fillable = [
        'title',
        'description',
        'path',
        'original_name',
        'mime_type',
        'size',
        'uploaded_by',
    ];

    protected static function booted(): void
    {
        // Its file goes with it.
        static::deleted(fn (self $document) => Storage::disk(self::DISK)->delete($document->path));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'size' => 'integer',
        ];
    }

    /**
     * The roles it's given to.
     *
     * @return BelongsToMany<Role, $this>
     */
    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class, 'document_role')->withPivot('position');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    /**
     * Who has opened it, and who has marked it read.
     *
     * @return HasMany<DocumentRead, $this>
     */
    public function reads(): HasMany
    {
        return $this->hasMany(DocumentRead::class);
    }

    /**
     * The documents given to one of $user's roles.
     *
     * @param  Builder<Document>  $query
     */
    public function scopeAssignedTo(Builder $query, User $user): void
    {
        $query->whereHas('roles', fn (Builder $roles) => $roles->whereIn('roles.id', $user->roles->modelKeys()));
    }

    /**
     * Those of them $user hasn't marked read yet.
     *
     * @param  Builder<Document>  $query
     */
    public function scopeUnreadBy(Builder $query, User $user): void
    {
        $query->whereDoesntHave('reads', fn (Builder $reads) => $reads->where('user_id', $user->id)->whereNotNull('read_at'));
    }

    /**
     * Whether it's given to one of $user's roles.
     */
    public function isAssignedTo(User $user): bool
    {
        return $this->roles()->whereIn('roles.id', $user->roles->modelKeys())->exists();
    }

    /**
     * Whether $user may open it: they manage the documents, or it's a step
     * of one of their guides that's open to them — every step before it
     * read (App\DocumentGuides).
     */
    public function canBeOpenedBy(User $user): bool
    {
        return $user->canManageDocuments() || DocumentGuides::isUnlockedFor($user, $this);
    }

    /**
     * Who it's for now: the people who can work holding one of its roles
     * (roles loaded) — from $people (with their roles), every such person
     * when not given.
     *
     * @param  Collection<int, User>|null  $people
     * @return Collection<int, User>
     */
    public function audience(?Collection $people = null): Collection
    {
        $roleIds = $this->roles->modelKeys();

        if ($roleIds === []) {
            return new Collection;
        }

        $people ??= User::query()->active()->with('roles')->orderBy('name')->get();

        return $people->filter(fn (User $person) => array_intersect($person->roles->modelKeys(), $roleIds) !== [])->values();
    }

    /**
     * $user's record of it — opened, read — or null before they first open it.
     */
    public function readBy(User $user): ?DocumentRead
    {
        return $this->relationLoaded('reads')
            ? $this->reads->firstWhere('user_id', $user->id)
            : $this->reads()->where('user_id', $user->id)->first();
    }

    /**
     * Notes that $user has opened it — the first time only, so opening it
     * again writes nothing (a live page mustn't write on every visit).
     */
    public function markOpenedBy(User $user): void
    {
        if ($this->reads()->where('user_id', $user->id)->whereNotNull('opened_at')->exists()) {
            return;
        }

        $this->reads()->updateOrCreate(['user_id' => $user->id], ['opened_at' => now()]);
    }

    /**
     * Marks it read by $user — opened now too, if it wasn't — once: marking
     * it again keeps the first time.
     */
    public function markReadBy(User $user): void
    {
        $read = $this->reads()->firstOrNew(['user_id' => $user->id]);

        if ($read->read_at !== null) {
            return;
        }

        $read->opened_at ??= now();
        $read->read_at = now();
        $read->save();
    }

    /**
     * Whether the browser shows it on its page; otherwise it's downloaded.
     */
    public function isShownInPlace(): bool
    {
        return in_array($this->mime_type, self::SHOWN_IN_PLACE, true);
    }

    /**
     * What sort of file it is — "pdf", "image", "video", "text" or "file".
     */
    public function kind(): string
    {
        return match (true) {
            $this->mime_type === 'application/pdf' => 'pdf',
            str_starts_with((string) $this->mime_type, 'image/') => 'image',
            str_starts_with((string) $this->mime_type, 'video/') => 'video',
            $this->mime_type === 'text/plain' => 'text',
            default => 'file',
        };
    }

    /**
     * A Bootstrap icon for its type, by its file's extension.
     */
    public function icon(): string
    {
        return match (strtolower(pathinfo($this->original_name, PATHINFO_EXTENSION))) {
            'pdf' => 'bi-file-earmark-pdf',
            'doc', 'docx' => 'bi-file-earmark-word',
            'xls', 'xlsx', 'csv' => 'bi-file-earmark-spreadsheet',
            'ppt', 'pptx' => 'bi-file-earmark-slides',
            'txt' => 'bi-file-earmark-text',
            'jpg', 'jpeg', 'png', 'gif', 'webp' => 'bi-file-earmark-image',
            'mp4' => 'bi-file-earmark-play',
            default => 'bi-file-earmark',
        };
    }

    /**
     * Its extension, in capitals, and its size: "PDF · 1.2 MB".
     */
    public function fileLabel(): string
    {
        return strtoupper(pathinfo($this->original_name, PATHINFO_EXTENSION)).' · '.Number::fileSize($this->size, 1);
    }
}
