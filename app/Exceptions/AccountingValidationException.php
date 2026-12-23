<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * Thrown whenever a deterministic accounting validation or FEC pre-export
 * completeness gate fails. Carries structured blockers rendered as HTTP 422 JSON.
 */
class AccountingValidationException extends RuntimeException
{
    /**
     * @param array<int, array<string, mixed>> $blockers
     */
    public function __construct(
        string $message,
        public readonly array $blockers = [],
        public readonly int $statusCode = 422,
    ) {
        parent::__construct($message);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function blockers(): array
    {
        return $this->blockers;
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json([
            'ok' => false,
            'message' => $this->getMessage(),
            'blockers' => $this->blockers,
        ], $this->statusCode);
    }
}
