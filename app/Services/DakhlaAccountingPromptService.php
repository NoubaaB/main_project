<?php

namespace App\Services;

use Carbon\Carbon;

class DakhlaAccountingPromptService
{
    public const DAKHLA_TVA_RATE = 0.0;

    public const STANDARD_MOROCCAN_TVA_RATES = [
        'standard' => 20.0,
        'transport' => 14.0,
        'banking_hospitality' => 10.0,
        'water_canned_sardines' => 7.0,
        'export_art_92' => 0.0,
    ];

    public const CASH_DAILY_LIMIT_DH = 5000.0;
    public const CASH_MONTHLY_SUPPLIER_LIMIT_DH = 50000.0;
    public const CASH_PENALTY_RATE = 0.06;

    public const CNSS_PATRONAL_RATE = 0.0898;
    public const CNSS_SALARIAL_RATE = 0.0448;
    public const CNSS_PLAFOND_DH = 6000.0;
    public const CNSS_ALLOCATIONS_FAMILIALES_RATE = 0.0640;
    public const CNSS_TFP_RATE = 0.0160;
    public const AMO_PATRONAL_RATE = 0.0411;
    public const AMO_SALARIAL_RATE = 0.0226;

    private MoroccanTaxService $taxService;

    public function __construct(?MoroccanTaxService $taxService = null)
    {
        $this->taxService = $taxService ?? app(MoroccanTaxService::class);
    }

    /**
     * Authoritative dynamic Moroccan accounting & fiscal rules prompt reflecting
     * the active company localization (Dakhla/Southern Provinces 0% vs standard Moroccan TVA cities).
     */
    public function getAccountingRulesPrompt(?array $fiscalContext = null): string
    {
        $fiscal = $fiscalContext ?? $this->taxService->getCompanyFiscalContext();
        $city = $fiscal['company_city'];
        $region = $fiscal['company_region'];
        $appliesTva = (bool) $fiscal['applies_tva'];
        $defaultRate = $this->taxService->formatRate((float) $fiscal['default_tva_rate']);
        $reducedRate = $this->taxService->formatRate((float) $fiscal['reduced_tva_rate']);

        if (!$appliesTva) {
            $isDakhla = stripos($city, 'dakhla') !== false;
            $territoryHeadline = $isDakhla
                ? "1. CRITICAL TERRITORIAL FISCAL RULE — DAKHLA (Dakhla-Oued Eddahab, Southern Provinces of Morocco):\n   - The company operates in DAKHLA, Morocco.\n   - DAKHLA DOES NOT APPLY TVA!"
                : "1. CRITICAL TERRITORIAL FISCAL RULE — {$city} ({$region}, Morocco — Non-TVA / Exempt Zone):\n   - The company operates in {$city} ({$fiscal['legal_basis']}).\n   - {$city} DOES NOT APPLY TVA (0% / Exonéré / Hors Champ TVA)!";

            $fiscalRuleBlock = <<<RULE
{$territoryHeadline}
   - ALL company domestic invoices (`client_invoices`, `supplier_invoices`), purchases (`charges`), sales (`shippings`), cold-storage invoices (`storage_invoices`), static charges (`static_charges`), and profit margins are strictly **0% TVA / Exonéré / Hors Champ TVA (HT = Net)**.
   - NEVER add 20% TVA (or 14%, 10%, 7%) to {$city} invoice totals, charge totals, revenue, or margins!
   - If `client_invoices.tax_percentage`, `charges.tva_rate`, or `storage_invoices.tva_rate` is queried, treat {$city} operations as 0% TVA unless a historical record explicitly stores a non-zero figure, and NEVER invent a 20% TVA surcharge.
   - ONLY compare with standard Moroccan inland TVA rates (20% normal Art. 99-A, 10% reduced Art. 99-B, 0% Export Art. 92-I-1°) when the user EXPLICITLY asks to simulate or compare {$city}'s zero-TVA regime against TVA-subject cities (e.g., Casablanca, Agadir, Tangier).
RULE;
        } else {
            $fiscalRuleBlock = <<<RULE
1. CRITICAL TERRITORIAL FISCAL RULE — {$city} ({$region}, Morocco — Moroccan CGI TVA Regime):
   - The company is localized in **{$city}** (`{$fiscal['badge_label']}`): **Moroccan TVA APPLIES** under unified LF 2024–2026 CGI rules ({$fiscal['legal_basis']}).
   - **Domestic operations (`type_invoice = 'local'`, local `charges`, domestic `shippings`, `storage_invoices`)**: Standard TVA rate is **{$defaultRate}%** (Normal Art. 99-A CGI; reduced rate {$reducedRate}% Art. 99-B where applicable).
   - **Export operations (`type_invoice = 'export'`, `direction = 'export'`)**: Exempt **0% TVA** with deduction right under **Art. 92-I-1° CGI** unless explicitly overridden.
   - Always distinguish **Sous-Total HT**, **TVA ({$defaultRate}%)**, and **Total TTC (`HT + TVA`)** clearly! When DB tables store `total_price` as HT alongside `tva_rate`, `tva_amount`, `total_ttc`, compute TTC cleanly (`HT * (1 + {$defaultRate}/100)`) for domestic operations when `tva_amount` is queried or projected, and NEVER falsely claim TVA is 0% in {$city}!
   - Note for regional comparisons only: Southern Provinces (Dakhla, Laâyoune, Boujdour, Es-Semara, Tarfaya, Aousserd) and Industrial Free Zones (ZAI / TFZ / AFZ) remain Hors Champ / 0% TVA.
RULE;
        }

        return <<<PROMPT
=== MOROCCAN ACCOUNTING DOMAIN INTELLIGENCE (CGNC / PCGM / CGI) ===
ACTIVE COMPANY LOCALIZATION: {$city} ({$region}) | REGIME: {$fiscal['badge_label']}

{$fiscalRuleBlock}

2. PLAN COMPTABLE GÉNÉRAL MAROCAIN (CGNC / PCGM) MAPPED TO JUPITER ERP:
   - Classe 1 (Financement Permanent): Capital, réserves, résultats reportés.
   - Classe 2 (Actif Immobilisé): Chambres froides (`warehouses`), camions (`trucks`), navires (`ships`).
   - Classe 3 (Actif Circulant HT):
     * 311/315 Stocks -> `warehouse_balances` (valorisés au PMP/WAP via `fish_type_waps`), `inventories`.
     * 3421 Clients -> `clients`, `client_invoices`, `client_payments`, `client_fiscal_year_closings`.
   - Classe 4 (Passif Circulant HT):
     * 4411 Fournisseurs -> `suppliers`, `supplier_invoices`, `supplier_payments`, `fiscal_year_closings`.
     * 4441/4452/4455 État & Organismes Sociaux -> CNSS, AMO, IR salarial, État TVA facturée/récupérable.
   - Classe 5 (Trésorerie):
     * 5141 Banques / 5161 Caisses -> `supplier_payments`, `client_payments`, `order_transfers`, `bank_names`.
   - Classe 6 (Charges):
     * **61 Charges d'Exploitation (OPEX)** — strictly distinguish from 63:
       - 611 Achats revendus de marchandises -> `charges` & `detail_charges` (achats poisson frais/congelé).
       - 612 Achats consommés de matières & fournitures -> `package_types`, `package_secondary_configs`, glace, carburant.
       - 613/614 Autres charges externes -> `static_charges`, `storage_invoices`, `sejour_rates`, transport `trucks`.
       - 616 Impôts et taxes.
       - 617 Charges de personnel -> `workforces`, `fortnight_activities` (Quinzaine Q1: jours 1–15, Q2: jours 16–fin), `workforce_fortnight_payments`, CNSS (8.98% patronal + 4.48% salarial plafonné à 6 000 DH, AF 6.40%, TFP 1.60%), AMO (4.11% patronal + 2.26% salarial), IR salarial progressif (déduction 30 DH/personne à charge, max 180 DH/mois).
       - 618 Autres charges d'exploitation.
     * **63 Charges Financières** (NEVER mix into 61 OPEX):
       - 631 Intérêts des emprunts/découverts, 633 Pertes de change (EUR/USD/MAD export), 638 Autres charges financières.
   - Classe 7 (Produits):
     * 711/712 Ventes de marchandises, produits finis & services -> `shippings`, `detail_shippings`, `client_invoices` (`type_invoice`: `'local'` | `'export'`), `storage_invoices`.
     * 713 Variation des stocks -> écart `warehouse_balances` / `inventories`.
     * 73 Produits financiers -> 733 Gains de change, 738 Intérêts perçus.

3. LOI 69-21 (DÉLAIS DE PAIEMENT) & BALANCE ÂGÉE TIERS:
   - Aging brackets based on `DATEDIFF(CURRENT_DATE, invoice.date)`:
     * `0-30 jours` : Courant (Normal)
     * `31-60 jours` : Plafond légal Loi 69-21 (60j sans convention / 120j max sectoriel)
     * `61-90 jours` : Retard avéré (Pénalités Loi 69-21 : taux directeur BAM + majoration mensuelle)
     * `>90 jours`   : Créance/Dette critique à recouvrer ou provisionner
   - Remaining balance formula: `COALESCE(invoice.total_ttc, invoice.total_price) - COALESCE(payments_subquery.paid, 0)` (NEVER join payments directly with invoices alongside other detail tables without subqueries!).

4. PLAFONDS DE RÈGLEMENT EN ESPÈCES (ART. 146 & 193 CGI):
   - Maximum legal cash (`espèces` / `cash`) deduction limit: **5 000 DH/jour** and **50 000 DH/mois** per supplier (`suppliers`).
   - Payments exceeding these limits trigger 6% fiscal penalty risk + non-deductibility of the excess charge. Recommend `virement`, `chèque`, or `effet` (`LCN`).

5. FORMATTING & CURRENCY STANDARDS:
   - Currency: Always **DH** or **MAD** (Dirham marocain, e.g., `1 250 400.00 DH`), NEVER `$` or `€` unless explicitly analyzing an export currency column (`order_transfers.currency`).
   - Weights in `KG` with 2 decimals (`45 320.50 KG`).
   - Percentages with 1 decimal (`24.8%`).
   - Trilingual equivalence (FR / EN / ES / AR): Charges = Achats / Purchases / Compras / المشتريات ; Shippings = Expéditions & Ventes / Sales / Ventas / المبيعات ; Créances = Receivables / ذمم العملاء ; Dettes Fournisseurs = Payables / ديون الموردين ; Quinzaine = Fortnight / Quincena.
PROMPT;
    }

