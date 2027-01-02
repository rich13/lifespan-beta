<?php

namespace Tests\Feature;

use Tests\TestCase;
use App\Models\User;
use App\Models\Span;
use App\Models\Connection;
use App\Models\ConnectionType;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class FlickrImportControllerTest extends TestCase
{

    protected $user;
    protected $personalSpan;

    protected function setUp(): void
    {
        parent::setUp();
        
        // Create a test user with personal span
        $this->user = User::factory()->create();
        $this->personalSpan = Span::factory()->create([
            'name' => 'Test User',
            'type_id' => 'person',
            'owner_id' => $this->user->id,
            'updater_id' => $this->user->id,
            'is_personal_span' => true,
        ]);
        $this->user->personal_span_id = $this->personalSpan->id;
        $this->user->save();
        
        // Set up Flickr API key in config
        config(['services.flickr.api_key' => 'test_api_key']);
        
        // Set up Flickr user ID in user metadata
        $this->user->setMeta('flickr.user_id', 'test_user_id');
        $this->user->save();
    }

    public function test_import_photos_creates_new_photos()
    {
        // Mock Flickr API response
        Http::fake([
            'api.flickr.com/*' => Http::response([
                'stat' => 'ok',
                'photos' => [
                    'photo' => [
                        [
                            'id' => '123456789',
                            'title' => 'Test Photo',
                            'datetaken' => '2023-01-15 12:00:00',
                            'dateupload' => '1642248000',
                            'description' => ['_content' => 'A test photo'],
                            'tags' => 'test photo',
                            'ispublic' => 1,
                            'license' => 1,
                            'owner' => 'test_user_id',
                            'url_s' => 'https://example.com/thumb.jpg',
                            'url_m' => 'https://example.com/medium.jpg',
                            'url_l' => 'https://example.com/large.jpg',
                        ]
                    ]
                ]
            ], 200)
        ]);

        $response = $this->actingAs($this->user)
            ->postJson('/settings/import/flickr/import-photos', [
                'max_photos' => 10,
                'import_private' => false,
                'import_metadata' => true,
                'update_existing' => false,
            ]);

        $response->assertStatus(200)
            ->assertJson([
                'success' => true,
                'imported_count' => 1,
                'updated_count' => 0,
            ]);

        // Check that photo span was created
        $photoSpan = Span::where('type_id', 'thing')
            ->whereJsonContains('metadata->subtype', 'photo')
            ->whereJsonContains('metadata->flickr_id', '123456789')
            ->first();

        $this->assertNotNull($photoSpan);
        $this->assertEquals('Test Photo', $photoSpan->name);
        $this->assertEquals(2023, $photoSpan->start_year);
        $this->assertEquals(1, $photoSpan->start_month);
        $this->assertEquals(15, $photoSpan->start_day);

        // Check that created connection was made
        $createdConnection = Connection::where('parent_id', $this->personalSpan->id)
            ->where('child_id', $photoSpan->id)
            ->where('type_id', 'created')
            ->first();

        $this->assertNotNull($createdConnection);
    }

    public function test_reimport_updates_existing_photos()
    {
        // Create an existing photo span (explicit end_year=null to avoid factory's random
        // end dates violating check_span_temporal_constraint when start_year is overridden)
        $existingPhoto = Span::factory()->create([
            'name' => 'Old Title',
            'type_id' => 'thing',
            'owner_id' => $this->user->id,
            'updater_id' => $this->user->id,
            'start_year' => 2022,
            'start_month' => 1,
            'start_day' => 1,
            'end_year' => null,
            'end_month' => null,
            'end_day' => null,
            'end_precision' => null,
            'metadata' => [
                'subtype' => 'photo',
                'flickr_id' => '123456789',
                'flickr_url' => 'https://www.flickr.com/photos/test/123456789/',
            ],
        ]);

        // Mock Flickr API response with updated data
        Http::fake([
            'api.flickr.com/*' => Http::response([
                'stat' => 'ok',
                'photos' => [
                    'photo' => [
                        [
                            'id' => '123456789',
                            'title' => 'Updated Title',
                            'datetaken' => '2023-06-20 14:30:00',
                            'dateupload' => '1687267800',
                            'description' => ['_content' => 'Updated description'],
                            'tags' => 'updated photo',
                            'ispublic' => 1,
                            'license' => 1,
                            'owner' => 'test_user_id',
                            'url_s' => 'https://example.com/new_thumb.jpg',
                            'url_m' => 'https://example.com/new_medium.jpg',
                            'url_l' => 'https://example.com/new_large.jpg',
                        ]
                    ]
                ]
            ], 200)
        ]);

        $response = $this->actingAs($this->user)
            ->postJson('/settings/import/flickr/import-photos', [
                'max_photos' => 10,
                'import_private' => false,
                'import_metadata' => true,
                'update_existing' => true,
            ]);

        $response->assertStatus(200)
            ->assertJson([
                'success' => true,
                'imported_count' => 0,
                'updated_count' => 1,
            ]);

        // Check that photo span was updated
        $updatedPhoto = Span::find($existingPhoto->id);
        $this->assertEquals('Updated Title', $updatedPhoto->name);
        $this->assertEquals(2023, $updatedPhoto->start_year);
        $this->assertEquals(6, $updatedPhoto->start_month);
        $this->assertEquals(20, $updatedPhoto->start_day);
        $this->assertEquals('Updated description', $updatedPhoto->description);
        $this->assertEquals(['updated', 'photo'], $updatedPhoto->metadata['tags']);
    }

    public function test_subject_connections_are_updated_on_reimport()
    {
        // Create a subject span
        $subjectSpan = Span::factory()->create([
            'name' => 'London',
            'type_id' => 'place',
            'owner_id' => $this->user->id,
            'updater_id' => $this->user->id,
        ]);

        // Create an existing photo span with old tags
        $existingPhoto = Span::factory()->create([
            'name' => 'Test Photo',
            'type_id' => 'thing',
            'owner_id' => $this->user->id,
            'updater_id' => $this->user->id,
            'metadata' => [
                'subtype' => 'photo',
                'flickr_id' => '123456789',
                'tags' => ['old', 'tags'],
            ],
        ]);

        // Create an old subject connection
        $oldSubjectSpan = Span::factory()->create([
            'name' => 'Old Subject',
            'type_id' => 'place',
            'owner_id' => $this->user->id,
            'updater_id' => $this->user->id,
        ]);

        $connectionSpan = Span::factory()->create([
            'name' => 'Test Photo features Old Subject',
            'type_id' => 'connection',
            'owner_id' => $this->user->id,
            'updater_id' => $this->user->id,
            'metadata' => ['connection_type' => 'features'],
        ]);

        Connection::create([
            'parent_id' => $existingPhoto->id,
            'child_id' => $oldSubjectSpan->id,
            'type_id' => 'features',
            'connection_span_id' => $connectionSpan->id,
        ]);

        // Mock Flickr API response with new tags
        Http::fake([
            'api.flickr.com/*' => Http::response([
                'stat' => 'ok',
                'photos' => [
                    'photo' => [
                        [
                            'id' => '123456789',
                            'title' => 'Test Photo',
                            'datetaken' => '2023-01-15 12:00:00',
                            'dateupload' => '1642248000',
                            'description' => ['_content' => 'A test photo'],
                            'tags' => 'london photo', // New tags
                            'ispublic' => 1,
                            'license' => 1,
                            'owner' => 'test_user_id',
                        ]
                    ]
                ]
            ], 200)
        ]);

        $response = $this->actingAs($this->user)
            ->postJson('/settings/import/flickr/import-photos', [
                'max_photos' => 10,
                'import_private' => false,
                'import_metadata' => true,
                'update_existing' => true,
            ]);

        $response->assertStatus(200);

        // Check that old connection was removed
        $oldConnection = Connection::where('parent_id', $existingPhoto->id)
            ->where('child_id', $oldSubjectSpan->id)
            ->where('type_id', 'features')
            ->first();
        $this->assertNull($oldConnection);

        // Check that new connection was created
        $newConnection = Connection::where('parent_id', $existingPhoto->id)
            ->where('child_id', $subjectSpan->id)
            ->where('type_id', 'features')
            ->first();
        $this->assertNotNull($newConnection);
    }

    public function test_get_imported_photos_returns_only_flickr_photos()
    {
        $flickrPhoto = Span::factory()->create([
            'name' => 'Flickr Photo',
            'type_id' => 'thing',
            'owner_id' => $this->user->id,
            'updater_id' => $this->user->id,
            'start_year' => 2023,
            'start_month' => 1,
            'start_day' => 15,
            'end_year' => 2023,
            'end_month' => 1,
            'end_day' => 15,
            'metadata' => [
                'subtype' => 'photo',
                'flickr_id' => '123456789',
                'flickr_url' => 'https://www.flickr.com/photos/test/123456789/',
            ],
        ]);

        $uploadedPhoto = Span::factory()->create([
            'name' => 'Uploaded Photo',
            'type_id' => 'thing',
            'owner_id' => $this->user->id,
            'updater_id' => $this->user->id,
            'start_year' => 2024,
            'start_month' => 2,
            'start_day' => 1,
            'end_year' => 2024,
            'end_month' => 2,
            'end_day' => 1,
            'metadata' => [
                'subtype' => 'photo',
                'upload_source' => 'direct_upload',
            ],
        ]);

        $response = $this->actingAs($this->user)
            ->getJson('/settings/import/flickr/get-imported-photos');

        $response->assertStatus(200)
            ->assertJson([
                'success' => true,
            ]);

        $photoIds = collect($response->json('photos'))->pluck('id');

        $this->assertTrue($photoIds->contains($flickrPhoto->id));
        $this->assertFalse($photoIds->contains($uploadedPhoto->id));
        $this->assertCount(1, $photoIds);
    }

    public function test_index_page_shows_condensed_browse_layout()
    {
        $response = $this->actingAs($this->user)
            ->get('/settings/import/flickr');

        $response->assertOk()
            ->assertSee('flickr-import-page', false)
            ->assertSee('Photos')
            ->assertSee('Albums')
            ->assertSee('Imported')
            ->assertSee('Import selected')
            ->assertSee('Click photos to select them for import. Already imported photos are hidden here and shown in the Imported tab.')
            ->assertSee('flickrPhotosImportProgress', false)
            ->assertSee('flickrAlbumImportProgress', false)
            ->assertDontSee('Import up to');
    }

    public function test_preview_photos_hides_already_imported_photos()
    {
        $importedPhoto = Span::factory()->create([
            'name' => 'Already imported',
            'type_id' => 'thing',
            'owner_id' => $this->user->id,
            'updater_id' => $this->user->id,
            'start_year' => 2023,
            'start_month' => 1,
            'start_day' => 15,
            'end_year' => 2023,
            'end_month' => 1,
            'end_day' => 15,
            'metadata' => [
                'subtype' => 'photo',
                'flickr_id' => '123456789',
            ],
        ]);

        Http::fake([
            'api.flickr.com/*' => Http::response([
                'stat' => 'ok',
                'photos' => [
                    'page' => 1,
                    'pages' => 1,
                    'perpage' => 48,
                    'total' => 2,
                    'photo' => [
                        [
                            'id' => '123456789',
                            'title' => 'Imported Flickr Photo',
                            'datetaken' => '2023-01-15 12:00:00',
                            'ispublic' => 1,
                            'owner' => 'test_user_id',
                            'url_q' => 'https://example.com/imported-q.jpg',
                            'url_m' => 'https://example.com/imported-m.jpg',
                        ],
                        [
                            'id' => '987654321',
                            'title' => 'New Flickr Photo',
                            'datetaken' => '2023-02-01 09:00:00',
                            'ispublic' => 1,
                            'owner' => 'test_user_id',
                            'url_q' => 'https://example.com/new-q.jpg',
                            'url_m' => 'https://example.com/new-m.jpg',
                        ],
                    ],
                ],
            ], 200),
        ]);

        $response = $this->actingAs($this->user)
            ->getJson('/settings/import/flickr/preview-photos');

        $response->assertOk()
            ->assertJson([
                'success' => true,
                'total' => 1,
                'hidden_imported_count' => 1,
            ]);

        $photos = collect($response->json('photos'))->keyBy('id');

        $this->assertFalse($photos->has('123456789'));
        $this->assertTrue($photos->has('987654321'));
        $this->assertSame('https://example.com/new-q.jpg', $photos['987654321']['thumbnail_url']);
        $this->assertFalse($photos['987654321']['imported']);
        $this->assertNull($photos['987654321']['span_id']);
        $this->assertNotNull($importedPhoto->id);
    }

    public function test_photosets_include_album_cover_urls()
    {
        Http::fake([
            'api.flickr.com/*' => Http::response([
                'stat' => 'ok',
                'photosets' => [
                    'photoset' => [
                        [
                            'id' => 'album-1',
                            'primary' => '555',
                            'photos' => 12,
                            'date_create' => '1642248000',
                            'date_update' => '1642248000',
                            'title' => ['_content' => 'Holiday'],
                            'description' => ['_content' => 'Trip photos'],
                            'primary_photo_extras' => [
                                'url_q' => 'https://example.com/album-cover.jpg',
                            ],
                        ],
                    ],
                ],
            ], 200),
        ]);

        $response = $this->actingAs($this->user)
            ->getJson('/settings/import/flickr/photosets');

        $response->assertOk()
            ->assertJson([
                'success' => true,
                'photosets' => [
                    [
                        'id' => 'album-1',
                        'title' => 'Holiday',
                        'photo_count' => 12,
                        'cover_url' => 'https://example.com/album-cover.jpg',
                    ],
                ],
            ]);
    }

    public function test_preview_photoset_returns_album_photo_thumbnails()
    {
        Http::fake([
            'api.flickr.com/*' => Http::response([
                'stat' => 'ok',
                'photoset' => [
                    'id' => 'album-1',
                    'title' => 'Holiday',
                    'page' => 1,
                    'pages' => 1,
                    'perpage' => 100,
                    'total' => 1,
                    'photo' => [
                        [
                            'id' => '555',
                            'title' => 'Album Photo',
                            'datetaken' => '2022-08-10 18:00:00',
                            'ispublic' => 1,
                            'owner' => 'test_user_id',
                            'url_q' => 'https://example.com/album-photo-q.jpg',
                            'url_m' => 'https://example.com/album-photo-m.jpg',
                        ],
                    ],
                ],
            ], 200),
        ]);

        $response = $this->actingAs($this->user)
            ->getJson('/settings/import/flickr/preview-photoset?photoset_id=album-1');

        $response->assertOk()
            ->assertJson([
                'success' => true,
                'photoset_id' => 'album-1',
                'title' => 'Holiday',
                'photos' => [
                    [
                        'id' => '555',
                        'title' => 'Album Photo',
                        'thumbnail_url' => 'https://example.com/album-photo-q.jpg',
                        'imported' => false,
                    ],
                ],
            ]);
    }

    public function test_import_photos_imports_only_selected_photo_ids()
    {
        Http::fake([
            'api.flickr.com/*' => Http::response([
                'stat' => 'ok',
                'photos' => [
                    'page' => 1,
                    'pages' => 1,
                    'photo' => [
                        [
                            'id' => '111',
                            'title' => 'Skip Me',
                            'datetaken' => '2023-01-15 12:00:00',
                            'dateupload' => '1642248000',
                            'description' => ['_content' => 'Not selected'],
                            'tags' => '',
                            'ispublic' => 1,
                            'license' => 1,
                            'owner' => 'test_user_id',
                        ],
                        [
                            'id' => '222',
                            'title' => 'Selected Photo',
                            'datetaken' => '2023-02-01 09:00:00',
                            'dateupload' => '1675242000',
                            'description' => ['_content' => 'Selected'],
                            'tags' => '',
                            'ispublic' => 1,
                            'license' => 1,
                            'owner' => 'test_user_id',
                            'url_s' => 'https://example.com/selected.jpg',
                        ],
                    ],
                ],
            ], 200),
        ]);

        $response = $this->actingAs($this->user)
            ->postJson('/settings/import/flickr/import-photos', [
                'photo_ids' => ['222'],
                'import_private' => false,
                'import_metadata' => true,
                'update_existing' => false,
            ]);

        $response->assertStatus(200)
            ->assertJson([
                'success' => true,
                'imported_count' => 1,
                'updated_count' => 0,
            ]);

        $this->assertNotNull(
            Span::where('owner_id', $this->user->id)
                ->whereJsonContains('metadata->flickr_id', '222')
                ->first()
        );
        $this->assertNull(
            Span::where('owner_id', $this->user->id)
                ->whereJsonContains('metadata->flickr_id', '111')
                ->first()
        );
    }

    public function test_import_photos_streams_progress_for_each_photo()
    {
        Http::fake([
            'api.flickr.com/*' => Http::response([
                'stat' => 'ok',
                'photos' => [
                    'page' => 1,
                    'pages' => 1,
                    'photo' => [
                        [
                            'id' => '111',
                            'title' => 'First Photo',
                            'datetaken' => '2023-01-15 12:00:00',
                            'dateupload' => '1642248000',
                            'description' => ['_content' => 'First'],
                            'tags' => '',
                            'ispublic' => 1,
                            'license' => 1,
                            'owner' => 'test_user_id',
                            'url_s' => 'https://example.com/first.jpg',
                        ],
                        [
                            'id' => '222',
                            'title' => 'Second Photo',
                            'datetaken' => '2023-02-01 09:00:00',
                            'dateupload' => '1675242000',
                            'description' => ['_content' => 'Second'],
                            'tags' => '',
                            'ispublic' => 1,
                            'license' => 1,
                            'owner' => 'test_user_id',
                            'url_s' => 'https://example.com/second.jpg',
                        ],
                    ],
                ],
            ], 200),
        ]);

        $response = $this->actingAs($this->user)
            ->post('/settings/import/flickr/import-photos', [
                'photo_ids' => ['111', '222'],
                'import_private' => false,
                'import_metadata' => true,
                'update_existing' => false,
                'stream' => 1,
            ]);

        $response->assertOk();
        $response->assertHeader('content-type', 'application/x-ndjson; charset=UTF-8');

        $events = collect(preg_split('/\n/', trim($response->streamedContent())))
            ->filter()
            ->map(fn (string $line) => json_decode($line, true))
            ->filter()
            ->values();

        $this->assertSame('start', $events->first()['event'] ?? null);
        $this->assertSame('complete', $events->last()['event'] ?? null);
        $this->assertSame(2, $events->last()['imported_count'] ?? null);

        $photoEvents = $events->where('event', 'photo')->values();
        $this->assertSame(['111', '111', '222', '222'], $photoEvents->pluck('flickr_id')->all());
        $this->assertSame(['importing', 'imported', 'importing', 'imported'], $photoEvents->pluck('status')->all());
        $this->assertNotEmpty($photoEvents[1]['span_id'] ?? null);
        $this->assertNotEmpty($photoEvents[3]['span_id'] ?? null);

        $this->assertNotNull(
            Span::where('owner_id', $this->user->id)
                ->whereJsonContains('metadata->flickr_id', '111')
                ->first()
        );
        $this->assertNotNull(
            Span::where('owner_id', $this->user->id)
                ->whereJsonContains('metadata->flickr_id', '222')
                ->first()
        );
    }

    public function test_import_photoset_streams_progress_for_each_photo()
    {
        Http::fake([
            'api.flickr.com/*' => Http::response([
                'stat' => 'ok',
                'photoset' => [
                    'id' => 'album-1',
                    'title' => 'Holiday',
                    'page' => 1,
                    'pages' => 1,
                    'perpage' => 100,
                    'total' => 1,
                    'photo' => [
                        [
                            'id' => '555',
                            'title' => 'Album Photo',
                            'datetaken' => '2022-08-10 18:00:00',
                            'dateupload' => '1660154400',
                            'ispublic' => 1,
                            'license' => 1,
                            'owner' => 'test_user_id',
                            'url_s' => 'https://example.com/album-photo.jpg',
                        ],
                    ],
                ],
            ], 200),
        ]);

        $response = $this->actingAs($this->user)
            ->post('/settings/import/flickr/import-photoset', [
                'photoset_id' => 'album-1',
                'photo_ids' => ['555'],
                'import_private' => false,
                'import_metadata' => true,
                'update_existing' => false,
                'stream' => 1,
            ]);

        $response->assertOk();
        $response->assertHeader('content-type', 'application/x-ndjson; charset=UTF-8');

        $events = collect(preg_split('/\n/', trim($response->streamedContent())))
            ->filter()
            ->map(fn (string $line) => json_decode($line, true))
            ->filter()
            ->values();

        $this->assertSame('start', $events->first()['event'] ?? null);
        $this->assertSame('complete', $events->last()['event'] ?? null);
        $this->assertSame(1, $events->last()['imported_count'] ?? null);
        $this->assertSame(['importing', 'imported'], $events->where('event', 'photo')->pluck('status')->all());

        $this->assertNotNull(
            Span::where('owner_id', $this->user->id)
                ->whereJsonContains('metadata->flickr_id', '555')
                ->first()
        );
    }
} 