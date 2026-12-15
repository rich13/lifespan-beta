<?php

namespace Tests\Feature;

use App\Models\Span;
use App\Models\SpanType;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ReconcileWikimediaPhotoDatesTest extends TestCase
{
    public function test_command_replaces_upload_timestamp_with_title_year(): void
    {
        $user = User::factory()->create();
        SpanType::firstOrCreate(['type_id' => 'thing'], ['name' => 'Thing', 'description' => 'A thing']);

        $photo = Span::create([
            'name' => 'Thom Yorke 1998',
            'type_id' => 'thing',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
            'state' => 'complete',
            'start_year' => 2019,
            'start_month' => 6,
            'start_day' => 29,
            'end_year' => 2019,
            'end_month' => 6,
            'end_day' => 29,
            'metadata' => [
                'subtype' => 'photo',
                'source' => 'Wikimedia Commons',
                'title' => 'File:Thom Yorke 1998.jpg',
                'description' => 'Wash D.C. 1998',
                'date' => '2019-06-29 20:27',
            ],
        ]);

        $this->artisan('wikimedia:reconcile-photo-dates')
            ->assertSuccessful();

        $photo->refresh();
        $this->assertSame(1998, $photo->start_year);
        $this->assertNull($photo->start_month);
        $this->assertNull($photo->start_day);
        $this->assertSame(1998, $photo->end_year);
        $this->assertNull($photo->end_month);
        $this->assertNull($photo->end_day);
    }

    public function test_dry_run_does_not_change_dates(): void
    {
        $user = User::factory()->create();
        SpanType::firstOrCreate(['type_id' => 'thing'], ['name' => 'Thing', 'description' => 'A thing']);

        $photo = Span::create([
            'name' => 'Thom Yorke 1998',
            'type_id' => 'thing',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
            'state' => 'complete',
            'start_year' => 2019,
            'start_month' => 6,
            'start_day' => 29,
            'end_year' => 2019,
            'end_month' => 6,
            'end_day' => 29,
            'metadata' => [
                'subtype' => 'photo',
                'source' => 'Wikimedia Commons',
                'title' => 'File:Thom Yorke 1998.jpg',
                'description' => 'Wash D.C. 1998',
                'date' => '2019-06-29 20:27',
            ],
        ]);

        $this->artisan('wikimedia:reconcile-photo-dates', ['--dry-run' => true])
            ->assertSuccessful();

        $photo->refresh();
        $this->assertSame(2019, $photo->start_year);
        $this->assertSame(6, $photo->start_month);
        $this->assertSame(29, $photo->start_day);
    }

    public function test_command_keeps_a_year_only_commons_date(): void
    {
        $user = User::factory()->create();
        SpanType::firstOrCreate(['type_id' => 'thing'], ['name' => 'Thing', 'description' => 'A thing']);

        $photo = Span::create([
            'name' => 'Charles Darwin 1880',
            'type_id' => 'thing',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
            'state' => 'complete',
            'start_year' => 1880,
            'start_month' => null,
            'start_day' => null,
            'end_year' => 1880,
            'end_month' => null,
            'end_day' => null,
            'metadata' => [
                'subtype' => 'photo',
                'source' => 'Wikimedia Commons',
                'title' => 'File:Charles Darwin 1880.jpg',
                'description' => 'Charles Darwin in 1881, cropped version.',
                'date' => '1881',
                'categories' => ['1881 portrait photographs'],
            ],
        ]);

        $this->artisan('wikimedia:reconcile-photo-dates')
            ->assertSuccessful();

        $photo->refresh();
        $this->assertSame(1881, $photo->start_year);
        $this->assertNull($photo->start_month);
        $this->assertNull($photo->start_day);
    }

    public function test_command_sets_a_missing_date_on_a_wikipedia_lead_image(): void
    {
        $user = User::factory()->create();
        SpanType::firstOrCreate(['type_id' => 'thing'], ['name' => 'Thing', 'description' => 'A thing']);

        Http::fake(function ($request) {
            $prop = (string) ($request->data()['prop'] ?? '');
            if (str_contains($prop, 'revisions')) {
                return Http::response([
                    'query' => [
                        'pages' => [
                            '76810572' => [
                                'revisions' => [[
                                    '*' => "{{Information\n| Description = N.A.B.O.B. press conf. Washington D.C. March 8, 1996 © copyright John Mathew Smith 2001\n| Date = 2010-10-24 23:15\n}}\n[[Category:March 1996 in Washington, D.C.]]\n[[Category:Al Green]]",
                                ]],
                            ],
                        ],
                    ],
                ]);
            }

            return Http::response([
                'query' => [
                    'pages' => [
                        '76810572' => [
                            'pageid' => 76810572,
                            'title' => 'File:Al Green in Washington D.C (cropped).jpg',
                            'imageinfo' => [[
                                'url' => 'https://upload.wikimedia.org/wikipedia/commons/1/1e/Al_Green.jpg',
                                'descriptionurl' => 'https://commons.wikimedia.org/wiki/File:Al_Green_in_Washington_D.C_(cropped).jpg',
                                'width' => 100,
                                'height' => 100,
                                'size' => 1000,
                                'mime' => 'image/jpeg',
                                'timestamp' => '2019-02-24T06:27:24Z',
                                'user' => 'Example',
                                'comment' => '',
                                'extmetadata' => [
                                    'DateTimeOriginal' => ['value' => '2010-10-24 23:15'],
                                ],
                            ]],
                        ],
                    ],
                ],
            ]);
        });

        $photo = Span::create([
            'name' => 'Photo of Al Green',
            'type_id' => 'thing',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
            'state' => 'placeholder',
            'metadata' => [
                'subtype' => 'photo',
                'source' => 'Wikipedia',
                'original_url' => 'https://upload.wikimedia.org/wikipedia/commons/1/1e/Al_Green_in_Washington_D.C_%28cropped%29.jpg',
                'requires_attribution' => true,
            ],
        ]);

        $this->artisan('wikimedia:reconcile-photo-dates')
            ->assertSuccessful();

        $photo->refresh();
        $this->assertSame(1996, $photo->start_year);
        $this->assertSame(3, $photo->start_month);
        $this->assertSame(8, $photo->start_day);
        $this->assertSame('complete', $photo->state);
        $this->assertSame('76810572', (string) $photo->metadata['wikimedia_id']);
        $this->assertTrue(collect($photo->sources)->contains(fn ($source) => is_array($source)
            && ($source['url'] ?? null) === 'https://commons.wikimedia.org/wiki/File:Al_Green_in_Washington_D.C_(cropped).jpg'));
    }
}
