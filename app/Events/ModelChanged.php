<?php

namespace App\Events;

use App\Support\BroadcastPayloadHelper;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PresenceChannel;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class ModelChanged implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    /**
     * Strictly user-scoped AI metadata models that must NOT fall back to `private-model-changes`
     * when targeted user channels are supplied in `$extraChannels`.
     *
     * @var array<int, string>
     */
    private const USER_SCOPED_META_MODELS = [
        'AiMutationProposal',
        'AiDataEntryBatch',
        'AiTrigger',
        'AiTriggerAlert',
        'AiProactiveAlert',
        'AiProactiveAlertState',
        'AiProactiveReport',
        'AiBusinessRule',
        'AiBusinessKnowledgeNote',
        'ChargeReminder',
        'charge_reminder',
    ];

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
        $this->recordData = BroadcastPayloadHelper::compact($model, $recordData);
        $this->actorId = $actorId;
        $this->permissionKey = $permissionKey;
        $this->extraChannels = $extraChannels;
    }

    public function broadcastOn(): array
    {
        $channels = [];

        $moduleChannel = match ($this->model) {
            'Charge' => 'charges',
            'Production' => 'productions',
            'QualityControl' => 'quality-control',
            'Shipping' => 'shippings',
            'WarehouseBalance', 'WarehouseBalanceOperation', 'StorageInvoice' => 'warehouses',
            'SupplierInvoice', 'SupplierPayment', 'SupplierPaymentOrder', 'FiscalYearClosing' => 'supplier-invoices',
            'ClientInvoice', 'ClientPayment', 'ClientFiscalYearClosing' => 'client-invoices',
            'RapportANouveau' => 'accounting',
            'AccountingEntry', 'AccountingAccount', 'AccountingAccountMapping', 'AccountingFecSetting', 'AccountingFecExport' => 'accounting-fec',
            'SparePart', 'SparePartMovement', 'SparePartCategory' => 'spare-parts',
            'Workforce', 'FortnightActivity', 'WorkforceFortnightPayment', 'WorkforceMovement', 'Team', 'Corporal', 'Section' => 'workforce',
            'AiBusinessRule', 'AiBusinessKnowledgeNote' => 'ai-business-knowledge',
            default => null,
        };

        if ($moduleChannel !== null) {
            $channels[] = new PrivateChannel($moduleChannel);
        }

        if (!empty($this->recordData['warehouse_touched'])) {
            $channels[] = new PrivateChannel('warehouses');
        }

        foreach ($this->extraChannels as $extra) {
            if ($extra instanceof PrivateChannel || $extra instanceof PresenceChannel) {
                $channels[] = $extra;
            } elseif ($extra instanceof Channel) {
                $clean = preg_replace('/^private-/', '', trim($extra->name));
                if ($clean !== '') {
                    $channels[] = new PrivateChannel($clean);
                }
            } elseif (is_string($extra) && trim($extra) !== '') {
                $clean = preg_replace('/^private-/', '', trim($extra));
                if ($clean !== '') {
                    $channels[] = new PrivateChannel($clean);
                }
            }
        }

        $isUserScopedMeta = in_array($this->model, self::USER_SCOPED_META_MODELS, true);
        if ($moduleChannel === null && (!$isUserScopedMeta || empty($this->extraChannels) || empty($channels))) {
            $channels[] = new PrivateChannel('model-changes');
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
        $wireData = BroadcastPayloadHelper::fitsWireBudget($this->recordData)
            ? $this->recordData
            : BroadcastPayloadHelper::compact($this->model, $this->recordData);

        $envelope = [
            'model' => $this->model,
            'action' => $this->action,
            'record_id' => $this->recordId,
            'user_name' => $this->userName,
            'timestamp' => $this->timestamp,
            'record_data' => $wireData,
            'actor_id' => $this->actorId,
            'permission_key' => $this->permissionKey,
        ];

        // Account for Pusher HTTP request channels list overhead so 55+ peer channels + payload
        // never exceed Reverb's 10,000-byte max_request_size ceiling.
        $channelNames = array_map(static fn ($ch): string => (string) $ch->name, $this->broadcastOn());
        $channelsOverhead = strlen((string) json_encode($channelNames)) + 96;
        $totalWireEstimate = BroadcastPayloadHelper::wireEscapedBytes($envelope) + $channelsOverhead;

        if ($totalWireEstimate > 9400 && !empty($wireData)) {
            $envelopeBaseOverhead = BroadcastPayloadHelper::wireEscapedBytes(array_merge($envelope, ['record_data' => []])) + $channelsOverhead + 128;
            $escapedDataBudget = max(450, 9400 - $envelopeBaseOverhead);
            $rawDataBudget = max(400, (int) floor($escapedDataBudget * 0.85));
            $envelope['record_data'] = BroadcastPayloadHelper::compact($this->model, $wireData, $rawDataBudget, $escapedDataBudget);
        }

        return $envelope;
    }
}
