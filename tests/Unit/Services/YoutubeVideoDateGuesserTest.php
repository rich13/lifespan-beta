<?php

namespace Tests\Unit\Services;

use App\Services\WikimediaPhotoDateParser;
use App\Services\YoutubeVideoDateGuesser;
use Tests\TestCase;

class YoutubeVideoDateGuesserTest extends TestCase
{
    private YoutubeVideoDateGuesser $guesser;

    protected function setUp(): void
    {
        parent::setUp();
        $this->guesser = new YoutubeVideoDateGuesser(new WikimediaPhotoDateParser());
    }

    public function test_prefers_a_recording_date_over_title_and_description(): void
    {
        $guess = $this->guesser->guess(
            '2002-09-19',
            'Parkinson 1999',
            'Broadcast in 2002',
            '2025-04-16T23:41:13-07:00'
        );

        $this->assertSame(2002, $guess['year']);
        $this->assertSame(9, $guess['month']);
        $this->assertSame(19, $guess['day']);
        $this->assertSame('recording', $guess['source']);
    }

    public function test_reads_a_year_from_the_description_and_ignores_decades(): void
    {
        $guess = $this->guesser->guess(
            null,
            'David Bowie - "I Got Fed Up With Being a Dreadful Person"',
            'David Bowie appears on Parkinson in 2002 alongside fellow guest Tom Hanks for a candid conversation about his 1970s struggles.',
            '2025-04-16T23:41:13-07:00'
        );

        $this->assertSame(2002, $guess['year']);
        $this->assertNull($guess['month']);
        $this->assertNull($guess['day']);
        $this->assertSame('description', $guess['source']);
        $this->assertSame('2002', $guess['label']);
    }

    public function test_prefers_a_title_year_over_the_description(): void
    {
        $guess = $this->guesser->guess(
            null,
            'Parkinson 21 September 2002',
            'Uploaded years later in 2025',
            '2025-04-16T23:41:13-07:00'
        );

        $this->assertSame(2002, $guess['year']);
        $this->assertSame(9, $guess['month']);
        $this->assertSame(21, $guess['day']);
        $this->assertSame('title', $guess['source']);
    }

    public function test_reads_a_month_and_year_from_the_description(): void
    {
        $guess = $this->guesser->guess(
            null,
            'Moon landing footage',
            'Recorded in July 1969.',
            '2011-07-20T00:00:00Z'
        );

        $this->assertSame(1969, $guess['year']);
        $this->assertSame(7, $guess['month']);
        $this->assertNull($guess['day']);
        $this->assertSame('description', $guess['source']);
    }

    public function test_does_not_use_the_upload_year_as_the_capture_date(): void
    {
        $guess = $this->guesser->guess(
            null,
            'A new vlog',
            'Thanks for watching in 2025.',
            '2025-04-16T23:41:13-07:00'
        );

        $this->assertNull($guess['year']);
        $this->assertNull($guess['source']);
    }

    public function test_ignores_the_upload_year_when_another_year_is_present(): void
    {
        $guess = $this->guesser->guess(
            null,
            'Archive clip',
            'Filmed in 2002 and uploaded in 2025.',
            '2025-04-16T23:41:13-07:00'
        );

        $this->assertSame(2002, $guess['year']);
        $this->assertSame('description', $guess['source']);
    }

    public function test_leaves_the_date_empty_when_several_capture_years_are_named(): void
    {
        $guess = $this->guesser->guess(
            null,
            'Career retrospective',
            'Clips from 1972 and 1983.',
            '2020-01-01T00:00:00Z'
        );

        $this->assertNull($guess['year']);
        $this->assertNull($guess['source']);
    }
}
