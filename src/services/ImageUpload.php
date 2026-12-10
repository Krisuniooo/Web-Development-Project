<?php

declare(strict_types=1);

namespace App\Service;

use finfo;
use GdImage;
use RuntimeException;

/**
 * Validates, strips EXIF/XMP/comment metadata via GD re-encoding, and stores uploaded screenshots outside public/.
 * Enforces file size, allowed extension, real binary MIME type (finfo), valid raster dimensions (getimagesize),
 * random non-guessable filenames, and strict relative-path traversal protection.
 */
final class ImageUpload
{
    public const MAX_BYTES = 5 * 1024 * 1024;
    // capped at 2560 px (QHD) and 4.5 MP so GD pixel decoding stays small in both PHP and native C memory
    public const MAX_DIMENSION = 2560;
    public const MAX_PIXELS = 4_500_000;
    public const RELATIVE_PREFIX = 'uploads/';

    /** @var array<string, string> verified MIME type => safe stored extension */
    public const ALLOWED_MIME = [
        'image/png' => 'png',
        'image/jpeg' => 'jpg',
        'image/webp' => 'webp',
    ];

    /** @var array<string, list<string>> allowed original filename extensions per MIME type */
    private const ALLOWED_EXTENSIONS = [
        'image/png' => ['png'],
        'image/jpeg' => ['jpg', 'jpeg'],
        'image/webp' => ['webp'],
    ];

    private const RELATIVE_PATH_PATTERN = '/^uploads\/[0-9a-f]{32}\.(png|jpg|webp)$/';

    private string $directory;

    public function __construct(?string $directory = null)
    {
        $configured = $directory ?? trim((string) getenv('UPLOADS_DIR'));
        $this->directory = rtrim($configured !== '' ? $configured : dirname(__DIR__, 2) . '/storage/uploads', '/\\');
    }

    /**
     * Validates a PHP $_FILES entry, re-encodes it without metadata, and saves it under a random filename.
     *
     * @param array<string, mixed> $file single entry from $_FILES
     * @return array{path: ?string, error: ?string} relative path ("uploads/<hex>.<ext>") or translation key on error
     */
    public function storeUploaded(array $file): array
    {
        $code = $file['error'] ?? UPLOAD_ERR_NO_FILE;

        if ($code === UPLOAD_ERR_NO_FILE) {
            return ['path' => null, 'error' => null];
        }

        if ($code === UPLOAD_ERR_INI_SIZE || $code === UPLOAD_ERR_FORM_SIZE) {
            return ['path' => null, 'error' => 'bugs.error.too_large'];
        }

        if ($code !== UPLOAD_ERR_OK) {
            return ['path' => null, 'error' => 'bugs.error.upload_failed'];
        }

        $tmpPath = is_string($file['tmp_name'] ?? null) ? $file['tmp_name'] : '';
        $size = is_int($file['size'] ?? null) ? $file['size'] : -1;
        $originalName = is_string($file['name'] ?? null) ? $file['name'] : '';

        if ($tmpPath === '' || !is_uploaded_file($tmpPath)) {
            return ['path' => null, 'error' => 'bugs.error.upload_failed'];
        }

        return $this->storeFile($tmpPath, $size, $originalName);
    }

    /**
     * Validates a local image file and writes a cleanly re-encoded copy (EXIF/GPS/XMP/polyglot payloads stripped)
     * into the private uploads directory under a random filename.
     *
     * @return array{path: ?string, error: ?string}
     */
    public function storeFile(string $sourcePath, int $reportedSize, string $originalName): array
    {
        $validation = $this->validateFile($sourcePath, $reportedSize, $originalName);

        if ($validation['error'] !== null) {
            return ['path' => null, 'error' => $validation['error']];
        }

        $this->ensureDirectory();
        $filename = bin2hex(random_bytes(16)) . '.' . $validation['extension'];
        $destination = $this->directory . DIRECTORY_SEPARATOR . $filename;

        $encoded = $this->reencodeWithoutMetadata($sourcePath, (string) $validation['mime'], $destination);

        if ($encoded === 'invalid') {
            @unlink($destination);
            return ['path' => null, 'error' => 'bugs.error.invalid_type'];
        }

        if ($encoded !== 'ok') {
            @unlink($destination);
            throw new RuntimeException('Could not store uploaded screenshot');
        }

        $storedSize = @filesize($destination);

        if (!is_int($storedSize) || $storedSize <= 0 || $storedSize > self::MAX_BYTES) {
            @unlink($destination);
            return ['path' => null, 'error' => 'bugs.error.too_large'];
        }

        @chmod($destination, 0640);

        return ['path' => self::RELATIVE_PREFIX . $filename, 'error' => null];
    }

