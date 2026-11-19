<?php

namespace App\Services\Email;

use App\Models\EmailCampaign;
use App\Models\EmailCampaignFolder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Nested campaign folders (client > event > campaigns).
 * Names are unique among siblings (case-insensitive); depth is limited; a folder can never
 * be moved into itself or one of its own sub-folders.
 */
class EmailFolderService
{
    /** @return Collection<int, EmailCampaignFolder> every folder keyed by id, with its direct campaign count */
    public function all(): Collection
    {
        return EmailCampaignFolder::query()->withCount('campaigns')->orderBy('name')->get()->keyBy('id');
    }

    /** Frontend shape: a flat list; the client builds the tree. */
    public function serializeAll(): array
    {
        $folders = $this->all();
        $childrenOf = $folders->groupBy(fn ($folder) => $folder->parent_id ?? 0);
        $total = function (int $id) use (&$total, $folders, $childrenOf): int {
            return (int) $folders[$id]->campaigns_count
                + $childrenOf->get($id, collect())->sum(fn ($child) => $total($child->id));
        };

        return $folders->map(fn (EmailCampaignFolder $folder) => [
            'id' => $folder->id,
            'name' => $folder->name,
            'parent_id' => $folder->parent_id,
            'campaigns_count' => (int) $folder->campaigns_count,
            'total_campaigns_count' => $total($folder->id),
            'path' => $this->path($folder->id, $folders),
            'created_at' => $folder->created_at?->toIso8601String(),
        ])->values()->all();
    }

    /** "Client / Event" or null for a campaign that is not in a folder. */
    public function path(?int $folderId, ?Collection $folders = null): ?string
    {
        if ($folderId === null) {
            return null;
        }
        $folders ??= $this->all();
        $names = [];
        $guard = 0;
        for ($id = $folderId; $id !== null && isset($folders[$id]) && $guard < 20; $guard++) {
            array_unshift($names, $folders[$id]->name);
            $id = $folders[$id]->parent_id;
        }

        return $names === [] ? null : implode(' / ', $names);
    }

    /** The folder itself plus every folder below it. @return list<int> */
    public function withDescendants(int $folderId, ?Collection $folders = null): array
    {
        $folders ??= $this->all();
        $childrenOf = $folders->groupBy('parent_id');
        $ids = [];
        $queue = [$folderId];
        while ($queue !== []) {
            $id = array_shift($queue);
            if (in_array($id, $ids, true)) {
                continue;
            }
            $ids[] = $id;
            foreach ($childrenOf->get($id, collect()) as $child) {
                $queue[] = $child->id;
            }
        }

        return $ids;
    }

    public function create(string $name, ?int $parentId, int $userId): EmailCampaignFolder
    {
        $name = $this->cleanName($name);
        $folders = $this->all();
        $this->assertParentAllowed($parentId, null, $folders);
        $this->assertNameFree($name, $parentId, null);

        return EmailCampaignFolder::create(['name' => $name, 'parent_id' => $parentId, 'created_by' => $userId]);
    }

    /** Rename and/or move. $changes may contain 'name' and 'parent_id' (null = top level). */
    public function update(EmailCampaignFolder $folder, array $changes): EmailCampaignFolder
    {
        $folders = $this->all();
        $name = array_key_exists('name', $changes) ? $this->cleanName($changes['name']) : $folder->name;
        $parentId = array_key_exists('parent_id', $changes) ? ($changes['parent_id'] ? (int) $changes['parent_id'] : null) : $folder->parent_id;

        if ($parentId !== $folder->parent_id) {
            $this->assertParentAllowed($parentId, $folder, $folders);
        }
        $this->assertNameFree($name, $parentId, $folder->id);
        $folder->update(['name' => $name, 'parent_id' => $parentId]);

        return $folder->fresh();
    }

    /** Campaigns and sub-folders move up to the parent; only the folder itself is removed. */
    public function delete(EmailCampaignFolder $folder): array
    {
        return DB::transaction(function () use ($folder) {
            $campaigns = EmailCampaign::where('folder_id', $folder->id)->update(['folder_id' => $folder->parent_id]);
            $children = EmailCampaignFolder::where('parent_id', $folder->id)->update(['parent_id' => $folder->parent_id]);
            $folder->delete();

            return ['moved_campaigns' => $campaigns, 'moved_folders' => $children];
        });
    }

    /** @param  list<int>  $campaignIds */
    public function moveCampaigns(array $campaignIds, ?int $folderId): int
    {
        return EmailCampaign::whereIn('id', $campaignIds)->update(['folder_id' => $folderId]);
    }

    private function cleanName(string $name): string
    {
        $name = trim(preg_replace('/\s+/', ' ', $name) ?? '');
        if ($name === '' || mb_strlen($name) > 150 || str_contains($name, '/')) {
            throw ValidationException::withMessages(['name' => ['Use a folder name of 1 to 150 characters, without "/".']]);
        }

        return $name;
    }

    private function assertNameFree(string $name, ?int $parentId, ?int $ignoreId): void
    {
        $exists = EmailCampaignFolder::query()
            ->where('parent_id', $parentId)
            ->when($parentId === null, fn ($query) => $query->whereNull('parent_id'))
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
            ->when($ignoreId, fn ($query) => $query->whereKeyNot($ignoreId))
            ->exists();
        if ($exists) {
            throw ValidationException::withMessages(['name' => ['A folder with this name already exists here.']]);
        }
    }

    private function assertParentAllowed(?int $parentId, ?EmailCampaignFolder $moving, Collection $folders): void
    {
        if ($parentId === null) {
            return;
        }
        if (! isset($folders[$parentId])) {
            throw ValidationException::withMessages(['parent_id' => ['The parent folder does not exist.']]);
        }
        if ($moving && in_array($parentId, $this->withDescendants($moving->id, $folders), true)) {
            throw ValidationException::withMessages(['parent_id' => ['A folder cannot be moved into itself or one of its own sub-folders.']]);
        }
        $parentDepth = substr_count((string) $this->path($parentId, $folders), ' / ') + 1;
        $subtreeHeight = $moving ? $this->height($moving->id, $folders) : 1;
        if ($parentDepth + $subtreeHeight > EmailCampaignFolder::MAX_DEPTH) {
            throw ValidationException::withMessages(['parent_id' => ['Folders can be nested up to '.EmailCampaignFolder::MAX_DEPTH.' levels deep.']]);
        }
    }

    /** Levels in the sub-tree rooted at the folder (itself = 1). */
    private function height(int $folderId, Collection $folders): int
    {
        $children = $folders->where('parent_id', $folderId);

        return 1 + ($children->isEmpty() ? 0 : $children->map(fn ($child) => $this->height($child->id, $folders))->max());
    }
}
