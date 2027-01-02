<?php

namespace Tests\Unit\Support;

use App\Models\Span;
use App\Support\PhotoImportSource;
use Tests\TestCase;

class PhotoImportSourceTest extends TestCase
{
    public function test_flickr_photos_use_the_stored_flickr_page_url(): void
    {
        $photo = Span::factory()->create([
            'type_id' => 'thing',
            'metadata' => [
                'subtype' => 'photo',
                'flickr_id' => '4935378570',
                'flickr_url' => 'https://www.flickr.com/photos/71106924@N00/4935378570/',
            ],
        ]);

        $source = PhotoImportSource::forSpan($photo);

        $this->assertSame('Flickr', $source['label']);
        $this->assertSame('https://www.flickr.com/photos/71106924@N00/4935378570/', $source['url']);
        $this->assertSame([], $source['extra_links']);
    }

    public function test_flickr_photos_without_a_stored_url_fall_back_to_the_flickr_id(): void
    {
        $photo = Span::factory()->create([
            'type_id' => 'thing',
            'metadata' => [
                'subtype' => 'photo',
                'flickr_id' => '4935378570',
            ],
        ]);

        $source = PhotoImportSource::forSpan($photo);

        $this->assertSame('Flickr', $source['label']);
        $this->assertSame('https://www.flickr.com/photo.gne?id=4935378570', $source['url']);
    }

    public function test_wikimedia_photos_use_the_commons_file_page(): void
    {
        $photo = Span::factory()->create([
            'type_id' => 'thing',
            'metadata' => [
                'subtype' => 'photo',
                'wikimedia_id' => '61961511',
                'source' => 'Wikimedia Commons',
                'description_url' => 'https://commons.wikimedia.org/wiki/File:Carla_Juri_2013.jpg',
            ],
            'sources' => [
                [
                    'url' => 'https://commons.wikimedia.org/wiki/File:Carla_Juri_2013.jpg',
                    'name' => 'Wikimedia Commons',
                    'type' => 'wikimedia_commons',
                ],
            ],
        ]);

        $source = PhotoImportSource::forSpan($photo);

        $this->assertSame('Wikimedia Commons', $source['label']);
        $this->assertSame('https://commons.wikimedia.org/wiki/File:Carla_Juri_2013.jpg', $source['url']);
        $this->assertSame([], $source['extra_links']);
    }

    public function test_manual_source_urls_are_shown_when_there_is_no_import_id(): void
    {
        $photo = Span::factory()->create([
            'type_id' => 'thing',
            'metadata' => [
                'subtype' => 'photo',
                'source_url' => 'https://example.com/photos/original',
            ],
        ]);

        $source = PhotoImportSource::forSpan($photo);

        $this->assertSame('example.com', $source['label']);
        $this->assertSame('https://example.com/photos/original', $source['url']);
    }

    public function test_uploaded_photos_without_an_original_link_have_no_import_details(): void
    {
        $photo = Span::factory()->create([
            'type_id' => 'thing',
            'metadata' => [
                'subtype' => 'photo',
                'upload_source' => 'direct_upload',
                'source' => 'direct_upload',
            ],
        ]);

        $this->assertFalse(PhotoImportSource::hasImportDetails($photo));
        $this->assertNull(PhotoImportSource::forSpan($photo)['label']);
        $this->assertNull(PhotoImportSource::forSpan($photo)['url']);
    }

    public function test_uploaded_photos_resolve_the_uploader_from_the_owner(): void
    {
        $user = \App\Models\User::factory()->create();
        $photo = Span::factory()->create([
            'type_id' => 'thing',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'metadata' => [
                'subtype' => 'photo',
                'upload_source' => 'direct_upload',
                'creator' => $user->personalSpan->id,
            ],
        ]);

        $this->assertTrue(PhotoImportSource::isDirectUpload($photo));
        $this->assertSame($user->personalSpan->id, PhotoImportSource::uploaderSpan($photo)?->id);
        $this->assertSame($user->personalSpan->name, PhotoImportSource::uploaderName($photo));
    }
}
