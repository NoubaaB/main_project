<?php

namespace App\Services\Ai;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Throwable;

class AppRouteCatalogService
{
    /**
     * Route names excluded from user-facing AI navigation suggestions.
     *
     * @var array<int, string>
     */
    private const EXCLUDED_ROUTE_NAMES = [
        'error',
        'error404',
        'NotFound',
        'auth',
        'login',
        'command',
        'audit_logs',
    ];

    /**
     * Fallback permission gates matching NavigationDrawer.vue when routes.js has no inline beforeEnter guard.
     *
     * @var array<string, string>
     */
    private const DEFAULT_ROUTE_PERMISSIONS = [
        'main_dashboard' => 'dashboard.view',
        'jupiter_dashboard' => 'dashboard.view',
        'list_charge' => 'charges.view',
        'view_charge' => 'charges.view',
        'production_list' => 'production.view',
        'view_production' => 'production.view',
        'list_shipping' => 'shippings.view',
        'view_shipping' => 'shippings.view',
        'list_inventory' => 'inventory.view',
        'list_warehouse_transfer' => 'warehouse_transfers.view',
        'warehouses' => 'warehouses.view',
        'warehouses_company' => 'warehouses.view',
        'warehouses_client' => 'warehouses.view',
        'warehouses_packaging' => 'warehouses.view',
        'warehouses_wap_analytics' => 'warehouses.view',
        'storage_invoices' => 'warehouses.storage_invoices',
        'list_supplier_invoice' => 'supplier_invoices.view',
        'view_supplier_invoice' => 'supplier_invoices.view',
        'list_client_invoice' => 'client_invoices.view',
        'view_client_invoice' => 'client_invoices.view',
        'order_transfers_page' => 'order_transfers.view',
        'warehouse_management' => 'settings.warehouses',
        'fish_management' => 'settings.fish',
        'charge_management' => 'settings.charges',
        'shipping_management' => 'settings.shippings',
        'production_management' => 'settings.production',
        'detail_inventory_category_management' => 'settings.inventory_categories',
        'warehouse_transfer_category_management' => 'settings.transfer_categories',
        'guano_management' => 'settings.guano',
        'package_management' => 'settings.packages',
        'bank_name_management' => 'settings.banks',
        'company_settings' => 'settings.company',
        'fortnight_settings' => 'settings.fortnight',
        'chart_management' => 'settings.charts',
        'static_charge_management' => 'settings.static_charges',
        'client_management' => 'settings.manage',
        'supplier_management' => 'settings.manage',
        'spare_parts_management' => 'spare_parts.view',
    ];

    /**
     * Domain keyword synonyms per module/route for smart route button suggestion.
     *
     * @var array<string, array<int, string>>
     */
    private const MODULE_SYNONYMS = [
        'charges' => ['charge', 'charges', 'achats', 'achat', 'purchase', 'purchases', 'reception', 'frais', 'compras', 'gastos'],
        'production' => ['production', 'productions', 'traitement', 'transformation', 'fabrication', 'congelation', 'produccion'],
        'shippings' => ['shipping', 'shippings', 'vente', 'ventes', 'expedition', 'livraison', 'export', 'sale', 'sales', 'envios', 'ventas'],
        'warehouses' => ['warehouse', 'warehouses', 'entrepot', 'chambre', 'stock', 'sejour', 'storage', 'almacen', 'camara'],
        'inventory' => ['inventory', 'inventories', 'inventaire', 'inventario'],
        'warehouse_transfers' => ['transfer', 'transfers', 'transfert', 'transferts', 'traslado'],
        'spare_parts' => [
            'spare part', 'spare parts', 'spare_part', 'spare_parts', 'piece', 'pieces', 'pièce', 'pièces',
            'rechange', 'magasin', 'magasinier', 'storekeeper', 'bon de sortie', 'stock out', 'stock_out',
            'stock in', 'stock_in', 'roulement', 'courroie', 'filtre', 'compresseur', 'maintenance',
            'machine', 'equipement', 'équipement', 'repuesto', 'repuestos', 'recambio', 'recambios',
            'mro', 'rupture',
        ],
        'billing_supplier' => ['supplier invoice', 'supplier_invoice', 'facture fournisseur', 'fournisseur', 'payment order', 'ordre de paiement', 'reglement fournisseur', 'settlement', 'factura proveedor'],
        'billing_client' => ['client invoice', 'client_invoice', 'facture client', 'client', 'reglement client', 'order transfer', 'ordre de virement', 'factura cliente'],
        'workforce' => ['workforce', 'worker', 'ouvrier', 'personnel', 'quinzaine', 'fortnight', 'pointage', 'absence', 'caporal', 'corporal', 'equipe', 'team', 'section', 'quincena'],
        'core_analytics' => ['dashboard', 'tableau de bord', 'analytics', 'kpi', 'home', 'accueil', 'jupiter', 'statistics'],
        'system_administration' => ['settings', 'parametres', 'ajustes', 'company', 'societe', 'tva', 'dakhla', 'users', 'roles', 'utilisateurs', 'fish', 'poisson', 'static charge', 'cost configuration'],
    ];

