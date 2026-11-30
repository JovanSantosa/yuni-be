<?php

namespace App\Services;

use GdImage;
use Illuminate\Support\Facades\Storage;
use Intervention\Image\Laravel\Facades\Image;
use Throwable;

class SpreadsheetImageHelper
{
    public function isAllowedRelativePath(string $path): bool
    {
        return preg_match('#^(products|customers)/[a-zA-Z0-9_/\-.]+$#', $path) === 1
            && ! str_contains($path, '..');
    }

    public function signatureFor(string $path): string
    {
        return hash_hmac('sha256', $path, (string) config('app.key'));
    }

    public function verifySignature(string $path, string $sig): bool
    {
        if ($sig === '') {
            return false;
        }

        return hash_equals($this->signatureFor($path), $sig);
    }

    /**
     * Normalize incoming path (strip optional transcoding .jpg suffix appended for Google Sheets =IMAGE() URLs).
     */
    public function normalizePath(string $path): string
    {
        $trimmed = ltrim($path, '/');
        if (preg_match('#\.(webp|png|jpeg|jpg|gif)\.jpg$#i', $trimmed)) {
            return substr($trimmed, 0, -4);
        }

        return $trimmed;
    }

    /**
     * Build a signed clean .jpg URL suitable for Google Sheets =IMAGE() formulas without query strings.
     */
    public function buildSignedJpegUrl(?string $pathOrUrl): string
    {
        if (! $pathOrUrl) {
            return '';
        }

        if (str_starts_with($pathOrUrl, 'http://') || str_starts_with($pathOrUrl, 'https://')) {
            return $pathOrUrl;
        }

        if (! $this->isAllowedRelativePath($pathOrUrl)) {
            return Storage::disk('public')->url($pathOrUrl);
        }

        $baseUrl = rtrim((string) config('app.url'), '/');
        $sig = $this->signatureFor($pathOrUrl);

        return "{$baseUrl}/api/media/sheet-image/{$sig}/{$pathOrUrl}.jpg";
    }

    /**
     * Encode a stored image as JPEG bytes for Google Sheets =IMAGE() or Excel embedding.
     */
    public function encodeJpegBytes(string $relativePath, int $maxWidth = 500, int $quality = 82): ?string
    {
        if (! $this->isAllowedRelativePath($relativePath) || ! Storage::disk('public')->exists($relativePath)) {
            return null;
        }

        try {
            $raw = Storage::disk('public')->get($relativePath);
            $image = Image::decode($raw);
            $image->scaleDown(width: $maxWidth);

            return (string) $image->encodeUsingFileExtension('jpg', quality: $quality);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Create an in-memory GdImage for PhpSpreadsheet MemoryDrawing (converts WebP safely to JPEG).
     */
    public function createGdImage(?string $relativePath, int $maxWidth = 300): ?GdImage
    {
        if (! $relativePath || str_starts_with($relativePath, 'http://') || str_starts_with($relativePath, 'https://')) {
            return null;
        }

        $jpegBytes = $this->encodeJpegBytes($relativePath, $maxWidth, 80);
        if (! $jpegBytes) {
            return null;
        }

        $gd = @imagecreatefromstring($jpegBytes);

        return $gd instanceof GdImage ? $gd : null;
    }
}
