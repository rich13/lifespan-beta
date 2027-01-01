<?php

namespace Tests\Hygiene;

use Tests\TestCase;

class ProductionStorageCacheTest extends TestCase
{
    public function test_production_entrypoint_creates_file_cache_data_directory(): void
    {
        $content = file_get_contents(base_path('docker/prod/entrypoint.sh'));

        $this->assertStringContainsString(
            'storage/framework/cache/data',
            $content,
            'Production entrypoint must create storage/framework/cache/data for the file cache'
        );
        $this->assertStringContainsString(
            'prepare_storage_directories',
            $content,
            'Production entrypoint must prepare storage directories in a repeatable function'
        );
    }

    public function test_production_entrypoint_restores_www_data_ownership_after_artisan(): void
    {
        $content = file_get_contents(base_path('docker/prod/entrypoint.sh'));
        $cacheClearPos = strpos($content, 'php artisan cache:clear');

        $this->assertNotFalse($cacheClearPos, 'Production entrypoint must clear the cache on deploy');

        $afterCacheClear = substr($content, $cacheClearPos);

        $this->assertStringContainsString(
            'prepare_storage_directories',
            $afterCacheClear,
            'Production entrypoint must restore storage ownership after Artisan, so PHP-FPM can write the file cache'
        );
        $this->assertMatchesRegularExpression(
            '/prepare_storage_directories\(\) \{[^}]*chown -R www-data:www-data storage bootstrap\/cache/s',
            $content,
            'Storage preparation must chown directories to www-data'
        );
    }

    public function test_production_image_creates_file_cache_data_directory(): void
    {
        $content = file_get_contents(base_path('Dockerfile'));

        $this->assertStringContainsString(
            '/var/www/storage/framework/cache/data',
            $content,
            'Production Dockerfile must create storage/framework/cache/data'
        );
    }
}
