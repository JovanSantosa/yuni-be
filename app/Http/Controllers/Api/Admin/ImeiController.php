<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Services\ImeiLookupService;
use Illuminate\Http\Request;

class ImeiController extends Controller
{
    public function lookup(Request $request, ImeiLookupService $imeiLookup)
    {
        $data = $request->validate([
            'imei' => ['required', 'string', 'max:30'],
            'use_external_api' => ['boolean'],
        ]);

        $result = $imeiLookup->lookup(
            $data['imei'],
            (bool) ($data['use_external_api'] ?? false)
        );

        return response()->json(['data' => $result]);
    }
}
