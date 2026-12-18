<?php

namespace App\Services\Ai\Tools;

use App\Models\User;
use App\Services\Ai\Agent\AiToolInterface;
use App\Services\Ai\AppRouteCatalogService;

class AppNavigationTool implements AiToolInterface
{
    public function __construct(
        private AppRouteCatalogService $routeCatalog
    ) {}

    public function name(): string
    {
        return 'app_navigation';
    }

    public function description(): string
    {
        return 'Discover exact verified Vue application routes permitted for the current user (e.g. charges, production, shippings, warehouses, spare parts, invoices, workforce, settings) so navigation links and route_buttons always use real, RBAC-allowed paths.';
    }

    public function parametersSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'query' => [
                    'type' => 'string',
                    'description' => 'Optional search keyword or user intent (in EN, FR, or ES) to match relevant pages.',
                ],
                'limit' => [
                    'type' => 'integer',
                    'minimum' => 1,
                    'maximum' => 12,
                    'description' => 'Max routes to return (1..12, default 6).',
                ],
            ],
            'required' => [],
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
        $query = isset($arguments['query']) ? trim((string) $arguments['query']) : '';
        $limit = max(1, min(12, (int) ($arguments['limit'] ?? 6)));

        return [
            'valid' => true,
            'arguments' => [
                'query' => $query,
                'limit' => $limit,
            ],
            'errors' => [],
        ];
    }

    public function execute(User $user, array $validatedArguments, array $context = []): array
    {
        $query = trim((string) ($validatedArguments['query'] ?? ''));
        $limit = (int) ($validatedArguments['limit'] ?? 6);

        $allPermitted = $this->routeCatalog->getRoutesForUser($user);

        if ($query !== '') {
            $matched = $this->routeCatalog->suggestRoutesForIntent($user, $query, $limit);

            // Supplement with substring search over permitted routes if intent scoring returned fewer than limit
            if (count($matched) < $limit) {
                $needle = mb_strtolower($query, 'UTF-8');
                $seenNames = array_flip(array_column($matched, 'name'));
                foreach ($allPermitted as $route) {
                    if (isset($seenNames[$route['name']]) || !empty($route['params'])) {
                        continue;
                    }
                    $haystack = mb_strtolower(implode(' ', [
                        (string) ($route['name'] ?? ''),
                        (string) ($route['path'] ?? ''),
                        (string) ($route['title'] ?? ''),
                        (string) ($route['module'] ?? ''),
                        (string) ($route['section'] ?? ''),
                    ]), 'UTF-8');
                    if (str_contains($haystack, $needle)) {
                        $matched[] = $route;
                        $seenNames[$route['name']] = true;
                        if (count($matched) >= $limit) {
                            break;
                        }
                    }
                }
            }
        } else {
            $nonParam = array_values(array_filter($allPermitted, fn (array $r) => empty($r['params'])));
            $matched = array_slice(!empty($nonParam) ? $nonParam : $allPermitted, 0, $limit);
        }

        $routes = array_map(static fn (array $r): array => [
            'name' => (string) ($r['name'] ?? ''),
            'path' => (string) ($r['path'] ?? ''),
            'title' => (string) ($r['title'] ?? ''),
            'module' => (string) ($r['module'] ?? ''),
            'icon' => (string) ($r['icon'] ?? 'mdi-open-in-new'),
            'color' => (string) ($r['color'] ?? '#42A5F5'),
        ], array_slice($matched, 0, $limit));

        return [
            'ok' => true,
            'tool_kind' => 'app_navigation',
            'query' => $query !== '' ? $query : null,
            'routes' => $routes,
            'row_count' => count($routes),
            'total_permitted_routes' => count($allPermitted),
            'truncated' => count($allPermitted) > count($routes),
        ];
    }
}
