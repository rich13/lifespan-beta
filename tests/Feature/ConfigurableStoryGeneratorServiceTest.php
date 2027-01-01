<?php

namespace Tests\Feature;

use Tests\TestCase;
use App\Models\Span;
use App\Models\Connection;
use App\Services\ConfigurableStoryGeneratorService;
use App\Support\PrecomputedSpanConnections;
use Illuminate\Support\Facades\DB;

class ConfigurableStoryGeneratorServiceTest extends TestCase
{
    public function test_person_story_generation_with_past_tense()
    {
        // Create a person who has ended (died)
        $person = Span::factory()->create([
            'name' => 'John Lennon',
            'type_id' => 'person',
            'start_year' => 1940,
            'start_month' => 10,
            'start_day' => 9,
            'end_year' => 1980,
            'end_month' => 12,
            'end_day' => 8,
            'metadata' => ['gender' => 'male'],
        ]);

        // Create parents
        $father = Span::factory()->create(['name' => 'Alfred Lennon', 'type_id' => 'person']);
        $mother = Span::factory()->create(['name' => 'Julia Lennon', 'type_id' => 'person']);
        
        // Connect parents
        Connection::factory()->create([
            'parent_id' => $father->id,
            'child_id' => $person->id,
            'type_id' => 'family',
        ]);
        Connection::factory()->create([
            'parent_id' => $mother->id,
            'child_id' => $person->id,
            'type_id' => 'family',
        ]);

        // Create a child
        $child = Span::factory()->create(['name' => 'Julian Lennon', 'type_id' => 'person']);
        Connection::factory()->create([
            'parent_id' => $person->id,
            'child_id' => $child->id,
            'type_id' => 'family',
        ]);

        $service = new ConfigurableStoryGeneratorService();
        $story = $service->generateStory($person);

        // The story structure has paragraphs as an array, get the first paragraph
        $storyText = $story['paragraphs'][0] ?? '';

        // Check that past tense is used
        $this->assertStringContainsString('was the child of', $storyText);
        $this->assertStringContainsString('had one child', $storyText);

        $plainText = $service->plainTextFromStory($story);
        $this->assertStringContainsString('was the child of', $plainText);
        $this->assertStringNotContainsString('<a ', $plainText);
        $this->assertStringContainsString('Alfred Lennon', $plainText);
    }

    public function test_deceased_person_age_sentence_uses_deceased_template()
    {
        // Create a deceased person
        $person = Span::factory()->create([
            'name' => 'Albert Einstein',
            'type_id' => 'person',
            'start_year' => 1879,
            'start_month' => 3,
            'start_day' => 14,
            'end_year' => 1955,
            'end_month' => 4,
            'end_day' => 18,
            'metadata' => ['gender' => 'male'],
        ]);

        $service = new ConfigurableStoryGeneratorService();
        $story = $service->generateStory($person);

        $storyText = $story['paragraphs'][0] ?? '';

        // Check that the deceased template is used for age
        // Should say "He lived to the age of 76." instead of "He was 76 years old."
        $this->assertStringContainsString('lived to the age of', $storyText);
        $this->assertStringNotContainsString('was 76 years old', $storyText);
        
        // Should contain the age
        $this->assertStringContainsString('76', $storyText);
    }

    public function test_living_person_age_sentence_uses_normal_template()
    {
        // Create a living person (explicitly set no end date)
        $person = Span::factory()->create([
            'name' => 'Jane Smith',
            'type_id' => 'person',
            'start_year' => 1990,
            'start_month' => 5,
            'start_day' => 15,
            'end_year' => null,
            'end_month' => null,
            'end_day' => null,
            'metadata' => ['gender' => 'female'],
        ]);

        $service = new ConfigurableStoryGeneratorService();
        $story = $service->generateStory($person);

        $storyText = $story['paragraphs'][0] ?? '';

        // Check that the normal template is used for age
        // Should say "She is X years old." instead of "She lived to the age of X."
        $this->assertStringContainsString('is', $storyText);
        $this->assertStringNotContainsString('lived to the age of', $storyText);
    }

    public function test_urls_are_preserved_in_story_generation(): void
    {
        $span = Span::factory()->create([
            'type_id' => 'person',
            'name' => 'Test Person',
            'start_year' => 1990,
            'end_year' => null,
            'end_month' => null,
            'end_day' => null,
        ]);

        $service = new ConfigurableStoryGeneratorService();
        
        // Generate a story
        $result = $service->generateStory($span);
        
        // Get the story text from the paragraphs
        $storyText = implode(' ', $result['paragraphs']);
        
        // Verify that URLs are preserved correctly (no spaces inserted)
        $this->assertStringContainsString('/spans/', $storyText);
        $this->assertStringNotContainsString('beta. lifespan. dev', $storyText);
        $this->assertStringNotContainsString('localhost:8000. spans', $storyText);
    }

