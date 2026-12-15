<?php

namespace Tests\Feature\Admin;

use App\Models\Span;
use App\Models\User;
use App\Services\HeicConverter;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\FakeHeicConverter;
use Tests\TestCase;

class ConvertHeicPhotosToolTest extends TestCase
{
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create(['is_admin' => true]);
        Storage::fake('r2');
        $this->app->instance(HeicConverter::class, new FakeHeicConverter());
    }

    public function test_the_tool_is_listed_on_the_data_quality_section(): void
    {
        $response = $this->actingAs($this->admin)->get('/admin');

        $response->assertOk();
        $response->assertSee('id="data-quality"', false);
        $response->assertSee('Convert HEIC photos');
        $response->assertSee(route('admin.tools.convert-heic-photos'), false);
    }

    public function test_non_admin_cannot_open_the_tool(): void
    {
        $user = User::factory()->create(['is_admin' => false]);

        $this->actingAs($user)
            ->get(route('admin.tools.convert-heic-photos'))
            ->assertForbidden();

        $this->actingAs($user)
            ->post(route('admin.tools.convert-heic-photos-action'), ['dry_run' => '0'])
            ->assertForbidden();
    }

    public function test_dry_run_leaves_the_photo_as_heic(): void
    {
        $photo = $this->heicPhoto('Dry run snap', 'dry-run.heic');
        Storage::disk('r2')->put('photos/original/dry-run.heic', 'not-a-real-heic');

        $this->actingAs($this->admin)
            ->get(route('admin.tools.convert-heic-photos'))
            ->assertOk()
            ->assertSee('Dry run snap')
            ->assertSee('Convert to dry-run.jpg');

        $this->actingAs($this->admin)
            ->post(route('admin.tools.convert-heic-photos-action'), ['dry_run' => '1'])
            ->assertRedirect(route('admin.tools.convert-heic-photos'));

        $photo->refresh();
        $this->assertSame('image/heic', $photo->metadata['mime_type']);
        $this->assertSame('dry-run.heic', $photo->metadata['filename']);
        $this->assertTrue(Storage::disk('r2')->exists('photos/original/dry-run.heic'));
    }

    public function test_apply_converts_a_stored_heic_file(): void
    {
        $photo = $this->heicPhoto('Phone snap', 'phone.heic');
        Storage::disk('r2')->put('photos/original/phone.heic', 'not-a-real-heic');

        $this->actingAs($this->admin)
            ->post(route('admin.tools.convert-heic-photos-action'), ['dry_run' => '0'])
            ->assertRedirect(route('admin.tools.convert-heic-photos'));

        $photo->refresh();
        $this->assertSame('phone.jpg', $photo->metadata['filename']);
        $this->assertSame('image/jpeg', $photo->metadata['mime_type']);
        $this->assertFalse(Storage::disk('r2')->exists('photos/original/phone.heic'));
        $this->assertTrue(Storage::disk('r2')->exists('photos/original/phone.jpg'));
        $this->assertStringStartsWith("\xFF\xD8", Storage::disk('r2')->get('photos/thumbnail/phone.jpg'));
    }

    public function test_apply_points_at_a_jpeg_that_is_already_stored(): void
    {
        $photo = $this->heicPhoto('Already converted', 'ready.heic');
        Storage::disk('r2')->put('photos/original/ready.jpg', 'jpeg-bytes');

        $this->actingAs($this->admin)
            ->post(route('admin.tools.convert-heic-photos-action'), ['dry_run' => '0'])
            ->assertRedirect(route('admin.tools.convert-heic-photos'));

        $photo->refresh();
        $this->assertSame('ready.jpg', $photo->metadata['filename']);
        $this->assertSame('image/jpeg', $photo->metadata['mime_type']);
        $this->assertSame(strlen('jpeg-bytes'), $photo->metadata['file_size']);
    }

    private function heicPhoto(string $name, string $filename): Span
    {
        return Span::factory()->create([
            'type_id' => 'thing',
            'name' => $name,
            'metadata' => [
                'subtype' => 'photo',
                'upload_source' => 'direct_upload',
                'filename' => $filename,
                'mime_type' => 'image/heic',
                'file_size' => 20,
            ],
        ]);
    }
}
