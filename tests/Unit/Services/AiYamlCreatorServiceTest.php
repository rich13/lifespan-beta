<?php

namespace Tests\Unit\Services;

use Tests\TestCase;
use App\Services\AiYamlCreatorService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;

class AiYamlCreatorServiceTest extends TestCase
{
    public function test_service_requires_anthropic_api_key()
    {
        // Clear the Anthropic API key
        Config::set('services.anthropic.api_key', null);
        
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('Anthropic API key not configured');
        
        new AiYamlCreatorService();
    }

    public function test_validate_yaml_with_valid_yaml()
    {
        Config::set('services.anthropic.api_key', 'test-key');
        
        $service = new AiYamlCreatorService();
        
        $validYaml = "name: Test Person\ntype: person\nstate: placeholder";
        $result = $service->validateYaml($validYaml);
        
        $this->assertTrue($result['valid']);
        $this->assertArrayHasKey('parsed', $result);
    }

    public function test_validate_yaml_with_invalid_yaml()
    {
        Config::set('services.anthropic.api_key', 'test-key');
        
        $service = new AiYamlCreatorService();
        
        $invalidYaml = "name: Test Person\n  invalid: indentation";
        $result = $service->validateYaml($invalidYaml);
        
        $this->assertFalse($result['valid']);
        $this->assertArrayHasKey('error', $result);
    }

    public function test_cache_key_generation()
    {
        Config::set('services.anthropic.api_key', 'test-key');
        
        $service = new AiYamlCreatorService();
        
        // Use reflection to access private method
        $reflection = new \ReflectionClass($service);
        $method = $reflection->getMethod('getCacheKey');
        $method->setAccessible(true);
        
        $key1 = $method->invoke($service, 'John Doe', null);
        $key2 = $method->invoke($service, 'John Doe', 'the actor');
        $key3 = $method->invoke($service, 'john doe', null);
        
        // Same name should generate same key (case insensitive)
        $this->assertEquals($key1, $key3);
        
        // Different disambiguation should generate different key
        $this->assertNotEquals($key1, $key2);
    }

    public function test_clean_yaml_response()
    {
        Config::set('services.anthropic.api_key', 'test-key');
        
        $service = new AiYamlCreatorService();
        
        // Use reflection to access private method
        $reflection = new \ReflectionClass($service);
        $method = $reflection->getMethod('cleanYamlResponse');
        $method->setAccessible(true);
        
        $responseWithMarkdown = "```yaml\nname: Test Person\ntype: person\n```";
        $cleaned = $method->invoke($service, $responseWithMarkdown);
        
        $this->assertEquals("name: Test Person\ntype: person", $cleaned);
        
        $responseWithText = "Here's the YAML:\nname: Test Person\ntype: person\nThat's it!";
        $cleaned = $method->invoke($service, $responseWithText);
        
        $this->assertEquals("name: Test Person\ntype: person", $cleaned);
    }

    public function test_fix_yaml_quoting()
    {
        Config::set('services.anthropic.api_key', 'test-key');
        
        $service = new AiYamlCreatorService();
        
        // Use reflection to access private method
        $reflection = new \ReflectionClass($service);
        $method = $reflection->getMethod('fixYamlQuoting');
        $method->setAccessible(true);
        
        // Test YAML with special characters that need quoting
        $yamlWithSpecialChars = "name: The Smashing Pumpkins\ntype: band\nmetadata:\n  genres:\n    - Alternative rock\n    - Grunge\n  formation_location: Chicago, Illinois, United States\nsources:\n  - \"https://en.wikipedia.org/wiki/The_Smashing_Pumpkins\"\nconnections:\n  created:\n    - name: Shiny and Oh So Bright, Vol. 1 / LP: No Past. No Future. No Sun.\n      type: album\n      start: '2018'\n      end: '2018'";
        
        $fixed = $method->invoke($service, $yamlWithSpecialChars);
        
        // Check that values with special characters are properly quoted
        $this->assertStringContainsString('formation_location: "Chicago, Illinois, United States"', $fixed);
        $this->assertStringContainsString('name: "Shiny and Oh So Bright, Vol. 1 / LP: No Past. No Future. No Sun."', $fixed);
        
        // Check that simple values are not quoted
        $this->assertStringContainsString('name: The Smashing Pumpkins', $fixed);
        $this->assertStringContainsString('type: band', $fixed);
        $this->assertStringContainsString('start: \'2018\'', $fixed);
        
        // Test that already quoted values are preserved (including URLs with colons)
        $this->assertStringContainsString('- "https://en.wikipedia.org/wiki/The_Smashing_Pumpkins"', $fixed);
        
        // Test that already quoted values are preserved
        $yamlWithQuotes = "name: \"Already Quoted\"\ntype: band";
        $fixed = $method->invoke($service, $yamlWithQuotes);
        $this->assertEquals($yamlWithQuotes, $fixed);
    }

