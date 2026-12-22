<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One person's record of a Document: when they first opened it, and when
 * they marked it read (Document::markOpenedBy(), markReadBy()). Marking it
 * read is open to them once they've opened it.
 *
 * @property int $id
 * @property int $document_id
 * @property int $user_id
 * @property Carbon|null $opened_at
 * @property Carbon|null $read_at
 */
class DocumentRead extends Model
{
    protected $fillable = [
        'document_id',
        'user_id',
        'opened_at',
        'read_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'opened_at' => 'datetime',
            'read_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Document, $this>
     */
    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
