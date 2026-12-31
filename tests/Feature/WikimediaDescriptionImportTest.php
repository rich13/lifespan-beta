<?php

namespace Tests\Feature;

use App\Models\Span;
use App\Services\WikipediaImportService;
use App\Services\WikimediaService;
use Tests\TestCase;

class WikimediaDescriptionImportTest extends TestCase
{
    public function test_admin_can_replace_an_existing_description_with_a_wikipedia_extract(): void
    {
        $admin = $this->createUserWithoutPersonalSpan(['is_admin' => true]);
        $span = $this->describedSpan($admin->id, 'A note written here.');

        $this->mockWikipediaDescription('Augusta Ada King, Countess of Lovelace was an English mathematician.', true);

        $response = $this->actingAs($admin)->postJson("/api/spans/{$span->id}/fetch-wikimedia-description");

        $response->assertOk();
        $response->assertJsonPath('success', true);
        $response->assertJsonPath('from_wikipedia', true);

        $span->refresh();
        $this->assertSame('Augusta Ada King, Countess of Lovelace was an English mathematician.', $span->description);
        $this->assertTrue($span->description_from_wikipedia);
        $this->assertSame('https://en.wikipedia.org/wiki/Ada_Lovelace', $span->wikipediaDescriptionUrl());

        $span->update(['notes' => 'Leave the description alone.']);
        $this->assertTrue($span->fresh()->description_from_wikipedia);
    }

    public function test_updating_the_same_wikipedia_description_keeps_the_flag(): void
    {
        $admin = $this->createUserWithoutPersonalSpan(['is_admin' => true]);
        $span = $this->describedSpan($admin->id, 'An older extract.');
        $span->updateWithWikipediaDescription([
            'description' => 'An older extract.',
        ], true);

        $this->mockWikipediaDescription('A newer extract from the article.', true);

        $this->actingAs($admin)
            ->postJson("/api/spans/{$span->id}/fetch-wikimedia-description")
            ->assertOk();

        $span->refresh();
        $this->assertSame('A newer extract from the article.', $span->description);
        $this->assertTrue($span->description_from_wikipedia);
    }

    public function test_a_wikidata_only_description_is_not_marked_as_wikipedia(): void
    {
        $admin = $this->createUserWithoutPersonalSpan(['is_admin' => true]);
        $span = $this->describedSpan($admin->id, 'Previous extract.');
        $span->updateWithWikipediaDescription([
            'description' => 'Previous extract.',
        ], true);

        $this->mockWikipediaDescription('English mathematician', false);

        $this->actingAs($admin)
            ->postJson("/api/spans/{$span->id}/fetch-wikimedia-description")
            ->assertOk()
            ->assertJsonPath('from_wikipedia', false);

        $span->refresh();
        $this->assertSame('English mathematician', $span->description);
        $this->assertFalse($span->description_from_wikipedia);
    }

    public function test_editing_the_description_clears_the_wikipedia_flag(): void
    {
        $admin = $this->createUserWithoutPersonalSpan(['is_admin' => true]);
        $span = $this->describedSpan($admin->id, 'Wikipedia extract.');
        $span->updateWithWikipediaDescription([
            'description' => 'Wikipedia extract.',
        ], true);

        $this->actingAs($admin)
            ->putJson("/api/spans/{$span->id}/description", [
                'description' => 'Rewritten by hand.',
            ])
            ->assertOk();

        $span->refresh();
        $this->assertSame('Rewritten by hand.', $span->description);
        $this->assertFalse($span->description_from_wikipedia);
    }

    public function test_non_admin_cannot_fetch_a_description(): void
    {
        $user = $this->createUserWithoutPersonalSpan(['is_admin' => false]);
        $span = $this->describedSpan($user->id, 'Keep this.');

        $this->actingAs($user)
            ->postJson("/api/spans/{$span->id}/fetch-wikimedia-description")
            ->assertForbidden();

        $this->assertSame('Keep this.', $span->fresh()->description);
        $this->assertFalse($span->fresh()->description_from_wikipedia);
    }

    public function test_description_card_shows_the_wikipedia_badge_and_an_update_button_for_admins(): void
    {
        $admin = $this->createUserWithoutPersonalSpan(['is_admin' => true]);
        $span = $this->describedSpan($admin->id, 'Wikipedia extract.');
        $span->updateWithWikipediaDescription([
            'description' => 'Wikipedia extract.',
            'sources' => [[
                'title' => 'Wikipedia',
                'url' => 'https://en.wikipedia.org/wiki/Ada_Lovelace',
                'type' => 'web',
                'added_by' => 'wikidata_fetch',
            ]],
        ], true);
        $span->refresh();

        $this->actingAs($admin)
            ->view('components.spans.cards.description-card', ['span' => $span])
            ->assertSee('from Wikipedia', false)
            ->assertSee('https://en.wikipedia.org/wiki/Ada_Lovelace', false)
            ->assertSee('Update from Wikidata', false)
            ->assertSee('js-fetch-wikimedia-description', false);
    }

