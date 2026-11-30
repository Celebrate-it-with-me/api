<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Services\Admin\Dashboard\PendingCounts;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** What waits for this person (the menu badges). Open to any staff member: every key is filtered by permission. */
class PendingController extends Controller
{
    public function __invoke(Request $request, PendingCounts $pending): JsonResponse
    {
        $f = $request->validate(['internal' => ['nullable', 'boolean']]);
        $result = $pending->build($request->user(), (bool) ($f['internal'] ?? false));

        return response()->json(['data' => (object) $result['data'], 'errors' => (object) $result['errors']]);
    }
}
