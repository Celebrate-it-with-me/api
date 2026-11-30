<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Services\Admin\Dashboard\GlobalSearch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SearchController extends Controller
{
    public function __invoke(Request $request, GlobalSearch $search): JsonResponse
    {
        $q = $request->validate(['q' => ['required', 'string', 'min:2', 'max:100']])['q'];

        return response()->json(['data' => (object) $search->run($request->user(), trim($q))]);
    }
}
