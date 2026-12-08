<?php

declare(strict_types=1);

namespace Tests;

use App\Service\ImageUpload;

/** Unit tests for ImageUpload validation, MIME/extension checks, GD metadata stripping, random naming, and traversal protection. */
final class ImageUploadTest extends TestCase
{
    // valid 1x1 PNG and 1x1 JPEG payloads
    private const TINY_PNG_B64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAADUlEQVQI12Pon/P/PwAHEgMqrOJI9AAAAABJRU5ErkJggg==';
    private const TINY_JPG_B64 = '/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDAAgGBgcGBQgHBwcJCQgKDBQNDAsLDBkSEw8UHRofHh0aHBwgJC4nICIsIxwcKDcpLDAxNDQ0Hyc5PTgyPC4zNDL/wAALCAABAAEBAREA/8QAFAABAAAAAAAAAAAAAAAAAAAACf/EABQQAQAAAAAAAAAAAAAAAAAAAAD/2gAIAQEAAD8AVN//2Q==';

    public function testValidPngAndJpegAreStoredWithRandomNamesAndCleanedUp(): void
    {
        $dir = $this->tempDir();
        $uploader = new ImageUpload($dir);

        try {
            $pngSrc = $this->tempFile(base64_decode(self::TINY_PNG_B64, true));
            $pngRes = $uploader->storeFile($pngSrc, filesize($pngSrc), 'My Screenshot (1).PNG');
            unlink($pngSrc);

            $this->assertSame(null, $pngRes['error']);
            $this->assertSame(1, preg_match('/^uploads\/[0-9a-f]{32}\.png$/', (string) $pngRes['path']));

            $resolved = $uploader->resolveSafeFile($pngRes['path']);
            $this->assertSame(true, is_array($resolved));
            $this->assertSame('image/png', $resolved['mime']);
            $this->assertSame(true, is_file($resolved['path']));

            $this->assertSame(true, $uploader->delete($pngRes['path']));
            $this->assertSame(null, $uploader->resolveSafeFile($pngRes['path']));
            // Deleting an already-absent file is idempotent
            $this->assertSame(true, $uploader->delete($pngRes['path']));

            $jpgSrc = $this->tempFile(base64_decode(self::TINY_JPG_B64, true));
            $jpgRes = $uploader->storeFile($jpgSrc, filesize($jpgSrc), 'proof.jpeg');
            unlink($jpgSrc);

            $this->assertSame(null, $jpgRes['error']);
            $this->assertSame(1, preg_match('/^uploads\/[0-9a-f]{32}\.jpg$/', (string) $jpgRes['path']));
            $this->assertSame('image/jpeg', $uploader->resolveSafeFile($jpgRes['path'])['mime'] ?? null);

            $this->assertSame(true, $uploader->delete($jpgRes['path']));

            // Corrupt non-image file with a valid stored filename can still be unlinked during cleanup
            $corruptRel = 'uploads/' . str_repeat('a', 32) . '.png';
            $corruptAbs = $dir . DIRECTORY_SEPARATOR . str_repeat('a', 32) . '.png';
            file_put_contents($corruptAbs, 'corrupted-zero-magic-bytes');
            $this->assertSame(null, $uploader->resolveSafeFile($corruptRel));
            $this->assertSame(true, $uploader->delete($corruptRel));
            $this->assertSame(false, file_exists($corruptAbs));

            // Traversal paths are refused by delete()
            $this->assertSame(false, $uploader->delete('../etc/passwd'));
        } finally {
            $this->removeDir($dir);
        }
    }

