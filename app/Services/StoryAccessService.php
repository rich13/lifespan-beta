<?php

namespace App\Services;

use App\Exceptions\StoryAccessClashException;
use App\Models\Connection;
use App\Models\Span;
use App\Models\SpanPermission;
use App\Models\User;
use Illuminate\Support\Collection;

class StoryAccessService
{
    /**
     * Spans that must be visible to a story audience when this target is featured.
     *
     * @return Collection<int, Span>
     */
    public function audienceSpansForTarget(Span $target): Collection
    {
        $spans = collect([$target]);

        if ($target->type_id !== 'connection') {
            return $spans;
        }

        $connection = Connection::query()
            ->where('connection_span_id', $target->id)
            ->with(['parent', 'child'])
            ->first();

        if ($connection?->parent) {
            $spans->push($connection->parent);
        }
        if ($connection?->child) {
            $spans->push($connection->child);
        }

        return $spans->unique('id')->values();
    }

    public function targetIsVisibleToStoryAudience(Span $story, Span $target, ?string $storyAccess = null, ?array $storyGroupIds = null): bool
    {
        foreach ($this->audienceSpansForTarget($target) as $span) {
            if (!$this->spanIsVisibleToStoryAudience($span, $story, $storyAccess, $storyGroupIds)) {
                return false;
            }
        }

        return true;
    }

    public function spanIsVisibleToStoryAudience(Span $item, Span $story, ?string $storyAccess = null, ?array $storyGroupIds = null): bool
    {
        $access = $storyAccess ?? $story->access_level;
        $owner = $story->owner;

        if ($owner && !$item->isAccessibleBy($owner)) {
            return false;
        }

        if ($item->access_level === 'public') {
            return true;
        }

        if ($access === 'public') {
            return false;
        }

        if ($access === 'private') {
            return $owner ? $item->isAccessibleBy($owner) : false;
        }

        $groupIds = $storyGroupIds ?? $this->groupIds($story);
        if ($groupIds === []) {
            return $owner ? $item->isAccessibleBy($owner) : false;
        }

        if ($item->access_level !== 'shared') {
            return false;
        }

        return array_diff($groupIds, $this->groupIds($item)) === [];
    }

    public function featureIsVisibleToViewer(Connection $feature, ?User $viewer): bool
    {
        $child = $feature->child;
        if (!$child || !$child->isAccessibleBy($viewer)) {
            return false;
        }

        foreach ($this->audienceSpansForTarget($child) as $span) {
            if (!$span->isAccessibleBy($viewer)) {
                return false;
            }
        }

        return true;
    }

    public function assertCanFeature(Span $story, Span $target): void
    {
        if ($this->targetIsVisibleToStoryAudience($story, $target)) {
            return;
        }

        throw new StoryAccessClashException($this->featureClashMessage($story, $target));
    }

    public function assertCanChangeAccess(Span $span, string $newAccess, ?array $newGroupIds = null): void
    {
        $message = $this->accessChangeClashMessage($span, $newAccess, $newGroupIds);
        if ($message !== null) {
            throw new StoryAccessClashException($message);
        }
    }

    public function assertCanChangeGroups(Span $span, array $newGroupIds): void
    {
        $this->assertCanChangeAccess($span, $span->access_level, $newGroupIds);
    }

    public function accessChangeClashMessage(Span $span, string $newAccess, ?array $newGroupIds = null): ?string
    {
        if ($span->type_id === 'story') {
            return $this->storyWidenClashMessage($span, $newAccess, $newGroupIds);
        }

        return $this->itemNarrowClashMessage($span, $newAccess, $newGroupIds);
    }

    public function syncFeatureConnectionAccess(Span $story): void
    {
        if ($story->type_id !== 'story') {
            return;
        }

        $features = Connection::query()
            ->where('parent_id', $story->id)
            ->where('type_id', 'features')
            ->with('connectionSpan')
            ->get();

        $groupIds = $story->access_level === 'shared' ? $this->groupIds($story) : [];

        foreach ($features as $feature) {
            $connectionSpan = $feature->connectionSpan;
            if (!$connectionSpan) {
                continue;
            }

            if ($connectionSpan->access_level !== $story->access_level) {
                $connectionSpan->access_level = $story->access_level;
                $connectionSpan->saveQuietly();
            }

            $this->replaceGroupPermissions($connectionSpan, $groupIds);
        }
    }

    /**
     * @return list<string>
     */
    public function groupIds(Span $span): array
    {
        return $span->spanPermissions()
            ->whereNotNull('group_id')
            ->whereIn('permission_type', ['view', 'edit'])
            ->pluck('group_id')
            ->unique()
            ->values()
            ->all();
    }

    public function replaceGroupPermissions(Span $span, array $groupIds): void
    {
        SpanPermission::query()
            ->where('span_id', $span->id)
            ->whereNotNull('group_id')
            ->delete();

        foreach (array_unique($groupIds) as $groupId) {
            SpanPermission::query()->create([
                'span_id' => $span->id,
                'group_id' => $groupId,
                'permission_type' => 'view',
            ]);
        }
    }