    public function test_schema_catalogue_lists_live_span_types_and_rejects_invented_work_types(): void
    {
        Config::set('services.anthropic.api_key', 'test-key');

        $catalogue = (new AiYamlCreatorService())->schemaCatalogueForPrompt();

        $this->assertStringContainsString('person', $catalogue);
        $this->assertStringContainsString('thing', $catalogue);
        $this->assertStringContainsString('project', $catalogue);
        $this->assertStringContainsString('journey', $catalogue);
        $this->assertStringContainsString('programme', $catalogue);
        $this->assertStringContainsString('spaceflight', $catalogue);
        $this->assertStringContainsString('creative_work', $catalogue);
        $this->assertStringContainsString('span type `thing`', $catalogue);
    }

    public function test_structural_validation_reports_invented_span_type(): void
    {
        Config::set('services.anthropic.api_key', 'test-key');

        $yaml = <<<'YAML'
name: Test Person
type: person
state: placeholder
connections:
  residence:
    - name: Edinburgh
      type: creative_work
YAML;

        $error = (new AiYamlCreatorService())->structuralValidationError($yaml);

        $this->assertNotNull($error);
        $this->assertStringContainsString('creative_work', $error);
    }

    public function test_improve_yaml_retries_once_with_the_validation_error(): void
    {
        Config::set('services.anthropic.api_key', 'test-key');
        Cache::flush();

        $invalid = <<<'YAML'
name: Test Person
type: person
state: placeholder
connections:
  residence:
    - name: Edinburgh
      type: creative_work
YAML;

        $valid = <<<'YAML'
name: Test Person
type: person
state: placeholder
connections:
  residence:
    - name: Edinburgh
      type: place
YAML;

        $service = new class($invalid, $valid) extends AiYamlCreatorService {
            /** @var list<string|null> */
            public array $validationErrors = [];

            public function __construct(
                private string $invalidYaml,
                private string $validYaml
            ) {
                parent::__construct();
            }

            protected function requestYamlImprovement(
                string $name,
                string $existingYaml,
                string $spanType,
                ?string $disambiguation,
                ?string $validationError
            ): array {
                $this->validationErrors[] = $validationError;

                return [
                    'success' => true,
                    'yaml' => $validationError === null ? $this->invalidYaml : $this->validYaml,
                    'usage' => [
                        'prompt_tokens' => 10,
                        'completion_tokens' => 5,
                        'total_tokens' => 15,
                    ],
                ];
            }
        };

        $result = $service->improveYaml('Test Person', "name: Test Person\ntype: person\nstate: placeholder\n", 'person');

        $this->assertTrue($result['success']);
        $this->assertStringContainsString('type: place', $result['yaml']);
        $this->assertCount(2, $service->validationErrors);
        $this->assertNull($service->validationErrors[0]);
        $this->assertStringContainsString('creative_work', (string) $service->validationErrors[1]);
        $this->assertSame(20, $result['usage']['prompt_tokens']);
    }

    public function test_improve_yaml_returns_the_validator_error_when_the_retry_still_fails(): void
    {
        Config::set('services.anthropic.api_key', 'test-key');
        Cache::flush();

        $invalid = <<<'YAML'
name: Test Person
type: person
state: placeholder
connections:
  residence:
    - name: Edinburgh
      type: creative_work
YAML;

        $service = new class($invalid) extends AiYamlCreatorService {
            public int $calls = 0;

            public function __construct(private string $invalidYaml)
            {
                parent::__construct();
            }

            protected function requestYamlImprovement(
                string $name,
                string $existingYaml,
                string $spanType,
                ?string $disambiguation,
                ?string $validationError
            ): array {
                $this->calls++;

                return [
                    'success' => true,
                    'yaml' => $this->invalidYaml,
                    'usage' => [
                        'prompt_tokens' => 1,
                        'completion_tokens' => 1,
                        'total_tokens' => 2,
                    ],
                ];
            }
        };

        $result = $service->improveYaml('Retry Person', "name: Retry Person\ntype: person\nstate: placeholder\n", 'person');

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('Failed to validate AI improvement data:', $result['error']);
        $this->assertStringContainsString('creative_work', $result['error']);
        $this->assertSame(2, $service->calls);
    }

