<?php

namespace App\Http\Controllers\Api\PublicApi;

use App\Http\Controllers\Controller;
use App\Services\SpreadsheetImageHelper;
use Illuminate\Http\Request;

class SheetMediaController extends Controller
{
    /**
     * Serve signed public-disk product/customer photos transcoded to JPEG
     * so Google Sheets =IMAGE() formulas render WebP uploads reliably.
     */
    public function show(Request $request, SpreadsheetImageHelper $helper)
    {
        $path = (string) $request->query('path', '');
        $sig = (string) $request->query('sig', '');

        if (! $helper->isAllowedRelativePath($path) || ! $helper->verifySignature($path, $sig)) {
            abort(403, 'Invalid image signature or path.');
        }

        $jpeg = $helper->encodeJpegBytes($path, maxWidth: 600, quality: 85);
        if ($jpeg === null) {
            abort(404, 'Image not found.');
        }

        return response($jpeg, 200, [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'public, max-age=86400',
        ]);
    }
}