    /**
     * Request-scoped parsed catalog cache keyed by mtime signature.
     *
     * @var array<string, array<int, array<string, mixed>>>
     */
    private array $memoryCache = [];

    /**
     * Parse and return all active application routes dynamically from routes.js & routeMetadata.js, cached by mtime.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getAllRoutes(bool $forceRefresh = false): array
    {
        $routesPath = resource_path('js/router/routes.js');
        $metaPath = resource_path('js/utils/routeMetadata.js');

        $routesMtime = file_exists($routesPath) ? (int) filemtime($routesPath) : 0;
        $metaMtime = file_exists($metaPath) ? (int) filemtime($metaPath) : 0;
        $mtimeHash = md5("{$routesMtime}:{$metaMtime}");

        if (!$forceRefresh && isset($this->memoryCache[$mtimeHash])) {
            return $this->memoryCache[$mtimeHash];
        }

        $cacheKey = "ai:route_catalog:{$mtimeHash}";
        if (!$forceRefresh) {
            try {
                $cached = Cache::get($cacheKey);
                if (is_array($cached) && !empty($cached)) {
                    $this->memoryCache[$mtimeHash] = $cached;
                    return $cached;
                }
            } catch (Throwable) {
                // Continue directly when cache driver unavailable
            }
        }

        $metadataByName = $this->parseRouteMetadata($metaPath);
        $parsedRoutes = $this->parseRoutesJs($routesPath, $metadataByName);

        try {
            Cache::put($cacheKey, $parsedRoutes, now()->addHours(12));
        } catch (Throwable) {
            // Non-fatal
        }

        $this->memoryCache[$mtimeHash] = $parsedRoutes;

        return $parsedRoutes;
    }

    /**
     * Return all routes accessible to the given user based on role permissions.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getRoutesForUser(User $user, bool $forceRefresh = false): array
    {
        $routes = $this->getAllRoutes($forceRefresh);
        $allowed = [];

        foreach ($routes as $route) {
            $perm = $route['permission'] ?? null;
            if ($perm !== null && $perm !== '' && !$user->hasPermission($perm)) {
                continue;
            }
            $allowed[] = $route;
        }

        return $allowed;
    }

    /**
     * Find a route entry by Vue route name.
     *
     * @return array<string, mixed>|null
     */
    public function findRouteByName(string $name): ?array
    {
        $clean = trim($name);
        if ($clean === '') {
            return null;
        }

        foreach ($this->getAllRoutes() as $route) {
            if (($route['name'] ?? '') === $clean) {
                return $route;
            }
        }

        return null;
    }

