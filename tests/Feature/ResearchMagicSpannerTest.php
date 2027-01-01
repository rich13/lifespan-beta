<?php

namespace Tests\Feature;

use App\Models\Span;
use App\Models\User;
use App\Services\AiYamlCreatorService;
use Mockery;
use Tests\TestCase;

class ResearchMagicSpannerTest extends TestCase
{
    public function test_magic_spanner_returns_yaml_from_the_notes(): void
    {
        $user = User::factory()->create();
        $span = Span::factory()->create([
            'name' => 'Robert Holden',
            'type_id' => 'person',
            'access_level' => 'private',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'notes' => 'Robert went to Alleyn\'s School.',
            'metadata' => ['subtype' => 'private_individual'],
        ]);

        $yaml = "name: Robert Holden\ntype: person\nstate: draft\nnotes: Robert went to Alleyn's School.\n";

        $service = Mockery::mock(AiYamlCreatorService::class);
        $service->shouldReceive('improveYamlFromNotes')
            ->once()
            ->withArgs(function (string $name, string $existingYaml, string $notes, string $spanType) {
                return $name === 'Robert Holden'
                    && str_contains($notes, "Alleyn's School")
                    && $spanType === 'person'
                    && str_contains($existingYaml, 'Robert Holden');
            })
            ->andReturn([
                'success' => true,
                'yaml' => $yaml,
                'usage' => ['total_tokens' => 12],
            ]);
        $this->app->instance(AiYamlCreatorService::class, $service);

        $response = $this->actingAs($user)->postJson(route('research.magic-spanner', $span));

        $response->assertOk();
        $response->assertJsonPath('success', true);
        $response->assertJsonPath('yaml', $yaml);
    }

    public function test_magic_spanner_refuses_a_public_figure(): void
    {
        $user = User::factory()->create();
        $span = Span::factory()->create([
            'name' => 'Ada Lovelace',
            'type_id' => 'person',
            'access_level' => 'public',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'notes' => 'Ada wrote notes about engines.',
            'metadata' => ['subtype' => 'public_figure'],
        ]);

        $service = Mockery::mock(AiYamlCreatorService::class);
        $service->shouldNotReceive('improveYamlFromNotes');
        $this->app->instance(AiYamlCreatorService::class, $service);

        $this->actingAs($user)
            ->postJson(route('research.magic-spanner', $span))
            ->assertStatus(422)
            ->assertJsonPath('success', false);
    }

    public function test_magic_spanner_ignores_unfilled_template_lines(): void
    {
        $user = User::factory()->create();
        $span = Span::factory()->create([
            'name' => 'Robert Holden',
            'type_id' => 'person',
            'access_level' => 'private',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'notes' => "I was born on 13 February 1976 in [birth place].\nI studied at Alleyn's from age 11 to 18.\n<!-- dates can be YYYY or MM/YYYY or DD/MM/YYYY -->\nI lived at [place] from [start date] to [end date].",
            'metadata' => ['subtype' => 'private_individual'],
        ]);

        $yaml = "name: Robert Holden\ntype: person\nstate: draft\n";

        $service = Mockery::mock(AiYamlCreatorService::class);
        $service->shouldReceive('improveYamlFromNotes')
            ->once()
            ->withArgs(function (string $name, string $existingYaml, string $notes, string $spanType) {
                return $name === 'Robert Holden'
                    && $spanType === 'person'
                    && str_contains($notes, 'I was born on 13 February 1976.')
                    && str_contains($notes, "I studied at Alleyn's from age 11 to 18.")
                    && !str_contains($notes, '[birth place]')
                    && !str_contains($notes, '[place]')
                    && !str_contains($notes, '<!-- dates can be YYYY');
            })
            ->andReturn([
                'success' => true,
                'yaml' => $yaml,
                'usage' => ['total_tokens' => 12],
            ]);
        $this->app->instance(AiYamlCreatorService::class, $service);

        $this->actingAs($user)
            ->postJson(route('research.magic-spanner', $span))
            ->assertOk()
            ->assertJsonPath('success', true);
    }

    public function test_magic_spanner_refuses_an_unfilled_template(): void
    {
        $user = User::factory()->create();
        $span = Span::factory()->create([
            'name' => 'Robert Holden',
            'type_id' => 'person',
            'access_level' => 'private',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'notes' => '',
            'metadata' => ['subtype' => 'private_individual'],
        ]);
        $span->update([
            'notes' => str_replace(
                (string) app(\App\Services\ResearchNotesTemplateService::class)->birthDateFor($span),
                '[birth date]',
                (string) app(\App\Services\ResearchNotesTemplateService::class)->templateFor($span)
            ),
        ]);

        $service = Mockery::mock(AiYamlCreatorService::class);
        $service->shouldNotReceive('improveYamlFromNotes');
        $this->app->instance(AiYamlCreatorService::class, $service);

        $this->actingAs($user)
            ->postJson(route('research.magic-spanner', $span))
            ->assertStatus(422)
            ->assertJsonPath('error', 'Fill in the template before using Magic spanner.');
    }

    public function test_magic_spanner_refuses_empty_notes(): void
    {
        $user = User::factory()->create();
        $span = Span::factory()->create([
            'name' => 'Robert Holden',
            'type_id' => 'person',
            'access_level' => 'private',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'notes' => '',
            'metadata' => ['subtype' => 'private_individual'],
        ]);

        $service = Mockery::mock(AiYamlCreatorService::class);
        $service->shouldNotReceive('improveYamlFromNotes');
        $this->app->instance(AiYamlCreatorService::class, $service);

        $this->actingAs($user)
            ->postJson(route('research.magic-spanner', $span))
            ->assertStatus(422)
            ->assertJsonPath('error', 'Add notes before using Magic spanner.');
    }
}
