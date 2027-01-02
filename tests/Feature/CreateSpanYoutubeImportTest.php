<?php

namespace Tests\Feature;

use App\Models\Span;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CreateSpanYoutubeImportTest extends TestCase
{
    public function test_guest_cannot_look_up_or_import_a_youtube_link(): void
    {
        $this->post(route('spans.create.youtube'), [
            'url' => 'https://www.youtube.com/watch?v=PvHroaq76jk',
        ])->assertRedirect(route('login'));

        $this->post(route('spans.create.youtube.store'), [
            'url' => 'https://www.youtube.com/watch?v=PvHroaq76jk',
        ])->assertRedirect(route('login'));
    }

    public function test_create_page_offers_import_from_a_link(): void
    {
        $user = $this->createUserWithoutPersonalSpan();

        $this->actingAs($user)
            ->get(route('spans.create'))
            ->assertOk()
            ->assertSee('Import from a link', false)
            ->assertSee('id="create-link-url"', false)
            ->assertSee('data-youtube-lookup-url', false);
    }

    public function test_lookup_returns_youtube_metadata_without_saving_a_span(): void
    {
        $user = $this->createUserWithoutPersonalSpan();
        $this->fakeYoutubeLookup();
        $before = Span::count();

        $response = $this->actingAs($user)->postJson(route('spans.create.youtube'), [
            'url' => 'https://youtu.be/PvHroaq76jk',
        ]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('youtube_id', 'PvHroaq76jk')
            ->assertJsonPath('youtube_url', 'https://www.youtube.com/watch?v=PvHroaq76jk')
            ->assertJsonPath('title', 'David Bowie - "I Got Fed Up With Being a Dreadful Person"')
            ->assertJsonPath('channel_name', 'Joe Bowieaddick')
            ->assertJsonPath('existing_span', null)
            ->assertJsonPath('guessed_year', null);

        $this->assertSame($before, Span::count());
    }

    public function test_lookup_guesses_a_capture_year_from_the_description(): void
    {
        $user = $this->createUserWithoutPersonalSpan();
        $this->fakeYoutubeLookup($this->parkinsonWatchHtml());

        $this->actingAs($user)->postJson(route('spans.create.youtube'), [
            'url' => 'https://www.youtube.com/watch?v=PvHroaq76jk',
        ])->assertOk()
            ->assertJsonPath('guessed_year', 2002)
            ->assertJsonPath('guessed_date_label', '2002')
            ->assertJsonPath('guessed_date_source', 'description')
            ->assertJsonPath('youtube_uploaded_at', '2025-04-16T23:41:13-07:00')
            ->assertJsonPath('youtube_uploaded_label', '17 April 2025');
    }

    public function test_lookup_rejects_a_link_that_is_not_youtube(): void
    {
        $user = $this->createUserWithoutPersonalSpan();

        $this->actingAs($user)->postJson(route('spans.create.youtube'), [
            'url' => 'https://vimeo.com/123456',
        ])->assertStatus(422)
            ->assertJsonPath('error', 'Paste a YouTube video link.');
    }

    public function test_store_creates_a_placeholder_video_span_with_youtube_metadata(): void
    {
        $user = $this->createUserWithoutPersonalSpan();
        $this->fakeYoutubeLookup();

        $response = $this->actingAs($user)->postJson(route('spans.create.youtube.store'), [
            'url' => 'https://www.youtube.com/watch?v=PvHroaq76jk',
            'name' => 'Bowie on Parkinson',
        ]);

        $response->assertOk()->assertJsonPath('success', true);

        $span = Span::find($response->json('span_id'));
        $this->assertNotNull($span);
        $this->assertSame('Bowie on Parkinson', $span->name);
        $this->assertSame('thing', $span->type_id);
        $this->assertSame('placeholder', $span->state);
        $this->assertSame('video', $span->metadata['subtype'] ?? null);
        $this->assertSame('PvHroaq76jk', $span->metadata['youtube_id'] ?? null);
        $this->assertSame('https://www.youtube.com/watch?v=PvHroaq76jk', $span->metadata['youtube_url'] ?? null);
        $this->assertSame('Joe Bowieaddick', $span->metadata['youtube_channel'] ?? null);
        $this->assertSame(['https://www.youtube.com/watch?v=PvHroaq76jk'], $span->sources);
        $this->assertNull($span->start_year);

        $this->actingAs($user)
            ->get(route('spans.show', $span->slug ?: $span))
            ->assertOk()
            ->assertSee('View on YouTube', false)
            ->assertSee('YouTube ID: PvHroaq76jk', false)
            ->assertSee('https://www.youtube.com/embed/PvHroaq76jk', false);
    }

    public function test_store_saves_the_guessed_capture_date_and_keeps_the_upload_date_in_metadata(): void
    {
        $user = $this->createUserWithoutPersonalSpan();
        $this->fakeYoutubeLookup($this->parkinsonWatchHtml());

        $response = $this->actingAs($user)->postJson(route('spans.create.youtube.store'), [
            'url' => 'https://www.youtube.com/watch?v=PvHroaq76jk',
        ]);

        $response->assertOk()->assertJsonPath('success', true);

        $span = Span::find($response->json('span_id'));
        $this->assertNotNull($span);
        $this->assertSame(2002, $span->start_year);
        $this->assertNull($span->start_month);
        $this->assertNull($span->start_day);
        $this->assertSame('draft', $span->state);
        $this->assertSame('description', $span->metadata['youtube_date_source'] ?? null);
        $this->assertSame('2025-04-16T23:41:13-07:00', $span->metadata['youtube_uploaded_at'] ?? null);
        $this->assertStringContainsString('Parkinson in 2002', $span->metadata['youtube_description'] ?? '');

        $this->actingAs($user)
            ->get(route('spans.show', $span->slug ?: $span))
            ->assertOk()
            ->assertSee('Guessed date:', false)
            ->assertSee('2002', false)
            ->assertSee('From the description.', false)
            ->assertSee('Uploaded to YouTube:', false)
            ->assertSee('17 April 2025', false);
    }

    public function test_store_reuses_an_existing_viewable_video_span(): void
    {
        $user = $this->createUserWithoutPersonalSpan();
        $this->fakeYoutubeLookup();

        $existing = Span::factory()->create([
            'name' => 'Existing Bowie clip',
            'type_id' => 'thing',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'private',
            'state' => 'placeholder',
            'start_year' => null,
            'start_month' => null,
            'start_day' => null,
            'end_year' => null,
            'end_month' => null,
            'end_day' => null,
            'metadata' => [
                'subtype' => 'video',
                'youtube_id' => 'PvHroaq76jk',
                'youtube_url' => 'https://www.youtube.com/watch?v=PvHroaq76jk',
            ],
        ]);

        $before = Span::count();

        $lookup = $this->actingAs($user)->postJson(route('spans.create.youtube'), [
            'url' => 'https://www.youtube.com/watch?v=PvHroaq76jk',
        ]);
        $lookup->assertOk()
            ->assertJsonPath('existing_span.id', $existing->id)
            ->assertJsonPath('existing_span.can_apply_guessed_date', false);

        $store = $this->actingAs($user)->postJson(route('spans.create.youtube.store'), [
            'url' => 'https://www.youtube.com/watch?v=PvHroaq76jk',
        ]);
        $store->assertOk()->assertJsonPath('span_id', $existing->id);
        $this->assertSame($before, Span::count());
        $this->assertNull($existing->fresh()->start_year);
    }

    public function test_store_adds_a_guessed_date_to_an_existing_undated_video_span(): void
    {
        $user = $this->createUserWithoutPersonalSpan();
        $this->fakeYoutubeLookup($this->parkinsonWatchHtml());

        $existing = Span::factory()->create([
            'name' => 'Existing Bowie clip',
            'type_id' => 'thing',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'private',
            'state' => 'placeholder',
            'start_year' => null,
            'start_month' => null,
            'start_day' => null,
            'end_year' => null,
            'end_month' => null,
            'end_day' => null,
            'metadata' => [
                'subtype' => 'video',
                'youtube_id' => 'PvHroaq76jk',
                'youtube_url' => 'https://www.youtube.com/watch?v=PvHroaq76jk',
            ],
        ]);

        $this->actingAs($user)->postJson(route('spans.create.youtube'), [
            'url' => 'https://www.youtube.com/watch?v=PvHroaq76jk',
        ])->assertOk()
            ->assertJsonPath('existing_span.id', $existing->id)
            ->assertJsonPath('existing_span.can_apply_guessed_date', true)
            ->assertJsonPath('guessed_year', 2002);

        $this->actingAs($user)->postJson(route('spans.create.youtube.store'), [
            'url' => 'https://www.youtube.com/watch?v=PvHroaq76jk',
        ])->assertOk()->assertJsonPath('span_id', $existing->id);

        $existing->refresh();
        $this->assertSame(2002, $existing->start_year);
        $this->assertSame('draft', $existing->state);
        $this->assertSame('description', $existing->metadata['youtube_date_source'] ?? null);
        $this->assertSame('Existing Bowie clip', $existing->name);
    }

    public function test_store_does_not_overwrite_an_existing_video_date(): void
    {
        $user = $this->createUserWithoutPersonalSpan();
        $this->fakeYoutubeLookup($this->parkinsonWatchHtml());

        $existing = Span::factory()->create([
            'name' => 'Existing Bowie clip',
            'type_id' => 'thing',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'private',
            'state' => 'draft',
            'start_year' => 2001,
            'metadata' => [
                'subtype' => 'video',
                'youtube_id' => 'PvHroaq76jk',
                'youtube_url' => 'https://www.youtube.com/watch?v=PvHroaq76jk',
            ],
        ]);

        $this->actingAs($user)->postJson(route('spans.create.youtube.store'), [
            'url' => 'https://www.youtube.com/watch?v=PvHroaq76jk',
        ])->assertOk()->assertJsonPath('span_id', $existing->id);

        $this->assertSame(2001, $existing->fresh()->start_year);
    }

    public function test_store_still_creates_a_span_when_the_watch_page_cannot_be_read(): void
    {
        $user = $this->createUserWithoutPersonalSpan();
        Http::fake([
            'https://www.youtube.com/oembed*' => Http::response([
                'title' => 'David Bowie - "I Got Fed Up With Being a Dreadful Person"',
                'author_name' => 'Joe Bowieaddick',
                'author_url' => 'https://www.youtube.com/@joebowieaddick',
                'thumbnail_url' => 'https://i.ytimg.com/vi/PvHroaq76jk/hqdefault.jpg',
            ], 200),
            'https://www.youtube.com/watch*' => Http::response('unavailable', 503),
        ]);

        $response = $this->actingAs($user)->postJson(route('spans.create.youtube.store'), [
            'url' => 'https://www.youtube.com/watch?v=PvHroaq76jk',
        ]);

        $response->assertOk()->assertJsonPath('success', true);
        $span = Span::find($response->json('span_id'));
        $this->assertNotNull($span);
        $this->assertNull($span->start_year);
        $this->assertSame('placeholder', $span->state);
    }

    private function fakeYoutubeLookup(?string $watchHtml = null): void
    {
        Http::fake([
            'https://www.youtube.com/oembed*' => Http::response([
                'title' => 'David Bowie - "I Got Fed Up With Being a Dreadful Person"',
                'author_name' => 'Joe Bowieaddick',
                'author_url' => 'https://www.youtube.com/@joebowieaddick',
                'thumbnail_url' => 'https://i.ytimg.com/vi/PvHroaq76jk/hqdefault.jpg',
            ], 200),
            'https://www.youtube.com/watch*' => Http::response($watchHtml ?? '<html></html>', 200),
        ]);
    }

    private function parkinsonWatchHtml(): string
    {
        return <<<'HTML'
<html>
<head>
<meta itemprop="uploadDate" content="2025-04-16T23:41:13-07:00">
<meta name="description" content="David Bowie appears on Parkinson in 2002 alongside fellow guest Tom Hanks.">
</head>
<body>
<script>
var ytInitialPlayerResponse = {"videoDetails":{"shortDescription":"David Bowie appears on Parkinson in 2002 alongside fellow guest Tom Hanks for a candid conversation about his 1970s struggles."},"microformat":{"playerMicroformatRenderer":{"uploadDate":"2025-04-16T23:41:13-07:00"}}};
</script>
</body>
</html>
HTML;
    }
}