    private function featureClashMessage(Span $story, Span $target): string
    {
        $hidden = $this->audienceSpansForTarget($target)
            ->first(fn (Span $span) => !$this->spanIsVisibleToStoryAudience($span, $story));

        $itemName = $hidden?->name ?? $target->name;
        $audience = $this->audienceLabel($story);

        return "This story is {$audience}, so it cannot include {$itemName}. Make that item visible to the same audience, or keep the story more restricted.";
    }

    private function storyWidenClashMessage(Span $story, string $newAccess, ?array $newGroupIds): ?string
    {
        $features = Connection::query()
            ->where('parent_id', $story->id)
            ->where('type_id', 'features')
            ->with(['child'])
            ->get();

        $blocked = [];
        foreach ($features as $feature) {
            $child = $feature->child;
            if (!$child) {
                continue;
            }
            if (!$this->targetIsVisibleToStoryAudience($story, $child, $newAccess, $newGroupIds)) {
                $blocked[] = $child->name;
            }
        }

        if ($blocked === []) {
            return null;
        }

        $audience = $this->audienceLabel($story, $newAccess, $newGroupIds);
        $names = $this->quotedList($blocked);

        return "This story cannot become {$audience} while it includes {$names}. Those items are not visible to that audience.";
    }

    private function itemNarrowClashMessage(Span $item, string $newAccess, ?array $newGroupIds): ?string
    {
        $originalGroups = $this->groupIds($item);
        $stories = $this->storiesFeaturing($item);
        $blocked = [];

        foreach ($stories as $story) {
            if (!$this->itemWouldRemainVisible($item, $story, $newAccess, $newGroupIds ?? $originalGroups)) {
                $blocked[] = $story->name;
            }
        }

        if ($blocked === []) {
            return null;
        }

        $names = $this->quotedList($blocked);

        return "{$item->name} cannot become {$newAccess} while it is part of {$names}. Those stories are visible to a wider audience.";
    }

    private function itemWouldRemainVisible(Span $item, Span $story, string $newAccess, array $newGroupIds): bool
    {
        $clone = $item;
        $clone->access_level = $newAccess;

        if ($newAccess === 'public') {
            return $this->spanIsVisibleToStoryAudience($clone, $story);
        }

        $owner = $story->owner;
        if ($owner && !$this->ownerWouldSeeItem($owner, $clone, $newAccess, $newGroupIds)) {
            return false;
        }

        if ($story->access_level === 'public') {
            return false;
        }

        if ($story->access_level === 'private') {
            return true;
        }

        $storyGroups = $this->groupIds($story);
        if ($storyGroups === []) {
            return true;
        }

        if ($newAccess !== 'shared') {
            return false;
        }

        return array_diff($storyGroups, $newGroupIds) === [];
    }

    private function ownerWouldSeeItem(User $owner, Span $item, string $newAccess, array $newGroupIds): bool
    {
        if ($item->owner_id === $owner->id || $owner->getEffectiveAdminStatus()) {
            return true;
        }

        if ($newAccess === 'public') {
            return true;
        }

        if ($newAccess === 'private') {
            return $item->spanPermissions()
                ->where('user_id', $owner->id)
                ->whereIn('permission_type', ['view', 'edit'])
                ->exists();
        }

        if ($item->spanPermissions()->where('user_id', $owner->id)->whereIn('permission_type', ['view', 'edit'])->exists()) {
            return true;
        }

        $ownerGroupIds = $owner->groups()->pluck('groups.id')->all();

        return array_intersect($ownerGroupIds, $newGroupIds) !== [];
    }

    /**
     * @return Collection<int, Span>
     */
    private function storiesFeaturing(Span $item): Collection
    {
        $featuredIds = collect([$item->id]);

        if ($item->type_id !== 'story') {
            $connectionSpanIds = Connection::query()
                ->where(function ($query) use ($item) {
                    $query->where('parent_id', $item->id)
                        ->orWhere('child_id', $item->id);
                })
                ->pluck('connection_span_id')
                ->filter();
            $featuredIds = $featuredIds->merge($connectionSpanIds)->unique();
        }

        $storyIds = Connection::query()
            ->where('type_id', 'features')
            ->whereIn('child_id', $featuredIds)
            ->whereHas('parent', fn ($query) => $query->where('type_id', 'story'))
            ->pluck('parent_id')
            ->unique();

        return Span::query()
            ->where('type_id', 'story')
            ->whereIn('id', $storyIds)
            ->with('owner')
            ->get();
    }

    private function audienceLabel(Span $story, ?string $access = null, ?array $groupIds = null): string
    {
        $level = $access ?? $story->access_level;
        if ($level === 'public') {
            return 'public';
        }
        if ($level === 'private') {
            return 'private';
        }

        $groups = $groupIds ?? $this->groupIds($story);

        return $groups === [] ? 'shared' : 'shared';
    }

    /**
     * @param  list<string>  $names
     */
    private function quotedList(array $names): string
    {
        $unique = array_values(array_unique($names));
        $quoted = array_map(fn (string $name) => '"'.$name.'"', $unique);

        if (count($quoted) === 1) {
            return $quoted[0];
        }

        $last = array_pop($quoted);

        return implode(', ', $quoted).' and '.$last;
    }
}
