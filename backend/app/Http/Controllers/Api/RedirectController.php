<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Redirect;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RedirectController extends Controller
{
    /**
     * Resolve a frontend path to an active redirect.
     *
     * GET /api/redirects/resolve?path=/connect
     */
    public function resolve(Request $request): JsonResponse
    {
        $request->validate([
            'path' => ['required', 'string', 'max:255'],
        ]);

        $redirect = Redirect::query()
            ->where('source_path', Redirect::normalisePath($request->query('path')))
            ->where('is_active', true)
            ->first();

        if (! $redirect) {
            return response()->json(['message' => 'No redirect found.'], 404);
        }

        $redirect->recordHit();

        return response()->json([
            'destination_url' => $redirect->destination_url,
            'status_code' => $redirect->status_code,
        ]);
    }
}