    public function testDisguisedPhpSvgAndMismatchedExtensionsAreRejected(): void
    {
        $dir = $this->tempDir();
        $uploader = new ImageUpload($dir);

        try {
            // PHP file disguised with .png extension
            $phpFile = $this->tempFile("<?php echo 'pwned'; ?>");
            $phpRes = $uploader->storeFile($phpFile, filesize($phpFile), 'shell.png');
            unlink($phpFile);
            $this->assertSame('bugs.error.invalid_type', $phpRes['error']);
            $this->assertSame(null, $phpRes['path']);

            // SVG rejected to prevent stored XSS
            $svgFile = $this->tempFile('<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
            $svgRes = $uploader->storeFile($svgFile, filesize($svgFile), 'icon.svg');
            unlink($svgFile);
            $this->assertSame('bugs.error.invalid_type', $svgRes['error']);

            // Valid PNG bytes given a .jpg filename
            $pngFile = $this->tempFile(base64_decode(self::TINY_PNG_B64, true));
            $mismatch = $uploader->storeFile($pngFile, filesize($pngFile), 'wrong.jpg');
            unlink($pngFile);
            $this->assertSame('bugs.error.invalid_type', $mismatch['error']);
        } finally {
            $this->removeDir($dir);
        }
    }

    public function testEmptyAndOversizedFilesAreRejected(): void
    {
        $dir = $this->tempDir();
        $uploader = new ImageUpload($dir);

        try {
            $empty = $this->tempFile('');
            $this->assertSame('bugs.error.too_large', $uploader->validateFile($empty, 0, 'empty.png')['error']);
            unlink($empty);

            $png = $this->tempFile(base64_decode(self::TINY_PNG_B64, true));
            $this->assertSame(
                'bugs.error.too_large',
                $uploader->validateFile($png, ImageUpload::MAX_BYTES + 1, 'huge.png')['error'],
            );
            unlink($png);

            // UPLOAD_ERR_NO_FILE is allowed (screenshot is optional)
            $this->assertSame(['path' => null, 'error' => null], $uploader->storeUploaded(['error' => UPLOAD_ERR_NO_FILE]));
            // UPLOAD_ERR_INI_SIZE maps to too_large
            $this->assertSame(['path' => null, 'error' => 'bugs.error.too_large'], $uploader->storeUploaded(['error' => UPLOAD_ERR_INI_SIZE]));
        } finally {
            $this->removeDir($dir);
        }
    }

    public function testResolveSafeFileBlocksTraversalAndInvalidNames(): void
    {
        $dir = $this->tempDir();
        $uploader = new ImageUpload($dir);

        try {
            foreach ([null, '', '../.env', 'uploads/../../etc/passwd', 'uploads/abc.php', 'uploads/not32chars.png'] as $bad) {
                $this->assertSame(null, $uploader->resolveSafeFile($bad));
            }
        } finally {
            $this->removeDir($dir);
        }
    }

    public function testExifAndTextMetadataAreStrippedOnUpload(): void
    {
        $dir = $this->tempDir();
        $uploader = new ImageUpload($dir);

        try {
            // PNG with injected tEXt chunk + trailing polyglot payload after IEND
            $basePng = base64_decode(self::TINY_PNG_B64, true);
            $textData = "Comment\0GPS_SECRET_PNG_META";
            $textChunk = pack('N', strlen($textData)) . 'tEXt' . $textData . pack('N', crc32('tEXt' . $textData));
            $iendPos = strpos($basePng, 'IEND') - 4;
            $dirtyPng = substr($basePng, 0, $iendPos) . $textChunk . substr($basePng, $iendPos) . '<?php echo "polyglot"; ?>';

            $this->assertSame(true, str_contains($dirtyPng, 'GPS_SECRET_PNG_META'));
            $this->assertSame(true, str_contains($dirtyPng, 'polyglot'));

            $pngSrc = $this->tempFile($dirtyPng);
            $pngRes = $uploader->storeFile($pngSrc, filesize($pngSrc), 'exif.png');
            unlink($pngSrc);

            $this->assertSame(null, $pngRes['error']);
            $pngResolved = $uploader->resolveSafeFile($pngRes['path']);
            $this->assertSame('image/png', $pngResolved['mime'] ?? null);
            $cleanPng = (string) file_get_contents($pngResolved['path']);
            $this->assertSame(false, str_contains($cleanPng, 'GPS_SECRET_PNG_META'));
            $this->assertSame(false, str_contains($cleanPng, 'polyglot'));

            // JPEG with injected APP1 Exif segment carrying synthetic GPS marker
            $baseJpg = base64_decode(self::TINY_JPG_B64, true);
            $exifPayload = "Exif\0\0GPS_SECRET_LAT_50_06";
            $app1Segment = "\xFF\xE1" . pack('n', strlen($exifPayload) + 2) . $exifPayload;
            $dirtyJpg = substr($baseJpg, 0, 2) . $app1Segment . substr($baseJpg, 2);

            $this->assertSame(true, str_contains($dirtyJpg, 'GPS_SECRET_LAT_50_06'));

            $jpgSrc = $this->tempFile($dirtyJpg);
            $jpgRes = $uploader->storeFile($jpgSrc, filesize($jpgSrc), 'camera.jpg');
            unlink($jpgSrc);

            $this->assertSame(null, $jpgRes['error']);
            $jpgResolved = $uploader->resolveSafeFile($jpgRes['path']);
            $this->assertSame('image/jpeg', $jpgResolved['mime'] ?? null);
            $cleanJpg = (string) file_get_contents($jpgResolved['path']);
            $this->assertSame(false, str_contains($cleanJpg, 'GPS_SECRET_LAT_50_06'));
        } finally {
            $this->removeDir($dir);
        }
    }

    private function tempDir(): string
    {
        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cw-upload-test-' . bin2hex(random_bytes(6));
        mkdir($path, 0750, true);

        return $path;
    }

    private function tempFile(string $bytes): string
    {
        $path = tempnam(sys_get_temp_dir(), 'cw-img-');
        file_put_contents($path, $bytes);

        return $path;
    }

    private function removeDir(string $dir): void
    {
        foreach (glob($dir . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($dir);
    }
}
