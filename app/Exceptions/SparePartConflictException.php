<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;
use Throwable;

class SparePartConflictException extends RuntimeException
{
    public readonly int $sparePartId;
    public readonly ?string $expectedVersion;
    public readonly ?string $actualVersion;

    public function __construct(
        int $sparePartId,
        ?string $expectedVersion,
        ?string $actualVersion,
        string $message = '',
        int $code = 409,
        ?Throwable $previous = null
    ) {
        $this->sparePartId = $sparePartId;
        $this->expectedVersion = $expectedVersion;
        $this->actualVersion = $actualVersion;

        if ($message === '') {
            $message = "Spare part #{$sparePartId} was modified concurrently. Please refresh and try again.";
        }

        parent::__construct($message, $code, $previous);
    }

    public function getStatusCode(): int
    {
        return 409;
    }

    public function toArray(): array
    {
        return [
            'message' => $this->getMessage(),
            'code' => 'spare_part_version_conflict',
            'spare_part_id' => $this->sparePartId,
            'expected_version' => $this->expectedVersion,
            'actual_version' => $this->actualVersion,
        ];
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json($this->toArray(), 409);
    }
}