    public function test_track_story_generation_with_artist_from_album(): void
    {
        // Create an artist
        $artist = Span::factory()->create([
            'name' => 'Foo Fighters',
            'type_id' => 'band',
        ]);

        // Create an album
        $album = Span::factory()->create([
            'name' => 'The Colour and the Shape',
            'type_id' => 'thing',
            'metadata' => ['subtype' => 'album'],
            'start_year' => 1997,
            'end_year' => null,
            'end_month' => null,
            'end_day' => null,
        ]);

        // Create a track
        $track = Span::factory()->create([
            'name' => 'Everlong',
            'type_id' => 'thing',
            'metadata' => ['subtype' => 'track', 'duration' => '4:10'],
            'start_year' => 1997,
            'end_year' => null,
            'end_month' => null,
            'end_day' => null,
        ]);

        // Connect artist to album
        Connection::factory()->create([
            'parent_id' => $artist->id,
            'child_id' => $album->id,
            'type_id' => 'created',
        ]);

        // Connect track to album
        Connection::factory()->create([
            'parent_id' => $album->id,
            'child_id' => $track->id,
            'type_id' => 'contains',
        ]);

        $service = new ConfigurableStoryGeneratorService();
        $story = $service->generateStory($track);

        $storyText = $story['paragraphs'][0] ?? '';

        // Should include release date
        $this->assertStringContainsString('It was released on', $storyText);
        $this->assertStringContainsString('1997', $storyText);
        
        // Should include album
        $this->assertStringContainsString('It appears on', $storyText);
        $this->assertStringContainsString('The Colour and the Shape', $storyText);
        
        // Should include artist (from album)
        $this->assertStringContainsString('is a track by', $storyText);
        $this->assertStringContainsString('Foo Fighters', $storyText);
    }

    public function test_track_story_generation_with_direct_artist(): void
    {
        // Create an artist
        $artist = Span::factory()->create([
            'name' => 'Dave Grohl',
            'type_id' => 'person',
        ]);

        // Create a track
        $track = Span::factory()->create([
            'name' => 'Everlong',
            'type_id' => 'thing',
            'metadata' => ['subtype' => 'track', 'duration' => '4:10'],
            'start_year' => 1997,
            'end_year' => null,
            'end_month' => null,
            'end_day' => null,
        ]);

        // Connect artist directly to track
        Connection::factory()->create([
            'parent_id' => $artist->id,
            'child_id' => $track->id,
            'type_id' => 'created',
        ]);

        $service = new ConfigurableStoryGeneratorService();
        $story = $service->generateStory($track);

        $storyText = $story['paragraphs'][0] ?? '';

        // Should include artist directly
        $this->assertStringContainsString('is a track by', $storyText);
        $this->assertStringContainsString('Dave Grohl', $storyText);
        
        // Should not include album (since no album connection)
        $this->assertStringNotContainsString('It appears on', $storyText);
    }

    public function test_plaque_story_generation_with_features_and_location(): void
    {
        // Create a person that the plaque features
        $person = Span::factory()->create([
            'name' => 'William Morris',
            'type_id' => 'person',
        ]);

        // Create a location for the plaque
        $location = Span::factory()->create([
            'name' => 'Woodford Hall',
            'type_id' => 'place',
        ]);

        // Create a plaque
        $plaque = Span::factory()->create([
            'name' => 'William Morris and Woodford Hall white plaque',
            'type_id' => 'thing',
            'metadata' => ['subtype' => 'plaque', 'colour' => 'white'],
            'start_year' => 1847,
        ]);

        // Connect plaque to person (plaque FEATURES person - plaque is parent, person is child)
        Connection::factory()->create([
            'parent_id' => $plaque->id,
            'child_id' => $person->id,
            'type_id' => 'features',
        ]);

        // Connect plaque to location (plaque is LOCATED at location - plaque is parent, location is child)
        Connection::factory()->create([
            'parent_id' => $plaque->id,
            'child_id' => $location->id,
            'type_id' => 'located',
        ]);

        $service = new ConfigurableStoryGeneratorService();
        $story = $service->generateStory($plaque);

        $storyText = $story['paragraphs'][0] ?? '';

        // Should include the featured person
        $this->assertStringContainsString('This plaque features', $storyText);
        $this->assertStringContainsString('William Morris', $storyText);

        // Should include the location
        $this->assertStringContainsString('located at', $storyText);
        $this->assertStringContainsString('Woodford Hall', $storyText);

        // Should NOT use the fallback template
        $this->assertStringNotContainsString('was a plaque thing', $storyText);
        $this->assertStringNotContainsString("That's all for now", $storyText);
    }

    public function test_plaque_story_without_connections_uses_fallback(): void
    {
        // Create a plaque without any connections
        $plaque = Span::factory()->create([
            'name' => 'Unknown Plaque',
            'type_id' => 'thing',
            'metadata' => ['subtype' => 'plaque'],
            'start_year' => 1900,
        ]);

        $service = new ConfigurableStoryGeneratorService();
        $story = $service->generateStory($plaque);

        $storyText = $story['paragraphs'][0] ?? '';

        // Without connections, should use the fallback template
        $this->assertStringContainsString('Unknown Plaque', $storyText);
        $this->assertStringContainsString('plaque thing', $storyText);
        $this->assertStringContainsString("That's all for now", $storyText);
    }

