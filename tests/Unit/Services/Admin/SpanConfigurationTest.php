<?php

namespace Tests\Unit\Services\Admin;

use App\Models\ConnectionType;
use App\Models\SpanType;
use App\Services\Admin\SpanConfiguration;
use Tests\TestCase;

class SpanConfigurationTest extends TestCase
{
    public function test_person_lists_subject_and_object_connections(): void
    {
        SpanType::query()->where('type_id', 'person')->firstOrFail();

        ConnectionType::query()->updateOrCreate(
            ['type' => 'employment'],
            [
                'forward_predicate' => 'worked at',
                'forward_description' => 'Worked at an organisation',
                'inverse_predicate' => 'employed',
                'inverse_description' => 'Employed a person',
                'constraint_type' => 'non_overlapping',
                'allowed_span_types' => [
                    'parent' => ['person'],
                    'child' => ['organisation'],
                ],
            ]
        );

        ConnectionType::query()->updateOrCreate(
            ['type' => 'features'],
            [
                'forward_predicate' => 'features',
                'forward_description' => 'Features another span',
                'inverse_predicate' => 'is subject of',
                'inverse_description' => 'Is featured by another span',
                'constraint_type' => 'timeless',
                'allowed_span_types' => [
                    'parent' => ['thing', 'story'],
                    'child' => ['person', 'organisation', 'place', 'event', 'band', 'thing'],
                    'unrestricted_child_parents' => ['story'],
                ],
            ]
        );

        $person = collect(app(SpanConfiguration::class)->build()['span_types'])
            ->firstWhere('id', 'person');

        $this->assertNotNull($person);
        $this->assertNotEmpty($person['schema_fields']);
        $occupation = collect($person['schema_fields'])->firstWhere('name', 'occupation');
        $this->assertNotNull($occupation);
        $this->assertSame('Primary Occupation', $occupation['label']);
        $this->assertSame('text', $occupation['type']);

        $subjectTypes = collect($person['as_subject'])->pluck('type');
        $objectTypes = collect($person['as_object'])->pluck('type');

        $this->assertTrue($subjectTypes->contains('employment'));
        $this->assertTrue($objectTypes->contains('features'));

        $employment = collect($person['as_subject'])->firstWhere('type', 'employment');
        $this->assertSame('worked at', $employment['predicate']);
        $this->assertSame(['organisation'], collect($employment['counterpart_types'])->pluck('id')->all());

        $features = collect($person['as_object'])->firstWhere('type', 'features');
        $this->assertSame('is subject of', $features['predicate']);
    }

    public function test_thing_records_subtype_limits_and_story_can_feature_any_type(): void
    {
        SpanType::query()->firstOrCreate(
            ['type_id' => 'thing'],
            ['name' => 'Thing', 'description' => 'A thing']
        );
        SpanType::query()->firstOrCreate(
            ['type_id' => 'story'],
            ['name' => 'Story', 'description' => 'A story']
        );
        SpanType::query()->firstOrCreate(
            ['type_id' => 'animal'],
            ['name' => 'Animal', 'description' => 'An animal']
        );
        SpanType::query()->firstOrCreate(
            ['type_id' => 'geometry'],
            ['name' => 'Geometry', 'description' => 'A geometry']
        );

        ConnectionType::query()->updateOrCreate(
            ['type' => 'has_geometry'],
            [
                'forward_predicate' => 'has geometry',
                'forward_description' => 'Has a geometry',
                'inverse_predicate' => 'is geometry of',
                'inverse_description' => 'Is the geometry of a span',
                'constraint_type' => 'non_overlapping',
                'allowed_span_types' => [
                    'parent' => ['place', 'thing'],
                    'child' => ['geometry'],
                    'parent_subtypes' => [
                        'thing' => ['infrastructure'],
                    ],
                ],
            ]
        );

        ConnectionType::query()->updateOrCreate(
            ['type' => 'features'],
            [
                'forward_predicate' => 'features',
                'forward_description' => 'Features another span',
                'inverse_predicate' => 'is subject of',
                'inverse_description' => 'Is featured by another span',
                'constraint_type' => 'timeless',
                'allowed_span_types' => [
                    'parent' => ['thing', 'story'],
                    'child' => ['person', 'organisation', 'place', 'event', 'band', 'thing'],
                    'unrestricted_child_parents' => ['story'],
                ],
            ]
        );

        $cards = collect(app(SpanConfiguration::class)->build()['span_types']);

        $thing = $cards->firstWhere('id', 'thing');
        $geometry = collect($thing['as_subject'])->firstWhere('type', 'has_geometry');
        $this->assertNotNull($geometry);
        $this->assertContains('This type must have subtype infrastructure.', $geometry['notes']);

        $story = $cards->firstWhere('id', 'story');
        $features = collect($story['as_subject'])->firstWhere('type', 'features');
        $this->assertNotNull($features);
        $this->assertTrue($features['unrestricted_counterparts']);
        $this->assertContains('This type can connect to any span type.', $features['notes']);

        $animal = $cards->firstWhere('id', 'animal');
        $featured = collect($animal['as_object'])->firstWhere('type', 'features');
        $this->assertNotNull($featured);
        $this->assertSame('is subject of', $featured['predicate']);
        $this->assertSame(['story'], collect($featured['counterpart_types'])->pluck('id')->all());
        $this->assertContains(
            'A listed subject type can connect to any span type, including this one.',
            $featured['notes']
        );
    }
}