    public function test_improve_yaml_retries_a_cut_off_response_as_incomplete_rather_than_a_quote_error(): void
    {
        Config::set('services.anthropic.api_key', 'test-key');
        Cache::flush();

        $cutOff = <<<'YAML'
name: Billie Eilish
type: person
state: placeholder
metadata:
  aliases:
    - "بیل
YAML;

        $valid = <<<'YAML'
name: Billie Eilish
type: person
state: placeholder
connections:
  residence:
    - name: Los Angeles
      type: place
YAML;

        $service = new class($cutOff, $valid) extends AiYamlCreatorService {
            /** @var list<string|null> */
            public array $validationErrors = [];

            public function __construct(
                private string $cutOffYaml,
                private string $validYaml
            ) {
                parent::__construct();
            }

            protected function requestYamlImprovement(
                string $name,
                string $existingYaml,
                string $spanType,
                ?string $disambiguation,
                ?string $validationError
            ): array {
                $this->validationErrors[] = $validationError;

                return [
                    'success' => true,
                    'yaml' => $validationError === null ? $this->cutOffYaml : $this->validYaml,
                    'truncated' => $validationError === null,
                    'usage' => [
                        'prompt_tokens' => 10,
                        'completion_tokens' => 5,
                        'total_tokens' => 15,
                    ],
                ];
            }
        };

        $result = $service->improveYaml('Billie Eilish', "name: Billie Eilish\ntype: person\nstate: placeholder\n", 'person');

        $this->assertTrue($result['success']);
        $this->assertCount(2, $service->validationErrors);
        $this->assertNull($service->validationErrors[0]);
        $this->assertStringContainsString('cut off before the YAML finished', (string) $service->validationErrors[1]);
        $this->assertStringNotContainsString('Malformed inline YAML', (string) $service->validationErrors[1]);
    }

    public function test_parse_identification_reads_json_and_drops_unsupported_types(): void
    {
        Config::set('services.anthropic.api_key', 'test-key');
        $service = new AiYamlCreatorService();

        $raw = <<<'JSON'
```json
{
  "suggestion": {
    "name": "Ada Lovelace",
    "type": "person",
    "summary": "Mathematician",
    "disambiguation": "the mathematician"
  },
  "alternatives": [
    {"name": "Not a span", "type": "connection", "summary": "no", "disambiguation": ""},
    {"name": "Analytical Engine", "type": "thing", "summary": "A machine", "disambiguation": "Babbage's engine"}
  ]
}
```
JSON;

        $parsed = $service->parseIdentification($raw);

        $this->assertTrue($parsed['success']);
        $this->assertSame('Ada Lovelace', $parsed['suggestion']['name']);
        $this->assertSame('person', $parsed['suggestion']['type']);
        $this->assertSame('the mathematician', $parsed['suggestion']['disambiguation']);
        $this->assertCount(1, $parsed['alternatives']);
        $this->assertSame('Analytical Engine', $parsed['alternatives'][0]['name']);
        $this->assertSame('thing', $parsed['alternatives'][0]['type']);
    }

    public function test_parse_identification_accepts_journey_and_project(): void
    {
        Config::set('services.anthropic.api_key', 'test-key');
        $service = new AiYamlCreatorService();

        $parsed = $service->parseIdentification(<<<'JSON'
{
  "suggestion": {
    "name": "Apollo 11",
    "type": "journey",
    "summary": "A spaceflight",
    "disambiguation": "the 1969 Moon landing mission"
  },
  "alternatives": [
    {"name": "Apollo", "type": "project", "summary": "The programme", "disambiguation": "NASA's Apollo programme"}
  ]
}
JSON);

        $this->assertTrue($parsed['success']);
        $this->assertSame('journey', $parsed['suggestion']['type']);
        $this->assertSame('project', $parsed['alternatives'][0]['type']);
    }

    public function test_identify_prompt_lists_journey_and_project(): void
    {
        Config::set('services.anthropic.api_key', 'test-key');
        $service = new AiYamlCreatorService();
        $prompt = (new \ReflectionMethod(AiYamlCreatorService::class, 'buildIdentifyPrompt'))
            ->invoke($service, 'Apollo 11', null);

        $this->assertStringContainsString('journey', $prompt);
        $this->assertStringContainsString('project', $prompt);
        $this->assertStringContainsString('An organised effort towards a stated goal', $prompt);
        $this->assertStringContainsString('Movement through a sequence of places over a bounded period', $prompt);
        $this->assertStringContainsString('well-known namesakes', $prompt);
    }