    public function test_photo_story_generation_with_education_and_employment(): void
    {
        // Create a person
        $person = Span::factory()->create([
            'name' => 'Richard Northover',
            'type_id' => 'person',
            'start_year' => 1977,
            'start_month' => 1,
            'start_day' => 15,
            'end_year' => null,
            'end_month' => null,
            'end_day' => null,
            'metadata' => ['gender' => 'male'],
        ]);

        // Create a school
        $school = Span::factory()->create([
            'name' => 'St Saviours School',
            'type_id' => 'organisation',
            'metadata' => ['subtype' => 'school'],
        ]);

        // Create a place (London)
        $london = Span::factory()->create([
            'name' => 'London',
            'type_id' => 'place',
        ]);

        // Create a photo taken in 1985
        $photo = Span::factory()->create([
            'name' => 'Photo of Richard Northover 1985',
            'type_id' => 'thing',
            'metadata' => ['subtype' => 'photo'],
            'start_year' => 1985,
            'start_month' => 9,
            'start_day' => 1,
            'end_year' => null,
            'end_month' => null,
            'end_day' => null,
            'start_precision' => 'day',
            'end_precision' => null,
        ]);

        // Connect photo to person
        Connection::factory()->create([
            'parent_id' => $photo->id,
            'child_id' => $person->id,
            'type_id' => 'features',
        ]);

        // Create education connection span (1982-1988)
        $educationSpan = Span::factory()->create([
            'type_id' => 'connection',
            'start_year' => 1982,
            'start_month' => null,
            'start_day' => null,
            'end_year' => 1988,
            'end_month' => null,
            'end_day' => null,
            'start_precision' => 'year',
            'end_precision' => 'year',
        ]);

        // Connect person to school
        Connection::factory()->create([
            'parent_id' => $person->id,
            'child_id' => $school->id,
            'type_id' => 'education',
            'connection_span_id' => $educationSpan->id,
        ]);

        // Create residence connection span (1977-1990)
        $residenceSpan = Span::factory()->create([
            'type_id' => 'connection',
            'start_year' => 1977,
            'start_month' => null,
            'start_day' => null,
            'end_year' => 1990,
            'end_month' => null,
            'end_day' => null,
            'start_precision' => 'year',
            'end_precision' => 'year',
        ]);

        // Connect person to place
        Connection::factory()->create([
            'parent_id' => $person->id,
            'child_id' => $london->id,
            'type_id' => 'residence',
            'connection_span_id' => $residenceSpan->id,
        ]);

        $service = new ConfigurableStoryGeneratorService();
        $story = $service->generateStory($photo);

        $storyText = implode(' ', $story['paragraphs']);

        // Should include basic photo information
        $this->assertStringContainsString('This is a photo of', $storyText);
        $this->assertStringContainsString('Richard Northover', $storyText);
        $this->assertStringContainsString('<ul', $storyText);
        $this->assertStringContainsString('<li>', $storyText);

        // Should include age (8 years old in 1985)
        $this->assertStringContainsString('8 years old', $storyText);

        // Should include education at photo date
        $this->assertStringContainsString('studied at', $storyText);
        $this->assertStringContainsString('St Saviours School', $storyText);

        // Should include residence at photo date
        $this->assertStringContainsString('lived in', $storyText);
        $this->assertStringContainsString('London', $storyText);
        $this->assertStringNotContainsString('He studied at', $story['paragraphs'][0] ?? '');
    }

    public function test_photo_story_lists_each_person_as_a_bullet(): void
    {
        $richard = Span::factory()->create([
            'name' => 'Richard Northover',
            'type_id' => 'person',
            'start_year' => 1976,
            'start_month' => 2,
            'start_day' => 13,
            'metadata' => ['gender' => 'male'],
        ]);
        $simon = Span::factory()->create([
            'name' => 'Simon Northover',
            'type_id' => 'person',
            'start_year' => 1978,
            'start_month' => 8,
            'start_day' => 15,
            'metadata' => ['gender' => 'male'],
        ]);
        $photo = Span::factory()->create([
            'name' => 'Brothers',
            'type_id' => 'thing',
            'metadata' => ['subtype' => 'photo'],
            'start_year' => 2006,
            'start_month' => 6,
            'start_day' => 25,
            'end_year' => 2006,
            'end_month' => 6,
            'end_day' => 25,
        ]);
        Connection::factory()->create([
            'parent_id' => $photo->id,
            'child_id' => $simon->id,
            'type_id' => 'features',
        ]);
        Connection::factory()->create([
            'parent_id' => $photo->id,
            'child_id' => $richard->id,
            'type_id' => 'features',
        ]);

        $bbc = Span::factory()->create([
            'name' => 'BBC',
            'type_id' => 'organisation',
        ]);
        $role = Span::factory()->create([
            'name' => 'Web Developer',
            'type_id' => 'role',
        ]);
        $roleSpan = Span::factory()->create([
            'type_id' => 'connection',
            'start_year' => 2006,
            'start_month' => 2,
            'end_year' => 2015,
            'end_month' => 9,
        ]);
        Connection::factory()->create([
            'parent_id' => $richard->id,
            'child_id' => $role->id,
            'type_id' => 'has_role',
            'connection_span_id' => $roleSpan->id,
        ]);
        Connection::factory()->create([
            'parent_id' => $roleSpan->id,
            'child_id' => $bbc->id,
            'type_id' => 'at_organisation',
        ]);

        $story = (new ConfigurableStoryGeneratorService())->generateStory($photo->fresh());
        $storyText = implode(' ', $story['paragraphs']);

        $this->assertStringContainsString('<li>', $storyText);
        $this->assertSame(2, substr_count($storyText, '<li>'));
        $this->assertStringContainsString('Richard Northover was 30 years old', $storyText);
        $this->assertStringContainsString('Simon Northover was 27 years old', $storyText);
        $this->assertTrue(
            strpos($story['paragraphs'][0], 'Richard Northover') < strpos($story['paragraphs'][0], 'Simon Northover')
        );
        $this->assertTrue(
            strpos($storyText, 'Richard Northover was 30 years old') < strpos($storyText, 'Simon Northover was 27 years old')
        );
        $this->assertStringContainsString('Web Developer', $storyText);
        $this->assertStringContainsString('BBC', $storyText);
        $this->assertStringNotContainsString('He was Web Developer', $storyText);
    }

