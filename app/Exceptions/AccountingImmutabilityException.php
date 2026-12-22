<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * Thrown whenever code, API, or UI attempts to mutate or delete
 * an immutable accounting entry (Safeguard #5 — CNC Opinion No. 24).
 */
class AccountingImmutabilityException extends RuntimeException
{
    public function __construct(
        string $message = "Les écritures comptables validées sont immuables et ne peuvent être ni modifiées ni supprimées. Utilisez une écriture d'extourne (OD).",
        public readonly int $statusCode = 409,
    ) {
        parent::__construct($message);
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json([
            'ok' => false,
            'error' => 'accounting_entry_immutable',
            'message' => $this->getMessage(),
        ], $this->statusCode);
    }
}
