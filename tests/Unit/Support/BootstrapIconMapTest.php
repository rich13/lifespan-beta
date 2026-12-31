<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Support\BootstrapIconMap;
use PHPUnit\Framework\TestCase;

final class BootstrapIconMapTest extends TestCase
{
    public function test_span_person_suffix(): void
    {
        $this->assertSame('person-fill', BootstrapIconMap::suffix('span', 'person'));
    }

    public function test_span_unknown_uses_default(): void
    {
        $this->assertSame('box', BootstrapIconMap::suffix('span', 'unknown_future_type'));
    }

    public function test_connection_employment(): void
    {
        $this->assertSame('briefcase-fill', BootstrapIconMap::suffix('connection', 'employment'));
        $this->assertSame('briefcase-fill', BootstrapIconMap::suffix('connection', 'work'));
    }

    public function test_subtype_film(): void
    {
        $this->assertSame('camera-video', BootstrapIconMap::suffix('subtype', 'film'));
        $this->assertSame('camera-video', BootstrapIconMap::suffix('subtype', 'film', 'thing'));
    }

    public function test_subtype_lookup_uses_span_type(): void
    {
        $this->assertSame('tv', BootstrapIconMap::suffix('subtype', 'programme', 'thing'));
        $this->assertSame('rocket-takeoff', BootstrapIconMap::suffix('subtype', 'programme', 'project'));
        $this->assertSame('tag', BootstrapIconMap::suffix('subtype', 'programme', 'organisation'));
        $this->assertSame('tag', BootstrapIconMap::suffix('subtype', 'programme'));
        $this->assertSame('shield', BootstrapIconMap::suffix('subtype', 'military', 'organisation'));
        $this->assertSame('shield', BootstrapIconMap::suffix('subtype', 'military', 'role'));
    }

    public function test_bi_class_prefix(): void
    {
        $this->assertSame('bi-person-fill', BootstrapIconMap::biClass('span', 'person'));
    }

    public function test_for_client_includes_defaults_and_span_keys(): void
    {
        $client = BootstrapIconMap::forClient();
        $this->assertArrayHasKey('defaults', $client);
        $this->assertSame('box', $client['defaults']['span']);
        $this->assertArrayHasKey('person', $client['span']);
        $this->assertArrayHasKey('thing', $client['subtype']);
        $this->assertSame('tv', $client['subtype']['thing']['programme']);
        $this->assertSame('rocket-takeoff', $client['subtype']['project']['programme']);
        $this->assertArrayNotHasKey('programme', $client['subtypeFallback']);
        $this->assertSame('bullseye', $client['span']['project']);
        $this->assertSame('signpost-split', $client['span']['journey']);
        $this->assertSame('rocket', $client['subtype']['journey']['spaceflight']);
        $this->assertSame('moon-stars', $client['subtype']['place']['celestial_body']);
    }

    public function test_no_subtype_action_is_x(): void
    {
        $this->assertSame('x', BootstrapIconMap::suffix('action', 'no_subtype'));
    }
}