    public function test_residence_places_deduplicate_by_city(): void
    {
        // Create a person with multiple residences in the same city
        $person = Span::factory()->create([
            'name' => 'Test Person',
            'type_id' => 'person',
            'start_year' => 1980,
            'start_month' => null,
            'start_day' => null,
            'end_year' => null,
            'end_month' => null,
            'end_day' => null,
            'metadata' => ['gender' => 'male'],
        ]);

        // Create two different London addresses (same city, different place spans)
        $londonAddress1 = Span::factory()->create([
            'name' => 'Brantwood Road, London Borough of Lambeth',
            'type_id' => 'place',
        ]);
        $londonAddress2 = Span::factory()->create([
            'name' => '15 Colne Road, Clapton Park',
            'type_id' => 'place',
        ]);

        // Add geospatial data so both resolve to "London" via hierarchy
        $londonHierarchy = [
            ['name' => 'London', 'type' => 'administrative', 'admin_level' => 8],
            ['name' => 'England', 'type' => 'state', 'admin_level' => 4],
            ['name' => 'United Kingdom', 'type' => 'country', 'admin_level' => 2],
        ];
        $osmBase = [
            'place_id' => 1,
            'osm_type' => 'way',
            'osm_id' => 1,
            'canonical_name' => 'London',
            'hierarchy' => $londonHierarchy,
        ];
        foreach ([$londonAddress1, $londonAddress2] as $i => $place) {
            $place->metadata = array_merge($place->metadata ?? [], [
                'external_refs' => [
                    'osm' => array_merge($osmBase, [
                        'place_id' => 100 + $i,
                        'osm_id' => 100 + $i,
                        'display_name' => $place->name,
                        'canonical_name' => $place->name,
                    ]),
                ],
            ]);
            $place->save();
        }

        // Create residence connections (chronological order)
        $residenceSpan1 = Span::factory()->create([
            'type_id' => 'connection',
            'start_year' => 1990,
            'end_year' => 1995,
            'start_precision' => 'year',
            'end_precision' => 'year',
        ]);
        $residenceSpan2 = Span::factory()->create([
            'type_id' => 'connection',
            'start_year' => 1996,
            'end_year' => 2000,
            'start_precision' => 'year',
            'end_precision' => 'year',
        ]);

        Connection::factory()->create([
            'parent_id' => $person->id,
            'child_id' => $londonAddress1->id,
            'type_id' => 'residence',
            'connection_span_id' => $residenceSpan1->id,
        ]);
        Connection::factory()->create([
            'parent_id' => $person->id,
            'child_id' => $londonAddress2->id,
            'type_id' => 'residence',
            'connection_span_id' => $residenceSpan2->id,
        ]);

        $service = new ConfigurableStoryGeneratorService();
        $story = $service->generateStory($person);

        $storyText = implode(' ', $story['paragraphs'] ?? []);

        // Should contain the residence sentence
        $this->assertStringContainsString('lived in', $storyText);
        $this->assertStringContainsString('London', $storyText);

        // With 2 London addresses: without dedup we'd have 2 London links in residence + 1 in longest = 3 total
        // With dedup we have 1 in residence + 1 in longest = 2 total
        preg_match_all('/<a [^>]*>[^<]*London[^<]*<\/a>/', $storyText, $londonLinks);
        $londonLinkCount = count($londonLinks[0] ?? []);
        $this->assertSame(2, $londonLinkCount, 'London should appear in residence (once, deduplicated) and longest-residence');
    }