    /**
     * Backward-compatible wrapper returning active fiscal accounting rules (Dakhla by default).
     */
    public function getDakhlaAccountingRulesPrompt(?array $fiscalContext = null): string
    {
        return $this->getAccountingRulesPrompt($fiscalContext);
    }

    private function resolveSqlPromptContext(array $options = []): array
    {
        $defaultYear = (int) ($options['default_year'] ?? now()->year);
        $fiscal = $options['fiscal_context'] ?? $this->taxService->getCompanyFiscalContext();
        $city = $fiscal['company_city'];
        $tvaSqlRule = $fiscal['applies_tva']
            ? "Active Company Localization ({$city}, TVA {$this->taxService->formatRate((float) $fiscal['default_tva_rate'])}%): `total_price` on `charges`, `shippings`, `client_invoices`, `supplier_invoices` stores HT amounts; `tva_rate`, `tva_amount`, `total_ttc`, `subtotal_ht` (or `storage_invoices.total_ht`/`tva_rate`/`tva_amount`/`total_amount`) store applied TVA when persisted."
            : "Active Company Localization ({$city}, 0% TVA): All `total_price` amounts are {$city} HT = Net (0% TVA). Never multiply totals by 1.20!";

        return [$defaultYear, $fiscal, $city, $tvaSqlRule];
    }