    public function test_identify_prompt_for_an_existing_span_keeps_type_subtype_and_sources(): void
    {
        Config::set('services.anthropic.api_key', 'test-key');
        $service = new AiYamlCreatorService();
        $prompt = (new \ReflectionMethod(AiYamlCreatorService::class, 'buildIdentifyPrompt'))
            ->invoke($service, 'Parkinson', null, [
                'span_type' => 'thing',
                'subtype' => 'series',
                'description' => 'A British television talk show hosted by Michael Parkinson.',
                'sources' => ['https://en.wikipedia.org/wiki/Parkinson_(TV_series)'],
            ]);

        $this->assertStringContainsString('improving an existing span', $prompt);
        $this->assertStringContainsString('Keep the existing span type', $prompt);
        $this->assertStringContainsString('- type: thing', $prompt);
        $this->assertStringContainsString('- subtype: series', $prompt);
        $this->assertStringContainsString('British television talk show', $prompt);
        $this->assertStringContainsString('https://en.wikipedia.org/wiki/Parkinson_(TV_series)', $prompt);
        $this->assertStringNotContainsString('Prefer the best-known match', $prompt);
    }

    public function test_identify_prefers_a_candidate_of_the_existing_span_type(): void
    {
        Config::set('services.anthropic.api_key', 'test-key');
        $service = new AiYamlCreatorService();
        $parsed = [
            'success' => true,
            'suggestion' => [
                'name' => 'Michael Parkinson',
                'type' => 'person',
                'summary' => 'The presenter',
                'disambiguation' => 'British TV host',
            ],
            'alternatives' => [
                [
                    'name' => 'Parkinson',
                    'type' => 'thing',
                    'summary' => 'The television series',
                    'disambiguation' => 'Parkinson TV series',
                ],
            ],
        ];

        $preferred = (new \ReflectionMethod(AiYamlCreatorService::class, 'preferExistingSpanIdentity'))
            ->invoke($service, $parsed, [
                'span_type' => 'thing',
                'subtype' => 'series',
                'description' => null,
                'sources' => [],
            ]);

        $this->assertSame('thing', $preferred['suggestion']['type']);
        $this->assertSame('Parkinson', $preferred['suggestion']['name']);
        $this->assertSame('person', $preferred['alternatives'][0]['type']);
    }

    public function test_improve_prompts_use_the_disambiguation_hint_to_pin_the_namesake(): void
    {
        Config::set('services.anthropic.api_key', 'test-key');
        $service = new AiYamlCreatorService();
        $yaml = "name: Michael Collins\ntype: person\nstate: draft\n";
        $hint = 'the Apollo 11 command module pilot';

        foreach (['buildImprovePrompt', 'buildSchemaImprovePrompt', 'buildRelationshipImprovePrompt'] as $methodName) {
            $prompt = (new \ReflectionMethod(AiYamlCreatorService::class, $methodName))
                ->invoke($service, 'Michael Collins', $yaml, 'person', $hint, null);

            $this->assertStringContainsString('disambiguation: ' . $hint, $prompt);
            $this->assertStringContainsString('pins which namesake this span is', $prompt);
            $this->assertStringContainsString('replace the conflicting facts with the hinted identity', $prompt);
        }

        $withoutHint = (new \ReflectionMethod(AiYamlCreatorService::class, 'buildRelationshipImprovePrompt'))
            ->invoke($service, 'Michael Collins', $yaml, 'person', null, null);
        $this->assertStringNotContainsString('pins which namesake this span is', $withoutHint);
    }

    public function test_schema_guided_improvement_sends_the_live_schema_and_not_the_classic_prompt(): void
    {
        Config::set('services.anthropic.api_key', 'test-key');
        Cache::flush();

        $service = new class extends AiYamlCreatorService {
            public ?string $system = null;

            public function __construct()
            {
                parent::__construct();
            }

            protected function requestWithSystem(
                string $systemPrompt,
                string $userPrompt,
                string $name,
                string $spanType,
                ?string $disambiguation,
                ?string $validationError,
                string $approach
            ): array {
                $this->system = $systemPrompt;

                return [
                    'success' => true,
                    'yaml' => "name: Fido\ntype: animal\nstate: placeholder\n",
                    'usage' => [
                        'prompt_tokens' => 3,
                        'completion_tokens' => 2,
                        'total_tokens' => 5,
                    ],
                ];
            }

            protected function requestYamlImprovement(
                string $name,
                string $existingYaml,
                string $spanType,
                ?string $disambiguation,
                ?string $validationError
            ): array {
                throw new \RuntimeException('Classic prompt was used');
            }
        };

        $result = $service->improveYamlFromSchema(
            'Fido',
            "name: Fido\ntype: animal\nstate: placeholder\n",
            'animal'
        );

        $this->assertTrue($result['success']);
        $this->assertStringContainsString('LIVE SCHEMA', (string) $service->system);
        $this->assertStringContainsString('has_pet', (string) $service->system);
        $this->assertStringContainsString('dog', (string) $service->system);
        $this->assertStringNotContainsString('comprehensive biographical research assistant', (string) $service->system);
    }