    public function test_residence_places_deduplicate_multiple_cities_preserves_order(): void
    {
        // Person who lived in Cape Town, then London, then Edinburgh
        $person = Span::factory()->create([
            'name' => 'Test Person',
            'type_id' => 'person',
            'start_year' => 1970,
            'start_month' => null,
            'start_day' => null,
            'end_year' => null,
            'end_month' => null,
            'end_day' => null,
            'metadata' => ['gender' => 'male'],
        ]);

        $osmRequired = ['place_id' => 1, 'osm_type' => 'way', 'osm_id' => 1, 'canonical_name' => 'Place'];

        $capeTown = Span::factory()->create(['name' => 'Cape Town suburb', 'type_id' => 'place']);
        $capeTown->metadata = array_merge($capeTown->metadata ?? [], [
            'external_refs' => ['osm' => array_merge($osmRequired, [
                'canonical_name' => 'Cape Town',
                'hierarchy' => [['name' => 'Cape Town', 'type' => 'city', 'admin_level' => 8]],
            ])],
        ]);
        $capeTown->save();

        $london1 = Span::factory()->create(['name' => 'London address 1', 'type_id' => 'place']);
        $london1->metadata = array_merge($london1->metadata ?? [], [
            'external_refs' => ['osm' => array_merge($osmRequired, [
                'place_id' => 2, 'osm_id' => 2, 'canonical_name' => 'London',
                'hierarchy' => [['name' => 'London', 'type' => 'administrative', 'admin_level' => 8]],
            ])],
        ]);
        $london1->save();

        $london2 = Span::factory()->create(['name' => 'London address 2', 'type_id' => 'place']);
        $london2->metadata = array_merge($london2->metadata ?? [], [
            'external_refs' => ['osm' => array_merge($osmRequired, [
                'place_id' => 3, 'osm_id' => 3, 'canonical_name' => 'London',
                'hierarchy' => [['name' => 'London', 'type' => 'administrative', 'admin_level' => 8]],
            ])],
        ]);
        $london2->save();

        $edinburgh = Span::factory()->create(['name' => 'Edinburgh address', 'type_id' => 'place']);
        $edinburgh->metadata = array_merge($edinburgh->metadata ?? [], [
            'external_refs' => ['osm' => array_merge($osmRequired, [
                'place_id' => 4, 'osm_id' => 4, 'canonical_name' => 'Edinburgh',
                'hierarchy' => [['name' => 'City of Edinburgh', 'type' => 'administrative', 'admin_level' => 8]],
            ])],
        ]);
        $edinburgh->save();

        foreach ([$capeTown, $london1, $london2, $edinburgh] as $i => $place) {
            $span = Span::factory()->create([
                'type_id' => 'connection',
                'start_year' => 1980 + $i * 5,
                'end_year' => 1984 + $i * 5,
                'start_precision' => 'year',
                'end_precision' => 'year',
            ]);
            Connection::factory()->create([
                'parent_id' => $person->id,
                'child_id' => $place->id,
                'type_id' => 'residence',
                'connection_span_id' => $span->id,
            ]);
        }

        $service = new ConfigurableStoryGeneratorService();
        $story = $service->generateStory($person);

        $storyText = implode(' ', $story['paragraphs'] ?? []);

        // Should contain all three cities in chronological order: Cape Town, London, Edinburgh
        $this->assertStringContainsString('Cape Town', $storyText);
        $this->assertStringContainsString('London', $storyText);
        $this->assertStringContainsString('Edinburgh', $storyText);

        // Order should be Cape Town, London, Edinburgh (first occurrence of each in residence sentence)
        $capeTownPos = strpos($storyText, 'Cape Town');
        $londonPos = strpos($storyText, 'London');
        $edinburghPos = strpos($storyText, 'Edinburgh');
        $this->assertLessThan($londonPos, $capeTownPos, 'Cape Town should appear before London');
        $this->assertLessThan($edinburghPos, $londonPos, 'London should appear before Edinburgh');
    }

    public function test_person_story_loads_subject_connections_once_without_precomputed_dump(): void
    {
        $person = Span::factory()->create([
            'name' => 'Query Person',
            'type_id' => 'person',
            'start_year' => 1970,
            'end_year' => 2020,
            'metadata' => ['gender' => 'male'],
        ]);

        $place = Span::factory()->create([
            'name' => 'Test Town',
            'type_id' => 'place',
            'access_level' => 'public',
        ]);
        $school = Span::factory()->create([
            'name' => 'Test School',
            'type_id' => 'organisation',
            'access_level' => 'public',
        ]);
        $employer = Span::factory()->create([
            'name' => 'Test Employer',
            'type_id' => 'organisation',
            'access_level' => 'public',
        ]);
        $band = Span::factory()->create([
            'name' => 'Test Band',
            'type_id' => 'band',
            'access_level' => 'public',
        ]);
        $partner = Span::factory()->create([
            'name' => 'Test Partner',
            'type_id' => 'person',
            'access_level' => 'public',
        ]);

        foreach ([
            ['child' => $place, 'type' => 'residence'],
            ['child' => $school, 'type' => 'education'],
            ['child' => $employer, 'type' => 'employment'],
            ['child' => $band, 'type' => 'membership'],
            ['child' => $partner, 'type' => 'relationship'],
        ] as $item) {
            Connection::factory()->create([
                'parent_id' => $person->id,
                'child_id' => $item['child']->id,
                'type_id' => $item['type'],
            ]);
        }

        $subjectConnectionLoads = 0;
        DB::listen(function ($query) use ($person, &$subjectConnectionLoads) {
            $sql = strtolower($query->sql);
            if (! str_contains($sql, 'from "connections"') && ! str_contains($sql, 'from connections')) {
                return;
            }
            if (! str_contains($sql, 'parent_id') || str_contains($sql, ' in (')) {
                return;
            }
            if (in_array($person->id, $query->bindings, true)) {
                $subjectConnectionLoads++;
            }
        });

        $story = (new ConfigurableStoryGeneratorService())->generateStory($person);

        $this->assertNotEmpty($story['paragraphs'] ?? []);
        $this->assertGreaterThan(0, $subjectConnectionLoads);
        $this->assertLessThanOrEqual(
            2,
            $subjectConnectionLoads,
            'Story should load subject connections once and reuse them for every sentence.'
        );
    }

