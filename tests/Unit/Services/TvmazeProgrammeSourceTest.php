<?php

namespace Tests\Unit\Services;

use App\Services\TvmazeProgrammeSource;
use Tests\TestCase;

class TvmazeProgrammeSourceTest extends TestCase
{
    public function test_it_normalises_a_show_and_strips_summary_html(): void
    {
        $source = new TvmazeProgrammeSource();

        $show = $source->normaliseShow([
            'id' => 65975,
            'name' => 'Parkinson',
            'type' => 'Talk Show',
            'premiered' => '1998-01-09',
            'ended' => '2004-05-08',
            'url' => 'https://www.tvmaze.com/shows/65975/parkinson',
            'summary' => '<p>Michael Parkinson returns.</p>',
            'network' => [
                'name' => 'BBC One',
                'country' => ['name' => 'United Kingdom'],
            ],
        ]);

        $this->assertSame('65975', $show['source_id']);
        $this->assertSame('Parkinson', $show['name']);
        $this->assertSame('BBC One', $show['network']);
        $this->assertSame('Michael Parkinson returns.', $show['summary']);
    }

    public function test_it_normalises_an_episode(): void
    {
        $source = new TvmazeProgrammeSource();

        $episode = $source->normaliseEpisode([
            'id' => 2454272,
            'name' => 'Tom Hanks',
            'season' => 8,
            'number' => 1,
            'airdate' => '2002-09-21',
            'url' => 'https://www.tvmaze.com/episodes/2454272/parkinson-8x01-tom-hanks',
            'summary' => null,
        ]);

        $this->assertSame('2454272', $episode['source_id']);
        $this->assertSame('Tom Hanks', $episode['name']);
        $this->assertSame('2002-09-21', $episode['airdate']);
        $this->assertSame(8, $episode['season']);
    }
}
