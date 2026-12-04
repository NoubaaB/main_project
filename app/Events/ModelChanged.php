<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class ModelChanged implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public string $model;
    public string $action;
    public int $recordId;
    public string $userName;
    public string $timestamp;
    public array $recordData;
    public ?int $actorId;
    public string $permissionKey;
    public array $extraChannels;

    public function __construct(
        string $model,
        string $action,
        int $recordId,
        string $userName,
        array $recordData = [],
        ?int $actorId = null,
        string $permissionKey = '',
        array $extraChannels = []
    ) {
        $this->model = $model;
        $this->action = $action;
        $this->recordId = $recordId;
        $this->userName = $userName;
        $this->timestamp = now()->toIso8601String();
        $this->recordData = $recordData;
        $this->actorId = $actorId;
        $this->permissionKey = $permissionKey;
        $this->extraChannels = $extraChannels;
    }

    public function broadcastOn(): array
    {
        $channels = [new Channel('model-changes')];

        $moduleChannel = match ($this->model) {
            'Charge' => 'charges',
            'Production' => 'productions',
            'Shipping' => 'shippings',
            'WarehouseBalance', 'WarehouseBalanceOperation', 'Warehouse', 'StorageInvoice' => 'warehouses',
            'RapportANouveau' => 'accounting',
            default => null,
        };

        if ($moduleChannel !== null) {
            $channels[] = new PrivateChannel($moduleChannel);
        }

        if (!empty($this->recordData['warehouse_touched'])) {
            $channels[] = new PrivateChannel('warehouses');
        }

        foreach ($this->extraChannels as $extra) {
            if ($extra instanceof Channel) {
                $channels[] = $extra;
            } elseif (is_string($extra) && trim($extra) !== '') {
                $clean = preg_replace('/^private-/', '', trim($extra));
                if ($clean !== '') {
                    $channels[] = new PrivateChannel($clean);
                }
            }
        }

        // Deduplicate channels by their wire name
        $unique = [];
        foreach ($channels as $ch) {
            $unique[$ch->name] = $ch;
        }

        return array_values($unique);
    }

    public function broadcastAs(): string
    {
        return 'model.changed';
    }

    public function broadcastWith(): array
    {
        return [
            'model' => $this->model,
            'action' => $this->action,
            'record_id' => $this->recordId,
            'user_name' => $this->userName,
            'timestamp' => $this->timestamp,
            'record_data' => $this->recordData,
            'actor_id' => $this->actorId,
            'permission_key' => $this->permissionKey,
        ];
    }
}
