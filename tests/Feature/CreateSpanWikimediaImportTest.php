<?php

namespace Tests\Feature;

use App\Models\Connection;
use App\Models\Span;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CreateSpanWikimediaImportTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        Config::set('services.wikimedia.import_on_create', true);
    }

    public function test_creating_a_span_imports_wikipedia_descriptions_and_images_for_new_spans_only(): void
    {
        $user = $this->createUserWithoutPersonalSpan();
        $this->ensureSystemUser();
        $kept = Span::factory()->create([
            'name' => 'Kept Place Xk7',
            'type_id' => 'place',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
            'description' => 'Leave this place alone.',
        ]);

        Http::fake(function ($request) {
            $url = $request->url();

            if (str_contains($url, 'wikipedia.org/w/api.php')) {
                $search = (string) ($request->data()['search'] ?? '');
                $title = str_contains($search, 'Unmatched Place Xk7') ? 'Different Place' : $search;

                return Http::response([$search, [$title], [''], ['https://en.wikipedia.org/wiki/'.str_replace(' ', '_', $title)]]);
            }

            if (str_contains($url, '/page/summary/Imported_Figure_Xk7')) {
                return Http::response($this->summary(
                    'Imported Figure Xk7 was a mathematician.',
                    'https://en.wikipedia.org/wiki/Imported_Figure_Xk7',
                    'Q111',
                    'https://upload.wikimedia.org/wikipedia/commons/imported-figure-xk7.png'
                ));
            }

            if (str_contains($url, '/page/summary/New_Place_Xk7')) {
                return Http::response($this->summary(
                    'New Place Xk7 is a coastal town.',
                    'https://en.wikipedia.org/wiki/New_Place_Xk7',
                    'Q222',
                    'https://upload.wikimedia.org/wikipedia/commons/new-place-xk7.png'
                ));
            }

            if (str_contains($url, '/page/summary/Different_Place')) {
                return Http::response($this->summary(
                    'Somewhere else entirely.',
                    'https://en.wikipedia.org/wiki/Different_Place',
                    'Q999',
                    null
                ));
            }

            return Http::response([], 404);
        });

        $yaml = <<<'YAML'
name: 'Imported Figure Xk7'
type: person
state: placeholder
start: '1815'
description: 'A note from the model.'
connections:
  residence:
    - name: 'Kept Place Xk7'
      type: place
      start: '1815'
      end: '1820'
    - name: 'New Place Xk7'
      type: place
      start: '1821'
      end: '1830'
    - name: 'Unmatched Place Xk7'
      type: place
      start: '1831'
      end: '1840'
YAML;

        $response = $this->actingAs($user)->post(route('spans.store'), [
            'name' => 'Imported Figure Xk7',
            'type_id' => 'person',
            'state' => 'placeholder',
            'ai_yaml' => $yaml,
            'stream' => 1,
        ]);

        $events = collect(preg_split('/\n/', trim($response->streamedContent())))
            ->filter()
            ->map(fn (string $line) => json_decode($line, true))
            ->filter()
            ->values();

        $this->assertSame('complete', $events->last()['event'] ?? null, json_encode($events->last()));
        $this->assertTrue($events->contains(fn (array $event) => ($event['event'] ?? null) === 'status'
            && ($event['message'] ?? null) === 'Fetching Wikipedia descriptions and images…'));

        $person = Span::where('name', 'Imported Figure Xk7')->where('type_id', 'person')->first();
        $this->assertNotNull($person);
        $this->assertSame('Imported Figure Xk7 was a mathematician.', $person->description);
        $this->assertTrue($person->description_from_wikipedia);
        $this->assertSame('Q111', $person->metadata['wikidata_id'] ?? null);
        $this->assertTrue($this->sourcesContain($person, 'https://en.wikipedia.org/wiki/Imported_Figure_Xk7'));
        $this->assertTrue($this->hasLeadImage($person, 'https://upload.wikimedia.org/wikipedia/commons/imported-figure-xk7.png'));

        $place = Span::where('name', 'New Place Xk7')->where('type_id', 'place')->first();
        $this->assertNotNull($place);
        $this->assertSame('New Place Xk7 is a coastal town.', $place->description);
        $this->assertTrue($place->description_from_wikipedia);
        $this->assertSame('Q222', $place->metadata['wikidata_id'] ?? null);
        $this->assertTrue($this->hasLeadImage($place, 'https://upload.wikimedia.org/wikipedia/commons/new-place-xk7.png'));

        $unmatched = Span::where('name', 'Unmatched Place Xk7')->where('type_id', 'place')->first();
        $this->assertNotNull($unmatched);
        $this->assertTrue($unmatched->description === null || $unmatched->description === '');
        $this->assertFalse($unmatched->description_from_wikipedia);
        $this->assertStringNotContainsString('Skipped Wikipedia', (string) $unmatched->notes);
        $this->assertFalse(Connection::where('type_id', 'features')->where('child_id', $unmatched->id)->exists());

        $kept->refresh();
        $this->assertSame('Leave this place alone.', $kept->description);
        $this->assertFalse($kept->description_from_wikipedia);
        $this->assertFalse(Connection::where('type_id', 'features')->where('child_id', $kept->id)->exists());
    }

    public function test_a_new_private_individual_is_not_looked_up(): void
    {
        $user = $this->createUserWithoutPersonalSpan();
        $this->ensureSystemUser();
        Http::fake();

        $yaml = <<<'YAML'
name: 'Private Figure Xk7'
type: person
state: placeholder
description: 'Keep the private note.'
metadata:
  subtype: private_individual
YAML;

        $response = $this->actingAs($user)->post(route('spans.store'), [
            'name' => 'Private Figure Xk7',
            'type_id' => 'person',
            'state' => 'placeholder',
            'ai_yaml' => $yaml,
            'stream' => 1,
        ]);

        $events = collect(preg_split('/\n/', trim($response->streamedContent())))
            ->filter()
            ->map(fn (string $line) => json_decode($line, true))
            ->filter()
            ->values();

        $this->assertSame('complete', $events->last()['event'] ?? null, json_encode($events->last()));

        $span = Span::where('name', 'Private Figure Xk7')->where('type_id', 'person')->first();
        $this->assertNotNull($span);
        $this->assertSame('Keep the private note.', $span->description);
        $this->assertFalse($span->description_from_wikipedia);
        Http::assertNothingSent();
    }

    /**
     * @return array<string, mixed>
     */
    private function summary(string $extract, string $url, string $wikidataId, ?string $image): array
    {
        $payload = [
            'extract' => $extract,
            'content_urls' => ['desktop' => ['page' => $url]],
            'wikibase_item' => $wikidataId,
        ];

        if ($image) {
            $payload['originalimage'] = ['source' => $image];
            $payload['thumbnail'] = ['source' => $image];
        }

        return $payload;
    }

    private function hasLeadImage(Span $span, string $url): bool
    {
        return Connection::where('type_id', 'features')
            ->where('child_id', $span->id)
            ->whereHas('parent', function ($query) use ($url) {
                $query->where('type_id', 'thing')
                    ->where('metadata->original_url', $url);
            })
            ->exists();
    }

    private function sourcesContain(Span $span, string $url): bool
    {
        foreach ($span->sources ?? [] as $source) {
            if (is_array($source) && ($source['url'] ?? null) === $url) {
                return true;
            }
        }

        return false;
    }

    private function ensureSystemUser(): void
    {
        if (User::where('email', 'system@lifespan.app')->exists()) {
            return;
        }

        User::factory()->create(['email' => 'system@lifespan.app']);
    }
}
