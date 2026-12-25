<?php

namespace App\Services\Ai\Tools;

use App\Models\User;
use App\Services\Ai\Agent\AiToolInterface;
use App\Services\Ai\ErpSchemaInspector;
use App\Services\Ai\Export\AiTabularExportService;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use Throwable;

class QueryErpDatabaseTool implements AiToolInterface
{
    private const IDENTIFIER_REGEX = '/^[a-zA-Z_][a-zA-Z0-9_]*$/';
    private const ALIAS_REGEX = '/^[a-zA-Z_][a-zA-Z0-9_]{0,63}$/';

    private const ALLOWED_OPERATORS = [
        '=', '!=', '>', '>=', '<', '<=', 'like', 'in', 'not_in', 'between', 'is_null', 'is_not_null',
    ];

    private const ALLOWED_AGGREGATES = ['count', 'sum', 'avg', 'min', 'max'];

    private const ALLOWED_GRANULARITIES = ['day', 'month', 'year'];

    private const MAX_JOINS = 4;
    private const MAX_FILTERS = 15;
    private const MAX_IN_ITEMS = 100;
    private const MAX_LIKE_LENGTH = 200;
    private const MAX_SELECT_ITEMS = 25;
    private const MAX_AGGREGATES = 10;
    private const MAX_GROUP_BY = 6;
    private const MAX_ORDER_BY = 5;

    private AiTabularExportService $exportService;

    public function __construct(
        private ErpSchemaInspector $schemaInspector,
        ?AiTabularExportService $exportService = null
    ) {
        $this->exportService = $exportService ?? app(AiTabularExportService::class);
    }

    public function name(): string
    {
        return 'query_erp_database';
    }

    public function description(): string
    {
        return 'Inspect authorized ERP database schema (`mode: "describe_schema"`), run a strictly read-only RBAC-enforced structured query (`mode: "query"`, up to 100 rows), or generate a private downloadable Excel (.xlsx) and/or CSV (.csv) export file (`mode: "export"`, up to 25,000 rows) across accessible ERP modules (charges, production, quality control, shippings, warehouses, transfers, inventory, workforce/fortnight, invoices, order transfers, spare parts, settings). Never executes raw SQL strings.';
    }