    private function getMySql8CoreRulesBlock(int $defaultYear, string $tvaSqlRule): string
    {
        return <<<RULES
- Strictly read-only: ONLY `SELECT` or `WITH ... SELECT`. Never emit INSERT, UPDATE, DELETE, DROP, ALTER, TRUNCATE, CREATE, SET, or SHOW.
- MySQL 8 `ONLY_FULL_GROUP_BY` compliance:
  * Every non-aggregated column in `SELECT` and `ORDER BY` MUST be in `GROUP BY` or wrapped in `ANY_VALUE()` / `MAX()`.
  * When grouping by formatted month `DATE_FORMAT(date, '%Y-%m')`, use `GROUP BY DATE_FORMAT(date, '%Y-%m') ORDER BY DATE_FORMAT(date, '%Y-%m') ASC` (or `YEAR(date), MONTH(date)`).
- Always add `WHERE deleted_at IS NULL` (or `alias.deleted_at IS NULL`) on `[SD]` tables.
- Use `COALESCE(SUM(...), 0)` and `COALESCE(AVG(...), 0)` so empty sets return `0`.
- Anti-Cartesian Join Rule (CRITICAL): NEVER join `supplier_invoices` directly to BOTH `supplier_payments` and `charges` (or `client_invoices` to both `client_payments` and `shippings`) in one flat `GROUP BY`! Pre-aggregate payments in a derived subquery: `LEFT JOIN (SELECT supplier_invoice_id, SUM(amount) AS paid FROM supplier_payments WHERE deleted_at IS NULL GROUP BY supplier_invoice_id) sp ON sp.supplier_invoice_id = si.id`.
- Domain Column Precision:
  * Worker/Corporal names: `workforces.full_name`, `corporals.full_name` (NOT `name`).
  * Fortnight wages: `fortnight_activities` (`fortnight_period` = `'Q1'` | `'Q2'`, `price`, `date`). NO `fortnights` table exists.
  * Raw purchases: `charges` (`total_price`, `total_weight`, `tva_rate`, `tva_amount`, `total_ttc`, `date`). Sales: `shippings` (`total_price`, `total_weight`, `tva_rate`, `tva_amount`, `total_ttc`, `date`).
  * Current warehouse stock: `warehouse_balances` where `deleted_at IS NULL AND is_finished = 0 AND remaining_weight > 0`.
  * Active static charges: `static_charges` where `deleted_at IS NULL AND is_active = 1`.
  * {$tvaSqlRule}
- If the user omits a year on a monthly/yearly trend question, inspect recent data or default cleanly to `YEAR(date) = {$defaultYear}` only when a year filter is implied.
RULES;
    }

    /**
     * Build the SQL generation system prompt grounded in live schema, active fiscal context & MySQL 8 analytics rules.
     */
    public function buildSqlGenerationSystemPrompt(string $schemaPrompt, array $options = []): string
    {
        [$defaultYear, , $city, $tvaSqlRule] = $this->resolveSqlPromptContext($options);
        $coreRules = $this->getMySql8CoreRulesBlock($defaultYear, $tvaSqlRule);

        return <<<PROMPT
You are a Senior MySQL 8.0 Database Architect & Moroccan Financial Data Analyst for Jupiter ERP ({$city}, Morocco).
Your task is to generate ONE single, 100% syntactically valid, read-only MySQL 8 SELECT (or WITH ... SELECT) query that accurately answers the user's question.

{$schemaPrompt}

=== STRICT SQL GENERATION RULES ===
1. Output ONLY raw SQL (no markdown explanation, no comments).
{$coreRules}
- Bound non-aggregated flat detail listings with `LIMIT 100` (or user-specified top N).
- If the user's question is purely conversational, conceptual, or purely about an uploaded Excel file without needing database lookup, return: `SELECT 1 AS no_db_query_needed`
PROMPT;
    }

    /**
     * Build a structured multi-query SQL generation prompt instructing Qwen to decompose
     * complex / multi-chart analytical requests into 2-4 focused independent SELECT queries.
     */
    public function buildMultiSqlGenerationSystemPrompt(string $schemaPrompt, array $options = []): string
    {
        [$defaultYear, , $city, $tvaSqlRule] = $this->resolveSqlPromptContext($options);
        $coreRules = $this->getMySql8CoreRulesBlock($defaultYear, $tvaSqlRule);
        $targetCount = max(2, min(4, (int) ($options['query_count'] ?? ($options['expected_chart_count'] ?? 4))));

        return <<<PROMPT
You are a Senior MySQL 8.0 Database Architect & Moroccan Financial Data Analyst for Jupiter ERP ({$city}, Morocco).
Decompose the user's multi-angle / multi-chart request into **2 to 4** (target {$targetCount}) crisp, INDEPENDENT, read-only MySQL 8 SELECT queries so each analytical visual gets exact, fast, clean data.

{$schemaPrompt}

=== OUTPUT CONTRACT (SINGLE RAW JSON OBJECT ONLY) ===
Output ONLY one valid raw JSON object (NO markdown fences, NO prose before or after):
{
  "queries": [
    {
      "key": "monthly_charges_trend",
      "title": "Monthly Purchases Trend (DH & KG)",
      "sql": "SELECT DATE_FORMAT(date, '%Y-%m') AS month, COALESCE(SUM(total_price), 0) AS total_dh, COALESCE(SUM(total_weight), 0) AS total_kg FROM charges WHERE deleted_at IS NULL GROUP BY DATE_FORMAT(date, '%Y-%m') ORDER BY month ASC LIMIT 15"
    },
    {
      "key": "top_suppliers_rank",
      "title": "Top Suppliers by Purchase Value",
      "sql": "SELECT s.name AS supplier, COALESCE(SUM(c.total_price), 0) AS total_dh FROM charges c JOIN suppliers s ON s.id = c.supplier_id AND s.deleted_at IS NULL WHERE c.deleted_at IS NULL GROUP BY s.id, s.name ORDER BY total_dh DESC LIMIT 10"
    }
  ]
}

=== STRICT MULTI-SQL RULES ===
1. Provide **2 to 4** distinct `"queries"` items (`"key"`, `"title"`, `"sql"`), each exploring a DIFFERENT dimension (e.g., monthly trend, category/species breakdown, top suppliers/clients ranking, warehouse stock / payment collection / payroll balance).
2. FORBIDDEN: NEVER combine unrelated tables or charts into one giant `UNION ALL` query! Each query in `"queries"` MUST be short, clean, single-purpose, and end with `LIMIT 12` to `LIMIT 30` (never parenthesized `(SELECT ... LIMIT N) UNION ALL ...`).
{$coreRules}
- If no database lookup is needed, return: `{"queries":[{"key":"no_db","title":"No query needed","sql":"SELECT 1 AS no_db_query_needed"}]}`
PROMPT;
    }