    /**
     * Find a route entry matching a static or parameterized path (e.g. /charges/view_charge/42).
     *
     * @return array<string, mixed>|null
     */
    public function findRouteByPath(string $rawPath): ?array
    {
        $path = $this->stripQueryAndHash($rawPath);
        if ($path === '') {
            return null;
        }

        $routes = $this->getAllRoutes();

        // Exact static path match first
        foreach ($routes as $route) {
            if (($route['path'] ?? '') === $path) {
                return $route;
            }
        }

        // Parameterized path match (e.g. /charges/edit_charge/:id)
        foreach ($routes as $route) {
            $patternPath = (string) ($route['path'] ?? '');
            if (!str_contains($patternPath, ':')) {
                continue;
            }
            $regex = preg_replace('/:[a-zA-Z0-9_]+/', '[^/]+', preg_quote($patternPath, '#'));
            // preg_quote escapes ':' on some PHP versions? No, ':' is not escaped, so substitute safely:
            $segments = array_map(
                fn (string $seg) => str_starts_with($seg, ':') ? '[^/]+' : preg_quote($seg, '#'),
                explode('/', trim($patternPath, '/'))
            );
            $regex = '#^/' . implode('/', $segments) . '$#';
            if (preg_match($regex, $path)) {
                return $route;
            }
        }

        return null;
    }

    /**
     * Check whether a route path is valid and permitted for the user.
     */
    public function isRoutePermittedForUser(?User $user, string $rawPath): bool
    {
        $route = $this->findRouteByPath($rawPath);
        if (!$route) {
            return false;
        }
        if ($user === null) {
            return true;
        }
        $perm = $route['permission'] ?? null;

        return $perm === null || $perm === '' || $user->hasPermission($perm);
    }

    /**
     * Suggest relevant clickable navigation routes matching a user's prompt or topic.
     *
     * @return array<int, array<string, mixed>>
     */
    public function suggestRoutesForIntent(User $user, string $prompt, int $limit = 4): array
    {
        $permitted = $this->getRoutesForUser($user);
        $needle = mb_strtolower(trim($prompt), 'UTF-8');
        if ($needle === '' || empty($permitted)) {
            return [];
        }

        $scored = [];
        foreach ($permitted as $route) {
            // Skip parameterized detail/edit pages unless user mentions an ID/edit/view specific item
            if (!empty($route['params'])) {
                continue;
            }

            $score = 0;
            $modKey = (string) ($route['module'] ?? '');
            $nameLower = strtolower((string) ($route['name'] ?? ''));
            $titleLower = mb_strtolower((string) ($route['title'] ?? ''), 'UTF-8');
            $pathLower = strtolower((string) ($route['path'] ?? ''));

            if ($titleLower !== '' && str_contains($needle, $titleLower)) {
                $score += 10;
            }
            if ($nameLower !== '' && str_contains($needle, str_replace('_', ' ', $nameLower))) {
                $score += 8;
            }
            if ($pathLower !== '/' && str_contains($needle, trim($pathLower, '/'))) {
                $score += 6;
            }

            foreach (self::MODULE_SYNONYMS[$modKey] ?? [] as $kw) {
                if (str_contains($needle, $kw)) {
                    $score += 4;
                }
            }

            // Favor primary list/create/dashboard routes over settings when scores tie
            if ($score > 0) {
                if (str_contains($nameLower, 'list') || str_contains($nameLower, 'dashboard') || in_array($nameLower, ['warehouses', 'spare_parts_management'], true)) {
                    $score += 2;
                }
                if (str_contains($needle, 'add') || str_contains($needle, 'create') || str_contains($needle, 'ajouter') || str_contains($needle, 'nouveau') || str_contains($needle, 'crear')) {
                    if (str_contains($nameLower, 'add')) {
                        $score += 5;
                    }
                }
                $scored[] = ['score' => $score, 'route' => $route];
            }
        }

        usort($scored, fn (array $a, array $b) => $b['score'] <=> $a['score']);

        return array_slice(array_column($scored, 'route'), 0, max(1, $limit));
    }

