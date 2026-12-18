<?php

namespace App\Services\Ai\Tools;

use App\Models\User;
use App\Services\Ai\Agent\AiToolInterface;
use App\Services\Ai\AiUiBlueprintService;

class RenderUiBlueprintTool implements AiToolInterface
{
    private const DECLARATIVE_TYPES = [
        'kpi_cards',
        'data_table',
        'apex_chart',
        'comparison_grid',
        'alert_banner',
        'route_buttons',
    ];

    private const ACCEPTED_TYPE_ALIASES = [
        'kpi_cards', 'kpis', 'kpi',
        'data_table', 'table',
        'apex_chart', 'chart', 'apexchart',
        'comparison_grid', 'comparison',
        'alert_banner', 'alert', 'banner',
        'route_buttons', 'buttons', 'routes', 'navigation',
    ];

    public function __construct(
        private AiUiBlueprintService $uiBlueprintService
    ) {}

    public function name(): string
    {
        return 'render_ui_blueprint';
    }

    public function description(): string
    {
        return 'Validate and emit declarative rich UI blocks (kpi_cards, data_table, apex_chart, comparison_grid, alert_banner, route_buttons) so the frontend renders interactive cards, charts, tables, and RBAC-verified navigation buttons via AiDynamicRenderer.vue.';
    }

    public function parametersSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'components' => [
                    'type' => 'array',
                    'minItems' => 1,
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'type' => [
                                'type' => 'string',
                                'enum' => self::DECLARATIVE_TYPES,
                                'description' => 'Declarative UI block type.',
                            ],
                            'title' => ['type' => 'string'],
                            'subtitle' => ['type' => 'string'],
                            'cards' => ['type' => 'array', 'items' => ['type' => 'object']],
                            'columns' => ['type' => 'array'],
                            'rows' => ['type' => 'array'],
                            'chart_type' => [
                                'type' => 'string',
                                'enum' => ['bar', 'line', 'area', 'pie', 'donut', 'radialBar', 'radar', 'heatmap', 'scatter'],
                            ],
                            'categories' => ['type' => 'array'],
                            'series' => ['type' => 'array'],
                            'unit' => ['type' => 'string'],
                            'left_label' => ['type' => 'string'],
                            'right_label' => ['type' => 'string'],
                            'variant' => ['type' => 'string', 'enum' => ['info', 'success', 'warning', 'error']],
                            'message' => ['type' => 'string'],
                            'buttons' => ['type' => 'array', 'items' => ['type' => 'object']],
                        ],
                        'required' => ['type'],
                    ],
                    'description' => 'Non-empty list of declarative UI blocks to validate and render.',
                ],
            ],
            'required' => ['components'],
        ];
    }

    public function requiredPermissions(): array
    {
        return ['ai_prompt.view'];
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function timeoutSeconds(): int
    {
        return 10;
    }

    public function validateArguments(array $arguments): array
    {
        $errors = [];
        $rawComponents = $arguments['components'] ?? null;

        if (!is_array($rawComponents) || empty($rawComponents)) {
            $errors[] = 'components must be a non-empty array of declarative UI blocks.';
            return ['valid' => false, 'arguments' => [], 'errors' => $errors];
        }

        // Support single associative component accidentally passed without outer array
        $items = isset($rawComponents['type']) ? [$rawComponents] : array_values($rawComponents);
        $cleanItems = [];

        foreach ($items as $idx => $item) {
            if (!is_array($item)) {
                $errors[] = "components[{$idx}] must be an object.";
                continue;
            }
            $type = strtolower(trim((string) ($item['type'] ?? '')));
            if (!in_array($type, self::ACCEPTED_TYPE_ALIASES, true)) {
                $errors[] = "components[{$idx}] has unsupported type '{$type}'. Allowed: " . implode(', ', self::DECLARATIVE_TYPES) . '.';
                continue;
            }
            $cleanItems[] = $this->stripUnsafeJsPayload($item);
        }

        if (empty($cleanItems) && empty($errors)) {
            $errors[] = 'No valid declarative UI components provided.';
        }

        return [
            'valid' => empty($errors),
            'arguments' => [
                'components' => $cleanItems,
            ],
            'errors' => $errors,
        ];
    }

    public function execute(User $user, array $validatedArguments, array $context = []): array
    {
        $components = $validatedArguments['components'] ?? [];
        $validatedUi = $this->uiBlueprintService->parseAndValidate($components, $user);

        // Keep strictly declarative types (exclude custom_vuetify if ever synthesized)
        $validatedUi = array_values(array_filter(
            $validatedUi,
            static fn (array $c) => in_array($c['type'] ?? '', self::DECLARATIVE_TYPES, true)
        ));

        if (empty($validatedUi)) {
            return [
                'ok' => false,
                'tool_kind' => 'ui_blueprint',
                'ui_components' => [],
                'ui_component_types' => [],
                'row_count' => 0,
                'error' => 'No valid or permitted UI components remained after validation.',
            ];
        }

        $types = array_values(array_unique(array_map(
            static fn (array $c) => (string) ($c['type'] ?? ''),
            $validatedUi
        )));

        return [
            'ok' => true,
            'tool_kind' => 'ui_blueprint',
            'ui_components' => $validatedUi,
            'ui_component_types' => $types,
            'row_count' => count($validatedUi),
            'truncated' => false,
        ];
    }

    /**
     * Defense-in-depth scrub of JS function bodies, event handlers, or javascript: URLs before blueprint normalization.
     *
     * @param array<mixed> $node
     * @return array<mixed>
     */
    private function stripUnsafeJsPayload(array $node): array
    {
        $clean = [];
        foreach ($node as $key => $value) {
            $kStr = (string) $key;
            $kLower = strtolower($kStr);

            if (
                $kLower === 'formatter'
                || $kLower === 'custom'
                || preg_match('/^(?:on[a-z_]|v-html|innerhtml|dangerously)/i', $kStr)
            ) {
                continue;
            }

            if (is_array($value)) {
                $clean[$key] = $this->stripUnsafeJsPayload($value);
            } elseif (is_string($value)) {
                if (
                    preg_match('/^\s*(?:function\s*\(|\(?[a-zA-Z0-9_,\s]*\)?\s*=>|javascript:)/i', $value)
                ) {
                    continue;
                }
                $clean[$key] = $value;
            } else {
                $clean[$key] = $value;
            }
        }

        return $clean;
    }
}
