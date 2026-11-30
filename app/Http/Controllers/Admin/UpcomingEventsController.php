<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Services\Admin\Dashboard\UpcomingEvents;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class UpcomingEventsController extends Controller
{
    public function __invoke(Request $request, UpcomingEvents $upcoming): JsonResponse
    {
        $f = $request->validate(['internal' => ['nullable', 'boolean']]);

        // Support does not see payments (D7): the payment_pending status is only computed for who manages purchases.
        return response()->json(['data' => $upcoming->build((bool) ($f['internal'] ?? false), $request->user()->can('admin.purchases.manage'))]);
    }
}
