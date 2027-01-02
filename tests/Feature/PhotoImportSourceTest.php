<?php

namespace Tests\Feature;

use App\Models\Span;
use App\Models\User;
use Tests\TestCase;

class PhotoImportSourceTest extends TestCase
{
    public function test_flickr_photo_page_shows_the_original_flickr_link(): void
    {
        $user = User::factory()->create();
        $photo = $this->photoOwnedBy($user, 'Flickr import photo', [
            'flickr_id' => '4935378570',
            'flickr_url' => 'https://www.flickr.com/photos/71106924@N00/4935378570/',
            'license' => '0',
        ]);

        $this->actingAs($user)
            ->get(route('photos.show', $photo))
            ->assertOk()
            ->assertSee('Imported from')
            ->assertSee('Flickr')
            ->assertSee('https://www.flickr.com/photos/71106924@N00/4935378570/', false)
            ->assertDontSee('>0<', false);
    }

    public function test_wikimedia_photo_page_links_to_the_commons_file_page(): void
    {
        $user = User::factory()->create();
        $photo = $this->photoOwnedBy($user, 'Wikimedia import photo', [
            'wikimedia_id' => '61961511',
            'source' => 'Wikimedia Commons',
            'description_url' => 'https://commons.wikimedia.org/wiki/File:Carla_Juri_2013.jpg',
            'license' => 'Creative Commons Attribution-3.0',
            'license_url' => 'https://creativecommons.org/licenses/by/3.0/',
            'author' => 'Siebbi',
        ], [
            [
                'url' => 'https://commons.wikimedia.org/wiki/File:Carla_Juri_2013.jpg',
                'name' => 'Wikimedia Commons',
                'type' => 'wikimedia_commons',
            ],
        ]);

        $this->actingAs($user)
            ->get(route('photos.show', $photo))
            ->assertOk()
            ->assertSee('Imported from')
            ->assertSee('Wikimedia Commons')
            ->assertSee('https://commons.wikimedia.org/wiki/File:Carla_Juri_2013.jpg', false)
            ->assertSee('Creative Commons Attribution-3.0');
    }

    public function test_uploaded_photo_page_does_not_claim_an_import_source(): void
    {
        $user = User::factory()->create();
        $photo = $this->photoOwnedBy($user, 'Uploaded photo', [
            'upload_source' => 'direct_upload',
            'source' => 'direct_upload',
        ]);

        $this->actingAs($user)
            ->get(route('photos.show', $photo))
            ->assertOk()
            ->assertSee('Uploaded by')
            ->assertSee($user->personalSpan->name)
            ->assertDontSee('Imported from');
    }

    /**
     * @param  array<string, mixed>  $metadata
     * @param  list<array<string, mixed>>|null  $sources
     */
    private function photoOwnedBy(User $user, string $name, array $metadata = [], ?array $sources = null): Span
    {
        return Span::factory()->create([
            'name' => $name,
            'type_id' => 'thing',
            'metadata' => array_merge(['subtype' => 'photo'], $metadata),
            'sources' => $sources,
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
        ]);
    }
}
