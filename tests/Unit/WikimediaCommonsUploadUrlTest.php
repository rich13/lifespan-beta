<?php

namespace Tests\Unit;

use App\Services\WikimediaCommonsApiService;
use Tests\TestCase;

class WikimediaCommonsUploadUrlTest extends TestCase
{
    public function test_file_title_from_an_original_commons_url(): void
    {
        $title = app(WikimediaCommonsApiService::class)->fileTitleFromUploadUrl(
            'https://upload.wikimedia.org/wikipedia/commons/1/1e/Al_Green_in_Washington_D.C_%28cropped%29.jpg'
        );

        $this->assertSame('File:Al_Green_in_Washington_D.C_(cropped).jpg', $title);
    }

    public function test_file_title_from_a_thumbnail_url(): void
    {
        $service = app(WikimediaCommonsApiService::class);

        $this->assertSame(
            'File:London_Underground_1992_Stock_at_Theydon_Bois_by_tompagenet.jpg',
            $service->fileTitleFromUploadUrl(
                'https://thumb.wikimedia.org/wikipedia/commons/thumb/8/85/London_Underground_1992_Stock_at_Theydon_Bois_by_tompagenet.jpg/3840px-London_Underground_1992_Stock_at_Theydon_Bois_by_tompagenet.jpg'
            )
        );
    }

    public function test_file_title_from_a_tiff_thumbnail_uses_the_original_file(): void
    {
        $title = app(WikimediaCommonsApiService::class)->fileTitleFromUploadUrl(
            'https://thumb.wikimedia.org/wikipedia/commons/thumb/5/5b/ETH-BIB-Jung%2C_Carl_Gustav_%281875-1961%29-Portrait-Portr_14163_%28cropped%29.tif/lossy-page1-1920px-ETH-BIB-Jung%2C_Carl_Gustav_%281875-1961%29-Portrait-Portr_14163_%28cropped%29.tif.jpg'
        );

        $this->assertSame(
            'File:ETH-BIB-Jung,_Carl_Gustav_(1875-1961)-Portrait-Portr_14163_(cropped).tif',
            $title
        );
    }

    public function test_non_commons_upload_urls_are_ignored(): void
    {
        $title = app(WikimediaCommonsApiService::class)->fileTitleFromUploadUrl(
            'https://upload.wikimedia.org/wikipedia/en/a/ab/Local_file.jpg'
        );

        $this->assertNull($title);
    }
}