    public function parametersSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'mode' => [
                    'type' => 'string',
                    'enum' => ['describe_schema', 'query', 'export'],
                    'description' => 'Operation mode: "describe_schema" to inspect authorized tables/columns/relations, "query" to run a bounded read-only query (<=100 rows), or "export" to generate downloadable Excel (.xlsx) and/or CSV (.csv) files up to 25,000 rows.',
                ],
                'tables' => [
                    'type' => 'array',
                    'items' => ['type' => 'string'],
                    'description' => 'Optional table filter when mode is "describe_schema".',
                ],
                'search' => [
                    'type' => 'string',
                    'description' => 'Optional keyword filter across table, model, or column names when mode is "describe_schema".',
                ],
                'table' => [
                    'type' => 'string',
                    'description' => 'Primary table name (required when mode is "query" or "export").',
                ],
                'select' => [
                    'type' => 'array',
                    'items' => [
                        'anyOf' => [
                            ['type' => 'string'],
                            [
                                'type' => 'object',
                                'properties' => [
                                    'column' => ['type' => 'string'],
                                    'alias' => ['type' => 'string'],
                                ],
                                'required' => ['column'],
                            ],
                        ],
                    ],
                    'description' => 'Columns to project (e.g. "charges.date", "suppliers.name as supplier_name", or {"column": "total_price", "alias": "amount"}).',
                ],
                'aggregates' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'fn' => ['type' => 'string', 'enum' => self::ALLOWED_AGGREGATES],
                            'column' => ['type' => 'string'],
                            'alias' => ['type' => 'string'],
                            'distinct' => ['type' => 'boolean'],
                        ],
                        'required' => ['fn'],
                    ],
                    'description' => 'Aggregate computations (count, sum, avg, min, max).',
                ],
                'joins' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'table' => ['type' => 'string'],
                            'first' => ['type' => 'string'],
                            'second' => ['type' => 'string'],
                            'type' => ['type' => 'string', 'enum' => ['inner', 'left']],
                        ],
                        'required' => ['table', 'first', 'second'],
                    ],
                    'description' => 'Optional table joins using authorized tables and explicit column pairs.',
                ],
                'filters' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'column' => ['type' => 'string'],
                            'operator' => ['type' => 'string', 'enum' => self::ALLOWED_OPERATORS],
                            'value' => [
                                'description' => 'Filter value (scalar for =/!=/</>/like, 2-element array for between, array for in/not_in, omitted for is_null/is_not_null).',
                            ],
                        ],
                        'required' => ['column', 'operator'],
                    ],
                    'description' => 'WHERE filter predicates.',
                ],
                'date_range' => [
                    'type' => 'object',
                    'properties' => [
                        'column' => ['type' => 'string'],
                        'start' => ['type' => 'string', 'description' => 'Start date (YYYY-MM-DD).'],
                        'end' => ['type' => 'string', 'description' => 'End date (YYYY-MM-DD).'],
                    ],
                    'required' => ['column'],
                ],
                'group_by' => [
                    'type' => 'array',
                    'items' => [
                        'anyOf' => [
                            ['type' => 'string'],
                            [
                                'type' => 'object',
                                'properties' => [
                                    'column' => ['type' => 'string'],
                                    'granularity' => ['type' => 'string', 'enum' => self::ALLOWED_GRANULARITIES],
                                    'alias' => ['type' => 'string'],
                                ],
                                'required' => ['column'],
                            ],
                        ],
                    ],
                    'description' => 'Grouping columns or date-bucket expressions (day, month, year).',
                ],
                'order_by' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'column' => ['type' => 'string'],
                            'alias' => ['type' => 'string'],
                            'direction' => ['type' => 'string', 'enum' => ['asc', 'desc']],
                        ],
                    ],
                    'description' => 'Sorting instructions using a valid column or output alias.',
                ],
                'limit' => [
                    'type' => 'integer',
                    'minimum' => 1,
                    'maximum' => 100,
                    'description' => 'Maximum rows to return in "query" mode (1..100, default 50).',
                ],
                'title' => [
                    'type' => 'string',
                    'description' => 'Human-readable title for the export card and Excel worksheet (used in "export" mode).',
                ],
                'filename_prefix' => [
                    'type' => 'string',
                    'description' => 'Short filename prefix without extension, e.g. "charges_2026_11" (used in "export" mode).',
                ],
                'formats' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'string',
                        'enum' => ['xlsx', 'csv'],
                    ],
                    'description' => 'Export file formats to generate in "export" mode (default: ["xlsx", "csv"]).',
                ],
                'max_rows' => [
                    'type' => 'integer',
                    'minimum' => 1,
                    'maximum' => 25000,
                    'description' => 'Maximum rows to export in "export" mode (1..25000, default 10000).',
                ],
            ],
            'required' => [],
        ];
    }

    public function requiredPermissions(): array
    {
        return [];
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function timeoutSeconds(): int
    {
        return 20;
    }

    public function validateArguments(array $arguments): array
    {
        $errors = [];
        $mode = strtolower(trim((string) ($arguments['mode'] ?? 'query')));
        if (!in_array($mode, ['describe_schema', 'query', 'export'], true)) {
            $errors[] = 'Invalid mode. Allowed values: describe_schema, query, export.';
            return ['valid' => false, 'arguments' => [], 'errors' => $errors];
        }

        if ($mode === 'describe_schema') {
            $tables = [];
            if (isset($arguments['tables'])) {
                if (!is_array($arguments['tables'])) {
                    $errors[] = 'tables must be an array of table names.';
                } else {
                    foreach ($arguments['tables'] as $t) {
                        $clean = $this->cleanIdentifier((string) $t);
                        if ($clean === '' || !preg_match(self::IDENTIFIER_REGEX, $clean)) {
                            $errors[] = 'Invalid table name in tables filter.';
                        } else {
                            $tables[] = $clean;
                        }
                    }
                }
            }

            $search = isset($arguments['search']) ? trim((string) $arguments['search']) : null;
            if ($search === '') {
                $search = null;
            }

            return [
                'valid' => empty($errors),
                'arguments' => [
                    'mode' => 'describe_schema',
                    'tables' => array_values(array_unique($tables)),
                    'search' => $search,
                ],
                'errors' => $errors,
            ];
        }

        // mode === 'query' || mode === 'export'
        $table = $this->cleanIdentifier((string) ($arguments['table'] ?? ''));
        if ($table === '' || !preg_match(self::IDENTIFIER_REGEX, $table)) {
            $errors[] = "A valid primary table name is required for {$mode} mode.";
        }

        $select = [];
        if (isset($arguments['select'])) {
            if (!is_array($arguments['select'])) {
                $errors[] = 'select must be an array.';
            } elseif (count($arguments['select']) > self::MAX_SELECT_ITEMS) {
                $errors[] = 'select cannot contain more than ' . self::MAX_SELECT_ITEMS . ' items.';
            } else {
                foreach ($arguments['select'] as $item) {
                    if (is_string($item)) {
                        $parsed = $this->parseSelectString($item);
                        if ($parsed === null) {
                            $errors[] = "Invalid select column '{$item}'.";
                        } else {
                            $select[] = $parsed;
                        }
                    } elseif (is_array($item)) {
                        $col = $this->cleanQualifiedColumn((string) ($item['column'] ?? ''));
                        $alias = isset($item['alias']) && trim((string) $item['alias']) !== ''
                            ? trim((string) $item['alias'], " \t\n\r\0\x0B`\"[]")
                            : null;
                        if ($col === null) {
                            $errors[] = 'Invalid select object column.';
                        } elseif ($alias !== null && !preg_match(self::ALIAS_REGEX, $alias)) {
                            $errors[] = "Invalid select alias '{$alias}'.";
                        } else {
                            $select[] = ['column' => $col, 'alias' => $alias];
                        }
                    } else {
                        $errors[] = 'Each select entry must be a string or {column, alias} object.';
                    }
                }
            }
        }

        $aggregates = [];
        if (isset($arguments['aggregates'])) {
            if (!is_array($arguments['aggregates'])) {
                $errors[] = 'aggregates must be an array.';
            } elseif (count($arguments['aggregates']) > self::MAX_AGGREGATES) {
                $errors[] = 'aggregates cannot contain more than ' . self::MAX_AGGREGATES . ' items.';
            } else {
                foreach ($arguments['aggregates'] as $agg) {
                    if (!is_array($agg)) {
                        $errors[] = 'Each aggregate entry must be an object.';
                        continue;
                    }
                    $fn = strtolower(trim((string) ($agg['fn'] ?? '')));
                    if (!in_array($fn, self::ALLOWED_AGGREGATES, true)) {
                        $errors[] = "Unsupported aggregate function '{$fn}'.";
                        continue;
                    }
                    $rawCol = trim((string) ($agg['column'] ?? ($fn === 'count' ? '*' : '')));
                    if ($rawCol === '*' && $fn === 'count') {
                        $col = '*';
                    } else {
                        $col = $this->cleanQualifiedColumn($rawCol);
                        if ($col === null) {
                            $errors[] = "Invalid column '{$rawCol}' for aggregate '{$fn}'.";
                            continue;
                        }
                    }
                    $alias = isset($agg['alias']) && trim((string) $agg['alias']) !== ''
                        ? trim((string) $agg['alias'])
                        : ($col === '*' ? "{$fn}_all" : "{$fn}_" . str_replace('.', '_', $col));
                    if (!preg_match(self::IDENTIFIER_REGEX, $alias)) {
                        $errors[] = "Invalid aggregate alias '{$alias}'.";
                        continue;
                    }
                    $aggregates[] = [
                        'fn' => $fn,
                        'column' => $col,
                        'alias' => $alias,
                        'distinct' => (bool) ($agg['distinct'] ?? false),
                    ];
                }
            }
        }

        $joins = [];
        if (isset($arguments['joins'])) {
            if (!is_array($arguments['joins'])) {
                $errors[] = 'joins must be an array.';
            } elseif (count($arguments['joins']) > self::MAX_JOINS) {
                $errors[] = 'joins cannot contain more than ' . self::MAX_JOINS . ' tables.';
            } else {
                $seenJoinTables = [];
                foreach ($arguments['joins'] as $j) {
                    if (!is_array($j)) {
                        $errors[] = 'Each join entry must be an object.';
                        continue;
                    }
                    $jTable = $this->cleanIdentifier((string) ($j['table'] ?? ''));
                    $first = $this->cleanQualifiedColumn((string) ($j['first'] ?? ''));
                    $second = $this->cleanQualifiedColumn((string) ($j['second'] ?? ''));
                    $type = strtolower(trim((string) ($j['type'] ?? 'inner')));
                    if ($jTable === '' || !preg_match(self::IDENTIFIER_REGEX, $jTable)) {
                        $errors[] = 'Invalid join table name.';
                    } elseif ($jTable === $table || isset($seenJoinTables[$jTable])) {
                        $errors[] = "Duplicate join table '{$jTable}' is not permitted.";
                    } elseif ($first === null || $second === null) {
                        $errors[] = "Invalid join columns for table '{$jTable}'.";
                    } elseif (!in_array($type, ['inner', 'left'], true)) {
                        $errors[] = "Invalid join type '{$type}'. Allowed: inner, left.";
                    } else {
                        $seenJoinTables[$jTable] = true;
                        $joins[] = [
                            'table' => $jTable,
                            'first' => $first,
                            'second' => $second,
                            'type' => $type,
                        ];
                    }
                }
            }
        }

        $filters = [];
        if (isset($arguments['filters'])) {
            if (!is_array($arguments['filters'])) {
                $errors[] = 'filters must be an array.';
            } elseif (count($arguments['filters']) > self::MAX_FILTERS) {
                $errors[] = 'filters cannot contain more than ' . self::MAX_FILTERS . ' predicates.';
            } else {
                foreach ($arguments['filters'] as $f) {
                    if (!is_array($f)) {
                        $errors[] = 'Each filter entry must be an object.';
                        continue;
                    }
                    $col = $this->cleanQualifiedColumn((string) ($f['column'] ?? ''));
                    $op = strtolower(trim((string) ($f['operator'] ?? '')));
                    if ($col === null) {
                        $errors[] = 'Invalid filter column.';
                        continue;
                    }
                    if (!in_array($op, self::ALLOWED_OPERATORS, true)) {
                        $errors[] = "Unsupported filter operator '{$op}'.";
                        continue;
                    }
                    $hasVal = array_key_exists('value', $f);
                    $val = $f['value'] ?? null;

                    if (in_array($op, ['is_null', 'is_not_null'], true)) {
                        $val = null;
                    } elseif (in_array($op, ['in', 'not_in'], true)) {
                        if (!is_array($val) || empty($val)) {
                            $errors[] = "Operator '{$op}' on '{$col}' requires a non-empty array value.";
                            continue;
                        }
                        if (count($val) > self::MAX_IN_ITEMS) {
                            $errors[] = "Operator '{$op}' on '{$col}' cannot exceed " . self::MAX_IN_ITEMS . ' items.';
                            continue;
                        }
                        $val = array_values(array_filter($val, fn ($v) => is_scalar($v) || $v === null));
                    } elseif ($op === 'between') {
                        if (!is_array($val) || count($val) !== 2 || !array_key_exists(0, $val) || !array_key_exists(1, $val)) {
                            $errors[] = "Operator 'between' on '{$col}' requires a 2-element [start, end] array.";
                            continue;
                        }
                        $val = [$val[0], $val[1]];
                    } else {
                        if (!$hasVal || is_array($val) || is_object($val)) {
                            $errors[] = "Operator '{$op}' on '{$col}' requires a scalar value.";
                            continue;
                        }
                        if ($op === 'like' && mb_strlen((string) $val, 'UTF-8') > self::MAX_LIKE_LENGTH) {
                            $errors[] = "Operator 'like' on '{$col}' cannot exceed " . self::MAX_LIKE_LENGTH . ' characters.';
                            continue;
                        }
                    }

                    $filters[] = [
                        'column' => $col,
                        'operator' => $op,
                        'value' => $val,
                    ];
                }
            }
        }

        $dateRange = null;
        if (isset($arguments['date_range']) && $arguments['date_range'] !== null) {
            if (!is_array($arguments['date_range'])) {
                $errors[] = 'date_range must be an object.';
            } else {
                $drCol = $this->cleanQualifiedColumn((string) ($arguments['date_range']['column'] ?? ''));
                $drStart = $this->normalizeDateInput($arguments['date_range']['start'] ?? null);
                $drEnd = $this->normalizeDateInput($arguments['date_range']['end'] ?? null);
                if ($drCol === null) {
                    $errors[] = 'date_range.column must be a valid column name.';
                } elseif (isset($arguments['date_range']['start']) && trim((string) $arguments['date_range']['start']) !== '' && $drStart === null) {
                    $errors[] = 'date_range.start must be a valid date (YYYY-MM-DD).';
                } elseif (isset($arguments['date_range']['end']) && trim((string) $arguments['date_range']['end']) !== '' && $drEnd === null) {
                    $errors[] = 'date_range.end must be a valid date (YYYY-MM-DD).';
                } else {
                    $dateRange = [
                        'column' => $drCol,
                        'start' => $drStart,
                        'end' => $drEnd,
                    ];
                }
            }
        }

        $groupBy = [];
        if (isset($arguments['group_by'])) {
            if (!is_array($arguments['group_by'])) {
                $errors[] = 'group_by must be an array.';
            } elseif (count($arguments['group_by']) > self::MAX_GROUP_BY) {
                $errors[] = 'group_by cannot contain more than ' . self::MAX_GROUP_BY . ' items.';
            } else {
                foreach ($arguments['group_by'] as $idx => $g) {
                    if (is_string($g)) {
                        $col = $this->cleanQualifiedColumn($g);
                        if ($col === null) {
                            $errors[] = "Invalid group_by column '{$g}'.";
                        } else {
                            $groupBy[] = [
                                'column' => $col,
                                'granularity' => null,
                                'alias' => null,
                            ];
                        }
                    } elseif (is_array($g)) {
                        $col = $this->cleanQualifiedColumn((string) ($g['column'] ?? ''));
                        $gran = isset($g['granularity']) && trim((string) $g['granularity']) !== ''
                            ? strtolower(trim((string) $g['granularity']))
                            : null;
                        $alias = isset($g['alias']) && trim((string) $g['alias']) !== ''
                            ? trim((string) $g['alias'])
                            : null;

                        if ($col === null) {
                            $errors[] = 'Invalid group_by object column.';
                        } elseif ($gran !== null && !in_array($gran, self::ALLOWED_GRANULARITIES, true)) {
                            $errors[] = "Invalid group_by granularity '{$gran}'. Allowed: day, month, year.";
                        } elseif ($alias !== null && !preg_match(self::IDENTIFIER_REGEX, $alias)) {
                            $errors[] = "Invalid group_by alias '{$alias}'.";
                        } else {
                            $groupBy[] = [
                                'column' => $col,
                                'granularity' => $gran,
                                'alias' => $gran !== null ? ($alias ?? ($idx === 0 ? 'period' : 'period_' . ($idx + 1))) : $alias,
                            ];
                        }
                    } else {
                        $errors[] = 'Each group_by entry must be a string or object.';
                    }
                }
            }
        }

        $orderBy = [];
        if (isset($arguments['order_by'])) {
            if (!is_array($arguments['order_by'])) {
                $errors[] = 'order_by must be an array.';
            } elseif (count($arguments['order_by']) > self::MAX_ORDER_BY) {
                $errors[] = 'order_by cannot contain more than ' . self::MAX_ORDER_BY . ' items.';
            } else {
                foreach ($arguments['order_by'] as $o) {
                    if (!is_array($o)) {
                        $errors[] = 'Each order_by entry must be an object.';
                        continue;
                    }
                    $rawTarget = trim((string) ($o['alias'] ?? $o['column'] ?? ''));
                    $dir = strtolower(trim((string) ($o['direction'] ?? 'asc')));
                    if ($rawTarget === '') {
                        $errors[] = 'order_by entry requires column or alias.';
                        continue;
                    }
                    if (!in_array($dir, ['asc', 'desc'], true)) {
                        $errors[] = "Invalid order_by direction '{$dir}'. Allowed: asc, desc.";
                        continue;
                    }
                    $cleanedTarget = $this->cleanQualifiedColumn($rawTarget);
                    if ($cleanedTarget === null) {
                        $errors[] = "Invalid order_by target '{$rawTarget}'.";
                        continue;
                    }
                    $orderBy[] = [
                        'target' => $cleanedTarget,
                        'is_alias' => isset($o['alias']) && !isset($o['column']),
                        'direction' => $dir,
                    ];
                }
            }
        }

        $limit = isset($arguments['limit']) ? (int) $arguments['limit'] : 50;
        $limit = max(1, min(100, $limit));

        $validated = [
            'mode' => $mode,
            'table' => $table,
            'select' => $select,
            'aggregates' => $aggregates,
            'joins' => $joins,
            'filters' => $filters,
            'date_range' => $dateRange,
            'group_by' => $groupBy,
            'order_by' => $orderBy,
            'limit' => $limit,
        ];

        if ($mode === 'export') {
            $title = isset($arguments['title']) ? trim((string) $arguments['title']) : null;
            if ($title === '') {
                $title = null;
            } elseif ($title !== null) {
                $title = mb_substr($title, 0, 255, 'UTF-8');
            }

            $filenamePrefix = isset($arguments['filename_prefix']) ? trim((string) $arguments['filename_prefix']) : null;
            if ($filenamePrefix === '') {
                $filenamePrefix = null;
            } elseif ($filenamePrefix !== null) {
                $filenamePrefix = mb_substr($filenamePrefix, 0, 120, 'UTF-8');
            }

            $formats = ['xlsx', 'csv'];
            if (array_key_exists('formats', $arguments) && $arguments['formats'] !== null) {
                if (!is_array($arguments['formats']) || empty($arguments['formats'])) {
                    $errors[] = 'formats must be a non-empty array containing "xlsx" and/or "csv".';
                } else {
                    $cleanFormats = [];
                    foreach ($arguments['formats'] as $fmt) {
                        $f = strtolower(trim((string) $fmt));
                        if (!in_array($f, ['xlsx', 'csv'], true)) {
                            $errors[] = "Unsupported export format '{$f}'. Allowed: xlsx, csv.";
                        } elseif (!in_array($f, $cleanFormats, true)) {
                            $cleanFormats[] = $f;
                        }
                    }
                    if (!empty($cleanFormats)) {
                        $formats = $cleanFormats;
                    }
                }
            }

            $maxRows = isset($arguments['max_rows'])
                ? (int) $arguments['max_rows']
                : AiTabularExportService::DEFAULT_MAX_ROWS;
            $maxRows = max(1, min(AiTabularExportService::MAX_ALLOWED_ROWS, $maxRows));

            $validated['title'] = $title;
            $validated['filename_prefix'] = $filenamePrefix;
            $validated['formats'] = $formats;
            $validated['max_rows'] = $maxRows;
        }

        return [
            'valid' => empty($errors),
            'arguments' => $validated,
            'errors' => $errors,
        ];
    }

    public function execute(User $user, array $validatedArguments, array $context = []): array
    {
        $mode = $validatedArguments['mode'] ?? 'query';
        if ($mode === 'describe_schema') {
            return $this->executeDescribeSchema($user, $validatedArguments);
        }
        if ($mode === 'export') {
            return $this->executeStructuredExport($user, $validatedArguments, $context);
        }

        return $this->executeStructuredQuery($user, $validatedArguments, $context);
    }

    private function executeDescribeSchema(User $user, array $args): array
    {
        $authorized = $this->schemaInspector->getAuthorizedSchema($user);
        $requestedTables = $args['tables'] ?? [];
        $search = isset($args['search']) ? mb_strtolower((string) $args['search'], 'UTF-8') : null;

        $deniedTables = [];
        if (!empty($requestedTables)) {
            foreach ($requestedTables as $reqTable) {
                if (!$this->schemaInspector->canUserViewTable($user, $reqTable)) {
                    $deniedTables[] = $reqTable;
                }
            }
            if (!empty($deniedTables) && count($deniedTables) === count($requestedTables)) {
                return [
                    'ok' => false,
                    'mode' => 'describe_schema',
                    'permission_denied' => true,
                    'denied_tables' => $deniedTables,
                    'error' => 'Permission denied for requested table(s): ' . implode(', ', $deniedTables) . '.',
                ];
            }
        }

        $authorizedSet = array_fill_keys(array_map('strtolower', array_keys($authorized)), true);

        $matched = [];
        foreach ($authorized as $tableName => $meta) {
            if (!empty($requestedTables) && !in_array($tableName, $requestedTables, true)) {
                continue;
            }
            if ($search !== null) {
                $haystack = mb_strtolower(implode(' ', [
                    $tableName,
                    (string) ($meta['model'] ?? ''),
                    (string) ($meta['comment'] ?? ''),
                    implode(' ', $meta['column_names'] ?? []),
                ]), 'UTF-8');
                if (!str_contains($haystack, $search)) {
                    continue;
                }
            }

            $columns = [];
            foreach ($meta['columns'] ?? [] as $col) {
                $colName = strtolower((string) ($col['name'] ?? ''));
                if ($colName === '' || in_array($colName, ErpSchemaInspector::REDACTED_COLUMNS, true)) {
                    continue;
                }
                $columns[] = [
                    'name' => $col['name'],
                    'type' => $col['type'],
                    'nullable' => (bool) ($col['nullable'] ?? false),
                ];
            }

            $matched[$tableName] = [
                'table' => $tableName,
                'model' => $meta['model'] ?? null,
                'soft_deletes' => (bool) ($meta['soft_deletes'] ?? false),
                'columns' => $columns,
                'foreign_keys' => $this->schemaInspector->filterForeignKeysToAuthorized(
                    is_array($meta['foreign_keys'] ?? null) ? $meta['foreign_keys'] : [],
                    $authorizedSet
                ),
                'relationships' => $this->schemaInspector->filterRelationshipsToAuthorized(
                    is_array($meta['relationships'] ?? null) ? $meta['relationships'] : [],
                    $authorizedSet
                ),
                'scopes' => $meta['scopes'] ?? [],
            ];
        }

        // Keep schema response compact when listing many tables without explicit `tables` filter
        $detailedTables = [];
        $compactIndex = [];
        $limitDetailed = empty($requestedTables) ? 20 : 50;
        $i = 0;
        foreach ($matched as $tableName => $info) {
            if ($i < $limitDetailed) {
                $detailedTables[] = $info;
            } else {
                $compactIndex[] = [
                    'table' => $tableName,
                    'model' => $info['model'],
                    'soft_deletes' => $info['soft_deletes'],
                    'column_names' => array_column($info['columns'], 'name'),
                ];
            }
            $i++;
        }

        return [
            'ok' => true,
            'mode' => 'describe_schema',
            'tool_kind' => 'schema_introspection',
            'authorized_table_count' => count($authorized),
            'matched_count' => count($matched),
            'tables' => $detailedTables,
            'compact_tables' => $compactIndex,
            'denied_tables' => $deniedTables,
            'row_count' => count($matched),
            'truncated' => !empty($compactIndex),
        ];
    }

    /**
     * Build and validate the RBAC-enforced structured Laravel Query Builder shared by
     * both `mode: "query"` and `mode: "export"`.
     *
     * @return array{
     *   ok: bool,
     *   query?: Builder,
     *   requested_tables?: array<int, string>,
     *   columns?: array<int, string>,
     *   driver?: string,
     *   mode?: string,
     *   permission_denied?: bool,
     *   denied_tables?: array<int, string>,
     *   tables_referenced?: array<int, string>,
     *   error?: string
     * }
     */
    private function prepareStructuredQuery(User $user, array $args, string $mode): array
    {
        $primaryTable = $args['table'];
        $joins = $args['joins'] ?? [];

        $requestedTables = [$primaryTable];
        foreach ($joins as $j) {
            $requestedTables[] = $j['table'];
        }
        $requestedTables = array_values(array_unique($requestedTables));

        // 1. Strict RBAC check BEFORE accessing schema columns or running query
        $deniedTables = [];
        foreach ($requestedTables as $tbl) {
            if (!$this->schemaInspector->canUserViewTable($user, $tbl)) {
                $deniedTables[] = $tbl;
            }
        }
        if (!empty($deniedTables)) {
            return [
                'ok' => false,
                'mode' => $mode,
                'permission_denied' => true,
                'denied_tables' => $deniedTables,
                'tables_referenced' => $requestedTables,
                'error' => 'Permission denied for table(s): ' . implode(', ', $deniedTables) . '.',
            ];
        }

        $authorizedSchema = $this->schemaInspector->getAuthorizedSchema($user);
        foreach ($requestedTables as $tbl) {
            if (!isset($authorizedSchema[$tbl])) {
                return [
                    'ok' => false,
                    'mode' => $mode,
                    'permission_denied' => false,
                    'tables_referenced' => $requestedTables,
                    'error' => "Table '{$tbl}' was not found in the database schema.",
                ];
            }
        }

        // Build column lookup per referenced table (excluding REDACTED_COLUMNS)
        $tableMeta = [];
        $tableColumns = [];
        foreach ($requestedTables as $tbl) {
            $meta = $authorizedSchema[$tbl];
            $tableMeta[$tbl] = $meta;
            $colsMap = [];
            foreach ($meta['columns'] ?? [] as $c) {
                $cName = (string) ($c['name'] ?? '');
                $cLower = strtolower($cName);
                if ($cName !== '' && !in_array($cLower, ErpSchemaInspector::REDACTED_COLUMNS, true)) {
                    $colsMap[$cLower] = [
                        'name' => $cName,
                        'type' => strtolower((string) ($c['type'] ?? 'string')),
                    ];
                }
            }
            $tableColumns[$tbl] = $colsMap;
        }

        $grammar = DB::connection()->getQueryGrammar();
        $driver = $this->schemaInspector->getDatabaseDriver();
        $query = DB::table($primaryTable);

        // Auto-apply soft deletes on primary table
        if ($this->hasSoftDeletes($tableMeta[$primaryTable], $tableColumns[$primaryTable])) {
            $query->whereNull("{$primaryTable}.deleted_at");
        }

        // Never expose SMTP/recovery diagnostic keys from company_settings via AI queries or exports
        if ($primaryTable === 'company_settings' && isset($tableColumns['company_settings']['key'])) {
            $keyCol = $grammar->wrap('company_settings.key');
            $query->where(function ($q) use ($keyCol): void {
                $q->whereNull('company_settings.key')
                    ->orWhere(function ($q2) use ($keyCol): void {
                        $q2->whereRaw("LOWER({$keyCol}) NOT LIKE ?", ['recovery_%'])
                            ->whereRaw("LOWER({$keyCol}) NOT LIKE ?", ['smtp_%'])
                            ->whereRaw("LOWER({$keyCol}) NOT LIKE ?", ['mail_%']);
                    });
            });
        }

        // 2. Validate & apply joins
        $activeTables = [$primaryTable];
        foreach ($joins as $j) {
            $jTable = $j['table'];
            if (!in_array($jTable, $activeTables, true)) {
                $activeTables[] = $jTable;
            }

            $first = $this->resolveColumnRef($j['first'], $activeTables, $primaryTable, $tableColumns);
            if (!$first['ok']) {
                return $this->queryValidationFailure($first, $requestedTables, $mode);
            }
            $second = $this->resolveColumnRef($j['second'], $activeTables, $primaryTable, $tableColumns);
            if (!$second['ok']) {
                return $this->queryValidationFailure($second, $requestedTables, $mode);
            }

            $jSoftDeletes = $this->hasSoftDeletes($tableMeta[$jTable], $tableColumns[$jTable]);
            $jFilterCompanySettings = $jTable === 'company_settings' && isset($tableColumns['company_settings']['key']);

            if (($j['type'] ?? 'inner') === 'left') {
                $query->leftJoin($jTable, function (JoinClause $join) use ($first, $second, $jSoftDeletes, $jTable, $jFilterCompanySettings, $grammar): void {
                    $join->on($first['qualified'], '=', $second['qualified']);
                    if ($jSoftDeletes) {
                        $join->whereNull("{$jTable}.deleted_at");
                    }
                    if ($jFilterCompanySettings) {
                        $keyCol = $grammar->wrap('company_settings.key');
                        $join->where(function ($jq) use ($keyCol): void {
                            $jq->whereNull('company_settings.key')
                                ->orWhere(function ($jq2) use ($keyCol): void {
                                    $jq2->whereRaw("LOWER({$keyCol}) NOT LIKE ?", ['recovery_%'])
                                        ->whereRaw("LOWER({$keyCol}) NOT LIKE ?", ['smtp_%'])
                                        ->whereRaw("LOWER({$keyCol}) NOT LIKE ?", ['mail_%']);
                                });
                        });
                    }
                });
            } else {
                $query->join($jTable, $first['qualified'], '=', $second['qualified']);
                if ($jSoftDeletes) {
                    $query->whereNull("{$jTable}.deleted_at");
                }
                if ($jFilterCompanySettings) {
                    $keyCol = $grammar->wrap('company_settings.key');
                    $query->where(function ($q) use ($keyCol): void {
                        $q->whereNull('company_settings.key')
                            ->orWhere(function ($q2) use ($keyCol): void {
                                $q2->whereRaw("LOWER({$keyCol}) NOT LIKE ?", ['recovery_%'])
                                    ->whereRaw("LOWER({$keyCol}) NOT LIKE ?", ['smtp_%'])
                                    ->whereRaw("LOWER({$keyCol}) NOT LIKE ?", ['mail_%']);
                            });
                    });
                }
            }
        }

        // 3. Validate & apply filters
        foreach ($args['filters'] ?? [] as $filter) {
            $colRef = $this->resolveColumnRef($filter['column'], $activeTables, $primaryTable, $tableColumns);
            if (!$colRef['ok']) {
                return $this->queryValidationFailure($colRef, $requestedTables, $mode);
            }
            $qCol = $colRef['qualified'];
            $op = $filter['operator'];
            $val = $filter['value'] ?? null;

            match ($op) {
                'is_null' => $query->whereNull($qCol),
                'is_not_null' => $query->whereNotNull($qCol),
                'in' => $query->whereIn($qCol, $val),
                'not_in' => $query->whereNotIn($qCol, $val),
                'between' => $query->whereBetween($qCol, [$val[0], $val[1]]),
                'like' => $query->where($qCol, 'like', $this->normalizeLikePattern((string) $val)),
                default => $query->where($qCol, $op, $val),
            };
        }

        // 4. Validate & apply date_range
        if (!empty($args['date_range'])) {
            $dr = $args['date_range'];
            $colRef = $this->resolveColumnRef($dr['column'], $activeTables, $primaryTable, $tableColumns);
            if (!$colRef['ok']) {
                return $this->queryValidationFailure($colRef, $requestedTables, $mode);
            }
            $qCol = $colRef['qualified'];
            $colType = $colRef['type'];

            if (!empty($dr['start'])) {
                $query->where($qCol, '>=', $dr['start']);
            }
            if (!empty($dr['end'])) {
                $endVal = $this->formatDateUpperBound($dr['end'], $colType, $driver);
                $query->where($qCol, '<=', $endVal);
            }
        }

        // 5. Track aliases and compile group_by, select (with collision auto-disambiguation), and aggregates
        $definedAliases = [];
        $usedOutputNames = [];
        $selectExpressions = [];
        $outputColumns = [];
        $groupByItems = $args['group_by'] ?? [];

        foreach ($groupByItems as $g) {
            $colRef = $this->resolveColumnRef($g['column'], $activeTables, $primaryTable, $tableColumns);
            if (!$colRef['ok']) {
                return $this->queryValidationFailure($colRef, $requestedTables, $mode);
            }

            if (($g['granularity'] ?? null) !== null) {
                $wrappedCol = $grammar->wrap($colRef['qualified']);
                $dateExpr = $this->compileDateBucketExpression($wrappedCol, $g['granularity'], $driver);
                $alias = $g['alias'] ?? 'period';
                $definedAliases[strtolower($alias)] = $alias;
                $usedOutputNames[strtolower($alias)] = true;
                $selectExpressions[] = DB::raw("{$dateExpr} as " . $grammar->wrap($alias));
                $outputColumns[] = $alias;
                $query->groupByRaw($dateExpr);
            } else {
                $query->groupBy($colRef['qualified']);
                if (($g['alias'] ?? null) !== null) {
                    $definedAliases[strtolower($g['alias'])] = $g['alias'];
                }
            }
        }

        $rawSelectItems = $args['select'] ?? [];
        $aggregateItems = $args['aggregates'] ?? [];

        // Reserve explicit aliases across select & aggregates first so unaliased columns never collide with them
        $resolvedSelects = [];
        $bareCounts = [];
        foreach ($rawSelectItems as $selRaw) {
            if (is_string($selRaw)) {
                $parsed = $this->parseSelectString($selRaw);
                if ($parsed === null) {
                    return [
                        'ok' => false,
                        'mode' => $mode,
                        'tables_referenced' => $requestedTables,
                        'error' => "Invalid select column '{$selRaw}'.",
                    ];
                }
                $sel = $parsed;
            } else {
                $sel = [
                    'column' => (string) ($selRaw['column'] ?? ''),
                    'alias' => $selRaw['alias'] ?? null,
                ];
            }

            $colRef = $this->resolveColumnRef($sel['column'], $activeTables, $primaryTable, $tableColumns);
            if (!$colRef['ok']) {
                return $this->queryValidationFailure($colRef, $requestedTables, $mode);
            }

            if ($sel['alias'] !== null) {
                $usedOutputNames[strtolower($sel['alias'])] = true;
            } else {
                $bareLower = strtolower($colRef['column']);
                $bareCounts[$bareLower] = ($bareCounts[$bareLower] ?? 0) + 1;
            }

            $resolvedSelects[] = [
                'colRef' => $colRef,
                'alias' => $sel['alias'],
            ];
        }

        foreach ($aggregateItems as $agg) {
            $aggAlias = (string) ($agg['alias'] ?? '');
            if ($aggAlias !== '') {
                $usedOutputNames[strtolower($aggAlias)] = true;
            }
        }

        // Emit SELECT expressions with explicit aliases & automatic collision disambiguation
        foreach ($resolvedSelects as $entry) {
            $colRef = $entry['colRef'];
            $explicitAlias = $entry['alias'];

            if ($explicitAlias !== null) {
                $definedAliases[strtolower($explicitAlias)] = $explicitAlias;
                $usedOutputNames[strtolower($explicitAlias)] = true;
                $selectExpressions[] = "{$colRef['qualified']} as {$explicitAlias}";
                $outputColumns[] = $explicitAlias;
                continue;
            }

            $bare = $colRef['column'];
            $bareLower = strtolower($bare);
            $collides = ($bareCounts[$bareLower] ?? 0) > 1 || isset($usedOutputNames[$bareLower]);

            if (!$collides) {
                $selectExpressions[] = $colRef['qualified'];
                $outputColumns[] = $bare;
                $usedOutputNames[$bareLower] = true;
            } elseif ($colRef['table'] === $primaryTable && !isset($usedOutputNames[$bareLower])) {
                // Keep primary table bare column name when available; joined tables get table_column
                $selectExpressions[] = $colRef['qualified'];
                $outputColumns[] = $bare;
                $usedOutputNames[$bareLower] = true;
            } else {
                $baseCandidate = "{$colRef['table']}_{$bare}";
                $candidate = $baseCandidate;
                $suffix = 2;
                while (isset($usedOutputNames[strtolower($candidate)])) {
                    $candidate = "{$baseCandidate}_{$suffix}";
                    $suffix++;
                }
                $definedAliases[strtolower($candidate)] = $candidate;
                $usedOutputNames[strtolower($candidate)] = true;
                $selectExpressions[] = "{$colRef['qualified']} as {$candidate}";
                $outputColumns[] = $candidate;
            }
        }

        // Auto-include plain group_by columns in SELECT if user didn't specify select explicitly
        if (empty($resolvedSelects) && !empty($groupByItems)) {
            $gbResolved = [];
            $gbBareCounts = [];
            foreach ($groupByItems as $g) {
                if (($g['granularity'] ?? null) === null) {
                    $colRef = $this->resolveColumnRef($g['column'], $activeTables, $primaryTable, $tableColumns);
                    if ($colRef['ok']) {
                        if (($g['alias'] ?? null) === null) {
                            $bLow = strtolower($colRef['column']);
                            $gbBareCounts[$bLow] = ($gbBareCounts[$bLow] ?? 0) + 1;
                        }
                        $gbResolved[] = ['colRef' => $colRef, 'alias' => $g['alias'] ?? null];
                    }
                }
            }

            foreach ($gbResolved as $gbEntry) {
                $colRef = $gbEntry['colRef'];
                $gbAlias = $gbEntry['alias'];
                if ($gbAlias !== null) {
                    $selectExpressions[] = "{$colRef['qualified']} as {$gbAlias}";
                    $outputColumns[] = $gbAlias;
                    $usedOutputNames[strtolower($gbAlias)] = true;
                    continue;
                }

                $bare = $colRef['column'];
                $bareLower = strtolower($bare);
                $collides = ($gbBareCounts[$bareLower] ?? 0) > 1 || isset($usedOutputNames[$bareLower]);
                if (!$collides || ($colRef['table'] === $primaryTable && !isset($usedOutputNames[$bareLower]))) {
                    $selectExpressions[] = $colRef['qualified'];
                    $outputColumns[] = $bare;
                    $usedOutputNames[$bareLower] = true;
                } else {
                    $baseCandidate = "{$colRef['table']}_{$bare}";
                    $candidate = $baseCandidate;
                    $suffix = 2;
                    while (isset($usedOutputNames[strtolower($candidate)])) {
                        $candidate = "{$baseCandidate}_{$suffix}";
                        $suffix++;
                    }
                    $definedAliases[strtolower($candidate)] = $candidate;
                    $usedOutputNames[strtolower($candidate)] = true;
                    $selectExpressions[] = "{$colRef['qualified']} as {$candidate}";
                    $outputColumns[] = $candidate;
                }
            }
        }

        foreach ($aggregateItems as $agg) {
            $fnUpper = strtoupper($agg['fn']);
            $alias = $agg['alias'];
            $definedAliases[strtolower($alias)] = $alias;
            $usedOutputNames[strtolower($alias)] = true;

            if ($agg['column'] === '*') {
                $expr = 'COUNT(*)';
            } else {
                $colRef = $this->resolveColumnRef($agg['column'], $activeTables, $primaryTable, $tableColumns);
                if (!$colRef['ok']) {
                    return $this->queryValidationFailure($colRef, $requestedTables, $mode);
                }
                $wrappedCol = $grammar->wrap($colRef['qualified']);
                $distinctSql = ($agg['fn'] === 'count' && !empty($agg['distinct'])) ? 'DISTINCT ' : '';
                $expr = "{$fnUpper}({$distinctSql}{$wrappedCol})";
            }

            $selectExpressions[] = DB::raw("{$expr} as " . $grammar->wrap($alias));
            $outputColumns[] = $alias;
        }

        // Never use SELECT *: always project explicit non-redacted columns when no select/aggregates/group_by specified
        if (empty($selectExpressions)) {
            foreach ($tableColumns[$primaryTable] as $colMeta) {
                $selectExpressions[] = "{$primaryTable}.{$colMeta['name']}";
                $outputColumns[] = $colMeta['name'];
            }
        }

        if (empty($selectExpressions)) {
            return [
                'ok' => false,
                'mode' => $mode,
                'tables_referenced' => $requestedTables,
                'error' => "No non-redacted columns available on table '{$primaryTable}'.",
            ];
        }

        $query->select($selectExpressions);

        // 6. Validate & apply order_by
        foreach ($args['order_by'] ?? [] as $ord) {
            $target = $ord['target'];
            $targetLower = strtolower($target);
            $dir = $ord['direction'];

            if (isset($definedAliases[$targetLower])) {
                $query->orderBy($definedAliases[$targetLower], $dir);
                continue;
            }

            if (!empty($ord['is_alias'])) {
                return [
                    'ok' => false,
                    'mode' => $mode,
                    'tables_referenced' => $requestedTables,
                    'error' => "Unknown order_by alias '{$target}'.",
                ];
            }

            $colRef = $this->resolveColumnRef($target, $activeTables, $primaryTable, $tableColumns);
            if (!$colRef['ok']) {
                return $this->queryValidationFailure($colRef, $requestedTables, $mode);
            }
            $query->orderBy($colRef['qualified'], $dir);
        }

        return [
            'ok' => true,
            'query' => $query,
            'requested_tables' => $requestedTables,
            'columns' => $outputColumns,
            'driver' => $driver,
        ];
    }

    private function executeStructuredQuery(User $user, array $args, array $context): array
    {
        $prepared = $this->prepareStructuredQuery($user, $args, 'query');
        if (empty($prepared['ok'])) {
            return $prepared;
        }

        /** @var Builder $query */
        $query = $prepared['query'];
        $requestedTables = $prepared['requested_tables'];
        $driver = $prepared['driver'];

        $limit = (int) ($args['limit'] ?? 50);
        $query->limit($limit + 1);

        $canViewSql = (bool) ($context['can_view_sql'] ?? $user->canViewAISql());
        $compiledSql = $this->renderDebugSql($query);

        $started = microtime(true);
        $timeoutVarApplied = null;
        $timeoutSeconds = max(1, (int) ($context['timeout_seconds'] ?? $this->timeoutSeconds()));

        try {
            $timeoutVarApplied = $this->applySessionQueryTimeout($driver, $timeoutSeconds);

            $rawRows = $query->get();
            $durationMs = round((microtime(true) - $started) * 1000, 2);

            $rows = [];
            foreach ($rawRows as $row) {
                $assoc = is_array($row) ? $row : (array) $row;
                foreach (array_keys($assoc) as $colKey) {
                    if (in_array(strtolower((string) $colKey), ErpSchemaInspector::REDACTED_COLUMNS, true)) {
                        unset($assoc[$colKey]);
                    }
                }
                $rows[] = $assoc;
            }

            $truncated = count($rows) > $limit;
            if ($truncated) {
                $rows = array_slice($rows, 0, $limit);
            }

            $columns = !empty($rows) ? array_keys($rows[0]) : ($prepared['columns'] ?? []);

            $result = [
                'ok' => true,
                'mode' => 'query',
                'tool_kind' => 'database_query',
                'rows' => $rows,
                'columns' => $columns,
                'row_count' => count($rows),
                'truncated' => $truncated,
                'duration_ms' => $durationMs,
                'tables_referenced' => $requestedTables,
                'sql_summary' => $canViewSql
                    ? $compiledSql
                    : sprintf('Structured query on %s (%d row(s))', implode(', ', $requestedTables), count($rows)),
            ];

            if ($canViewSql) {
                $result['sql'] = $compiledSql;
            }

            return $result;
        } catch (Throwable $e) {
            return $this->handleExecutionException($e, $started, $requestedTables, $canViewSql, 'query');
        } finally {
            $this->resetSessionQueryTimeout($timeoutVarApplied);
        }
    }

    private function executeStructuredExport(User $user, array $args, array $context): array
    {
        $prepared = $this->prepareStructuredQuery($user, $args, 'export');
        if (empty($prepared['ok'])) {
            return $prepared;
        }

        /** @var Builder $query */
        $query = $prepared['query'];
        $requestedTables = $prepared['requested_tables'];
        $outputColumns = $prepared['columns'];
        $driver = $prepared['driver'];

        $maxRows = max(
            1,
            min(
                AiTabularExportService::MAX_ALLOWED_ROWS,
                (int) ($args['max_rows'] ?? AiTabularExportService::DEFAULT_MAX_ROWS)
            )
        );
        $formats = is_array($args['formats'] ?? null) && !empty($args['formats'])
            ? $args['formats']
            : ['xlsx', 'csv'];

        $canViewSql = (bool) ($context['can_view_sql'] ?? $user->canViewAISql());
        $previewQuery = (clone $query)->limit($maxRows);
        $compiledSql = $this->renderDebugSql($previewQuery);

        $started = microtime(true);
        $timeoutVarApplied = null;
        $timeoutSeconds = max(1, (int) ($context['timeout_seconds'] ?? $this->timeoutSeconds()));

        try {
            $timeoutVarApplied = $this->applySessionQueryTimeout($driver, $timeoutSeconds);

            $exportResult = $this->exportService->exportFromQueryBuilder(
                user: $user,
                builder: $query,
                tablesReferenced: $requestedTables,
                columnKeys: $outputColumns,
                options: [
                    'title' => $args['title'] ?? null,
                    'filename_prefix' => $args['filename_prefix'] ?? null,
                    'formats' => $formats,
                    'max_rows' => $maxRows,
                    'conversation_id' => $context['conversation_id'] ?? null,
                    'ai_message_id' => $context['ai_message_id'] ?? null,
                ]
            );

            $durationMs = round((microtime(true) - $started) * 1000, 2);
            $export = $exportResult['export'];
            $uiBlock = $exportResult['ui_block'];

            $result = [
                'ok' => true,
                'mode' => 'export',
                'tool_kind' => 'database_export',
                'export_uuid' => $export->uuid,
                'title' => $export->title,
                'filename_base' => $export->filename_base,
                'formats' => $uiBlock['formats'] ?? $formats,
                'row_count' => (int) $export->row_count,
                'truncated' => (bool) $export->truncated,
                'columns' => $exportResult['columns'],
                'sample_rows' => $exportResult['sample_rows'],
                'tables_referenced' => $requestedTables,
                'duration_ms' => $durationMs,
                'ui_components' => [$uiBlock],
                'sql_summary' => $canViewSql
                    ? $compiledSql
                    : sprintf('Structured export on %s (%d row(s))', implode(', ', $requestedTables), (int) $export->row_count),
            ];

            if ($canViewSql) {
                $result['sql'] = $compiledSql;
            }

            return $result;
        } catch (Throwable $e) {
            return $this->handleExecutionException($e, $started, $requestedTables, $canViewSql, 'export');
        } finally {
            $this->resetSessionQueryTimeout($timeoutVarApplied);
        }
    }

    private function applySessionQueryTimeout(string $driver, int $timeoutSeconds): ?string
    {
        if (!in_array($driver, ['mysql', 'mariadb'], true)) {
            return null;
        }

        try {
            DB::statement('SET SESSION max_statement_time = ' . (float) $timeoutSeconds);
            return 'max_statement_time';
        } catch (Throwable) {
            try {
                DB::statement('SET SESSION max_execution_time = ' . ($timeoutSeconds * 1000));
                return 'max_execution_time';
            } catch (Throwable) {
                return null;
            }
        }
    }

    private function resetSessionQueryTimeout(?string $timeoutVarApplied): void
    {
        if ($timeoutVarApplied === 'max_statement_time') {
            try {
                DB::statement('SET SESSION max_statement_time = 0');
            } catch (Throwable) {
                // Non-fatal cleanup
            }
        } elseif ($timeoutVarApplied === 'max_execution_time') {
            try {
                DB::statement('SET SESSION max_execution_time = 0');
            } catch (Throwable) {
                // Non-fatal cleanup
            }
        }
    }

    private function handleExecutionException(
        Throwable $e,
        float $started,
        array $requestedTables,
        bool $canViewSql,
        string $mode
    ): array {
        $durationMs = round((microtime(true) - $started) * 1000, 2);
        $msg = $e->getMessage();
        $code = (string) $e->getCode();
        $errorInfo = property_exists($e, 'errorInfo') && is_array($e->errorInfo) ? $e->errorInfo : [];
        $sqlState = (string) ($errorInfo[0] ?? '');
        $driverCode = (string) ($errorInfo[1] ?? '');

        $isTimeout = $code === '70100'
            || $sqlState === '70100'
            || in_array($driverCode, ['1969', '3024'], true)
            || in_array($code, ['1969', '3024'], true)
            || (bool) preg_match(
                '/(max_statement_time|max_execution_time|statement timeout|query execution was interrupted|timed?\s*out|timeout|SQLSTATE\[70100\]|\b1969\b|\b3024\b)/i',
                $msg
            );

        return [
            'ok' => false,
            'mode' => $mode,
            'timeout' => $isTimeout,
            'timed_out' => $isTimeout,
            'duration_ms' => $durationMs,
            'tables_referenced' => $requestedTables,
            'error' => $canViewSql
                ? mb_substr(ErpSchemaInspector::scrubDatabaseError($msg, false), 0, 400)
                : $this->sanitizeErrorForNonSqlUser($msg, $isTimeout),
        ];
    }

    /**
     * Parse `"table.column as alias"`, `"table.column AS alias"`, `"column as alias"`,
     * or plain `"table.column"` / `"column"` select string expressions safely.
     *
     * @return array{column: string, alias: ?string}|null
     */
    private function parseSelectString(string $raw): ?array
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return null;
        }

        if (preg_match('/^(.+?)\s+as\s+([^\s]+)$/i', $trimmed, $m)) {
            $col = $this->cleanQualifiedColumn($m[1]);
            $alias = trim($m[2], " \t\n\r\0\x0B`\"[]");
            if ($col === null || $alias === '' || !preg_match(self::ALIAS_REGEX, $alias)) {
                return null;
            }

            return [
                'column' => $col,
                'alias' => $alias,
            ];
        }

        $col = $this->cleanQualifiedColumn($trimmed);
        if ($col === null) {
            return null;
        }

        return [
            'column' => $col,
            'alias' => null,
        ];
    }

    private function cleanIdentifier(string $raw): string
    {
        return strtolower(trim($raw, " \t\n\r\0\x0B`\"[]"));
    }

    private function cleanQualifiedColumn(string $raw): ?string
    {
        $clean = trim($raw, " \t\n\r\0\x0B`\"[]");
        if ($clean === '') {
            return null;
        }
        if (str_contains($clean, '.')) {
            $parts = explode('.', $clean);
            if (count($parts) !== 2) {
                return null;
            }
            $t = $this->cleanIdentifier($parts[0]);
            $c = $this->cleanIdentifier($parts[1]);
            if (!preg_match(self::IDENTIFIER_REGEX, $t) || !preg_match(self::IDENTIFIER_REGEX, $c)) {
                return null;
            }
            return "{$t}.{$c}";
        }

        $c = $this->cleanIdentifier($clean);
        if (!preg_match(self::IDENTIFIER_REGEX, $c)) {
            return null;
        }

        return $c;
    }

    /**
     * Resolve an unqualified or `table.col` reference against active authorized tables and reject redacted columns.
     *
     * @param array<int, string> $activeTables
     * @param array<string, array<string, array{name: string, type: string}>> $tableColumns
     * @return array{ok: bool, qualified?: string, table?: string, column?: string, type?: string, permission_denied?: bool, error?: string}
     */
    private function resolveColumnRef(string $rawRef, array $activeTables, string $primaryTable, array $tableColumns): array
    {
        if (str_contains($rawRef, '.')) {
            [$tbl, $col] = explode('.', $rawRef, 2);
            if (!in_array($tbl, $activeTables, true)) {
                return [
                    'ok' => false,
                    'permission_denied' => false,
                    'error' => "Table '{$tbl}' in column '{$rawRef}' is not in the query's primary/joined tables.",
                ];
            }
            if (in_array(strtolower($col), ErpSchemaInspector::REDACTED_COLUMNS, true)) {
                return [
                    'ok' => false,
                    'permission_denied' => true,
                    'error' => "Access to sensitive column '{$tbl}.{$col}' is redacted.",
                ];
            }
            if (!isset($tableColumns[$tbl][$col])) {
                return [
                    'ok' => false,
                    'permission_denied' => false,
                    'error' => "Unknown column '{$tbl}.{$col}'.",
                ];
            }

            $meta = $tableColumns[$tbl][$col];
            return [
                'ok' => true,
                'table' => $tbl,
                'column' => $meta['name'],
                'type' => $meta['type'],
                'qualified' => "{$tbl}.{$meta['name']}",
            ];
        }

        if (in_array(strtolower($rawRef), ErpSchemaInspector::REDACTED_COLUMNS, true)) {
            return [
                'ok' => false,
                'permission_denied' => true,
                'error' => "Access to sensitive column '{$rawRef}' is redacted.",
            ];
        }

        if (isset($tableColumns[$primaryTable][$rawRef])) {
            $meta = $tableColumns[$primaryTable][$rawRef];
            return [
                'ok' => true,
                'table' => $primaryTable,
                'column' => $meta['name'],
                'type' => $meta['type'],
                'qualified' => "{$primaryTable}.{$meta['name']}",
            ];
        }

        $matches = [];
        foreach ($activeTables as $tbl) {
            if (isset($tableColumns[$tbl][$rawRef])) {
                $matches[] = ['table' => $tbl, 'meta' => $tableColumns[$tbl][$rawRef]];
            }
        }

        if (count($matches) === 1) {
            $m = $matches[0];
            return [
                'ok' => true,
                'table' => $m['table'],
                'column' => $m['meta']['name'],
                'type' => $m['meta']['type'],
                'qualified' => "{$m['table']}.{$m['meta']['name']}",
            ];
        }

        if (count($matches) > 1) {
            return [
                'ok' => false,
                'permission_denied' => false,
                'error' => "Column '{$rawRef}' is ambiguous across joined tables; qualify it as table.{$rawRef}.",
            ];
        }

        return [
            'ok' => false,
            'permission_denied' => false,
            'error' => "Unknown column '{$rawRef}'.",
        ];
    }

    private function queryValidationFailure(array $colRef, array $requestedTables, string $mode = 'query'): array
    {
        return [
            'ok' => false,
            'mode' => $mode,
            'permission_denied' => (bool) ($colRef['permission_denied'] ?? false),
            'tables_referenced' => $requestedTables,
            'error' => (string) ($colRef['error'] ?? 'Invalid query column reference.'),
        ];
    }

    private function hasSoftDeletes(array $meta, array $colsMap): bool
    {
        return !empty($meta['soft_deletes']) || isset($colsMap['deleted_at']);
    }

    private function compileDateBucketExpression(string $wrappedColumn, string $granularity, string $driver): string
    {
        if ($driver === 'sqlite') {
            $fmt = match ($granularity) {
                'day' => '%Y-%m-%d',
                'year' => '%Y',
                default => '%Y-%m',
            };
            return "strftime('{$fmt}', {$wrappedColumn})";
        }

        $fmt = match ($granularity) {
            'day' => '%Y-%m-%d',
            'year' => '%Y',
            default => '%Y-%m',
        };
        return "DATE_FORMAT({$wrappedColumn}, '{$fmt}')";
    }

    private function normalizeLikePattern(string $raw): string
    {
        if (str_contains($raw, '%') || str_contains($raw, '_')) {
            return $raw;
        }
        return '%' . $raw . '%';
    }

    private function normalizeDateInput(mixed $raw): ?string
    {
        $str = trim((string) ($raw ?? ''));
        if ($str === '') {
            return null;
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $str)) {
            return $str;
        }
        try {
            return Carbon::parse($str)->format('Y-m-d');
        } catch (Throwable) {
            return null;
        }
    }

    private function formatDateUpperBound(string $dateYmd, string $colType, string $driver): string
    {
        $clean = substr(trim($dateYmd), 0, 10);
        if ($driver === 'sqlite' || str_contains($colType, 'time')) {
            return $clean . ' 23:59:59';
        }
        return $clean;
    }

    private function sanitizeErrorForNonSqlUser(string $rawMsg, bool $isTimeout): string
    {
        if ($isTimeout) {
            return 'Database query exceeded the execution time limit.';
        }

        $cleaned = ErpSchemaInspector::scrubDatabaseError($rawMsg, true);
        if ($cleaned === '') {
            return 'Database query failed due to an execution error.';
        }

        return mb_substr($cleaned, 0, 250);
    }

    private function renderDebugSql(Builder $query): string
    {
        $sql = $query->toSql();
        foreach ($query->getBindings() as $binding) {
            if ($binding === null) {
                $replacement = 'NULL';
            } elseif (is_bool($binding)) {
                $replacement = $binding ? '1' : '0';
            } elseif (is_int($binding) || is_float($binding)) {
                $replacement = (string) $binding;
            } else {
                $escaped = str_replace("'", "''", (string) $binding);
                $replacement = "'{$escaped}'";
            }
            $sql = preg_replace('/\?/', $replacement, $sql, 1) ?? $sql;
        }
        return $sql;
    }
}
