<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;
use Throwable;

class ShippingConflictException extends RuntimeException
{
    public readonly int $shippingId;
    public readonly ?string $expectedVersion;
    public readonly ?string $actualVersion;
    public int $status = 409;

    public function __construct(
        int $shippingId,
        ?string $expectedVersion,
        ?string $actualVersion,
        string $message = '',
        int $code = 409,
        ?Throwable $previous = null
    ) {
        $this->shippingId = $shippingId;
        $this->expectedVersion = $expectedVersion;
        $this->actualVersion = $actualVersion;

        if ($message === '') {
            $message = "Shipping #{$shippingId} was modified concurrently. Please refresh and try again.";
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
            'shipping_id' => $this->shippingId,
            'expected_version' => $this->expectedVersion,
            'actual_version' => $this->actualVersion,
        ];
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json($this->toArray(), $this->status);
    }
}
