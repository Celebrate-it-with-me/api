<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;

/**
 * A rejection of the Seating 1.5 board endpoints. Unlike SeatingException it carries its HTTP status (409 for a rule of
 * the board, 422 for a missing piece) and, for a version conflict, the board as it is now so the app can recover.
 */
class SeatingBoardException extends SeatingException
{
    public function __construct(string $errorCode, string $message, array $context = [], public readonly int $status = 409, public readonly ?array $board = null)
    {
        parent::__construct($errorCode, $message, $context);
    }

    public static function conflict(string $code, array $replace = [], array $context = [], int $status = 409, ?array $board = null): self
    {
        return new self($code, (string) __("seating.board.$code", $replace), $context, $status, $board);
    }

    /** The JSON the app reads: `code`, a localized `message`, the `context` and, on a version conflict, the current board. */
    public function toResponse(bool $canEdit): JsonResponse
    {
        $body = ['success' => false, 'code' => $this->errorCode, 'message' => $this->getMessage()];
        if ($this->context !== []) {
            $body['context'] = $this->context;
        }
        if ($this->errorCode === 'version_required') {
            $body['errors'] = ['version' => ['required']];
        }
        if ($this->board !== null) {
            $body['data'] = $this->board;
            $body['meta'] = ['can_edit' => $canEdit];
        }

        return response()->json($body, $this->status);
    }
}
