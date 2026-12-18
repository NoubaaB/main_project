<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;
use Throwable;

class InsufficientSparePartStockException extends RuntimeException
{
    public readonly float $availableStock;
    public readonly float $requestedQuantity;
    public readonly string $reference;
    public readonly string $name;
    public readonly string $unit;

    public function __construct(
        float $availableStock,
        float $requestedQuantity,
        string $reference = '',
        string $name = '',
        string $unit = 'pcs',
        string $message = '',
        int $code = 422,
        ?Throwable $previous = null
    ) {
        $this->availableStock = $availableStock;
        $this->requestedQuantity = $requestedQuantity;
        $this->reference = $reference;
        $this->name = $name;
        $this->unit = $unit !== '' ? $unit : 'pcs';

        if ($message === '') {
            $label = $reference !== '' && $name !== ''
                ? "{$reference} ({$name})"
                : ($reference !== '' ? $reference : ($name !== '' ? $name : 'spare part'));
            $message = "Insufficient stock for {$label}: available {$this->availableStock} {$this->unit}, requested {$this->requestedQuantity} {$this->unit}.";
        }

        parent::__construct($message, $code, $previous);
    }

    public function getStatusCode(): int
    {
        return 422;
    }

    public function toArray(): array
    {
        return [
            'message' => $this->getMessage(),
            'errors' => [
                'quantity' => ["Insufficient stock: only {$this->availableStock} {$this->unit} available."],
            ],
            'available_stock' => $this->availableStock,
            'requested_quantity' => $this->requestedQuantity,
        ];
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json($this->toArray(), 422);
    }
}