    public function test_person_story_does_not_run_spatial_place_relation_queries(): void
    {
        $person = Span::factory()->create([
            'name' => 'Geo Person',
            'type_id' => 'person',
            'start_year' => 1980,
            'metadata' => ['gender' => 'male'],
        ]);

        $place = Span::factory()->create([
            'name' => 'Brantwood Road, London Borough of Lambeth',
            'type_id' => 'place',
            'access_level' => 'public',
        ]);
        $place->metadata = array_merge($place->metadata ?? [], [
            'coordinates' => [
                'latitude' => 51.45,
                'longitude' => -0.12,
            ],
            'external_refs' => [
                'osm' => [
                    'place_id' => 1,
                    'osm_type' => 'way',
                    'osm_id' => 1,
                    'canonical_name' => 'Brantwood Road',
                    'hierarchy' => [
                        ['name' => 'London', 'type' => 'administrative', 'admin_level' => 8],
                    ],
                ],
            ],
        ]);
        $place->save();

        Connection::factory()->create([
            'parent_id' => $person->id,
            'child_id' => $place->id,
            'type_id' => 'residence',
        ]);

        $spatialSql = [];
        DB::listen(function ($query) use (&$spatialSql) {
            $sql = strtolower($query->sql);
            if (str_contains($sql, "metadata->'coordinates'") || str_contains($sql, 'boundary_geojson')) {
                $spatialSql[] = $query->sql;
            }
        });

        $story = (new ConfigurableStoryGeneratorService())->generateStory($person);
        $storyText = implode(' ', $story['paragraphs'] ?? []);

        $this->assertStringContainsString('London', $storyText);
        $this->assertSame([], $spatialSql, 'Story should not scan place coordinates or boundaries.');
    }

    public function test_person_story_reuses_passed_family_data_instead_of_walking_the_tree(): void
    {
        $person = Span::factory()->create([
            'name' => 'Query Person',
            'type_id' => 'person',
            'start_year' => 1970,
            'end_year' => 2020,
            'metadata' => ['gender' => 'male'],
        ]);
        $parent = Span::factory()->create([
            'name' => 'Parent Person',
            'type_id' => 'person',
            'access_level' => 'public',
        ]);
        $sibling = Span::factory()->create([
            'name' => 'Sibling Person',
            'type_id' => 'person',
            'access_level' => 'public',
        ]);
        $child = Span::factory()->create([
            'name' => 'Child Person',
            'type_id' => 'person',
            'access_level' => 'public',
        ]);

        Connection::factory()->create([
            'parent_id' => $parent->id,
            'child_id' => $person->id,
            'type_id' => 'family',
        ]);
        Connection::factory()->create([
            'parent_id' => $parent->id,
            'child_id' => $sibling->id,
            'type_id' => 'family',
        ]);
        Connection::factory()->create([
            'parent_id' => $person->id,
            'child_id' => $child->id,
            'type_id' => 'family',
        ]);

        $familyData = [
            'ancestors' => collect([['generation' => 1, 'span' => $parent]]),
            'descendants' => collect([['generation' => 1, 'span' => $child]]),
            'siblings' => collect([$sibling]),
        ];

        $familyJoins = [];
        DB::listen(function ($query) use (&$familyJoins) {
            $sql = strtolower($query->sql);
            if (str_contains($sql, 'inner join') && str_contains($sql, 'connections')) {
                $familyJoins[] = $query->sql;
            }
        });

        $story = (new ConfigurableStoryGeneratorService())->generateStory($person, null, $familyData);
        $storyText = implode(' ', $story['paragraphs'] ?? []);

        $this->assertStringContainsString('Parent Person', $storyText);
        $this->assertStringContainsString('Child Person', $storyText);
        $this->assertStringContainsString('Sibling Person', $storyText);
        $this->assertSame(
            [],
            $familyJoins,
            'Story should not walk parents/children/siblings again when familyData is provided.'
        );
    }

    public function test_current_relationship_without_a_different_past_omits_the_had_a_relationship_sentence(): void
    {
        $person = Span::factory()->create([
            'name' => 'Sigourney Weaver',
            'type_id' => 'person',
            'start_year' => 1949,
            'end_year' => null,
            'end_month' => null,
            'end_day' => null,
            'end_precision' => null,
            'metadata' => ['gender' => 'female'],
            'access_level' => 'public',
        ]);
        $partner = Span::factory()->create([
            'name' => 'Jim Simpson',
            'type_id' => 'person',
            'end_year' => null,
            'end_month' => null,
            'end_day' => null,
            'end_precision' => null,
            'access_level' => 'public',
        ]);

        $this->createRelationship($person, $partner, null);

        $storyText = $this->storyText($person);

        $this->assertStringContainsString('current relationship is with', $storyText);
        $this->assertStringContainsString('Jim Simpson', $storyText);
        $this->assertStringNotContainsString('had a relationship', $storyText);
    }

    public function test_current_relationship_with_a_different_past_keeps_both_sentences(): void
    {
        $person = Span::factory()->create([
            'name' => 'Sigourney Weaver',
            'type_id' => 'person',
            'start_year' => 1949,
            'end_year' => null,
            'end_month' => null,
            'end_day' => null,
            'end_precision' => null,
            'metadata' => ['gender' => 'female'],
            'access_level' => 'public',
        ]);
        $pastPartner = Span::factory()->create([
            'name' => 'Alex Past',
            'type_id' => 'person',
            'end_year' => null,
            'end_month' => null,
            'end_day' => null,
            'end_precision' => null,
            'access_level' => 'public',
        ]);
        $currentPartner = Span::factory()->create([
            'name' => 'Jim Simpson',
            'type_id' => 'person',
            'end_year' => null,
            'end_month' => null,
            'end_day' => null,
            'end_precision' => null,
            'access_level' => 'public',
        ]);

        $this->createRelationship($person, $pastPartner, 1985);
        $this->createRelationship($person, $currentPartner, null);

        $storyText = $this->storyText($person);

        $this->assertStringContainsString('had a relationship with', $storyText);
        $this->assertStringContainsString('Alex Past', $storyText);
        $this->assertStringContainsString('current relationship is with', $storyText);
        $this->assertStringContainsString('Jim Simpson', $storyText);
        $this->assertStringNotContainsString('had relationships with', $storyText);
        $this->assertSame(1, substr_count($storyText, 'Jim Simpson'));
    }