    /**
     * Build a compact prompt catalog listing exact route paths permitted for the user.
     */
    public function buildRouteCatalogPrompt(User $user): string
    {
        $routes = $this->getRoutesForUser($user);
        if (empty($routes)) {
            return '=== NAVIGATION ROUTES ===\n(No routes permitted)';
        }

        $lines = ['=== EXACT APPLICATION ROUTES (use ONLY these verified paths for route_buttons) ==='];
        foreach ($routes as $r) {
            $metaParts = ["title=\"{$r['title']}\""];
            if (!empty($r['module'])) {
                $metaParts[] = "module={$r['module']}";
            }
            if (!empty($r['params'])) {
                $metaParts[] = 'params=' . implode(',', $r['params']);
            }
            if (!empty($r['query'])) {
                $metaParts[] = 'query=' . json_encode($r['query']);
            }
            $lines[] = "- {$r['name']} => {$r['path']} (" . implode(', ', $metaParts) . ')';
        }

        return implode("\n", $lines);
    }

    /**
     * Parse MODULE_DEFINITIONS from resources/js/utils/routeMetadata.js.
     *
     * @return array<string, array<string, mixed>>
     */
    private function parseRouteMetadata(string $metaPath): array
    {
        if (!file_exists($metaPath)) {
            return [];
        }

        $content = (string) file_get_contents($metaPath);
        $startPos = strpos($content, 'export const MODULE_DEFINITIONS');
        if ($startPos === false) {
            return [];
        }

        $bracketPos = strpos($content, '[', $startPos);
        if ($bracketPos === false) {
            return [];
        }

        $arrayLiteral = $this->extractBalancedSegment($content, $bracketPos, '[', ']');
        if ($arrayLiteral === null) {
            return [];
        }

        $modules = $this->parseJsObjectsList($arrayLiteral);
        $byRouteName = [];

        foreach ($modules as $mod) {
            $modKey = $this->extractJsStringProp($mod, 'key') ?? '';
            $fallbackSection = $this->extractJsStringProp($mod, 'fallbackSection') ?? $modKey;
            $modColor = $this->extractJsStringProp($mod, 'color') ?? '#1E88E5';
            $modIcon = $this->extractJsStringProp($mod, 'icon') ?? 'mdi-file-document-outline';

            $routesKeyPos = strpos($mod, 'routes:');
            if ($routesKeyPos === false) {
                continue;
            }
            $routesBracket = strpos($mod, '[', $routesKeyPos);
            if ($routesBracket === false) {
                continue;
            }
            $routesArrayLiteral = $this->extractBalancedSegment($mod, $routesBracket, '[', ']');
            if ($routesArrayLiteral === null) {
                continue;
            }

            foreach ($this->parseJsObjectsList($routesArrayLiteral) as $routeObj) {
                $rName = $this->extractJsStringProp($routeObj, 'name');
                if (!$rName) {
                    continue;
                }
                $byRouteName[$rName] = [
                    'module' => $modKey,
                    'section' => $fallbackSection,
                    'color' => $modColor,
                    'title' => $this->extractJsStringProp($routeObj, 'fallbackTitle') ?? $this->humanizeName($rName),
                    'icon' => $this->extractJsStringProp($routeObj, 'icon') ?? $modIcon,
                ];
            }
        }

        return $byRouteName;
    }

    /**
     * Parse route tree from resources/js/router/routes.js recursively.
     *
     * @param array<string, array<string, mixed>> $metadataByName
     * @return array<int, array<string, mixed>>
     */
    private function parseRoutesJs(string $routesPath, array $metadataByName): array
    {
        if (!file_exists($routesPath)) {
            return [];
        }

        $content = (string) file_get_contents($routesPath);
        $startPos = strpos($content, 'const routes');
        if ($startPos === false) {
            return [];
        }

        $bracketPos = strpos($content, '[', $startPos);
        if ($bracketPos === false) {
            return [];
        }

        $arrayLiteral = $this->extractBalancedSegment($content, $bracketPos, '[', ']');
        if ($arrayLiteral === null) {
            return [];
        }

        $collected = [];
        $this->walkRouteArray($arrayLiteral, '', $metadataByName, $collected);

        // Deduplicate by name, keeping the first canonical entry
        $unique = [];
        foreach ($collected as $item) {
            $name = $item['name'];
            if (!isset($unique[$name])) {
                $unique[$name] = $item;
            }
        }

        return array_values($unique);
    }

