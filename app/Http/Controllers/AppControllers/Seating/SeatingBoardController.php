<?php

namespace App\Http\Controllers\AppControllers\Seating;

use App\Exceptions\SeatingBoardException;
use App\Http\Controllers\Controller;
use App\Http\Requests\app\Seating\AssignBoardRequest;
use App\Http\Requests\app\Seating\ReuniteBoardRequest;
use App\Http\Requests\app\Seating\UnassignBoardRequest;
use App\Http\Services\AppServices\Seating\SeatingBoard;
use App\Http\Services\AppServices\Seating\SeatingMutations;
use App\Models\Events;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The Seating 1.5 board (docs/plans/seating-v15-contract.md): one read and the all-or-nothing writes. Reads need
 * `view_event`, writes `edit_event`; the route group and each request enforce it. Every answer carries the whole board
 * with its new `version`, so the app never has to ask again.
 */
class SeatingBoardController extends Controller
{
    public function __construct(private SeatingBoard $board, private SeatingMutations $mutations) {}

    public function show(Request $request, Events $event): JsonResponse|Response
    {
        $canEdit = $this->canEdit($request, $event);
        $board = $this->board->build($event);

        // Read-only users get another tag: the same plan with `can_edit: false` is not the same answer.
        $etag = '"' . $board['version'] . ($canEdit ? '' : '-ro') . '"';
        $headers = ['ETag' => $etag, 'Cache-Control' => 'private, no-cache'];
        if (in_array($etag, array_map('trim', explode(',', (string) $request->header('If-None-Match'))), true)) {
            return response('', 304, $headers);
        }

        return response()->json(['success' => true, 'data' => $board, 'meta' => ['can_edit' => $canEdit]], 200, $headers);
    }

    public function assign(AssignBoardRequest $request, Events $event): JsonResponse
    {
        return $this->run($request, $event, function () use ($request, $event) {
            $result = $this->mutations->assign(
                $event, $request->user()->id, (int) $request->input('table_id'),
                $request->filled('party_id') ? (int) $request->input('party_id') : null,
                $request->filled('guest_ids') ? array_map('intval', $request->input('guest_ids')) : null,
                $request->version(),
            );

            return $this->ok($request, $event, __('seating.board.assigned', ['table' => $result['table']['name']]), $result);
        });
    }

    public function reunite(ReuniteBoardRequest $request, Events $event): JsonResponse
    {
        return $this->run($request, $event, function () use ($request, $event) {
            if ($request->version() === null) {
                throw SeatingBoardException::conflict('version_required', [], [], 422);
            }

            $result = $this->mutations->reunite(
                $event, $request->user()->id, (int) $request->input('party_id'),
                $request->filled('table_id') ? (int) $request->input('table_id') : null,
                $request->version(),
            );
            $message = $result['meta']['moved_guest_ids'] === []
                ? __('seating.board.reunited_nothing')
                : __('seating.board.reunited', ['table' => $result['table']['name']]);

            return $this->ok($request, $event, $message, $result);
        });
    }

    public function unassign(UnassignBoardRequest $request, Events $event): JsonResponse
    {
        return $this->run($request, $event, function () use ($request, $event) {
            if ($request->needsVersion() && $request->version() === null) {
                throw SeatingBoardException::conflict('version_required', [], [], 422);
            }

            $result = $this->mutations->unassign(
                $event,
                $request->filled('guest_ids') ? array_map('intval', $request->input('guest_ids')) : null,
                $request->filled('table_id') ? (int) $request->input('table_id') : null,
                $request->boolean('all'),
                $request->version(),
            );

            return $this->ok($request, $event, __('seating.board.unassigned'), $result);
        });
    }

    /** @param  callable(): JsonResponse  $action */
    private function run(Request $request, Events $event, callable $action): JsonResponse
    {
        try {
            return $action();
        } catch (SeatingBoardException $e) {
            return $e->toResponse($this->canEdit($request, $event));
        }
    }

    /** @param  array{board: array, meta: array<string, mixed>}  $result */
    private function ok(Request $request, Events $event, string $message, array $result): JsonResponse
    {
        return response()->json([
            'success' => true,
            'message' => $message,
            'data' => $result['board'],
            'meta' => ['can_edit' => $this->canEdit($request, $event)] + $result['meta'],
        ]);
    }

    private function canEdit(Request $request, Events $event): bool
    {
        $user = $request->user();

        return $user !== null && in_array('edit_event', $user->getEventPermissions($event), true);
    }
}