    public function test_past_relationship_sentence_names_partners_and_omits_the_current_one(): void
    {
        $person = Span::factory()->create([
            'name' => 'Sigourney Weaver',
            'type_id' => 'person',
            'start_year' => 1949,
            'end_year' => null,
            'end_month' => null,
            'end_day' => null,
            'end_precision' => null,
            'metadata' => ['gender' => 'female'],
            'access_level' => 'public',
        ]);
        $firstPast = Span::factory()->create([
            'name' => 'Alex Past',
            'type_id' => 'person',
            'access_level' => 'public',
        ]);
        $secondPast = Span::factory()->create([
            'name' => 'Blair Past',
            'type_id' => 'person',
            'access_level' => 'public',
        ]);
        $currentPartner = Span::factory()->create([
            'name' => 'Jim Simpson',
            'type_id' => 'person',
            'end_year' => null,
            'end_month' => null,
            'end_day' => null,
            'end_precision' => null,
            'access_level' => 'public',
        ]);

        $this->createRelationship($person, $secondPast, 1990, 1986);
        $this->createRelationship($person, $firstPast, 1985, 1980);
        $this->createRelationship($person, $currentPartner, null, 1992);

        $storyText = $this->storyText($person);

        $this->assertStringContainsString('had relationships with', $storyText);
        $this->assertStringContainsString('Alex Past', $storyText);
        $this->assertStringContainsString('Blair Past', $storyText);
        $this->assertLessThan(
            strpos($storyText, 'Blair Past'),
            strpos($storyText, 'Alex Past')
        );
        $this->assertStringContainsString('current relationship is with', $storyText);
        $this->assertSame(1, substr_count($storyText, 'Jim Simpson'));
    }

    public function test_ended_relationship_without_a_current_one_keeps_the_had_a_relationship_sentence(): void
    {
        $person = Span::factory()->create([
            'name' => 'Sigourney Weaver',
            'type_id' => 'person',
            'start_year' => 1949,
            'end_year' => null,
            'end_month' => null,
            'end_day' => null,
            'end_precision' => null,
            'metadata' => ['gender' => 'female'],
            'access_level' => 'public',
        ]);
        $partner = Span::factory()->create([
            'name' => 'Alex Past',
            'type_id' => 'person',
            'access_level' => 'public',
        ]);

        $this->createRelationship($person, $partner, 1985);

        $storyText = $this->storyText($person);

        $this->assertStringContainsString('has had a relationship with', $storyText);
        $this->assertStringContainsString('Alex Past', $storyText);
        $this->assertStringNotContainsString('current relationship', $storyText);
    }

    public function test_story_includes_relationship_when_the_person_is_the_object(): void
    {
        $person = Span::factory()->create([
            'name' => 'John Northover',
            'type_id' => 'person',
            'start_year' => 1947,
            'end_year' => null,
            'end_month' => null,
            'end_day' => null,
            'end_precision' => null,
            'metadata' => ['gender' => 'male'],
            'access_level' => 'public',
        ]);
        $partner = Span::factory()->create([
            'name' => 'Lindsay Northover',
            'type_id' => 'person',
            'access_level' => 'public',
        ]);

        $this->createRelationship($partner, $person, 2015);

        $storyText = $this->storyText($person);

        $this->assertStringContainsString('has had a relationship with', $storyText);
        $this->assertStringContainsString('Lindsay Northover', $storyText);
    }

    public function test_story_counts_subject_and_object_relationships_as_the_same_kind_of_connection(): void
    {
        $person = Span::factory()->create([
            'name' => 'John Northover',
            'type_id' => 'person',
            'start_year' => 1947,
            'end_year' => null,
            'end_month' => null,
            'end_day' => null,
            'end_precision' => null,
            'metadata' => ['gender' => 'male'],
            'access_level' => 'public',
        ]);
        $firstPartner = Span::factory()->create([
            'name' => 'Sheila Northover',
            'type_id' => 'person',
            'access_level' => 'public',
        ]);
        $secondPartner = Span::factory()->create([
            'name' => 'Lindsay Northover',
            'type_id' => 'person',
            'access_level' => 'public',
        ]);

        $this->createRelationship($secondPartner, $person, 2015, 1984);
        $this->createRelationship($person, $firstPartner, 1984, 1972);

        $storyText = $this->storyText($person);

        $this->assertStringContainsString('had relationships with', $storyText);
        $this->assertStringContainsString('Sheila Northover', $storyText);
        $this->assertStringContainsString('Lindsay Northover', $storyText);
        $this->assertLessThan(
            strpos($storyText, 'Lindsay Northover'),
            strpos($storyText, 'Sheila Northover')
        );
    }

    public function test_story_counts_a_relationship_stored_in_both_directions_once(): void
    {
        $person = Span::factory()->create([
            'name' => 'John Northover',
            'type_id' => 'person',
            'start_year' => 1947,
            'end_year' => null,
            'end_month' => null,
            'end_day' => null,
            'end_precision' => null,
            'metadata' => ['gender' => 'male'],
            'access_level' => 'public',
        ]);
        $partner = Span::factory()->create([
            'name' => 'Lindsay Northover',
            'type_id' => 'person',
            'access_level' => 'public',
        ]);

        $this->createRelationship($person, $partner, 2015);
        $this->createRelationship($partner, $person, 2015);

        $storyText = $this->storyText($person);

        $this->assertStringContainsString('has had a relationship with', $storyText);
        $this->assertStringContainsString('Lindsay Northover', $storyText);
        $this->assertStringNotContainsString('had relationships with', $storyText);
    }

