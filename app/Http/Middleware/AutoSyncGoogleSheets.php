<?php

namespace App\Http\Middleware;

use App\Services\GoogleSheetsSyncService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AutoSyncGoogleSheets
{
    private const MUTATING_METHODS = ['POST', 'PUT', 'PATCH', 'DELETE'];

    private const EXCLUDED_PATHS = [
        'api/admin/google-sheets/*',
        'api/admin/imei/lookup',
        'api/admin/profile/*',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (
            in_array($request->method(), self::MUTATING_METHODS, true)
            && $response->isSuccessful()
            && ! $request->is(self::EXCLUDED_PATHS)
        ) {
            app(GoogleSheetsSyncService::class)->dispatchAutoSyncIfEnabled();
        }

        return $response;
    }
}