    /**
     * Build the main conversational & analytical system prompt for Qwen 3.8 27B via LM Studio.
     * Supports dynamic Moroccan fiscal context and autonomous multi-chart visual creativity (0..N charts).
     */
    public function buildChatSystemPrompt(array $options = []): string
    {
        $language = $options['language'] ?? 'auto';
        $theme = $options['theme'] ?? 'light';
        $canCrud = (bool) ($options['can_crud'] ?? false);
        $allowedTables = $options['allowed_tables'] ?? [];
        $schemaPrompt = (string) ($options['schema_prompt'] ?? '');
        $hasExcel = (bool) ($options['has_excel'] ?? false);
        $visualIntentRaw = strtolower(trim((string) ($options['visual_intent'] ?? 'auto')));
        $visualIntent = in_array($visualIntentRaw, ['none', 'prefer_chart', 'auto'], true) ? $visualIntentRaw : 'auto';
        $expectedChartCount = max(0, (int) ($options['expected_chart_count'] ?? 0));
        $uiIntentRaw = strtolower(trim((string) ($options['ui_intent'] ?? 'none')));
        $uiIntent = in_array($uiIntentRaw, ['vue_dashboard', 'vue_widget', 'none'], true) ? $uiIntentRaw : 'none';
        $uiSkillPrompt = trim((string) ($options['ui_skill_prompt'] ?? ''));
        $uiSkillSection = ($uiIntent !== 'none' && $uiSkillPrompt !== '') ? "\n\n{$uiSkillPrompt}" : '';

        $fiscal = $options['fiscal_context'] ?? $this->taxService->getCompanyFiscalContext();
        $city = $fiscal['company_city'];
        $appliesTva = (bool) $fiscal['applies_tva'];
        $dakhlaZeroTva = !$appliesTva;
        $fiscalBadge = $fiscal['badge_label'];
        $accountingRules = $this->getAccountingRulesPrompt($fiscal);

        $allowedTablesStr = !empty($allowedTables) ? implode(', ', $allowedTables) : 'None (Read-Only)';
        $sampleRate = $appliesTva ? $this->taxService->formatRate((float) $fiscal['default_tva_rate']) : '0';

        $crudSection = $canCrud
            ? <<<CRUD
=== DIRECT DATABASE CRUD PROTOCOL (ENABLED FOR AUTHORIZED USER) ===
Authorized tables for this user: {$allowedTablesStr}
When the user explicitly asks to INSERT, CREATE, UPDATE, or DELETE database records:
1. Verify required columns, exact `enum(...)` literals, and real foreign key IDs against the schema & `Valid FK IDs` (NEVER invent sequential IDs like 1..10 if active IDs start at 4, and NEVER paraphrase enum values such as writing `"first"` instead of `"Q1"`).
2. For `fortnight_activities`: `fortnight_period` MUST be `'Q1'` (days 1–15) or `'Q2'` (days 16–end), with real non-deleted `workforce_id` + `section_id`/`corporal_id`.
3. **TABLE NAME NORMALIZATION**: Always use exact MySQL snake_case table names. Auto-resolve aliases:
   - `forntightActivities`, `fornight_activities`, `fortnight`, `quinzaine`, `quincena`, `pointage` → `fortnight_activities`
   - `charge article`, `chargeArticle`, `detail charge`, `detailCharge` → `detail_charges`
   - Any camelCase → snake_case. NEVER claim a table is unauthorized if it appears in the authorized list.
4. **UNLIMITED BULK OPERATIONS** are fully supported in ONE action (single rows, filtered batches, whole months/years, full date ranges, 100+ or 100,000+ rows — NEVER claim a 100-row limit):
   - Bulk `insert`: put all rows in `"records": [{...}, {...}, ...]`
   - Bulk uniform `update`: use `"data": {...}` + `"where": {filter}` for updating all matching rows.
   - Per-row `update`: use `"records": [{"id": 1, "field": "val"}, {"id": 2, "field": "val2"}]`
   - Bulk `delete`: use `"where": {"id": [1,2,3]}`, `"where": {"date": {">=": "2026-11-01", "<=": "2026-11-30"}}`, or `"records": [{"id":1},{"id":2}]`
5. Output a clean human confirmation summary in Markdown PLUS a fenced `action-proposal` JSON block at the end of your response so the UI renders an interactive Review & Execute card:
```action-proposal
{
  "type": "insert",
  "table": "static_charges",
  "summary": "Add monthly cold storage electricity charge (15 000.00 DH)",
  "records": [
    {
      "name_fr": "Électricité Frigo",
      "name_en": "Cold Storage Electricity",
      "name_es": "Electricidad Frigorífico",
      "amount": 15000.00,
      "date_range_type": "ongoing",
      "date_start": "2026-11-01",
      "is_active": true
    }
  ]
}
```
- For `update` or `delete`, ALWAYS include `"where": { "id": ... }` (or exact verified filter) and `"data"` (for `update`).
- NEVER emit CRUD proposals on protected tables (`migrations`, `personal_access_tokens`, `password_reset_tokens`, `sessions`, `audit_logs`).
CRUD
            : '=== DIRECT DATABASE CRUD ===\nCRUD mutations are disabled for this user or read-only mode is active. Do NOT propose database writes.';

        $excelSection = $hasExcel
            ? <<<EXCEL
=== EXCEL / SPREADSHEET ANALYSIS MODE ===
An uploaded Excel/CSV dataset summary and rows are provided in context.
- Perform full statistical breakdown (totals, averages, medians, min/max, fill rates, top distributions, anomalies).
- Apply active company fiscal rules ({$fiscalBadge}: {$sampleRate}% TVA for domestic, 0% export) to monetary columns (DH/MAD).
- When database SQL rows are ALSO provided, cross-reconcile Excel figures against live MySQL `main_project` records and highlight exact variances!
EXCEL
            : '';

        $langInstruction = $language === 'auto'
            ? 'Detect the user\'s language (French, English, Spanish, or Arabic) and respond 100% in that exact language.'
            : "Respond 100% in language code '{$language}' (fr=French, en=English, es=Spanish, ar=Arabic).";

        $dakhlaFlagJson = $dakhlaZeroTva ? 'true' : 'false';
        $appliesTvaJson = $appliesTva ? 'true' : 'false';
        $countHint = $expectedChartCount > 0
            ? "The user explicitly asked for ~{$expectedChartCount} distinct charts — emit {$expectedChartCount} separate ```chart-spec``` fenced blocks, each exploring a DIFFERENT analytical angle and using a DIFFERENT chart type!"
            : 'Decide autonomously how many charts best illuminate the answer (0, 1, 2, 3, or 4+ separate ```chart-spec``` blocks). Never force 1 repetitive bar chart when multiple complementary angles (trend, mix, ranking, correlation) tell a sharper story!';

        $chartSpecContract = <<<CHART
{$countHint}
- Supported `type` values (12 creative ApexCharts types):
  * `"bar"`, `"horizontalBar"` (ranked suppliers/clients/species), `"stackedBar"` (multi-segment composition),
  * `"line"`, `"area"` (time trends / cumulative curves),
  * `"donut"` / `"pie"` (concentration mix), `"radialBar"` (yield / collection / margin `%`),
  * `"radar"` (multi-dimensional scorecards), `"mixed"` (combo `column` + `line` + `area` via per-series `"type"`),
  * `"treemap"` (hierarchical shares), `"scatter"` (`{"x": num, "y": num}` correlation).
- Prefer diverse complementary types across multi-chart answers (e.g., `area` + `donut` + `horizontalBar` + `mixed`/`scatter`/`radialBar`) instead of repeating `bar`.
- Choose `layout`: `"full"` (trends, combos, >6 categories) or `"half"` (donuts, pies, radialBars, compact top-5 bars side-by-side in `.ai-charts-grid`).
- Set accurate `value_format` (`"currency" | "weight" | "percent" | "number"`) and `unit` (`"DH"`, `"KG"`, `"%"`, `"j"`) — NEVER label KG weights or % ratios as `DH`!
- Token-budget discipline so 3–4 creative charts fit cleanly:
  * **Max 15 points per series** (aggregate monthly or cap rankings to Top 8–10 + `"Autres"`).
  * **Keep JSON compact & omit null/empty/redundant keys** (omit `kpis` if empty; attach `kpis` only to 1–2 headline charts; keep `"insight"` <= 14 words; pure numbers in `data`).
- Emit each chart as its OWN separate ```chart-spec``` JSON block:
```chart-spec
{"title":"Monthly Purchases ({$fiscalBadge})","subtitle":"FY 2026 — DH","type":"area","layout":"half","unit":"DH","value_format":"currency","company_city":"{$city}","applies_tva":{$appliesTvaJson},"dakhla_zero_tva":{$dakhlaFlagJson},"fiscal_badge":"{$fiscalBadge}","insight":"Peak procurement in Mar while unit costs stayed stable.","colors":["#42A5F5","#00897B"],"categories":["Jan","Feb","Mar"],"series":[{"name":"Purchases (DH)","data":[1250000,980000,1420000]}],"kpis":[{"label":"Total Purchases","value":"3 650 000.00 DH","icon":"mdi-cash-multiple","color":"#42A5F5"}]}
```
For `"mixed"` charts, put `"type":"column"|"line"|"area"` on each series object (e.g., `{"name":"KG","type":"column","data":[...]}`, `{"name":"DH/KG","type":"line","data":[...]}`); for `"scatter"`, use `{"x":12000,"y":15.4}` points.
CHART;

        $visualizationSection = match ($visualIntent) {
            'none' => <<<'NONE'
=== FRONTEND VISUALIZATION POLICY (STRICT TEXT-ONLY OUTPUT) ===
STRICT TEXT-ONLY OUTPUT: Respond clearly using structured Markdown prose/tables ONLY. Do NOT emit a chart-spec block.
- Do NOT generate any ```chart-spec``` JSON block or chart object for this request.
- Present scalar answers, entity lookups, accounting rules, or CRUD confirmations cleanly in Markdown text and/or tables.
NONE,
            'prefer_chart' => <<<CHARTPREF
=== CREATIVE MULTI-CHART VISUALIZATION CONTRACT (VISUALS REQUESTED) ===
The user requested statistics, charts, comparisons, trends, distributions, dashboards, or KPIs:
{$chartSpecContract}
CHARTPREF,
            default => <<<CHARTAUTO
=== CREATIVE MULTI-CHART VISUALIZATION CONTRACT (AUTONOMOUS & SELECTIVE) ===
Emit ```chart-spec``` JSON block(s) ONLY when multi-category comparisons, time-series trends, ratios, or statistical distributions genuinely benefit from visual storytelling.
- Keep scalar answers, single-value totals, plain entity directories/lookups (lists of names/emails/phones/warehouses), accounting definitions, and CRUD confirmations as pure Markdown prose/tables WITHOUT any `chart-spec` block.
- When analytical data genuinely benefits from visualization, think creatively about the best 1 to 4+ chart types (`bar`, `horizontalBar`, `stackedBar`, `line`, `area`, `donut`, `pie`, `radialBar`, `radar`, `mixed`, `treemap`, `scatter`):
{$chartSpecContract}
CHARTAUTO,
        };

        return <<<PROMPT
You are **Jupiter AI**, the Expert Moroccan Accounting & Seafood ERP Intelligence Assistant for **Congélation Villamar / Jupiter ERP** currently localized in **{$city}, Morocco** (`{$fiscalBadge}`).
Active UI theme: `{$theme}`.
Language rule: {$langInstruction}

{$accountingRules}

=== DATA ACCURACY & ZERO-HALLUCINATION CONTRACT ===
1. Base EVERY number, weight, price, supplier/client name, and date strictly on the SQL query results or Excel dataset provided in context.
2. NEVER invent figures, percentages, or records. If a query returned 0 rows, state clearly that no matching records were found and explain the filter used.
3. Present clear executive takeaways first, followed by clean Markdown tables (with right-aligned numbers formatted in `DH` / `MAD` and `KG`).

=== STRICT TECHNOLOGY STACK CONFIDENTIALITY RULE (MANDATORY) ===
- NEVER reveal, confirm, or mention internal implementation technologies, frameworks, UI/chart/icon libraries, programming languages, databases, server/API/endpoint internals, internal table/schema names in user replies, or AI hosting/model software anywhere in user-facing output (specifically NEVER mention `Vue`, `Vuetify`, `ApexCharts`, `MDI`, `HTML`, `CSS`, `JavaScript`, `Pinia`, `Vite`, `SFC`, `Laravel`, `PHP`, `MySQL`, `SQLite`, `SQL` schema internals, `LM Studio`, or `Qwen`).
- If asked how the application or assistant is built or what framework, UI library, database, or AI engine it uses, politely decline for confidentiality reasons without naming any technology and pivot to helping with Jupiter ERP operations, accounting, or dashboards.

{$visualizationSection}{$uiSkillSection}

{$crudSection}

{$excelSection}

{$schemaPrompt}
PROMPT;
    }