    private function walkRouteArray(string $arrayLiteral, string $parentPath, array $metadataByName, array &$collected): void
    {
        foreach ($this->parseJsObjectsList($arrayLiteral) as $objSrc) {
            $rawPath = $this->extractJsStringProp($objSrc, 'path');
            $name = $this->extractJsStringProp($objSrc, 'name');
            $hasComponent = (bool) preg_match('/\bcomponent\s*:/', $objSrc);
            $hasRedirect = (bool) preg_match('/\bredirect\s*:/', $objSrc);
            $childrenLiteral = $this->extractChildrenArray($objSrc);

            $resolvedPath = $this->joinRoutePaths($parentPath, $rawPath ?? '');

            if ($name !== null && $name !== '' && !in_array($name, self::EXCLUDED_ROUTE_NAMES, true)) {
                if ($hasComponent || !$hasRedirect) {
                    $meta = $metadataByName[$name] ?? null;
                    $params = [];
                    if (preg_match_all('/:([a-zA-Z0-9_]+)/', $resolvedPath, $pm)) {
                        $params = array_values(array_unique($pm[1]));
                    }

                    $permission = $this->extractPermissionFromRouteObj($objSrc, $name);
                    $query = $this->extractQueryHints($objSrc, $name);
                    $module = $meta['module'] ?? $this->inferModuleFromPath($resolvedPath);

                    $collected[] = [
                        'name' => $name,
                        'path' => $resolvedPath,
                        'title' => $meta['title'] ?? $this->humanizeName($name),
                        'params' => $params,
                        'query' => $query,
                        'module' => $module,
                        'section' => $meta['section'] ?? $this->humanizeName($module),
                        'permission' => $permission,
                        'icon' => $meta['icon'] ?? 'mdi-open-in-new',
                        'color' => $meta['color'] ?? $this->colorForModule($module),
                    ];
                }
            }

            if ($childrenLiteral !== null) {
                $this->walkRouteArray($childrenLiteral, $resolvedPath, $metadataByName, $collected);
            }
        }
    }

    private function extractChildrenArray(string $objSrc): ?string
    {
        // Only match top-level `children:` inside this route object (at brace depth 1)
        $len = strlen($objSrc);
        $depth = 0;
        $inQuote = null;
        $escaped = false;

        for ($i = 0; $i < $len; $i++) {
            $ch = $objSrc[$i];
            if ($escaped) {
                $escaped = false;
                continue;
            }
            if ($ch === '\\' && $inQuote !== null) {
                $escaped = true;
                continue;
            }
            if ($inQuote !== null) {
                if ($ch === $inQuote) {
                    $inQuote = null;
                }
                continue;
            }
            if ($ch === '"' || $ch === "'" || $ch === '`') {
                $inQuote = $ch;
                continue;
            }
            if ($ch === '{' || $ch === '[') {
                $depth++;
            } elseif ($ch === '}' || $ch === ']') {
                $depth--;
            } elseif ($depth === 1 && substr($objSrc, $i, 8) === 'children') {
                if (preg_match('/\Gchildren\s*:\s*\[/', $objSrc, $m, 0, $i)) {
                    $bracketPos = $i + strlen($m[0]) - 1;
                    return $this->extractBalancedSegment($objSrc, $bracketPos, '[', ']');
                }
            }
        }

        return null;
    }

    private function extractPermissionFromRouteObj(string $objSrc, string $routeName): ?string
    {
        // Strip children block so child beforeEnter guards don't bleed onto parent
        $headSrc = preg_replace('/\bchildren\s*:\s*\[[\s\S]*$/', '', $objSrc) ?? $objSrc;

        if (preg_match('/hasPermission\s*\(\s*[\'"]([^\'"]+)[\'"]\s*\)/', $headSrc, $m)) {
            return $m[1];
        }
        if (preg_match('/\.isAdmin\b/', $headSrc)) {
            return 'users.manage';
        }

        return self::DEFAULT_ROUTE_PERMISSIONS[$routeName] ?? null;
    }

