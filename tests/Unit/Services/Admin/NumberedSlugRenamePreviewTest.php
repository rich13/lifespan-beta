<?php

namespace Tests\Unit\Services\Admin;

use App\Models\Connection;
use App\Models\Span;
use App\Models\User;
use App\Services\Admin\NumberedSlugRenamePreview;
use Tests\RequiresPerTestIsolation;
use Tests\TestCase;

class NumberedSlugRenamePreviewTest extends TestCase
{
    use RequiresPerTestIsolation;

    private User $owner;

    private NumberedSlugRenamePreview $preview;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create(['is_admin' => true]);
        $this->preview = app(NumberedSlugRenamePreview::class);
    }

    public function test_it_proposes_a_type_suffix_and_leaves_the_clean_slug_alone(): void
    {
        $track = $this->span('America', 'thing', 'america', ['subtype' => 'track']);
        $person = $this->span('America', 'person', 'america-1');

        $group = $this->group('america');

        $this->assertSame('america', $group['canonical']['slug']);
        $this->assertSame($track->id, $group['canonical']['id']);
        $this->assertSame('rename', $group['rows'][0]['action']);
        $this->assertSame('america-person', $group['rows'][0]['proposed_slug']);
        $this->assertSame($person->id, $group['rows'][0]['id']);
    }

    public function test_it_uses_thing_subtype_for_a_numbered_photo(): void
    {
        $this->span('John F. Kennedy', 'person', 'john-f-kennedy');
        $this->span('John F Kennedy', 'thing', 'john-f-kennedy-2', ['subtype' => 'photo']);

        $group = $this->group('john-f-kennedy');

        $this->assertSame('john-f-kennedy-photo', $group['rows'][0]['proposed_slug']);
    }

    public function test_it_ignores_names_that_already_end_in_a_number(): void
    {
        $this->span('Thom Yorke', 'person', 'thom-yorke');
        $this->span('Thom Yorke 1998', 'thing', 'thom-yorke-1998', ['subtype' => 'photo']);

        $this->assertNull($this->groupOrNull('thom-yorke'));
    }

    public function test_it_uses_the_linked_artist_for_same_name_tracks(): void
    {
        $artist = $this->span('Nick Drake', 'person', 'nick-drake');
        $this->span('A Spotless Rose', 'thing', 'a-spotless-rose', ['subtype' => 'track']);
        $track = $this->span('A Spotless Rose', 'thing', 'a-spotless-rose-1', ['subtype' => 'track']);
        $this->created($artist, $track);

        $group = $this->group('a-spotless-rose');

        $this->assertSame('a-spotless-rose-nick-drake', $group['rows'][0]['proposed_slug']);
    }

    public function test_it_uses_the_year_when_same_name_tracks_have_no_artist(): void
    {
        $this->span('A Spotless Rose', 'thing', 'a-spotless-rose', ['subtype' => 'track'], 1970);
        $this->span('A Spotless Rose', 'thing', 'a-spotless-rose-1', ['subtype' => 'track'], 1972);

        $group = $this->group('a-spotless-rose');

        $this->assertSame('a-spotless-rose-1972', $group['rows'][0]['proposed_slug']);
    }

    public function test_it_flags_likely_duplicate_people_and_does_not_rename_them(): void
    {
        $this->span('Charlotte Brontë', 'person', 'charlotte-bronte');
        $this->span('Charlotte Bronte', 'person', 'charlotte-bronte-1');

        $preview = $this->preview->preview();
        $group = $this->group('charlotte-bronte');

        $this->assertSame('flag_duplicate', $group['rows'][0]['action']);
        $this->assertNull($group['rows'][0]['proposed_slug']);
        $this->assertFalse($group['can_apply']);
        $this->assertGreaterThanOrEqual(2, $preview['duplicates']->count());
    }

    public function test_it_excludes_connections(): void
    {
        $this->span('Radiohead created Kid A', 'connection', 'radiohead-created-kid-a', [], 2000);
        $this->span('Radiohead created Kid A', 'connection', 'radiohead-created-kid-a-2', [], 2000);

        $this->assertNull($this->groupOrNull('radiohead-created-kid-a'));
    }

    public function test_dry_run_does_not_change_slugs_and_apply_renames_the_group(): void
    {
        $this->span('America', 'thing', 'america', ['subtype' => 'track']);
        $person = $this->span('America', 'person', 'america-1');

        $dryRun = $this->preview->apply(['america'], true, $this->owner->id);
        $person->refresh();

        $this->assertSame(1, $dryRun['renamed']);
        $this->assertSame('america-1', $person->slug);

        $applied = $this->preview->apply(['america'], false, $this->owner->id);
        $person->refresh();

        $this->assertSame(1, $applied['renamed']);
        $this->assertSame('america-person', $person->slug);
        $this->assertSame('america', Span::query()->where('slug', 'america')->value('slug'));
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function span(
        string $name,
        string $typeId,
        string $slug,
        array $metadata = [],
        int $startYear = 1941
    ): Span {
        return Span::create([
            'name' => $name,
            'type_id' => $typeId,
            'slug' => $slug,
            'owner_id' => $this->owner->id,
            'updater_id' => $this->owner->id,
            'start_year' => $startYear,
            'access_level' => 'public',
            'state' => 'complete',
            'metadata' => $metadata,
        ]);
    }

    private function created(Span $artist, Span $work): void
    {
        $connectionSpan = $this->span($artist->name.' created '.$work->name, 'connection', $artist->slug.'-created-'.$work->slug, [], 1972);

        Connection::create([
            'type_id' => 'created',
            'parent_id' => $artist->id,
            'child_id' => $work->id,
            'connection_span_id' => $connectionSpan->id,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function group(string $key): array
    {
        $group = $this->groupOrNull($key);
        $this->assertNotNull($group, 'Expected collision group '.$key);

        return $group;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function groupOrNull(string $key): ?array
    {
        return $this->preview->preview()['groups']->firstWhere('key', $key);
    }
}
