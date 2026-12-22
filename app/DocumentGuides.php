<?php

namespace App;

use App\Models\Document;
use App\Models\DocumentRead;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Each role's documents as a step-by-step guide, since 2026-12-22 at the
 * user's request: a document's step is its position in that role's guide
 * (document_role.position), set on Documentation → Role guides. Someone
 * reading a guide opens a step only once every step before it is marked
 * read; one they've read stays open to them, however the steps are moved
 * later. A document can be a step in several roles' guides, and marking it
 * read counts in each. Admin isn't given documents (GUIDELESS_ROLE).
 */
final class DocumentGuides
{
    /**
     * The role documents aren't given to.
     */
    public const GUIDELESS_ROLE = 'admin';

    /**
     * The roles a document can be given to — all but Admin — by name.
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, Role>
     */
    public static function roles(): \Illuminate\Database\Eloquent\Collection
    {
        return Role::query()->where('slug', '!=', self::GUIDELESS_ROLE)->orderBy('name')->get();
    }

    /**
     * $user's guides — one for each of their roles with documents, by the
     * role's name — each with its steps in order, and where they are with
     * each: read, open to them (unlocked), and which is next.
     *
     * @return Collection<int, array{role: Role, steps: Collection<int, array{number: int, document: Document, read: DocumentRead|null, isRead: bool, unlocked: bool, isNext: bool}>, readCount: int, total: int}>
     */
    public static function for(User $user): Collection
    {
        $roles = $user->roles->reject(fn (Role $role) => $role->slug === self::GUIDELESS_ROLE)->sortBy('name');

        if ($roles->isEmpty()) {
            return collect();
        }

        $rows = DB::table('document_role')->whereIn('role_id', $roles->modelKeys())->orderBy('position')->orderBy('document_id')->get(['role_id', 'document_id']);
        $documents = Document::query()->whereKey($rows->pluck('document_id')->unique()->all())->get()->keyBy('id');
        $reads = DocumentRead::query()->where('user_id', $user->id)->whereIn('document_id', $documents->keys()->all())->get()->keyBy('document_id');

        return $roles->map(function (Role $role) use ($rows, $documents, $reads) {
            $everyEarlierRead = true;
            $nextFound = false;

            $steps = $rows->where('role_id', $role->id)->values()->map(function (object $row, int $index) use ($documents, $reads, &$everyEarlierRead, &$nextFound) {
                $read = $reads->get($row->document_id);
                $isRead = $read?->read_at !== null;
                $unlocked = $isRead || $everyEarlierRead;
                $isNext = ! $isRead && $unlocked && ! $nextFound;
                $nextFound = $nextFound || $isNext;
                $everyEarlierRead = $everyEarlierRead && $isRead;

                return [
                    'number' => $index + 1,
                    'document' => $documents->get($row->document_id),
                    'read' => $read,
                    'isRead' => $isRead,
                    'unlocked' => $unlocked,
                    'isNext' => $isNext,
                ];
            });

            return [
                'role' => $role,
                'steps' => $steps,
                'readCount' => $steps->where('isRead', true)->count(),
                'total' => $steps->count(),
            ];
        })->filter(fn (array $guide) => $guide['total'] > 0)->values();
    }

    /**
     * Where $document is in $user's guides: the guide it's being read in —
     * the role $roleId's, if that's one of them, else the first where it's
     * open to them — its step, and the step after it. Null when it's in none
     * of their guides.
     *
     * @return array{role: Role, total: int, step: array{number: int, document: Document, read: DocumentRead|null, isRead: bool, unlocked: bool, isNext: bool}, next: array{number: int, document: Document, read: DocumentRead|null, isRead: bool, unlocked: bool, isNext: bool}|null, blockedBy: Document|null}|null
     */
    public static function stepOf(User $user, Document $document, ?int $roleId = null): ?array
    {
        $guides = self::for($user)->filter(fn (array $guide) => $guide['steps']->contains(fn (array $step) => $step['document']->is($document)));
        $stepIn = fn (array $guide) => $guide['steps']->first(fn (array $step) => $step['document']->is($document));

        $guide = $guides->first(fn (array $guide) => $guide['role']->id === $roleId)
            ?? $guides->first(fn (array $guide) => $stepIn($guide)['unlocked'])
            ?? $guides->first();

        if ($guide === null) {
            return null;
        }

        $step = $stepIn($guide);

        return [
            'role' => $guide['role'],
            'total' => $guide['total'],
            'step' => $step,
            'next' => $guide['steps']->get($step['number']),
            // The first step before it not read yet — what keeps it locked.
            'blockedBy' => $guide['steps']->first(fn (array $earlier) => $earlier['number'] < $step['number'] && ! $earlier['isRead'])['document'] ?? null,
        ];
    }

    /**
     * Whether $user may open $document as a step: it's in one of their
     * guides, and open to them in it.
     */
    public static function isUnlockedFor(User $user, Document $document): bool
    {
        return self::stepOf($user, $document)['step']['unlocked'] ?? false;
    }

    /**
     * $role's guide: its documents in step order, each with its position.
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, Document>
     */
    public static function documentsOf(Role $role): \Illuminate\Database\Eloquent\Collection
    {
        return Document::query()
            ->join('document_role', 'document_role.document_id', '=', 'documents.id')
            ->where('document_role.role_id', $role->id)
            ->orderBy('document_role.position')
            ->orderBy('documents.id')
            ->select('documents.*', 'document_role.position')
            ->get();
    }

    /**
     * Gives $document to $roleIds — as the last step of each guide it's new
     * to — and takes it off the guides of every other role. A guide it's
     * already in keeps it where it is.
     *
     * @param  array<int, int|string>  $roleIds
     */
    public static function giveTo(Document $document, array $roleIds): void
    {
        $roleIds = array_map('intval', $roleIds);
        $current = DB::table('document_role')->where('document_id', $document->id)->pluck('role_id')->all();

        DB::table('document_role')->where('document_id', $document->id)->whereNotIn('role_id', $roleIds)->delete();

        foreach (array_diff($roleIds, $current) as $roleId) {
            self::append($document, $roleId);
        }
    }

    /**
     * Puts $document at the end of the role $roleId's guide, if it isn't in
     * it already.
     */
    public static function append(Document $document, int $roleId): void
    {
        $rows = DB::table('document_role')->where('role_id', $roleId);

        if ((clone $rows)->where('document_id', $document->id)->exists()) {
            return;
        }

        DB::table('document_role')->insert([
            'document_id' => $document->id,
            'role_id' => $roleId,
            'position' => ((int) (clone $rows)->max('position')) + 1,
        ]);
    }

    /**
     * Moves $document one step earlier ('up') or later ('down') in $role's
     * guide, swapping it with its neighbour; the steps are numbered afresh,
     * 1 to n, first.
     */
    public static function move(Role $role, Document $document, string $direction): void
    {
        DB::transaction(function () use ($role, $document, $direction) {
            $order = self::documentsOf($role)->modelKeys();
            $index = array_search($document->id, $order, true);
            $swapWith = $direction === 'up' ? $index - 1 : $index + 1;

            if ($index === false || ! isset($order[$swapWith])) {
                return;
            }

            [$order[$index], $order[$swapWith]] = [$order[$swapWith], $order[$index]];

            foreach ($order as $position => $documentId) {
                DB::table('document_role')->where('role_id', $role->id)->where('document_id', $documentId)->update(['position' => $position + 1]);
            }
        });
    }
}