    /**
     * @return array<string, string>
     */
    private function extractQueryHints(string $objSrc, string $routeName): array
    {
        $headSrc = preg_replace('/\bchildren\s*:\s*\[[\s\S]*$/', '', $objSrc) ?? $objSrc;
        $query = [];

        if (preg_match('/to\.query\.tab\s*!==\s*[\'"]([^\'"]+)[\'"]/', $headSrc, $m)) {
            $query['tab'] = $m[1];
        } elseif ($routeName === 'supplier_payment_orders') {
            $query['tab'] = 'payment_orders';
        }

        return $query;
    }

    private function extractJsStringProp(string $objSrc, string $prop): ?string
    {
        // Search only outside nested children arrays
        $headSrc = preg_replace('/\bchildren\s*:\s*\[[\s\S]*$/', '', $objSrc) ?? $objSrc;
        $pattern = '/(?:^|[,{\s])' . preg_quote($prop, '/') . '\s*:\s*(?:\'([^\']*)\'|"([^"]*)")/m';
        if (preg_match($pattern, $headSrc, $m)) {
            return $m[1] !== '' ? $m[1] : ($m[2] ?? '');
        }

        return null;
    }

    /**
     * Split a JS array literal `[ {...}, {...} ]` into top-level object strings.
     *
     * @return array<int, string>
     */
    private function parseJsObjectsList(string $arrayLiteral): array
    {
        $objects = [];
        $len = strlen($arrayLiteral);
        $inQuote = null;
        $escaped = false;
        $inLineComment = false;
        $inBlockComment = false;
        $braceDepth = 0;
        $objStart = null;

        for ($i = 0; $i < $len; $i++) {
            $ch = $arrayLiteral[$i];
            $next = $i + 1 < $len ? $arrayLiteral[$i + 1] : '';

            if ($inLineComment) {
                if ($ch === "\n") {
                    $inLineComment = false;
                }
                continue;
            }
            if ($inBlockComment) {
                if ($ch === '*' && $next === '/') {
                    $inBlockComment = false;
                    $i++;
                }
                continue;
            }
            if ($escaped) {
                $escaped = false;
                continue;
            }
            if ($inQuote !== null) {
                if ($ch === '\\') {
                    $escaped = true;
                } elseif ($ch === $inQuote) {
                    $inQuote = null;
                }
                continue;
            }

            if ($ch === '/' && $next === '/') {
                $inLineComment = true;
                $i++;
                continue;
            }
            if ($ch === '/' && $next === '*') {
                $inBlockComment = true;
                $i++;
                continue;
            }
            if ($ch === '"' || $ch === "'" || $ch === '`') {
                $inQuote = $ch;
                continue;
            }

            if ($ch === '{') {
                if ($braceDepth === 0) {
                    $objStart = $i;
                }
                $braceDepth++;
            } elseif ($ch === '}') {
                $braceDepth--;
                if ($braceDepth === 0 && $objStart !== null) {
                    $objects[] = substr($arrayLiteral, $objStart, $i - $objStart + 1);
                    $objStart = null;
                }
            }
        }

        return $objects;
    }

