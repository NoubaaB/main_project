<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;
use Throwable;

class ChargeConflictException extends RuntimeException
{
    public readonly int $chargeId;
    public readonly ?string $expectedVersion;
    public readonly ?string $actualVersion;
    public int $status = 409;

    public function __construct(
        int $chargeId,
        ?string $expectedVersion,
        ?string $actualVersion,
        string $message = '',
        int $code = 409,
        ?Throwable $previous = null
    ) {
        $this->chargeId = $chargeId;
        $this->expectedVersion = $expectedVersion;
        $this->actualVersion = $actualVersion;

        if ($message === '') {
            $message = "Charge #{$chargeId} was modified concurrently. Please refresh and try again.";
        }

        parent::__construct($message, $code, $previous);
    }

    public function getStatusCode(): int
    {
        return $this->status;
    }

    public function toArray(): array
    {
        return [
            'message' => $this->getMessage(),
            'code' => 'concurrency_conflict',
            'charge_id' => $this->chargeId,
            'expected_version' => $this->expectedVersion,
            'actual_version' => $this->actualVersion,
        ];
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json($this->toArray(), $this->status);
    }
}
