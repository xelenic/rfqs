<?php

use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Marks the reviewers' Returns add_is_return_to_rfq_returns_table missed:
     * it looked for '"returned":true' in the comments' meta, which MySQL
     * keeps as '"returned": true' — so there, none made before it was marked,
     * and the Sourcing KPI report counted them as rejected. Reads each
     * comment's meta here instead, and goes by who sent it back and which
     * part, too.
     */
    public function up(): void
    {
        DB::table('rfq_comments')
            ->where('action', 'rejected')
            ->whereNotNull('meta')
            ->orderBy('id')
            ->get(['rfq_id', 'user_id', 'meta', 'created_at'])
            ->each(function (object $comment) {
                $meta = json_decode((string) $comment->meta, true);

                if (! is_array($meta) || ($meta['returned'] ?? false) !== true) {
                    return;
                }

                $at = CarbonImmutable::parse($comment->created_at);

                DB::table('rfq_returns')
                    ->where('rfq_id', $comment->rfq_id)
                    ->where('returned_by', $comment->user_id)
                    ->when(isset($meta['part']), fn ($returns) => $returns->where('part_number', (int) $meta['part']))
                    ->whereBetween('created_at', [$at->subSeconds(10)->toDateTimeString(), $at->toDateTimeString()])
                    ->update(['is_return' => true]);
            });
    }

    /**
     * Nothing to undo: they were Returns all along.
     */
    public function down(): void
    {
        //
    }
};
