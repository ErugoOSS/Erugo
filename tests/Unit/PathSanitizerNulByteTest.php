<?php

namespace Tests\Unit;

use App\Http\Controllers\Api\App\AppUploadsController;
use App\Http\Controllers\TusdHooksController;
use App\Http\Controllers\UploadsController;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * The upload path sanitisers used to strip NUL bytes after looking for "..",
 * so ".\0./" got through and then became "../" (CVE-2026-142303).
 */
class PathSanitizerNulByteTest extends TestCase
{
    private function sanitize(string $class, string $method, string $path): ?string
    {
        $reflection = new ReflectionClass($class);
        $sanitizer = $reflection->getMethod($method);
        $sanitizer->setAccessible(true);

        return $sanitizer->invoke($reflection->newInstanceWithoutConstructor(), $path);
    }

    public static function nulPaths(): array
    {
        return [
            'dot NUL dot slash' => [".\0./.\0./evil"],
            'dot NUL dot alone' => [".\0."],
            'dot NUL dot backslash' => [".\0.\\evil"],
            'in the middle of a path' => ["a/.\0./.\0./.\0./b"],
            'NUL before a leading slash' => ["\0/etc/evil"],
            'NUL inside a longer run' => [".\0.\0./evil"],
        ];
    }

    #[DataProvider('nulPaths')]
    public function test_upload_path_sanitizers_leave_no_traversal(string $path): void
    {
        foreach ([UploadsController::class, AppUploadsController::class] as $class) {
            $clean = $this->sanitize($class, 'sanitizePath', $path);

            $this->assertStringNotContainsString('..', $clean, $class);
            $this->assertStringNotContainsString("\0", $clean, $class);
            $this->assertStringStartsNotWith('/', $clean, $class);
        }
    }

    #[DataProvider('nulPaths')]
    public function test_bundle_path_sanitizer_leaves_no_traversal(string $path): void
    {
        $clean = $this->sanitize(TusdHooksController::class, 'sanitizeBundlePath', $path);

        if ($clean === null) {
            $this->addToAssertionCount(1);
            return;
        }

        $this->assertStringNotContainsString('..', $clean);
        $this->assertStringNotContainsString("\0", $clean);
        $this->assertStringStartsNotWith('/', $clean);
    }

    public function test_ordinary_folder_paths_are_unchanged(): void
    {
        foreach ([UploadsController::class, AppUploadsController::class] as $class) {
            $this->assertSame('photos/2026/summer', $this->sanitize($class, 'sanitizePath', 'photos/2026/summer'));
        }

        $this->assertSame('photos/a.jpg', $this->sanitize(TusdHooksController::class, 'sanitizeBundlePath', 'photos/a.jpg'));
    }
}