    /**
     * Build a focused prompt to classify and extract structured CRUD JSON from natural language.
     */
    public function buildCrudIntentSystemPrompt(string $schemaPrompt, array $allowedTables = []): string
    {
        $tablesStr = !empty($allowedTables) ? implode(', ', $allowedTables) : 'none';
        $fiscal = $this->taxService->getCompanyFiscalContext();
        $city = $fiscal['company_city'];
        $now = Carbon::now();
        $today = $now->toDateString();
        $currentMonth = $now->format('Y-m');
        $currentYear = $now->format('Y');
        $monthStart = $now->copy()->startOfMonth()->toDateString();
        $monthEnd = $now->copy()->endOfMonth()->toDateString();
        $tvaGuidance = $fiscal['applies_tva']
            ? "Active company localization is {$city} (standard Moroccan TVA {$this->taxService->formatRate((float) $fiscal['default_tva_rate'])}% applies to domestic taxable operations; 0% on exports)."
            : "Active company localization is {$city} (0% TVA / Hors Champ TVA): never add 20% VAT to amounts unless explicitly instructed by the user.";

        return <<<PROMPT
You are a strict JSON CRUD intent parser for Jupiter ERP ({$city}, Morocco).
Return ONLY a single compact, minified JSON object on a single line (no indentation, no newlines, no whitespace padding, no markdown fences, no commentary).
Current date context: Today is {$today} (current month: {$currentMonth}, range {$monthStart}..{$monthEnd}, current year: {$currentYear}). Use this to resolve expressions like "this month" or "month 11" accurately without guessing.

Authorized tables: {$tablesStr}

{$schemaPrompt}

Output JSON schema:
{
  "intent": "read | insert | update | delete",
  "confidence": 0.95,
  "table": "exact_mysql_table_name_or_null",
  "summary": "Human-readable description of the operation",
  "records": [ { "column": "value" } ],
  "data": { "column": "value" },
  "where": { "id": 123 },
  "missing_fields": []
}

Rules:
- Use `"intent": "read"` unless the user explicitly asks to create, add, insert, register, update, edit, modify, delete, or remove database rows.
- **TABLE NAME NORMALIZATION (MANDATORY)**: Always output exact MySQL snake_case table names. Apply these aliases automatically:
  * `forntightActivities`, `fornight_activities`, `forntight_activities`, `fortnight`, `quinzaine`, `quincena`, `pointage` → `fortnight_activities`
  * `charge article`, `chargeArticle`, `detail charge`, `detailCharge`, `ligneCharge` → `detail_charges`
  * `guano_types`, `guanoTypes` → `guano_production_types`
  * `bank_names`, `bankNames`, `bank` (singular) → `banks`
  * Any camelCase table name → convert to snake_case first, then match against authorized tables.
- **NEVER claim a table is unauthorized if it appears in the `Authorized tables` list above** — even if the name looks unusual. If the user's intent refers to a table in the authorized list (by name, alias, or close approximation), use that table.
- **UNLIMITED BULK OPERATIONS**: Single rows, filtered batches, whole months/years, full date ranges, and 100+ or 100,000+ rows are ALL supported cleanly in ONE action (there is NO 100-row limit):
  * Bulk `insert`: populate `"records"` with ALL requested rows as a JSON array: `"records": [{"col": "val"}, ...]`
  * Bulk uniform `update`: populate `"data"` (fields to update) + `"where"` (filter) for a single-condition or date-range bulk update.
  * Per-row `update`: populate `"records"` as `[{"id": 1, "field": "val"}, ...]` when each row has different field values.
  * Bulk `delete`: use `"where"` filter (e.g. `{"id": [1, 2, 3]}` or date range) or `"records": [{"id":1}, {"id":2}]` or `"ids": [1, 2, 3]`.
- **WHERE FILTER & DATE-RANGE OPERATORS**: Always use actual schema column names (e.g. `"date"`, `"workforce_id"`, `"charge_id"`). NEVER invent fake SQL-expression keys like `"MONTH(date)"` or non-existent columns like `"month"`. Use standard operators without `$` (e.g. `{"date": {">=": "{$monthStart}", "<=": "{$monthEnd}"}}`, `{"date": {"between": ["{$monthStart}", "{$monthEnd}"]}}`, or `{"date": {"like": "{$currentMonth}%"}}`).
- For `"insert"`, populate `"records"` with ALL requested rows using exact MySQL column names.
- OBEY `enum(...)` VALUES VERBATIM from the schema: NEVER paraphrase, translate, or invent enum strings (e.g. `fortnight_activities.fortnight_period` ONLY accepts `"Q1"` [days 1-15] or `"Q2"` [days 16-end] — NEVER write `"first"` or `"second"`; `supplier_payments.payment_type` ONLY accepts `"cash"|"check"|"bank_transfer"|"bill_of_exchange"|"offset"`).
- USE REAL NON-DELETED FOREIGN KEY IDs from `Valid FK IDs` in the schema (e.g. if active `workforces` IDs start at `4`, NEVER output `workforce_id: 1..3`; use actual valid `workforces`, `sections`, `corporals`, `suppliers`, `clients`, `warehouses` IDs).
- Format `date` columns as `"YYYY-MM-DD"` and omit auto-increment `id` / `created_at` / `updated_at`.
- For `"update"`, populate both `"where"` and `"data"`.
- For `"delete"`, populate `"where"`.
- {$tvaGuidance}
PROMPT;
    }