    /**
     * Pure validation of size, filename extension, real binary MIME type, and image dimensions.
     *
     * @return array{extension: ?string, mime: ?string, error: ?string}
     */
    public function validateFile(string $path, int $reportedSize, string $originalName): array
    {
        if (!is_file($path) || !is_readable($path)) {
            return ['extension' => null, 'mime' => null, 'error' => 'bugs.error.upload_failed'];
        }

        $actualSize = filesize($path);

        if (!is_int($actualSize) || $actualSize <= 0 || $reportedSize <= 0 || $actualSize > self::MAX_BYTES || $reportedSize > self::MAX_BYTES) {
            return ['extension' => null, 'mime' => null, 'error' => 'bugs.error.too_large'];
        }

        // reject missing or disallowed extensions before inspecting bytes (blocks .php, .svg, .html, etc.)
        $rawExt = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        $allAllowedExts = array_merge(...array_values(self::ALLOWED_EXTENSIONS));

        if ($rawExt === '' || !in_array($rawExt, $allAllowedExts, true)) {
            return ['extension' => null, 'mime' => null, 'error' => 'bugs.error.invalid_type'];
        }

        // detect real MIME type from file magic bytes rather than trusting Content-Type or filename
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($path);

        if (!is_string($mime) || !isset(self::ALLOWED_MIME[$mime])) {
            return ['extension' => null, 'mime' => null, 'error' => 'bugs.error.invalid_type'];
        }

        // a name that disagrees with the bytes is refused rather than trusted either way
        if (!in_array($rawExt, self::ALLOWED_EXTENSIONS[$mime], true)) {
            return ['extension' => null, 'mime' => null, 'error' => 'bugs.error.invalid_type'];
        }

        // finfo reads only the first bytes, so the header must also parse; the size limits keep
        // the GD re-encoding in storeFile() from running out of memory on a small file that unpacks huge
        $dimensions = @getimagesize($path);

        if (
            !is_array($dimensions)
            || ($dimensions[0] ?? 0) <= 0
            || ($dimensions[1] ?? 0) <= 0
            || $dimensions[0] > self::MAX_DIMENSION
            || $dimensions[1] > self::MAX_DIMENSION
            || ($dimensions[0] * $dimensions[1]) > self::MAX_PIXELS
        ) {
            return ['extension' => null, 'mime' => null, 'error' => 'bugs.error.invalid_type'];
        }

        return [
            'extension' => self::ALLOWED_MIME[$mime],
            'mime' => $mime,
            'error' => null,
        ];
    }

    /**
     * Resolves a stored relative path ("uploads/<32-hex>.<ext>") to an existing absolute file path,
     * rejecting any path traversal or unexpected characters.
     *
     * @return array{path: string, mime: string}|null
     */
    public function resolveSafeFile(?string $relativePath): ?array
    {
        if (!is_string($relativePath) || preg_match(self::RELATIVE_PATH_PATTERN, $relativePath) !== 1) {
            return null;
        }

        $filename = substr($relativePath, strlen(self::RELATIVE_PREFIX));
        $fullPath = $this->directory . DIRECTORY_SEPARATOR . $filename;

        if (!is_file($fullPath) || !is_readable($fullPath)) {
            return null;
        }

        $realDir = realpath($this->directory);
        $realFile = realpath($fullPath);

        if ($realDir === false || $realFile === false || !str_starts_with($realFile, $realDir . DIRECTORY_SEPARATOR)) {
            return null;
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($realFile);

        if (!is_string($mime) || !isset(self::ALLOWED_MIME[$mime])) {
            return null;
        }

        return ['path' => $realFile, 'mime' => $mime];
    }

    /**
     * Removes a previously stored screenshot if it exists safely within the uploads directory.
     * Deliberately skips binary MIME verification so truncated or corrupted files with valid
     * upload filenames can still be cleaned up. Returns false only if an unexpected path or
     * filesystem unlink failure occurred.
     */
    public function delete(?string $relativePath): bool
    {
        if ($relativePath === null || $relativePath === '') {
            return true;
        }

        if (preg_match(self::RELATIVE_PATH_PATTERN, $relativePath) !== 1) {
            return false;
        }

        $filename = substr($relativePath, strlen(self::RELATIVE_PREFIX));
        $fullPath = $this->directory . DIRECTORY_SEPARATOR . $filename;

        if (!file_exists($fullPath) && !is_link($fullPath)) {
            return true;
        }

        if (is_link($fullPath) || !is_file($fullPath)) {
            return false;
        }

        $realDir = realpath($this->directory);
        $realFile = realpath($fullPath);

        if ($realDir === false || $realFile === false || !str_starts_with($realFile, $realDir . DIRECTORY_SEPARATOR)) {
            return false;
        }

        return @unlink($realFile);
    }

    /**
     * Decodes and re-encodes raster pixels through GD so all EXIF (GPS, device), XMP, IPTC,
     * text chunks, and trailing polyglot bytes are stripped before saving.
     *
     * @return 'ok'|'invalid'|'write_error'
     */
    private function reencodeWithoutMetadata(string $sourcePath, string $mime, string $destination): string
    {
        if (!extension_loaded('gd')) {
            throw new RuntimeException('GD extension is required to strip image metadata');
        }

        $image = match ($mime) {
            'image/png' => @imagecreatefrompng($sourcePath),
            'image/jpeg' => @imagecreatefromjpeg($sourcePath),
            'image/webp' => @imagecreatefromwebp($sourcePath),
            default => false,
        };

        if (!$image instanceof GdImage) {
            return 'invalid';
        }

        try {
            $written = match ($mime) {
                'image/png' => (function () use ($image, $destination): bool {
                    imagealphablending($image, false);
                    imagesavealpha($image, true);
                    return @imagepng($image, $destination, 6);
                })(),
                'image/jpeg' => @imagejpeg($image, $destination, 88),
                'image/webp' => (function () use ($image, $destination): bool {
                    imagealphablending($image, false);
                    imagesavealpha($image, true);
                    return @imagewebp($image, $destination, 88);
                })(),
                default => false,
            };

            return $written ? 'ok' : 'write_error';
        } finally {
            imagedestroy($image);
        }
    }

    private function ensureDirectory(): void
    {
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0750, true) && !is_dir($this->directory)) {
            throw new RuntimeException('Could not create uploads directory');
        }
    }
}