    public function test_description_card_keeps_the_hidden_create_span_button_outside_the_action_group(): void
    {
        $admin = $this->createUserWithoutPersonalSpan(['is_admin' => true]);
        $span = $this->describedSpan($admin->id, 'Wikipedia extract.');

        $html = (string) $this->actingAs($admin)
            ->view('components.spans.cards.description-card', ['span' => $span]);

        $document = new \DOMDocument();
        @$document->loadHTML($html);
        $xpath = new \DOMXPath($document);

        $group = $xpath->query('//*[@id="description-card"]//*[contains(concat(" ", normalize-space(@class), " "), " btn-group ")]')->item(0);
        $this->assertNotNull($group);

        $createButtonInGroup = $xpath->query('.//*[@id="create-span-from-selection-btn"]', $group);
        $this->assertSame(0, $createButtonInGroup->length);

        $firstGroupButton = $xpath->query('.//*[contains(concat(" ", normalize-space(@class), " "), " btn ")]', $group)->item(0);
        $this->assertNotNull($firstGroupButton);
        $this->assertSame('edit-description-btn', $firstGroupButton->getAttribute('id'));

        $createButton = $xpath->query('//*[@id="create-span-from-selection-btn"]')->item(0);
        $this->assertNotNull($createButton);
    }

    public function test_a_private_individual_is_not_offered_a_wikipedia_import(): void
    {
        $admin = $this->createUserWithoutPersonalSpan(['is_admin' => true]);
        $span = Span::create([
            'name' => 'Alex Smith',
            'type_id' => 'person',
            'state' => 'placeholder',
            'access_level' => 'public',
            'owner_id' => $admin->id,
            'updater_id' => $admin->id,
            'metadata' => ['subtype' => 'private_individual'],
        ]);

        $this->actingAs($admin)
            ->view('components.spans.cards.description-card', ['span' => $span])
            ->assertDontSee('Fetch from Wikidata', false)
            ->assertDontSee('Update from Wikidata', false)
            ->assertDontSee('js-fetch-wikimedia-description', false)
            ->assertDontSee('Research this', false);

        $this->actingAs($admin)
            ->postJson("/api/spans/{$span->id}/fetch-wikimedia-description")
            ->assertStatus(422)
            ->assertJsonPath('success', false);
    }

    public function test_description_card_hides_the_badge_and_the_import_button_from_other_users(): void
    {
        $owner = $this->createUserWithoutPersonalSpan(['is_admin' => false]);
        $span = $this->describedSpan($owner->id, 'Written here.');

        $this->actingAs($owner)
            ->view('components.spans.cards.description-card', ['span' => $span])
            ->assertDontSee('from Wikipedia', false)
            ->assertDontSee('Update from Wikidata', false)
            ->assertDontSee('Fetch from Wikidata', false);
    }

    public function test_bulk_wikipedia_import_marks_the_description(): void
    {
        $admin = $this->createUserWithoutPersonalSpan(['is_admin' => true]);
        $span = Span::create([
            'name' => 'Ada Lovelace',
            'type_id' => 'person',
            'state' => 'placeholder',
            'access_level' => 'public',
            'owner_id' => $admin->id,
            'updater_id' => $admin->id,
            'metadata' => ['subtype' => 'public_figure'],
            'sources' => [[
                'title' => 'Wikipedia',
                'url' => 'https://en.wikipedia.org/wiki/Ada_Lovelace',
                'type' => 'web',
            ]],
        ]);

        $this->mock(WikimediaService::class, function ($mock) {
            $mock->shouldReceive('getDescriptionForSpan')->once()->andReturn([
                'description' => 'English mathematician and writer.',
                'from_wikipedia' => true,
                'wikipedia_url' => 'https://en.wikipedia.org/wiki/Ada_Lovelace',
                'dates' => null,
            ]);
            $mock->shouldReceive('recordedNameMatches')->once()->andReturn(true);
        });

        $result = app(WikipediaImportService::class)->processSpan($span->fresh());

        $this->assertTrue($result['success']);
        $span->refresh();
        $this->assertSame('English mathematician and writer.', $span->description);
        $this->assertTrue($span->description_from_wikipedia);
    }

    private function describedSpan(string $ownerId, string $description): Span
    {
        return Span::create([
            'name' => 'Ada Lovelace',
            'type_id' => 'person',
            'state' => 'placeholder',
            'access_level' => 'public',
            'owner_id' => $ownerId,
            'updater_id' => $ownerId,
            'description' => $description,
        ]);
    }

    private function mockWikipediaDescription(string $description, bool $fromWikipedia): void
    {
        $this->mock(WikimediaService::class, function ($mock) use ($description, $fromWikipedia) {
            $mock->shouldReceive('getDescriptionForSpan')->once()->andReturn([
                'description' => $description,
                'from_wikipedia' => $fromWikipedia,
                'wikipedia_url' => 'https://en.wikipedia.org/wiki/Ada_Lovelace',
                'dates' => null,
            ]);
        });
    }
};