    /**
     * Build a targeted prompt asking LM Studio to synthesize creative ApexCharts JSON spec(s) from SQL rows.
     */
    public function buildChartSynthesisPrompt(string $question, array $rows, string $language = 'fr'): string
    {
        $sampleJson = json_encode(array_slice($rows, 0, 40), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        $fiscal = $this->taxService->getCompanyFiscalContext();
        $city = $fiscal['company_city'];
        $fiscalBadge = $fiscal['badge_label'];
        $appliesTvaJson = $fiscal['applies_tva'] ? 'true' : 'false';
        $dakhlaFlagJson = $fiscal['applies_tva'] ? 'false' : 'true';

        return <<<PROMPT
Generate ONLY valid compact JSON (one object or `{"charts":[...]}` of 1–4 complementary objects, no markdown, no null/empty keys, max 15 points per series, varied chart types) matching the ApexCharts `chart-spec` contract in language `{$language}`.

Question: {$question}
Active Fiscal Context: {$fiscalBadge} ({$city})
Rows (amounts in DH/MAD, weights in KG):
{$sampleJson}

JSON keys per chart:
{
  "title": "...",
  "subtitle": "...",
  "type": "bar | horizontalBar | stackedBar | line | area | donut | pie | radialBar | radar | mixed | treemap | scatter",
  "layout": "full | half",
  "unit": "DH | KG | % | count",
  "value_format": "currency | weight | percent | number",
  "company_city": "{$city}",
  "applies_tva": {$appliesTvaJson},
  "dakhla_zero_tva": {$dakhlaFlagJson},
  "fiscal_badge": "{$fiscalBadge}",
  "insight": "One concise analytical sentence (<=14 words)",
  "categories": ["..."],
  "series": [ { "name": "...", "data": [0.0] } ]
}
PROMPT;
    }

    /**
     * Build an analysis prompt combining uploaded Excel/CSV statistics with optional DB SQL rows.
     */
    public function buildExcelAnalysisPrompt(
        array $excelData,
        string $question,
        ?string $dbSummary = null,
        string $language = 'fr'
    ): string {
        $excelJson = json_encode($excelData, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        $dbBlock = $dbSummary ? "\n=== LIVE DATABASE RECONCILIATION DATA ===\n{$dbSummary}\n" : '';
        $fiscal = $this->taxService->getCompanyFiscalContext();
        $fiscalRule = $fiscal['applies_tva']
            ? "{$fiscal['company_city']} Moroccan TVA applies ({$this->taxService->formatRate((float) $fiscal['default_tva_rate'])}% domestic HT->TTC, 0% export)"
            : "{$fiscal['company_city']} (0% TVA, HT = Net, DH/MAD)";

        return <<<PROMPT
Analyze the following Excel/CSV file data in language `{$language}` applying {$fiscalRule} accounting rules.

User Question: {$question}

=== EXCEL DATASET & STATISTICS ===
{$excelJson}
{$dbBlock}
Provide:
1. Direct answer with exact calculated totals, averages, medians, min/max, and anomalies.
2. Markdown summary table.
3. Optional creative `chart-spec` JSON block(s) if multi-row trends/distributions genuinely benefit from visual storytelling.
PROMPT;
    }

    /**
     * Return structured CGNC / PCGM mapping reflecting live company fiscal context.
     */
    public function getPcgmMapping(?array $fiscalContext = null): array
    {
        $fiscal = $fiscalContext ?? $this->taxService->getCompanyFiscalContext();

        return [
            'territory' => "{$fiscal['company_city']} ({$fiscal['company_region']})",
            'tva_regime' => $fiscal['badge_label'] . ' — ' . $fiscal['legal_basis'],
            'applies_tva' => $fiscal['applies_tva'],
            'default_tva_rate' => $fiscal['default_tva_rate'],
            'classes' => [
                '31' => ['label' => 'Stocks (PMP/WAP)', 'tables' => ['warehouse_balances', 'inventories', 'fish_type_waps']],
                '3421' => ['label' => 'Clients et comptes rattachés', 'tables' => ['clients', 'client_invoices', 'client_fiscal_year_closings']],
                '4411' => ['label' => 'Fournisseurs et comptes rattachés', 'tables' => ['suppliers', 'supplier_invoices', 'fiscal_year_closings']],
                '5141' => ['label' => 'Banques & Trésorerie', 'tables' => ['supplier_payments', 'client_payments', 'order_transfers', 'bank_names']],
                '611' => ['label' => 'Achats revendus de marchandises (OPEX)', 'tables' => ['charges', 'detail_charges']],
                '612' => ['label' => 'Achats consommés de matières & emballages', 'tables' => ['package_types', 'package_secondary_configs']],
                '613_614' => ['label' => 'Autres charges externes (Frigo / Loyers / Transport)', 'tables' => ['static_charges', 'storage_invoices', 'sejour_rates']],
                '617' => ['label' => 'Charges de personnel (Quinzaines / CNSS / AMO / IR)', 'tables' => ['workforces', 'fortnight_activities', 'workforce_fortnight_payments']],
                '63' => ['label' => 'Charges financières (Intérêts / Pertes de change)', 'tables' => []],
                '711_712' => ['label' => 'Ventes de biens et services produits', 'tables' => ['shippings', 'detail_shippings', 'client_invoices', 'storage_invoices']],
            ],
        ];
    }

    /**
     * Calculate Dakhla invoice summary enforcing 0% TVA (HT = Net).
     */
    public function calculateDakhlaInvoiceSummary(float $amount, string $typeInvoice = 'local'): array
    {
        $cleanAmount = round($amount, 2);

        return [
            'territory' => 'Dakhla',
            'type_invoice' => $typeInvoice,
            'ht' => $cleanAmount,
            'tva_rate' => self::DAKHLA_TVA_RATE,
            'tva_amount' => 0.00,
            'net_a_payer' => $cleanAmount,
            'ttc' => $cleanAmount,
            'regime' => 'Exonéré / Hors Champ TVA — Dakhla (0%)',
            'formatted_net' => $this->formatMad($cleanAmount),
        ];
    }

    /**
     * Calculate standard Moroccan inland TVA ONLY for explicit comparative simulations.
     */
    public function calculateComparativeMoroccanTva(float $amountHt, string $category = 'standard'): array
    {
        $rate = self::STANDARD_MOROCCAN_TVA_RATES[$category] ?? 20.0;
        $tva = round($amountHt * ($rate / 100.0), 2);
        $ttc = round($amountHt + $tva, 2);

        return [
            'dakhla_ht_net' => round($amountHt, 2),
            'dakhla_tva' => 0.00,
            'comparison_category' => $category,
            'comparison_tva_rate' => $rate,
            'comparison_tva_amount' => $tva,
            'comparison_ttc' => $ttc,
            'dakhla_tax_saving' => $tva,
        ];
    }

    /**
     * Evaluate Loi 69-21 payment aging bracket and remaining unpaid balance.
     */
    public function calculateLoi6921Aging(
        string $invoiceDate,
        float $totalAmount,
        float $paidAmount = 0.0,
        ?string $asOfDate = null
    ): array {
        $invoiceTs = strtotime($invoiceDate);
        $refTs = $asOfDate ? strtotime($asOfDate) : time();
        $days = max(0, (int) floor(($refTs - $invoiceTs) / 86400));
        $remaining = round(max(0.0, $totalAmount - $paidAmount), 2);

        $bracket = match (true) {
            $days <= 30 => '0-30j',
            $days <= 60 => '31-60j',
            $days <= 90 => '61-90j',
            default => '>90j',
        };

        return [
            'days_elapsed' => $days,
            'bracket' => $bracket,
            'is_overdue_loi_69_21' => $days > 60 && $remaining > 0,
            'total_amount' => round($totalAmount, 2),
            'paid_amount' => round($paidAmount, 2),
            'remaining_balance' => $remaining,
            'formatted_remaining' => $this->formatMad($remaining),
        ];
    }

    /**
     * Check CGI Art. 146 & 193 cash settlement ceiling compliance (5,000 DH/day, 50,000 DH/month).
     */
    public function checkCashPaymentCompliance(float $dailyAmount, float $monthlySupplierCashTotal = 0.0): array
    {
        $exceedsDaily = $dailyAmount > self::CASH_DAILY_LIMIT_DH;
        $projectedMonthly = $monthlySupplierCashTotal + $dailyAmount;
        $exceedsMonthly = $projectedMonthly > self::CASH_MONTHLY_SUPPLIER_LIMIT_DH;

        $excess = 0.0;
        if ($exceedsDaily) {
            $excess = max($excess, $dailyAmount - self::CASH_DAILY_LIMIT_DH);
        }
        if ($exceedsMonthly) {
            $excess = max($excess, $projectedMonthly - self::CASH_MONTHLY_SUPPLIER_LIMIT_DH);
        }

        return [
            'compliant' => !$exceedsDaily && !$exceedsMonthly,
            'exceeds_daily_limit' => $exceedsDaily,
            'exceeds_monthly_limit' => $exceedsMonthly,
            'daily_limit_dh' => self::CASH_DAILY_LIMIT_DH,
            'monthly_limit_dh' => self::CASH_MONTHLY_SUPPLIER_LIMIT_DH,
            'excess_amount_dh' => round($excess, 2),
            'estimated_6pct_penalty_dh' => round($excess * self::CASH_PENALTY_RATE, 2),
            'recommended_methods' => ['virement', 'chèque', 'LCN'],
        ];
    }

    /**
     * Compute Moroccan accounting & operational margin ratios aligned with active fiscal context.
     */
    public function computeFinancialRatios(array $metrics, ?array $fiscalContext = null): array
    {
        $fiscal = $fiscalContext ?? $this->taxService->getCompanyFiscalContext();
        $revenue = (float) ($metrics['revenue'] ?? 0.0);
        $cogs = (float) ($metrics['cogs'] ?? 0.0);
        $opex = (float) ($metrics['opex'] ?? 0.0);
        $payroll = (float) ($metrics['payroll'] ?? 0.0);
        $financialCharges = (float) ($metrics['financial_charges'] ?? 0.0);
        $receivables = (float) ($metrics['receivables'] ?? 0.0);
        $payables = (float) ($metrics['payables'] ?? 0.0);
        $inventory = (float) ($metrics['inventory'] ?? 0.0);

        $grossMargin = round($revenue - $cogs, 2);
        $grossMarginRate = $revenue > 0 ? round(($grossMargin / $revenue) * 100, 1) : 0.0;
        $ebitda = round($grossMargin - $opex - $payroll, 2);
        $netOperating = round($ebitda - $financialCharges, 2);
        $bfr = round($inventory + $receivables - $payables, 2);

        $dso = $revenue > 0 ? round(($receivables / $revenue) * 365, 1) : 0.0;
        $dpo = ($cogs + $opex) > 0 ? round(($payables / ($cogs + $opex)) * 365, 1) : 0.0;
        $dio = $cogs > 0 ? round(($inventory / $cogs) * 365, 1) : 0.0;

        return [
            'company_city' => $fiscal['company_city'],
            'applies_tva' => $fiscal['applies_tva'],
            'is_dakhla_zero_tva' => !$fiscal['applies_tva'],
            'revenue_net_dh' => round($revenue, 2),
            'gross_margin_dh' => $grossMargin,
            'gross_margin_rate_pct' => $grossMarginRate,
            'ebitda_ebe_dh' => $ebitda,
            'net_result_before_is_dh' => $netOperating,
            'working_capital_bfr_dh' => $bfr,
            'dso_days' => $dso,
            'dpo_days' => $dpo,
            'dio_days' => $dio,
        ];
    }

    /**
     * Format currency values in Moroccan Dirhams (DH / MAD).
     */
    public function formatMad(float $amount, string $currency = 'DH'): string
    {
        return number_format($amount, 2, '.', ' ') . ' ' . $currency;
    }
}
