<?php

namespace Tests\Feature;

use App\Services\ThumbnailService;
use Intervention\Image\Drivers\Gd\Driver;
use Intervention\Image\ImageManager;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

// A DNG with no JPEG preview, laid out like an iPhone ProRAW file: a
// big-endian TIFF header followed by "APPLEDNG". ImageMagick 7.1.2 recognises
// that header and hands the file to its RAW coder, which needs libraw, unless
// it is told to read it as a TIFF. The file is built here rather than kept as
// a fixture.
class DngThumbnailTest extends TestCase
{
    private ?string $dir = null;

    protected function setUp(): void
    {
        parent::setUp();

        if (!trim((string) shell_exec('command -v convert 2>/dev/null'))) {
            $this->markTestSkipped('ImageMagick is not installed.');
        }

        $this->dir = sys_get_temp_dir() . '/dng-thumb-' . uniqid();
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        // setUp() skips before making the folder when ImageMagick is missing.
        if ($this->dir !== null) {
            array_map('unlink', glob($this->dir . '/*') ?: []);
            @rmdir($this->dir);
        }
        parent::tearDown();
    }

    /**
     * The top pixel row is red and the rest blue, with orientation 6 (the
     * camera was turned a quarter clockwise). Upright, the red is on the right.
     */
    private function appleDng(int $width = 4, int $height = 3): string
    {
        $entries = [
            [256, 3, 1, $width],
            [257, 3, 1, $height],
            [258, 3, 3, 'bits'],
            [259, 3, 1, 1],
            [262, 3, 1, 2],
            [273, 4, 1, 'pixels'],
            [274, 3, 1, 6],
            [277, 3, 1, 3],
            [278, 3, 1, $height],
            [279, 4, 1, $width * $height * 3],
            [50706, 1, 4, 'version'],
        ];

        // Header (8 bytes) and "APPLEDNG\0\0" (10), so the IFD starts at 18.
        // BitsPerSample's three values follow the IFD, then the pixels.
        $bitsAt = 18 + 2 + 12 * count($entries) + 4;
        $pixelsAt = $bitsAt + 6;

        $tiff = "MM\x00\x2a" . pack('N', 18) . "APPLEDNG\x00\x00" . pack('n', count($entries));
        foreach ($entries as [$tag, $type, $count, $value]) {
            $tiff .= pack('nnN', $tag, $type, $count);
            $tiff .= match (true) {
                $value === 'version' => "\x01\x04\x00\x00",
                $value === 'bits' => pack('N', $bitsAt),
                $value === 'pixels' => pack('N', $pixelsAt),
                $type === 3 => pack('n', $value) . "\x00\x00",
                default => pack('N', $value),
            };
        }
        $tiff .= pack('N', 0) . pack('nnn', 8, 8, 8);

        return $tiff
            . str_repeat("\xff\x00\x00", $width)
            . str_repeat("\x00\x00\xff", $width * ($height - 1));
    }

    #[Test]
    public function iphone_proraw_dng_gets_an_upright_thumbnail()
    {
        $source = $this->dir . '/IMG_0001.DNG';
        $thumb = $this->dir . '/thumb.webp';
        file_put_contents($source, $this->appleDng());

        $made = app(ThumbnailService::class)
            ->generateThumbnailFromPath($source, $thumb, 'image/x-adobe-dng', 'IMG_0001.DNG');

        $this->assertTrue($made);

        $image = (new ImageManager(new Driver()))->read($thumb);
        $this->assertSame([150, 200], [$image->width(), $image->height()]);

        // Red down the right, blue down the left.
        [$r, , $b] = $image->pickColor(145, 100)->toArray();
        $this->assertGreaterThan($b, $r);
        [$r, , $b] = $image->pickColor(5, 100)->toArray();
        $this->assertGreaterThan($r, $b);
    }
}