    public function test_relationship_prompt_reads_part_of_subtypes_and_leaves_the_classic_prompt_unchanged(): void
    {
        Config::set('services.anthropic.api_key', 'test-key');
        $service = new AiYamlCreatorService();

        $prompt = $service->relationshipSystemPrompt('thing');

        $this->assertStringContainsString('Here are the relationships you should respect.', $prompt);
        $this->assertStringContainsString('Write description as one quoted string on a single line.', $prompt);
        $this->assertStringContainsString('Incoming groups are as important as outgoing groups.', $prompt);
        $this->assertStringContainsString('Do not leave a documented relationship only in the description.', $prompt);
        $this->assertStringContainsString('Acting in, presenting, or appearing in a film, series, episode, play, or similar work is features.', $prompt);
        $this->assertStringContainsString('connections.features:', $prompt);

        $personPrompt = $service->relationshipSystemPrompt('person');
        $this->assertStringContainsString('connections.features_incoming', $personPrompt);
        $this->assertStringContainsString('write those works under features_incoming', $personPrompt);
        $this->assertStringNotContainsString('astronaut', $prompt);
        $this->assertStringNotContainsString('belongs to a project or a larger journey', $prompt);
        $this->assertStringContainsString('connections.part_of:', $prompt);
        $this->assertStringContainsString('must have subtype infrastructure, vehicle, device.', $prompt);
        $this->assertStringContainsString('metadata.subtype:', $prompt);
        $this->assertStringNotContainsString('Use part_of only when metadata.subtype is infrastructure.', $prompt);
        $this->assertStringNotContainsString('creator: person, organisation, or band that created this thing', $prompt);

        $classic = (new \ReflectionMethod(AiYamlCreatorService::class, 'getThingSystemPrompt'))->invoke($service);
        $this->assertStringContainsString('Use part_of only when metadata.subtype is infrastructure.', $classic);
    }

    public function test_person_prompts_ask_for_events_organisation_subtypes_and_real_employers(): void
    {
        Config::set('services.anthropic.api_key', 'test-key');
        $service = new AiYamlCreatorService();

        foreach (['getPersonSystemPrompt', 'getPersonImproveSystemPrompt'] as $methodName) {
            $method = new \ReflectionMethod(AiYamlCreatorService::class, $methodName);
            $prompt = $method->invoke($service);

            $this->assertStringContainsString('participation: events the person personally took part in', $prompt);
            $this->assertStringContainsString('type: event', $prompt);
            $this->assertStringContainsString('such as school or university', $prompt);
            $this->assertStringContainsString('unless sources say they were on the staff', $prompt);
            $this->assertStringContainsString('description: one or two sentences', $prompt);
            $this->assertStringContainsString('features_incoming: films, series, episodes, plays, and other works that feature this person', $prompt);
            $this->assertStringContainsString('Do not list films or series they only acted in', $prompt);
        }
    }

    public function test_notes_magic_spanner_prompt_uses_the_notes_and_not_public_research(): void
    {
        Config::set('services.anthropic.api_key', 'test-key');
        $service = new AiYamlCreatorService();

        $system = $service->notesMagicSpannerSystemPrompt('person');
        $prompt = $service->buildNotesMagicSpannerPrompt(
            'Robert Holden',
            "name: Robert Holden\ntype: person\n",
            "Robert went to Alleyn's School.",
            'person'
        );

        $this->assertStringContainsString('The notes are the only source.', $system);
        $this->assertStringContainsString('Do not look the person up on Wikipedia', $system);
        $this->assertStringContainsString('LIVE SCHEMA', $system);
        $this->assertStringContainsString('private_individual', $system);
        $this->assertStringNotContainsString('publicly verifiable information', $system);
        $this->assertStringContainsString("Robert went to Alleyn's School.", $prompt);
        $this->assertStringContainsString('Use only facts stated in the notes.', $prompt);
        $this->assertStringContainsString('Ignore HTML comments and any sentence or list item that still contains a square-bracket placeholder', $system);
        $this->assertStringContainsString('convert those ages to years', $system);
        $this->assertStringContainsString('Ignore HTML comments and any sentence that still contains a square-bracket placeholder.', $prompt);
        $this->assertStringContainsString('convert those ages to years', $prompt);
    }
} 