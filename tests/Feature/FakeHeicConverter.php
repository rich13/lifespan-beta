<?php

namespace Tests\Feature;

use App\Services\HeicConverter;

class FakeHeicConverter extends HeicConverter
{
    public function convertToJpeg(string $sourcePath): string
    {
        $path = sys_get_temp_dir().'/'.uniqid('heic-test-', true).'.jpg';
        $image = imagecreatetruecolor(30, 20);
        imagejpeg($image, $path, 80);
        imagedestroy($image);

        return $path;
    }
}
