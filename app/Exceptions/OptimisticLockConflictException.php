<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;
use Throwable;

class OptimisticLockConflictException extends RuntimeException
{
    public readonly int $lotId;
    public readonly ?int $expectedVersion;
    public readonly ?int $actualVersion;
    public int $status = 409;

    public function __construct(
        int $lotId,
        ?int $expectedVersion = null,
        ?int $actualVersion = null,
        string $message = '',
        int $code = 409,
        ?Throwable $previous = null
    ) {
        $this->lotId = $lotId;
        $this->expectedVersion = $expectedVersion;
        $this->actualVersion = $actualVersion;

        if ($message === '') {
            $message = "Stock lot #{$lotId} was modified concurrently. Please refresh and try again.";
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
            'code' => 'optimistic_lock_conflict',
            'lot_id' => $this->lotId,
            'expected_lock_version' => $this->expectedVersion,
            'actual_lock_version' => $this->actualVersion,
        ];
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json($this->toArray(), $this->status);
    }
}