    public function test_precomputed_story_includes_object_side_relationships(): void
    {
        $person = Span::factory()->create([
            'name' => 'John Northover',
            'type_id' => 'person',
            'start_year' => 1947,
            'end_year' => null,
            'end_month' => null,
            'end_day' => null,
            'end_precision' => null,
            'metadata' => ['gender' => 'male'],
            'access_level' => 'public',
        ]);
        $partner = Span::factory()->create([
            'name' => 'Lindsay Northover',
            'type_id' => 'person',
            'access_level' => 'public',
        ]);

        $this->createRelationship($partner, $person, 2015);

        $precomputed = new PrecomputedSpanConnections(
            $person->connectionsAsSubject()->with(['child', 'parent', 'connectionSpan', 'type'])->get(),
            $person->connectionsAsObject()->with(['child', 'parent', 'connectionSpan', 'type'])->get(),
        );

        $story = (new ConfigurableStoryGeneratorService())->generateStory($person, $precomputed);
        $storyText = implode(' ', $story['paragraphs'] ?? []);

        $this->assertStringContainsString('has had a relationship with', $storyText);
        $this->assertStringContainsString('Lindsay Northover', $storyText);
    }

    public function test_has_role_connection_story_names_the_organisation(): void
    {
        $person = Span::factory()->create([
            'name' => 'Richard Northover',
            'type_id' => 'person',
            'start_year' => 1976,
        ]);
        $role = Span::factory()->create([
            'name' => 'Web Content Developer',
            'type_id' => 'role',
        ]);
        $organisation = Span::factory()->create([
            'name' => 'STM',
            'type_id' => 'organisation',
        ]);
        $hasRole = Connection::factory()->create([
            'parent_id' => $person->id,
            'child_id' => $role->id,
            'type_id' => 'has_role',
        ]);
        $hasRole->connectionSpan->update([
            'start_year' => 2010,
            'start_month' => null,
            'start_day' => null,
            'end_year' => 2012,
            'end_month' => null,
            'end_day' => null,
        ]);
        Connection::factory()->create([
            'parent_id' => $hasRole->connection_span_id,
            'child_id' => $organisation->id,
            'type_id' => 'at_organisation',
        ]);

        $storyText = $this->storyText($hasRole->connectionSpan->fresh());

        $this->assertStringContainsString('Richard Northover', $storyText);
        $this->assertStringContainsString('had the role', $storyText);
        $this->assertStringContainsString('Web Content Developer', $storyText);
        $this->assertStringContainsString('at ', $storyText);
        $this->assertStringContainsString('STM', $storyText);
        $this->assertStringContainsString('from', $storyText);
        $this->assertStringContainsString('2010', $storyText);
        $this->assertStringContainsString('until', $storyText);
        $this->assertStringContainsString('2012', $storyText);
    }

    public function test_ongoing_has_role_connection_story_names_the_organisation(): void
    {
        $person = Span::factory()->create([
            'name' => 'Richard Northover',
            'type_id' => 'person',
            'start_year' => 1976,
        ]);
        $role = Span::factory()->create([
            'name' => 'Consultant Product Manager',
            'type_id' => 'role',
        ]);
        $organisation = Span::factory()->create([
            'name' => 'STM',
            'type_id' => 'organisation',
        ]);
        $hasRole = Connection::factory()->create([
            'parent_id' => $person->id,
            'child_id' => $role->id,
            'type_id' => 'has_role',
        ]);
        $hasRole->connectionSpan->update([
            'start_year' => 2023,
            'start_month' => null,
            'start_day' => null,
            'end_year' => null,
            'end_month' => null,
            'end_day' => null,
        ]);
        Connection::factory()->create([
            'parent_id' => $hasRole->connection_span_id,
            'child_id' => $organisation->id,
            'type_id' => 'at_organisation',
        ]);

        $storyText = $this->storyText($hasRole->connectionSpan->fresh());

        $this->assertStringContainsString('has role', $storyText);
        $this->assertStringNotContainsString('had the role', $storyText);
        $this->assertStringContainsString('Consultant Product Manager', $storyText);
        $this->assertStringContainsString('STM', $storyText);
        $this->assertStringContainsString('since', $storyText);
        $this->assertStringContainsString('2023', $storyText);
    }

    private function storyText(Span $person): string
    {
        $story = (new ConfigurableStoryGeneratorService())->generateStory($person);

        return implode(' ', $story['paragraphs'] ?? []);
    }

    private function createRelationship(Span $person, Span $partner, ?int $endYear, int $startYear = 1980): void
    {
        $connectionSpan = Span::factory()->create([
            'type_id' => 'connection',
            'start_year' => $startYear,
            'start_month' => null,
            'start_day' => null,
            'start_precision' => 'year',
            'end_year' => $endYear,
            'end_month' => null,
            'end_day' => null,
            'end_precision' => $endYear ? 'year' : null,
        ]);

        Connection::factory()->create([
            'parent_id' => $person->id,
            'child_id' => $partner->id,
            'type_id' => 'relationship',
            'connection_span_id' => $connectionSpan->id,
        ]);
    }
} 