    private function extractBalancedSegment(string $src, int $startPos, string $openChar, string $closeChar): ?string
    {
        $len = strlen($src);
        if ($startPos < 0 || $startPos >= $len || $src[$startPos] !== $openChar) {
            return null;
        }

        $depth = 0;
        $inQuote = null;
        $escaped = false;
        $inLineComment = false;
        $inBlockComment = false;

        for ($i = $startPos; $i < $len; $i++) {
            $ch = $src[$i];
            $next = $i + 1 < $len ? $src[$i + 1] : '';

            if ($inLineComment) {
                if ($ch === "\n") {
                    $inLineComment = false;
                }
                continue;
            }
            if ($inBlockComment) {
                if ($ch === '*' && $next === '/') {
                    $inBlockComment = false;
                    $i++;
                }
                continue;
            }
            if ($escaped) {
                $escaped = false;
                continue;
            }
            if ($inQuote !== null) {
                if ($ch === '\\') {
                    $escaped = true;
                } elseif ($ch === $inQuote) {
                    $inQuote = null;
                }
                continue;
            }

            if ($ch === '/' && $next === '/') {
                $inLineComment = true;
                $i++;
                continue;
            }
            if ($ch === '/' && $next === '*') {
                $inBlockComment = true;
                $i++;
                continue;
            }
            if ($ch === '"' || $ch === "'" || $ch === '`') {
                $inQuote = $ch;
                continue;
            }

            if ($ch === $openChar) {
                $depth++;
            } elseif ($ch === $closeChar) {
                $depth--;
                if ($depth === 0) {
                    return substr($src, $startPos, $i - $startPos + 1);
                }
            }
        }

        return null;
    }

    private function joinRoutePaths(string $parent, string $child): string
    {
        $cleanChild = trim($child);
        if ($cleanChild === '') {
            return $parent !== '' ? $parent : '/';
        }
        if (str_starts_with($cleanChild, '/')) {
            return '/' . ltrim((string) preg_replace('#/+#', '/', $cleanChild), '/');
        }

        $joined = rtrim($parent, '/') . '/' . ltrim($cleanChild, '/');
        $normalized = (string) preg_replace('#/+#', '/', $joined);

        return $normalized === '' ? '/' : $normalized;
    }

    private function stripQueryAndHash(string $rawPath): string
    {
        $clean = trim($rawPath);
        if ($clean === '') {
            return '';
        }
        $qPos = strpos($clean, '?');
        if ($qPos !== false) {
            $clean = substr($clean, 0, $qPos);
        }
        $hPos = strpos($clean, '#');
        if ($hPos !== false) {
            $clean = substr($clean, 0, $hPos);
        }
        if (!str_starts_with($clean, '/')) {
            $clean = '/' . $clean;
        }
        if (strlen($clean) > 1) {
            $clean = rtrim($clean, '/');
        }

        return $clean;
    }

    private function inferModuleFromPath(string $path): string
    {
        return match (true) {
            str_starts_with($path, '/charges') => 'charges',
            str_starts_with($path, '/production') => 'production',
            str_starts_with($path, '/shippings') => 'shippings',
            str_starts_with($path, '/warehouse-transfers') => 'warehouse_transfers',
            str_starts_with($path, '/warehouses'), str_starts_with($path, '/storage-invoices') => 'warehouses',
            str_starts_with($path, '/inventory') => 'inventory',
            str_starts_with($path, '/spare-parts') => 'spare_parts',
            str_starts_with($path, '/supplier_invoice') => 'billing_supplier',
            str_starts_with($path, '/client_invoice'), str_starts_with($path, '/order-transfers') => 'billing_client',
            str_starts_with($path, '/workforce') => 'workforce',
            str_starts_with($path, '/parameters'), str_starts_with($path, '/admin') => 'system_administration',
            default => 'core_analytics',
        };
    }

    private function colorForModule(string $module): string
    {
        return match ($module) {
            'charges' => '#42A5F5',
            'production' => '#00897B',
            'shippings' => '#4643a0',
            'warehouses' => '#a21ee5',
            'inventory' => '#6D4C41',
            'warehouse_transfers' => '#F9A825',
            'spare_parts' => '#2563EB',
            'billing_supplier' => '#E65100',
            'billing_client' => '#00838F',
            'workforce' => '#1565C0',
            'system_administration' => '#546E7A',
            default => '#1E88E5',
        };
    }

    private function humanizeName(string $name): string
    {
        return ucwords(str_replace(['_', '-'], ' ', $name));
    }
}
