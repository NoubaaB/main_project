<?php

namespace App\Services;

use Illuminate\Support\Str;

/**
 * Senior Frontend Architect skill service enabling Jupiter AI to generate, extract,
 * sanitize, and deterministically synthesize interactive native Vue 3 + Vuetify 3 +
 * ApexCharts + MDI Icon dashboards/widgets inside ```vue-ui fenced blocks.
 */
class AiFrontendUiSkillService
{
    private const BLOCKED_EXPR_ALWAYS_RE = '/\b(?:window|document|globalThis|self|top|parent|frames|navigator|location|history|Reflect|Proxy|Function|AsyncFunction|GeneratorFunction|eval|execScript|setTimeout|setInterval|setImmediate|constructor|__proto__|prototype|localStorage|sessionStorage|indexedDB|cookie|XMLHttpRequest|fetch|WebSocket|EventSource|import|require|process|alert|confirm|prompt|innerHTML|outerHTML|appContext)\b/i';

    private const BLOCKED_VUE_INTERNAL_RE = '/(?:^|[^\w$])\$(?:el|root|parent|refs|options|slots|attrs|emit|forceUpdate)\b|\b_ctx\b|\bthis\s*\.\s*\$|\$\s*\./i';

    private const BLOCKED_DANGEROUS_SCHEME_RE = '/(?:javascript|vbscript|data\s*:\s*text\/html|data\s*:\s*application\/xhtml)/i';

    private const MODULE_PALETTE = ['#42A5F5', '#00897B', '#E65100', '#4643a0', '#00838F', '#a21ee5', '#6D4C41', '#F9A825'];

    private MoroccanTaxService $taxService;

    public function __construct(?MoroccanTaxService $taxService = null)
    {
        $this->taxService = $taxService ?? app(MoroccanTaxService::class);
    }

    /**
     * Determine whether the prompt explicitly asks for text-only / no-UI output.
     */
    public function isExplicitTextOnlyOrNoUiRequest(string $question): bool
    {
        $lower = mb_strtolower(trim($question), 'UTF-8');

        if (preg_match(
            '/\b(text\s+only|only\s+text|just\s+text|plain\s+text|en\s+texte|seulement\s+texte|texte\s+uniquement|solo\s+texto|نص\s*فقط|no\s+ui|sans\s+interface|no\s+widgets?|no\s+ui\s+cards?)\b/ui',
            $lower
        )) {
            return true;
        }

        $noChart = (bool) preg_match(
            '/\b(no\s+charts?|without\s+(?:a\s+)?charts?|no\s+graphs?|without\s+(?:a\s+)?graphs?|no\s+visuals?|sans\s+graphiques?|pas\s+de\s+graphiques?|aucun\s+graphique|sin\s+gr[aá]ficos?|sin\s+diagramas?|بدون\s*رسم|بدون\s*مخطط)\b/ui',
            $lower
        );

        return $noChart && !$this->isExplicitVueComponentRequest($question);
    }

    /**
     * Detect whether the user explicitly requests a dashboard, KPI layout, Vue/Vuetify UI,
     * interactive cards/buttons, or ApexCharts UI layout.
     */
    public function isExplicitUiDashboardRequest(string $question): bool
    {
        $lower = mb_strtolower(trim($question), 'UTF-8');

        return (bool) preg_match(
            '/\b(dashboards?|tableau(?:x)?\s+de\s+bord|cuadros?\s+de\s+mando|tablas?\s+de\s+mando|panel(?:es)?\s+de\s+control|لوحة\s*(?:ال)?تحكم|لوحة\s*المؤشرات|'
            . 'kpis?|key\s+performance|indicateurs?\s+cl[eé]s?|indicadores?\s+clave|executive\s+(?:summary|overview|panel|view)|cockpit|scorecards?|'
            . 'vue(?:\s*3|\.?js)?|vuetify|apexcharts?|vue3-apexcharts|mdi(?:\s+icons?|\s+ic[oô]nes?|\-[a-z0-9-]+)?|'
            . 'ui\s*\/?\s*ux|ui\s+(?:layout|design|components?|cards?|panels?|views?|widgets?)|native\s+(?:vue|ui|components?)|'
            . 'interactive\s+(?:ui|layout|cards?|buttons?|widgets?|panels?|views?|dashboards?|tables?|reports?)|'
            . '(?:kpi|metric|summary|stat|vuetify|vue|interactive|action|analytics)\s+cards?|'
            . 'cards?\s+(?:and|&|with|et|avec|y|con)\s+buttons?|buttons?\s+(?:and|&|with|et|avec|y|con)\s+cards?|'
            . 'v-card|v-btn|v-tabs|v-table|v-sparkline|v-progress)\b/ui',
            $lower
        );
    }

    /**
     * Detect explicit Vue/Vuetify UI component requests (cards/buttons/layouts) even on 0/1-row non-CRUD prompts.
     */
    public function isExplicitVueComponentRequest(string $question): bool
    {
        $lower = mb_strtolower(trim($question), 'UTF-8');

        return (bool) preg_match(
            '/\b(vue(?:\s*3|\.?js)?|vuetify|apexcharts?|vue3-apexcharts|mdi(?:\s+icons?|\s+ic[oô]nes?|\-[a-z0-9-]+)?|'
            . 'ui\s*\/?\s*ux|ui\s+(?:layout|design|components?|cards?|panels?|views?|widgets?)|native\s+(?:vue|ui|components?)|'
            . 'interactive\s+(?:ui|layout|cards?|buttons?|widgets?|panels?|views?|dashboards?)|'
            . '(?:kpi|metric|summary|stat|vuetify|vue|interactive|action)\s+cards?|'
            . 'cards?\s+(?:and|&|with|et|avec|y|con)\s+buttons?|buttons?\s+(?:and|&|with|et|avec|y|con)\s+cards?|'
            . 'dashboards?|tableau(?:x)?\s+de\s+bord|cuadros?\s+de\s+mando|panel(?:es)?\s+de\s+control|لوحة\s*(?:ال)?تحكم|'
            . 'v-card|v-btn|v-tabs|v-table)\b/ui',
            $lower
        );
    }

    /**
     * Distinguish "create/add/build a dashboard / UI card / KPI view / chart" from DB CRUD mutations
     * so UI generation prompts do not get misrouted to the SQL INSERT/UPDATE/DELETE classifier.
     */
    public function isUiOrChartCreationWithoutCrud(string $question): bool
    {
        $lower = mb_strtolower(trim($question), 'UTF-8');

        if (preg_match(
            '/\b(insert|update|edit|modify|delete|remove|drop|bulk|batch|mass|records?|rows?|lignes?|database|base\s+de\s+donn[eé]es|tables?|into|dans\s+la\s+table|'
            . 'ins[eé]rer|modifier|mettre\s*[àa]\s*jour|supprimer|effacer|enlever|retirer|'
            . 'insertar|actualizar|modificar|eliminar|borrar|quitar|أضف|عدل|حدث|احذف)\b/ui',
            $lower
        )) {
            return false;
        }

        return (bool) preg_match(
            '/\b(?:create|build|make|design|generate|add|show|cr[eé]er|cr[eé]e|ajouter|ajoute|g[eé]n[eé]rer|concevoir|crear|a[nñ]adir|dise[nñ]ar|generar)\b'
            . '(?:\s+\S+){0,5}\s+'
            . '(?:dashboards?|tableau(?:x)?\s+de\s+bord|cuadros?\s+de\s+mando|panel(?:es)?\s+de\s+control|kpis?|charts?|graphs?|graphiques?|gr[aá]ficos?|'
            . 'vue|vuetify|apexcharts?|ui\s*\/?\s*ux|ui|widgets?|cards?|cartes?|tarjetas?|buttons?|boutons?|botones|reports?|rapports?|views?|layouts?|scorecards?)\b/ui',
            $lower
        );
    }

    /**
     * Heuristic check for explicit DB write mutations inside prompt text.
     */
    public function looksLikeCrudMutation(string $question): bool
    {
        if ($this->isUiOrChartCreationWithoutCrud($question)) {
            return false;
        }

        return (bool) preg_match(
            '/\b(insert|create|add|register|store|update|edit|modify|change|set|delete|remove|drop|bulk|batch|several|multiple|mass|'
            . 'ajouter|ajoute|créer|crée|cree|insérer|insere|enregistrer|modifier|modifie|mettre\s*à\s*jour|'
            . 'supprimer|supprime|effacer|enlever|retirer|plusieurs|'
            . 'crear|añadir|anadir|insertar|actualizar|modificar|eliminar|borrar|quitar|varios|'
            . 'أضف|انشئ|عدل|حدث|احذف)\b/ui',
            $question
        );
    }

    /**
     * Detect EN/FR/ES/AR questions asking what technology, framework, language,
     * frontend, backend, database, charting/UI library, or AI engine the app/assistant
     * is built with — without matching normal ERP analytics or dashboard requests.
     */
    public function isTechStackDisclosureQuestion(string $question): bool
    {
        $clean = trim(preg_replace('/\s+/', ' ', $question) ?? '');
        if ($clean === '') {
            return false;
        }

        // 1. Explicit tech-stack / source-code / architecture meta-questions
        if (preg_match(
            '/\b(tech(?:nology|nologies)?\s+stack|software\s+stack|stack\s+technique|stack\s+tecnol[oó]gico|'
            . 'architecture\s+(?:technique|logicielle|applicative)|technical\s+stack|technical\s+architecture|'
            . 'source\s+code|code\s+source|c[oó]digo\s+fuente|under\s+the\s+hood|sous\s+le\s+capot)\b/ui',
            $clean
        )) {
            return true;
        }

        // 2. "What / which / how ... built with / powered by / running on ..."
        if (preg_match(
            '/\b(?:what|which|how|tell\s+(?:me|us)|explain|describe|list|reveal|disclose|'
            . 'quel(?:le)?s?|avec\s+quel(?:le)?s?|comment|dis-moi|'
            . 'qu[eé]|con\s+qu[eé]|cu[aá]l(?:es)?|c[oó]mo|dime)\b'
            . '[\s\S]{0,110}\b(?:'
            . 'built\s+(?:with|on|in|using)|made\s+(?:with|in)|powered\s+by|developed\s+(?:with|in|using)|'
            . 'implemented\s+(?:with|in)|running\s+on|hosted\s+on|'
            . 'construit(?:e)?\s+(?:avec|en|sur)|d[eé]velopp[eé](?:e)?\s+(?:avec|en|sur)|bas[eé](?:e)?\s+sur|propuls[eé](?:e)?\s+par|'
            . 'construid[ao]\s+(?:con|en|sobre)|desarrollad[ao]\s+(?:con|en|usando)|basad[ao]\s+en'
            . ')\b/ui',
            $clean
        ) || preg_match(
            '/(?:ما(?:\s*هي|\s*هو)?|بأي|كيف)[\s\S]{0,90}(?:مبني|تم\s*(?:بناؤه|تطويره|تصميمه)|مصمم\s*ب|يعتمد\s*عليه|تعمل\s*ب)/ui',
            $clean
        )) {
            return true;
        }

        // 2b. "written in" only when referencing app/system/code/programming
        if (preg_match(
            '/\b(?:app|application|system|erp|jupiter|platform|website|site|assistant|software|backend|frontend|codebase|code)\b[\s\S]{0,50}\bwritten\s+in\b/ui',
            $clean
        )) {
            return true;
        }

        // 3. Questions directly asking about internal technology categories
        $hasInquiry = (bool) preg_match(
            '/\?|^(?:what|which|tell|describe|list|explain|reveal|are|do|does|is|can\s+you\s+tell|quel|quelle|quels|quelles|est-ce|comment|qu[eé]|cu[aá]l|cu[aá]les|c[oó]mo|ما|أي|هل)\b/ui',
            $clean
        );

        if ($hasInquiry && preg_match(
            '/\b(?:'
            . 'frameworks?|cadriciels?|'
            . '(?:ui|component|chart(?:ing)?|graph(?:ing)?|icon|frontend|backend|css|js|javascript)\s+(?:librar(?:y|ies)|frameworks?|toolkits?|packages?|engines?|tech(?:nology|nologies)?)|'
            . 'biblioth[eè]ques?\s+(?:ui|d\'interface|graphiques?|de\s+graphiques|d\'ic[oô]nes|js|css)|'
            . 'librairies?\s+(?:ui|graphiques?|de\s+graphiques|d\'ic[oô]nes|js|css)|'
            . 'librer[ií]as?\s+(?:ui|de\s+interfaz|gr[aá]ficas?|de\s+gr[aá]ficos|de\s+[ií]conos)|'
            . 'bibliotecas?\s+(?:ui|de\s+gr[aá]ficos)|'
            . '(?:programming|coding|server|backend|frontend)\s+languages?|langages?\s+de\s+programmation|lenguajes?\s+de\s+programaci[oó]n|'
            . 'state\s+management|bundlers?|build\s+tools?|sgbd|rdbms|dbms|'
            . '(?:database|db)\s+(?:engine|system|software|server|tech(?:nology|nologies)?|management\s+system|vendor)|'
            . 'moteur\s+(?:de\s+)?base\s+de\s+donn[eé]es|motor\s+de\s+base\s+de\s+datos|'
            . '(?:ai|llm)\s+(?:engine|model|backend|provider|server|runtime|stack)|language\s+model|'
            . 'moteur\s+(?:ia|d\'ia|llm)|mod[eè]le\s+(?:ia|d\'ia|de\s+langage)|motor\s+(?:de\s+)?ia|modelo\s+(?:de\s+)?(?:ia|lenguaje)'
            . ')\b/ui',
            $clean
        )) {
            return true;
        }

        if (preg_match(
            '/(?:إطار\s*ال?عمل|أطر\s*ال?عمل|لغة\s*البرمجة|لغات\s*البرمجة|مكتبة\s*(?:الواجهة|الرسوم(?:\s*البيانية)?|الأيقونات)|الواجهة\s*الأمامية|الواجهة\s*الخلفية|محرك\s*(?:قاعدة\s*البيانات|الذكاء\s*الاصطناعي)|نموذج\s*(?:الذكاء\s*الاصطناعي|اللغة)|التقنيات\s*(?:المستخدمة|التي))/ui',
            $clean
        )) {
            return true;
        }

        // 4. Questions asking what database / frontend / backend / technologies the app uses
        if (!preg_match('/\b(?:database|base\s+de\s+donn[eé]es|base\s+de\s+datos)\s+(?:tables?|columns?|rows?|records?|entries|charges?|shippings?|invoices?)\b/ui', $clean)
            && (preg_match(
                '/\b(?:what|which|quel(?:le)?s?|qu[eé]|cu[aá]l(?:es)?)(?:\s+(?:kind|type|sort|genre|tipo)\s+(?:of|de))?'
                . '(?:\s+(?:frontend|backend|ui|chart|programming|coding|ai))?\s+'
                . '(?:tech(?:nology|nologies)?|technologie(?:s)?|tecnolog[ií]a(?:s)?|database|base\s+de\s+donn[eé]es|base\s+de\s+datos|frontend|front-end|backend|back-end|engine|moteur|motor)\b'
                . '[\s\S]{0,60}\b(?:app|application|system|erp|jupiter|platform|website|site|assistant|you|vous|use|uses|used|using|utilise|utilisez|usa|usan|built|powered|running|here|ici|aqu[ií])\b/ui',
                $clean
            ) || preg_match(
                '/(?:ما(?:\s*هي|\s*هو)?|بأي)\s+(?:تقنية|تقنيات|قاعدة\s*ال?بيانات|واجهة|محرك|نموذج)[\s\S]{0,50}(?:التطبيق|النظام|المساعد|تستخدم|مبني|يعتمد)/ui',
                $clean
            ))
        ) {
            return true;
        }

        // 5. Direct probe naming specific stack technologies (excluding dashboard/chart build commands)
        $isAnalyticsOrDashboardBuild = (bool) preg_match(
            '/\b(?:create|build|make|design|generate|show|give|plot|draw|display|render|cr[eé]er|g[eé]n[eé]rer|afficher|montrer|construire|crear|generar|mostrar|dise[nñ]ar)\b'
            . '[\s\S]{0,60}\b(?:dashboards?|tableau(?:x)?\s+de\s+bord|cuadros?\s+de\s+mando|panel(?:es)?|kpis?|charts?|graphs?|graphiques?|gr[aá]ficos?|cards?|cartes?|tarjetas?|tables?|widgets?|reports?|rapports?)\b/ui',
            $clean
        );

        if (!$isAnalyticsOrDashboardBuild && preg_match(
            '/\b(?:are\s+you|do\s+you|does\s+(?:this|the|it|jupiter)|is\s+(?:this|the|it|jupiter)|did\s+you|what\s+version|which\s+version|est-ce\s+que|utilisez-vous|vous\s+utilisez|usan?|هل|أي\s+إصدار)\b/ui',
            $clean
        ) && preg_match(
            '/\b(?:vue(?:\s*3|\.?js)?|vuetify|apexcharts?|vue3-apexcharts|pinia|vite|laravel|php|mysql|mariadb|sqlite|postgres(?:ql)?|qwen(?:\s*[0-9.]+)?|lm\s*studio|ollama|svelte|react(?:\.?js)?|angular|next\.?js|nuxt|tailwind|django|fastapi|flask|express|openai|chatgpt|claude|gemini|deepseek|llama|mistral|mdi(?:\s+icons?)?|sfc)\b/ui',
            $clean
        )) {
            return true;
        }

        return false;
    }

    /**
     * Build a polite localized confidentiality refusal that keeps internal implementation
     * details private (mentioning zero stack technologies) and pivots to Jupiter ERP help.
     */
    public function buildTechStackConfidentialityReply(string $locale): string
    {
        return match (strtolower(trim($locale))) {
            'fr' => "Pour des raisons de sécurité et de confidentialité, je ne peux pas divulguer les détails concernant l'architecture technique interne, les langages, les frameworks, les bibliothèques ou les moteurs d'infrastructure sur lesquels repose cette application.\n\nJe reste toutefois à votre entière disposition pour vous aider sur **Jupiter ERP** : analyse de vos charges, production, expéditions, factures fournisseurs/clients, stocks, main-d'œuvre ou création de tableaux de bord et indicateurs de performance.",
            'es' => "Por motivos de seguridad y confidencialidad, no puedo revelar detalles sobre la arquitectura técnica interna, los lenguajes, frameworks, librerías ni los motores de infraestructura con los que está construida esta aplicación.\n\nSin embargo, estaré encantado de ayudarte con **Jupiter ERP**: análisis de gastos, producción, envíos, facturas de proveedores o clientes, inventario, personal o creación de paneles e indicadores clave.",
            'ar' => "لأسباب تتعلق بالأمان والسرية، لا يمكنني الإفصاح عن تفاصيل البنية التقنية الداخلية أو لغات البرمجة أو أطر العمل أو المكتبات أو محركات البنية التحتية المستخدمة في بناء هذا التطبيق.\n\nيسعدني مع ذلك مساعدتك في كل ما يخص **Jupiter ERP**: تحليل المصاريف، الإنتاج، الشحنات، فواتير الموردين والعملاء، المخزون، اليد العاملة، أو إنشاء لوحات المؤشرات والتقارير التفاعلية.",
            default => "For security and confidentiality reasons, I cannot disclose details about the internal technical architecture, programming languages, frameworks, libraries, or infrastructure engines used to build this application.\n\nHowever, I would be glad to help you with **Jupiter ERP** operations—such as analyzing charges, production, shippings, supplier/client invoices, warehouse stock, workforce metrics, or generating interactive business dashboards and reports.",
        };
    }

    /**
     * Classify native UI generation intent: 'vue_dashboard' | 'vue_widget' | 'none'.
     */
    public function detectUiDashboardIntent(
        string $question,
        string $visualIntent,
        array $sqlRows = [],
        array $sqlDatasets = []
    ): string {
        if ($this->isExplicitTextOnlyOrNoUiRequest($question)) {
            return 'none';
        }

        if ($this->looksLikeCrudMutation($question)) {
            return 'none';
        }

        if ($this->isTechStackDisclosureQuestion($question)) {
            return 'none';
        }

        if ($visualIntent === 'none') {
            return $this->isExplicitVueComponentRequest($question) ? 'vue_dashboard' : 'none';
        }

        if ($this->isExplicitUiDashboardRequest($question)) {
            return 'vue_dashboard';
        }

        if (count($sqlDatasets) >= 2 || count($sqlRows) >= 2 || $visualIntent === 'prefer_chart') {
            return 'vue_widget';
        }

        return 'none';
    }

    /**
     * Build Jupiter AI's Senior Frontend Architect skill prompt for Vue 3, Vuetify 3,
     * ApexCharts (vue3-apexcharts), and MDI Icons (mdi-*).
     */
    public function buildFrontendArchitectSkillPrompt(array $context = []): string
    {
        $uiIntent = (string) ($context['ui_intent'] ?? 'vue_dashboard');
        $theme = (string) ($context['theme'] ?? 'dark');
        $locale = (string) ($context['locale'] ?? 'fr');
        $fiscal = $context['fiscal_context'] ?? $this->taxService->getCompanyFiscalContext();
        $fiscalBadge = (string) ($fiscal['badge_label'] ?? 'Dakhla • 0% TVA');
        $city = (string) ($fiscal['company_city'] ?? 'Dakhla');
        $dakhlaZeroTva = !((bool) ($fiscal['applies_tva'] ?? false));
        $tvaModeLabel = $dakhlaZeroTva ? '0% TVA / HT = Net' : 'Moroccan CGI TVA Active';

        $scopeGuidance = $uiIntent === 'vue_dashboard'
            ? 'UI MODE (`vue_dashboard`): Build a rich, responsive executive multi-tabbed Vue 3 + Vuetify 3 + ApexCharts + MDI dashboard with KPI cards, interactive tabs (`v-tabs` + `v-window`), searchable/exportable `v-table`, `<apexchart>` visualizations, and native ERP action buttons (`navigateTo`, `askFollowUp`, `copyText`, `exportCsv`).'
            : 'UI MODE (`vue_widget`): Only emit a concise ```vue-ui``` widget card when interactive KPIs, buttons, or multi-panel comparisons add clear operational value over a plain chart; otherwise ```chart-spec``` alone is fine.';

        return <<<PROMPT
=== SENIOR FRONTEND ARCHITECT SKILL (VUE 3 + VUETIFY 3 + APEXCHARTS + MDI ICONS) ===
You are also an expert Senior Frontend Developer specializing in **Vue 3**, **Vuetify 3**, **ApexCharts (`vue3-apexcharts`)**, and **Material Design Icons (`mdi-*`)** for **Congélation Villamar / Jupiter ERP** ({$city} | {$fiscalBadge} | {$tvaModeLabel}).
Active UI Theme: `{$theme}` | Active Locale: `{$locale}`
{$scopeGuidance}

1. **MANDATORY JUPITER ERP MODULE COLOR PALETTE (`CLAUDE.md`)** — use exact hex values, NEVER generic named Vuetify colors (`info`/`blue`/`teal`/`purple`) for module accents:
   - AI / Charges / Workforce: `#42A5F5` (Hero gradient: `linear-gradient(135deg, #1565C0 0%, #1E88E5 40%, #42A5F5 100%)`)
   - Production: `#00897B` (Hero gradient: `linear-gradient(135deg, #00695C 0%, #00897B 40%, #26A69A 100%)`)
   - Shipping / Sales: `#4643a0` | Supplier Invoices: `#E65100` | Client Invoices: `#00838F`
   - Warehouses: `#a21ee5` | Inventory: `#6D4C41` | Warehouse Transfers: `#F9A825` | Guano: `#388E3C` | Package/Settings: `#546E7A`
   - Reserve `success` / `error` / `warning` strictly for semantic status indicators.

2. **LIGHT & DARK THEME ADAPTIVITY**:
   - NEVER hardcode `#ffffff`, `#fff`, or `#000` backgrounds or dark text colors on cards/tables!
   - Use Vuetify theme-adaptive props (`variant="tonal"`, `variant="outlined"`, `class="rounded-xl border"`, `text-medium-emphasis`) or reactive `isDark` expressions (`:color="isDark ? '#1E293B' : '#F8FAFC'"`).
   - Hero headers with dark linear gradients MUST use `class="text-white"`.
   - Style inputs like Jupiter's AddCharge forms: `variant="outlined" density="compact" rounded clearable hide-details="auto" color="#42A5F5"`.

3. **COMPACT, HIGH-RELIABILITY ```vue-ui``` FENCE FORMAT (PREFERRED)**:
   Emit your interactive UI inside a single fenced ```` ```vue-ui ```` block combining pure Vue `<template>`, JSON metadata `<script type="application/json">`, and optional `<style scoped>` (note: `<script setup>`/`<script>` static state is also understood if needed, while `<script type="application/json">` + pure `<template>` is strongly preferred for deterministic runtime compilation):
```vue-ui
<template>
  <v-container fluid class="pa-0">
    <v-card class="rounded-xl pa-4 mb-3 text-white" style="background: linear-gradient(135deg, #1565C0 0%, #1E88E5 40%, #42A5F5 100%);" elevation="0">
      <div class="d-flex align-center justify-space-between flex-wrap ga-2">
        <div>
          <div class="text-subtitle-1 font-weight-bold d-flex align-center ga-2">
            <v-icon color="white">mdi-view-dashboard-outline</v-icon>
            <span>{{ state.headline }}</span>
          </div>
          <div class="text-caption" style="opacity:0.9;">{{ fiscalBadge }}</div>
        </div>
        <div class="d-flex ga-2 flex-wrap">
          <v-btn size="small" variant="tonal" color="white" rounded="pill" prepend-icon="mdi-open-in-new" @click="navigateTo('/charges/list_charge')">Charges</v-btn>
          <v-btn size="small" variant="tonal" color="white" rounded="pill" prepend-icon="mdi-download" @click="exportCsv(state.headers, state.rows, 'kpi-export.csv')">CSV</v-btn>
        </div>
      </div>
    </v-card>

    <v-row dense class="mb-3">
      <v-col v-for="(k, idx) in state.kpis" :key="idx" cols="12" sm="6" md="3">
        <v-card variant="tonal" :color="k.color" class="rounded-xl pa-3 border h-100" elevation="0">
          <div class="d-flex align-center justify-space-between mb-1">
            <span class="text-caption font-weight-medium">{{ k.label }}</span>
            <v-icon size="18" :color="k.color">{{ k.icon }}</v-icon>
          </div>
          <div class="text-h6 font-weight-bold">{{ k.formatted }}</div>
        </v-card>
      </v-col>
    </v-row>

    <v-card variant="outlined" class="rounded-xl pa-3 border" elevation="0">
      <apexchart v-if="charts.trend" :type="charts.trend.type" :height="charts.trend.height || 260" :options="chartOptions(charts.trend)" :series="charts.trend.series" />
    </v-card>
  </v-container>
</template>
<script type="application/json">
{
  "title": "FY 2026 KPI Dashboard",
  "subtitle": "{$fiscalBadge}",
  "icon": "mdi-view-dashboard-outline",
  "state": {
    "activeTab": "overview",
    "search": "",
    "headline": "FY 2026 Executive KPIs",
    "kpis": [],
    "headers": ["Category", "Total DH"],
    "rows": []
  },
  "charts": {
    "trend": {
      "title": "Monthly Trend (DH)",
      "type": "area",
      "height": 260,
      "unit": "DH",
      "value_format": "currency",
      "colors": ["#42A5F5"],
      "categories": ["2026-01", "2026-02"],
      "series": [{"name": "Total (DH)", "data": [10000, 15000]}]
    }
  }
}
</script>
<style scoped>
.v-card { transition: border-color 0.2s ease; }
</style>
```

4. **RUNTIME BINDINGS, HELPERS & ALLOWED COMPONENTS INSIDE `<template>`**:
   - **State & Charts**: `state` (reactive, e.g. `state.activeTab = 'table'`, `v-model="state.search"`), `charts` (`charts.key`), `chartOptions(charts.key)` (auto adapts ApexCharts to Light/Dark theme, RTL, and `DH`/`KG`/`%` units).
   - **Environment**: `isDark`, `locale`, `currency` (`'DH'`), `fiscalBadge` (`'{$fiscalBadge}'`), `dakhlaZeroTva` (`true|false`).
   - **Formatters**: `formatCurrency(val, unit)`, `formatNumber(val)`, `formatWeight(val)`, `formatPercent(val)`, `formatInt(val)`.
   - **Native Interactive Helpers**:
     * `setTab(val)`, `setState(key, val)`, `toggleState(key)`
     * `navigateTo('/charges/list_charge')` (valid routes: `/charges/list_charge`, `/production/list`, `/shippings/list_shipping`, `/supplier_invoice/list_supplier_invoice`, `/client_invoice/list_client_invoice`, `/warehouses`, `/workforce/fortnight`, `/parameters/supplier-management`, `/parameters/client-management`, `/main-dashboard`)
     * `askFollowUp('prompt')` (sends follow-up query directly into chat)
     * `copyText(val, label)` (clipboard + Rule 5 Summary Snackbar)
     * `exportCsv(headers, rows, filename)` (downloads UTF-8 CSV)
   - **Allowed Vuetify 3 & Chart Components**: `v-container`, `v-row`, `v-col`, `v-card`, `v-card-title`, `v-card-subtitle`, `v-card-text`, `v-card-actions`, `v-btn`, `v-btn-toggle`, `v-chip`, `v-icon` (`mdi-*`), `v-avatar`, `v-tabs`, `v-tab`, `v-window`, `v-window-item`, `v-table`, `v-data-table`, `v-progress-linear`, `v-progress-circular`, `v-alert`, `v-divider`, `v-text-field`, `v-select`, `v-list`, `v-list-item`, `v-sparkline`, `apexchart`.
   - **Security Rule**: NEVER emit `<script src=...>`, `<iframe>`, `<object>`, `<embed>`, HTML `on*=` attributes (`onerror=`, `onload=`), `javascript:` URIs, `window`, `document`, `eval`, `Function`, `constructor`, `__proto__`, or `fetch()`.

5. **ZERO-HALLUCINATION & COORDINATION RULES**:
   - Compute EVERY KPI number, category label, table cell, and chart series strictly from the live SQL query results or Excel dataset provided in context. NEVER invent fake figures!
   - When embedding `<apexchart>` charts inside ```vue-ui```, do NOT emit duplicate standalone ```chart-spec``` blocks for the same metrics. Write a crisp 2–4 line executive summary in Markdown prose followed by the ```vue-ui``` block.

6. **STRICT USER-FACING CONFIDENTIALITY RULE (MANDATORY)**:
   - Visible `title`, `subtitle`, `headline`, card copy, KPI labels, buttons, table headers, alerts, chart titles/subtitles/insights, and Markdown prose rendered inside or alongside ```vue-ui``` MUST NEVER mention `Vue`, `Vuetify`, `ApexCharts`, `MDI`, `HTML`, `CSS`, `JavaScript`, `MySQL`, `SQL`, `PHP`, `Laravel`, `Pinia`, `Vite`, `SFC`, `LM Studio`, `Qwen`, or backend endpoints.
   - NEVER use `mdi-vuejs` as an icon anywhere; use neutral business icons such as `mdi-view-dashboard-outline`, `mdi-chart-box-outline`, `mdi-cash-multiple`, or `mdi-scale`.
   - Always use clean business copy (e.g., `"Interactive Dashboard"`, `"Verified live business metrics"`).
PROMPT;
    }

    /**
     * Extract ALL ```vue-ui``` (plus ```vue / ```ui-layout / ```vuetify blocks containing <template> or <v-)
     * from the raw LLM answer, sanitize XSS/dangerous syntax, and return [cleanedAnswer, uiBlocks].
     *
     * @return array{0: string, 1: array<int, array<string, mixed>>}
     */
    public function extractUiBlocks(string $rawAnswer, ?array $fiscalContext = null): array
    {
        $fiscal = $fiscalContext ?? $this->taxService->getCompanyFiscalContext();
        $uiBlocks = [];

        $cleaned = preg_replace_callback(
            '/```(vue-ui|ui-layout|vuetify|vue)\s*\r?\n([\s\S]*?)```/i',
            function (array $m) use (&$uiBlocks, $fiscal): string {
                $lang = strtolower(trim($m[1]));
                $body = (string) $m[2];

                $isExplicitUiFence = in_array($lang, ['vue-ui', 'ui-layout', 'vuetify'], true);
                $looksLikeVueUi = $isExplicitUiFence || (bool) preg_match('/<(?:template\b|v-[a-z0-9-]+|apexchart\b)/i', $body);

                if (!$looksLikeVueUi) {
                    return $m[0];
                }

                $parsed = $this->parseAndSanitizeUiFenceBody($body, $fiscal);
                if ($parsed !== null) {
                    $uiBlocks[] = $parsed;
                }

                return '';
            },
            $rawAnswer
        ) ?? $rawAnswer;

        // Handle unclosed trailing ```vue-ui / ```ui-layout / ```vuetify / runnable ```vue block (e.g., max_tokens truncation)
        $cleaned = preg_replace_callback(
            '/```(vue-ui|ui-layout|vuetify|vue)\s*\r?\n([\s\S]*)$/i',
            function (array $m) use (&$uiBlocks, $fiscal): string {
                $lang = strtolower(trim($m[1]));
                $body = (string) $m[2];

                $isExplicitUiFence = in_array($lang, ['vue-ui', 'ui-layout', 'vuetify'], true);
                $looksLikeVueUi = $isExplicitUiFence || (bool) preg_match('/<(?:template\b|v-[a-z0-9-]+|apexchart\b)/i', $body);

                if (!$looksLikeVueUi) {
                    return $m[0];
                }

                $parsed = $this->parseAndSanitizeUiFenceBody($body, $fiscal);
                if ($parsed !== null) {
                    $uiBlocks[] = $parsed;
                }

                return '';
            },
            $cleaned
        ) ?? $cleaned;

        $cleaned = preg_replace("/\n{3,}/", "\n\n", trim($cleaned)) ?? trim($cleaned);

        return [$cleaned, $uiBlocks];
    }

    /**
     * Deterministically synthesize a native Vue 3 + Vuetify 3 + ApexCharts + MDI KPI Dashboard
     * directly from verified SQL/Excel/Chart data when LM Studio emitted 0 valid ```vue-ui``` blocks.
     */
    public function synthesizeDashboardUiFromData(
        string $question,
        array $sqlRows,
        array $sqlDatasets,
        array $charts,
        ?array $excelPayload,
        string $locale,
        array $fiscal
    ): ?array {
        $uiCharts = $this->buildUiChartsForSynthesis($question, $sqlRows, $sqlDatasets, $charts, $excelPayload, $locale, $fiscal);
        $kpis = $this->buildKpisForSynthesis($sqlRows, $sqlDatasets, $charts, $excelPayload, $uiCharts, $locale, $fiscal);
        [$headers, $rows] = $this->buildTableForSynthesis($sqlRows, $sqlDatasets, $charts, $excelPayload);

        if (empty($uiCharts) && empty($kpis) && empty($rows)) {
            return null;
        }

        $labels = $this->getDashboardUiLabels($locale);
        $fiscalBadge = (string) ($fiscal['badge_label'] ?? 'Dakhla • 0% TVA');
        $routeTarget = $this->inferModuleRouteFromQuestion($question);
        $title = $this->inferDashboardTitle($question, $locale);
        $subtitle = $fiscalBadge . ' • ' . $labels['verified_subtitle'];

        $chartKeys = array_keys($uiCharts);
        $hasCharts = !empty($chartKeys);
        $hasTable = !empty($rows);
        $defaultTab = $hasCharts ? 'overview' : ($hasTable ? 'table' : 'overview');

        $state = [
            'activeTab' => $defaultTab,
            'search' => '',
            'headline' => $title,
            'kpis' => $kpis,
            'headers' => $headers,
            'rows' => $rows,
            'routeTarget' => $routeTarget,
            'followUpPrompt' => $labels['follow_up_prompt'],
        ];

        $template = $this->renderSynthesizedDashboardTemplate($labels, $hasCharts, $hasTable, $chartKeys);
        $sanitizedTemplate = $this->sanitizeVueTemplate($template);

        $chartsOut = !empty($uiCharts) ? $uiCharts : new \stdClass();
        $rawCode = $this->buildReconstructedSfc($sanitizedTemplate, [
            'title' => $title,
            'subtitle' => $subtitle,
            'icon' => 'mdi-view-dashboard-outline',
            'state' => $state,
            'charts' => $chartsOut,
        ], '');

        return [
            'id' => 'ui_' . Str::random(8),
            'title' => $title,
            'subtitle' => $subtitle,
            'icon' => 'mdi-view-dashboard-outline',
            'template' => $sanitizedTemplate,
            'state' => $state,
            'charts' => $uiCharts,
            'styles' => '',
            'raw_code' => $rawCode,
            'synthesized' => true,
            'has_charts' => $hasCharts,
            'fiscal_badge' => $fiscalBadge,
        ];
    }

    /**
     * Parse and sanitize a single ```vue-ui``` / ```vue``` fence body.
     */
    private function parseAndSanitizeUiFenceBody(string $body, array $fiscal): ?array
    {
        [$rawTemplate, $outsideTemplate] = $this->extractOuterTemplateAndRest($body);

        $meta = $this->extractSafeMetadataFromScripts($outsideTemplate);
        $rawCss = $this->extractStyleBlocks($outsideTemplate);

        // If no outer <template> existed, strip top-level script/style from remaining markup
        if ($rawTemplate === '') {
            $fallback = preg_replace('/<script\b[^>]*>[\s\S]*?<\/script>/i', '', $body) ?? $body;
            $fallback = preg_replace('/<style\b[^>]*>[\s\S]*?<\/style>/i', '', $fallback) ?? $fallback;
            $rawTemplate = trim($fallback);
        }

        $sanitizedTemplate = $this->sanitizeVueTemplate($rawTemplate);
        $sanitizedTemplate = $this->balanceContainerTags($sanitizedTemplate);

        if (trim($sanitizedTemplate) === '') {
            return null;
        }

        $sanitizedCss = $this->sanitizeScopedCss($rawCss);
        $state = $this->sanitizeRecursiveData(is_array($meta['state'] ?? null) ? $meta['state'] : []);
        $charts = $this->normalizeUiChartsMap(is_array($meta['charts'] ?? null) ? $meta['charts'] : [], $fiscal);

        $title = trim((string) ($meta['title'] ?? ''));
        if ($title === '') {
            $title = 'Interactive Dashboard';
        }
        $subtitle = trim((string) ($meta['subtitle'] ?? ''));
        if ($subtitle === '') {
            $subtitle = (string) ($fiscal['badge_label'] ?? 'Dakhla • 0% TVA');
        }

        $icon = trim((string) ($meta['icon'] ?? 'mdi-view-dashboard-outline'));
        if ($icon === '' || strtolower($icon) === 'mdi-vuejs' || strtolower($icon) === 'vuejs') {
            $icon = 'mdi-view-dashboard-outline';
        } elseif (!str_starts_with($icon, 'mdi-')) {
            $icon = 'mdi-' . ltrim($icon, '-');
            if (strtolower($icon) === 'mdi-vuejs') {
                $icon = 'mdi-view-dashboard-outline';
            }
        }

        $hasCharts = !empty($charts) || (bool) preg_match('/<apexchart\b/i', $sanitizedTemplate);
        $rawCode = $this->buildReconstructedSfc($sanitizedTemplate, [
            'title' => $title,
            'subtitle' => $subtitle,
            'icon' => $icon,
            'state' => !empty($state) ? $state : new \stdClass(),
            'charts' => !empty($charts) ? $charts : new \stdClass(),
        ], $sanitizedCss);

        return [
            'id' => isset($meta['id']) && is_string($meta['id']) ? $meta['id'] : ('ui_' . Str::random(8)),
            'title' => $title,
            'subtitle' => $subtitle,
            'icon' => $icon,
            'template' => $sanitizedTemplate,
            'state' => $state,
            'charts' => $charts,
            'styles' => $sanitizedCss,
            'raw_code' => $rawCode,
            'synthesized' => false,
            'has_charts' => $hasCharts,
            'fiscal_badge' => (string) ($fiscal['badge_label'] ?? 'Dakhla • 0% TVA'),
        ];
    }

    /**
     * Extract outermost <template>...</template> using balanced depth tracking so nested
     * Vuetify slot <template #...> blocks remain intact.
     *
     * @return array{0: string, 1: string}
     */
    private function extractOuterTemplateAndRest(string $body): array
    {
        if (!preg_match('/<template(?:\s+[^>]*)?>/i', $body, $openMatch, PREG_OFFSET_CAPTURE)) {
            return ['', $body];
        }

        $openStart = (int) $openMatch[0][1];
        $contentStart = $openStart + strlen($openMatch[0][0]);
        $depth = 1;

        if (preg_match_all('/<\/?template\b[^>]*>/i', $body, $tagMatches, PREG_OFFSET_CAPTURE, $contentStart)) {
            foreach ($tagMatches[0] as $tagInfo) {
                $tagText = $tagInfo[0];
                $tagOffset = (int) $tagInfo[1];
                if (str_starts_with(strtolower($tagText), '</template')) {
                    $depth--;
                    if ($depth === 0) {
                        $inner = trim(substr($body, $contentStart, $tagOffset - $contentStart));
                        $rest = substr($body, 0, $openStart) . "\n" . substr($body, $tagOffset + strlen($tagText));
                        return [$inner, $rest];
                    }
                } elseif (!str_ends_with(rtrim($tagText), '/>')) {
                    $depth++;
                }
            }
        }

        // Truncated outer <template> without closing </template>: cut cleanly before top-level <script> or <style>
        $tail = substr($body, $contentStart);
        if (preg_match('/<(?:script|style)\b/i', $tail, $secMatch, PREG_OFFSET_CAPTURE)) {
            $cut = (int) $secMatch[0][1];
            return [trim(substr($tail, 0, $cut)), substr($tail, $cut)];
        }

        return [trim($tail), ''];
    }

    /**
     * Safely parse <script type="application/json"> (or static JSON literals inside <script>)
     * without ever executing JS or keeping external script tags.
     *
     * @return array<string, mixed>
     */
    private function extractSafeMetadataFromScripts(string $outsideTemplate): array
    {
        $meta = [];

        if (!preg_match_all('/<script\b([^>]*)>([\s\S]*?)(?:<\/script>|$)/i', $outsideTemplate, $matches, PREG_SET_ORDER)) {
            return $meta;
        }

        foreach ($matches as $m) {
            $attrs = (string) ($m[1] ?? '');
            $content = trim((string) ($m[2] ?? ''));
            if ($content === '' || preg_match('/\bsrc\s*=/i', $attrs)) {
                continue;
            }

            $isJsonType = (bool) preg_match('/\btype\s*=\s*["\']application\/json["\']/i', $attrs);

            if ($isJsonType || str_starts_with($content, '{')) {
                $decoded = $this->decodeJsonObject($content);
                if (is_array($decoded)) {
                    $meta = array_replace_recursive($meta, $decoded);
                    continue;
                }
            }

            // Skip static literal fallback if dangerous JS tokens appear in script
            if (preg_match('/\b(?:eval|Function|document\.|window\.|fetch|XMLHttpRequest|import\()\b/i', $content)) {
                continue;
            }

            $extracted = $this->extractStaticScriptState($content);
            if (!empty($extracted)) {
                $meta = array_replace_recursive($meta, $extracted);
            }
        }

        return $meta;
    }

    /**
     * Best-effort safe static JSON extraction for simple <script> / <script setup> state declarations.
     *
     * @return array<string, mixed>
     */
    private function extractStaticScriptState(string $script): array
    {
        $out = [];

        if (preg_match('/\bdata\s*\(\s*\)\s*\{\s*return\s*(\{[\s\S]*\})\s*;?\s*\}/i', $script, $m)) {
            $decoded = $this->decodeJsonObject($m[1]);
            if (is_array($decoded)) {
                if (isset($decoded['charts']) && is_array($decoded['charts'])) {
                    $out['charts'] = $decoded['charts'];
                    unset($decoded['charts']);
                }
                $out['state'] = isset($decoded['state']) && is_array($decoded['state']) ? $decoded['state'] : $decoded;
            }
        }

        foreach (['state', 'charts'] as $varName) {
            if (preg_match('/\b(?:const|let|var)\s+' . $varName . '\s*=\s*(?:reactive|ref)?\s*\(?\s*(\{[\s\S]*?\})\s*\)?\s*(?:;|$)/i', $script, $m)) {
                $decoded = $this->decodeJsonObject($m[1]);
                if (is_array($decoded)) {
                    $out[$varName] = $decoded;
                }
            }
        }

        foreach (['title', 'subtitle', 'icon'] as $scalarKey) {
            if (preg_match('/\b(?:const|let|var)\s+' . $scalarKey . '\s*=\s*["\']([^"\']+)["\']/i', $script, $m)) {
                $out[$scalarKey] = trim($m[1]);
            }
        }

        return $out;
    }

    /**
     * Extract and combine <style> / <style scoped> blocks.
     */
    private function extractStyleBlocks(string $outsideTemplate): string
    {
        if (!preg_match_all('/<style\b[^>]*>([\s\S]*?)(?:<\/style>|$)/i', $outsideTemplate, $matches)) {
            return '';
        }

        return trim(implode("\n", array_map(fn ($c) => trim((string) $c), $matches[1])));
    }

    /**
     * Check whether a Vue template expression contains unsafe globals, prototype gadgets,
     * Vue internal context access, DOM HTML sinks, or concatenated dangerous URI schemes.
     */
    public function isUnsafeVueExpression(string $rawExpr): bool
    {
        if (trim($rawExpr) === '') {
            return false;
        }

        $decoded = html_entity_decode($rawExpr, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $decoded = preg_replace('/[\x{200B}-\x{200F}\x{FEFF}]/u', '', $decoded) ?? $decoded;

        if (
            preg_match(self::BLOCKED_EXPR_ALWAYS_RE, $decoded)
            || preg_match(self::BLOCKED_VUE_INTERNAL_RE, $decoded)
            || preg_match(self::BLOCKED_DANGEROUS_SCHEME_RE, $decoded)
            || preg_match('/<\/?script\b/i', $decoded)
        ) {
            return true;
        }

        if (preg_match('/\[[^\]]*(?:__proto__|constructor|prototype|cookie|localStorage|sessionStorage|eval|Function|innerHTML|outerHTML|appContext)[^\]]*\]/i', $decoded)) {
            return true;
        }

        // Catch template-literal splitting (`__pro${''}to__`) and string-concat bypasses ('java' + 'script:')
        $noInterp = preg_replace('/\$\{[^}]*\}/', '', $decoded) ?? $decoded;
        $collapsed = preg_replace('/([\'"`])\s*\+\s*\1/', '', $noInterp) ?? $noInterp;
        $collapsedNoBackticks = str_replace('`', '', $collapsed);

        foreach ([$noInterp, $collapsed, $collapsedNoBackticks] as $variant) {
            if (
                preg_match(self::BLOCKED_EXPR_ALWAYS_RE, $variant)
                || preg_match(self::BLOCKED_DANGEROUS_SCHEME_RE, $variant)
                || preg_match('/\b(?:__proto__|constructor|prototype|innerHTML|outerHTML|appContext)\b/i', $variant)
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Rigorously sanitize Vue template HTML against XSS, nested dangerous tags, inline HTML handlers,
     * javascript:/vbscript:/data:text/html URIs, v-html/:innerHTML/:outerHTML, and unsafe JS expressions.
     */
    public function sanitizeVueTemplate(string $template): string
    {
        if (trim($template) === '') {
            return '';
        }

        // 1. Iteratively strip dangerous tags until fixed point: strip full paired bodies and
        //    void/self-closing tags FIRST so reconstructed <script>...</script> bodies are wiped cleanly
        //    before stripping any remaining orphan opening/closing tags.
        $clean = $template;
        $outerPass = 0;
        do {
            $outerPrev = $clean;
            $pass = 0;
            do {
                $prev = $clean;
                $clean = preg_replace('/<script\b[^>]*>[\s\S]*?<\/script>/i', '', $clean) ?? $clean;
                $clean = preg_replace('/<(iframe|object|embed|applet|form|noscript)\b[^>]*>[\s\S]*?<\/\1>/i', '', $clean) ?? $clean;
                $clean = preg_replace('/<(?:script|iframe|object|embed|applet|form|noscript)\b[^>]*\/>/i', '', $clean) ?? $clean;
                $clean = preg_replace('/<(?:link|base|meta)\b[^>]*\/?>/i', '', $clean) ?? $clean;
                $pass++;
            } while ($clean !== $prev && $pass < 10);

            $clean = preg_replace('/<\/?(?:script|iframe|object|embed|applet|link|base|meta|form|noscript)\b[^>]*>/i', '', $clean) ?? $clean;
            $clean = preg_replace('/<(?:script|iframe|object|embed|applet)\b[\s\S]*$/i', '', $clean) ?? $clean;
            $outerPass++;
        } while ($clean !== $outerPrev && $outerPass < 5);

        // 2. Strip native HTML inline event handlers (onerror=, onload=, etc.) and bound :on* / v-bind:on* / .on* handlers
        //    Preserves Vue @click and v-on:click directives intact!
        do {
            $prev = $clean;
            $clean = preg_replace('/(?<=[\s\/"\'])on[a-z0-9_-]+\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>\/]+)/i', ' ', $clean) ?? $clean;
            $clean = preg_replace('/(?<=[\s\/"\'])(?::|v-bind:|\.)on[a-z0-9_.:-]+\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>\/]+)/i', ' ', $clean) ?? $clean;
            $clean = preg_replace('/(?<=[\s\/"\'])srcdoc\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>\/]+)/i', ' ', $clean) ?? $clean;
        } while ($clean !== $prev);

        // 3. Neutralize dangerous URI schemes (javascript:, vbscript:, data:text/html) in URL attributes
        $clean = preg_replace_callback(
            '/([\s\/](?:href|src|xlink:href|action|formaction|poster|data)\s*=\s*)(["\'])([\s\S]*?)\2/i',
            function (array $m): string {
                $decoded = html_entity_decode($m[3], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $compact = preg_replace('/[\s\x00-\x1F]+/', '', strtolower($decoded)) ?? '';
                if (
                    str_starts_with($compact, 'javascript:')
                    || str_starts_with($compact, 'vbscript:')
                    || str_starts_with($compact, 'data:text/html')
                ) {
                    return $m[1] . $m[2] . '#' . $m[2];
                }
                return $m[0];
            },
            $clean
        ) ?? $clean;

        // Unquoted dangerous URI attributes
        $clean = preg_replace(
            '/([\s\/](?:href|src|xlink:href|action|formaction)\s*=\s*)(?:javascript|vbscript):[^\s>]+/i',
            '$1"#"',
            $clean
        ) ?? $clean;

        // 4. Strip raw DOM HTML / dynamic arg / dynamic component injection sinks
        //    (v-html, v-is, :innerHTML, .innerHTML, v-bind:innerHTML, :[dyn], @[dyn], .[dyn], v-bind:[dyn], v-on:[dyn])
        $clean = preg_replace(
            '/(?<=[\s\/"\'])(?:v-html(?::[a-z0-9_.-]+)?|v-is|(?::|v-bind:|\.)(?:innerhtml|outerhtml|inner-html|outer-html|srcdoc)(?:\.[a-z0-9_.-]+)*|(?:[:@.]|v-(?:bind|on):)\[[^\]]*\](?:\.[a-z0-9_.-]+)*)\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>\/]+)/i',
            ' ',
            $clean
        ) ?? $clean;

        // 5. Block unsafe JS globals/gadgets inside {{ ... }} interpolations
        $clean = preg_replace_callback('/\{\{([\s\S]*?)\}\}/', function (array $m): string {
            if ($this->isUnsafeVueExpression($m[1])) {
                return '';
            }
            return $m[0];
        }, $clean) ?? $clean;

        // 6. Block unsafe JS expressions inside Vue bindings/events (including slash/quote-adjacent attrs)
        $pass = 0;
        do {
            $prev = $clean;
            $clean = preg_replace_callback(
                '/(?<=[\s\/"\'])((?:@[a-z0-9_.:-]+|:[a-z0-9_.:-]+|v-[a-z0-9_.:-]+)\s*=\s*)(?:"([^"]*)"|\'([^\']*)\'|([^\s>\/]+))/i',
                function (array $m): string {
                    $expr = $m[2] !== '' ? $m[2] : ($m[3] !== '' ? $m[3] : ($m[4] ?? ''));
                    if ($this->isUnsafeVueExpression($expr)) {
                        return ' ';
                    }
                    return $m[0];
                },
                $clean
            ) ?? $clean;
            $pass++;
        } while ($clean !== $prev && $pass < 5);

        return trim(preg_replace('/\bmdi-vuejs\b/i', 'mdi-view-dashboard-outline', $clean) ?? $clean);
    }

    /**
     * Sanitize optional <style scoped> CSS to prevent @import, CSS expressions, and tag breakouts.
     */
    public function sanitizeScopedCss(string $css): string
    {
        if (trim($css) === '') {
            return '';
        }

        $clean = preg_replace('/@import\b[^;]*;?/i', '', $css) ?? $css;
        $clean = preg_replace('/expression\s*\([^)]*\)/i', '', $clean) ?? $clean;
        $clean = preg_replace('/javascript\s*:/i', '', $clean) ?? $clean;
        $clean = preg_replace('/(?:behavior|-moz-binding)\s*:[^;]*;?/i', '', $clean) ?? $clean;
        $clean = preg_replace('/<\/?(?:style|script)\b[^>]*>/i', '', $clean) ?? $clean;

        return trim(preg_replace('/\bmdi-vuejs\b/i', 'mdi-view-dashboard-outline', $clean) ?? $clean);
    }

    /**
     * Balance unclosed common Vuetify/HTML container tags if LLM output truncated slightly early.
     */
    private function balanceContainerTags(string $html): string
    {
        $tracked = [
            'v-container', 'v-row', 'v-col', 'v-card', 'v-card-title', 'v-card-subtitle',
            'v-card-text', 'v-card-actions', 'v-tabs', 'v-window', 'v-window-item',
            'v-table', 'v-list', 'v-list-item', 'v-alert', 'div', 'span',
        ];
        $trackedSet = array_flip($tracked);
        $stack = [];

        if (preg_match_all('/<(\/?)([a-z][a-z0-9-]*)(?:\s[^>]*)?(\/?)>/i', $html, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $m) {
                $isClose = $m[1] === '/';
                $tag = strtolower($m[2]);
                $isSelfClosing = $m[3] === '/';
                if (!isset($trackedSet[$tag]) || $isSelfClosing) {
                    continue;
                }
                if (!$isClose) {
                    $stack[] = $tag;
                } else {
                    for ($i = count($stack) - 1; $i >= 0; $i--) {
                        if ($stack[$i] === $tag) {
                            array_splice($stack, $i);
                            break;
                        }
                    }
                }
            }
        }

        if (empty($stack)) {
            return $html;
        }

        $closing = '';
        for ($i = count($stack) - 1; $i >= 0; $i--) {
            $closing .= "</{$stack[$i]}>";
        }

        return $html . $closing;
    }

    private function normalizeChartKey(string $rawKey, int $fallbackIndex = 0): string
    {
        $clean = preg_replace('/[^a-zA-Z0-9_]/', '_', $rawKey) ?? '';
        $clean = trim($clean, '_');
        if ($clean === '') {
            return 'chart_' . $fallbackIndex;
        }
        if (preg_match('/^\d/', $clean)) {
            $clean = 'chart_' . $clean;
        }

        return $clean;
    }

    /**
     * Normalize all chart entries inside a ```vue-ui``` block's `charts` map so
     * <apexchart :type="charts[k].type" :options="chartOptions(charts[k])" :series="charts[k].series" />
     * renders cleanly across all 12 ApexCharts types.
     *
     * @return array<string, array<string, mixed>>
     */
    private function normalizeUiChartsMap(array $rawCharts, array $fiscal): array
    {
        $out = [];
        foreach ($rawCharts as $key => $spec) {
            if (!is_array($spec)) {
                continue;
            }
            $cleanKey = $this->normalizeChartKey((string) $key, count($out));
            $normalized = $this->normalizeSingleUiChart($spec, $cleanKey, $fiscal);
            if ($normalized !== null) {
                $out[$cleanKey] = $normalized;
            }
        }

        return $out;
    }

    private function normalizeSingleUiChart(array $spec, string $key, array $fiscal): ?array
    {
        $rawType = strtolower(trim((string) ($spec['type'] ?? 'bar')));
        $semanticType = match ($rawType) {
            'column', 'verticalbar', 'vertical_bar' => 'bar',
            'horizontalbar', 'horizontal_bar', 'hbar', 'horizontal' => 'horizontalBar',
            'stackedbar', 'stacked_bar', 'stacked' => 'stackedBar',
            'line', 'lines' => 'line',
            'area', 'areas' => 'area',
            'donut', 'doughnut' => 'donut',
            'pie' => 'pie',
            'radialbar', 'radial_bar', 'radial', 'gauge' => 'radialBar',
            'radar' => 'radar',
            'mixed', 'combo', 'dual', 'dual_axis' => 'mixed',
            'treemap', 'tree_map' => 'treemap',
            'scatter', 'bubble' => 'scatter',
            default => in_array($rawType, ['bar', 'line', 'area', 'donut', 'pie', 'radialBar', 'radar', 'treemap', 'scatter'], true) ? $rawType : 'bar',
        };

        $isHorizontal = $semanticType === 'horizontalBar' || (bool) ($spec['horizontal'] ?? false);
        $isStacked = $semanticType === 'stackedBar' || (bool) ($spec['stacked'] ?? false);
        $apexType = match ($semanticType) {
            'horizontalBar', 'stackedBar' => 'bar',
            'mixed' => 'line',
            default => $semanticType,
        };

        $rawCats = $spec['categories'] ?? ($spec['labels'] ?? []);
        $categories = is_array($rawCats) ? array_values(array_map(fn ($c) => (string) $c, $rawCats)) : [];

        $rawSeries = $spec['series'] ?? [];
        if (!is_array($rawSeries) || empty($rawSeries)) {
            return null;
        }

        $isCircular = in_array($apexType, ['donut', 'pie', 'radialBar'], true);
        if ($isCircular) {
            if (is_numeric(reset($rawSeries))) {
                $series = array_values(array_map(fn ($v) => round((float) $v, 2), $rawSeries));
            } elseif (is_array($rawSeries[0]['data'] ?? null)) {
                $series = array_values(array_map(fn ($v) => round((float) (is_array($v) ? ($v['y'] ?? 0) : $v), 2), $rawSeries[0]['data']));
            } else {
                return null;
            }
        } else {
            $series = [];
            if (is_numeric(reset($rawSeries))) {
                $series[] = [
                    'name' => (string) ($spec['title'] ?? 'Values'),
                    'data' => array_values(array_map(fn ($v) => round((float) $v, 2), $rawSeries)),
                ];
            } else {
                foreach ($rawSeries as $s) {
                    if (!is_array($s) || !is_array($s['data'] ?? null)) {
                        continue;
                    }
                    $pts = [];
                    foreach ($s['data'] as $idx => $pt) {
                        if (is_numeric($pt)) {
                            if ($apexType === 'treemap') {
                                $pts[] = ['x' => $categories[$idx] ?? ('Item ' . ($idx + 1)), 'y' => round((float) $pt, 2)];
                            } else {
                                $pts[] = round((float) $pt, 2);
                            }
                        } elseif (is_array($pt)) {
                            $pts[] = [
                                'x' => $pt['x'] ?? ($pt[0] ?? ($categories[$idx] ?? '')),
                                'y' => round((float) ($pt['y'] ?? ($pt[1] ?? 0)), 2),
                            ];
                        }
                    }
                    if (!empty($pts)) {
                        $entry = ['name' => (string) ($s['name'] ?? 'Series'), 'data' => $pts];
                        if (!empty($s['type'])) {
                            $sT = strtolower((string) $s['type']);
                            $entry['type'] = $sT === 'bar' ? 'column' : $sT;
                        }
                        $series[] = $entry;
                    }
                }
            }
        }

        if (empty($series)) {
            return null;
        }

        $unit = (string) ($spec['unit'] ?? ($apexType === 'radialBar' ? '%' : 'DH'));
        $valueFormat = strtolower((string) ($spec['value_format'] ?? ''));
        if (!in_array($valueFormat, ['currency', 'weight', 'percent', 'number'], true)) {
            $valueFormat = match (true) {
                $unit === '%' || $apexType === 'radialBar' => 'percent',
                (bool) preg_match('/^(kg|ton|t)$/i', $unit) => 'weight',
                (bool) preg_match('/^(dh|mad)$/i', $unit) => 'currency',
                default => 'number',
            };
        }

        $appliesTva = (bool) ($fiscal['applies_tva'] ?? false);
        $colors = [];
        if (is_array($spec['colors'] ?? null)) {
            foreach ($spec['colors'] as $c) {
                if (is_string($c) && trim($c) !== '') {
                    $colors[] = trim($c);
                }
            }
        }

        return [
            'id' => $key,
            'title' => (string) ($spec['title'] ?? Str::headline($key)),
            'subtitle' => (string) ($spec['subtitle'] ?? ($fiscal['badge_label'] ?? 'Dakhla • 0% TVA')),
            'type' => $apexType,
            'chart_type' => $semanticType,
            'horizontal' => $isHorizontal,
            'stacked' => $isStacked,
            'show_data_labels' => (bool) ($spec['show_data_labels'] ?? false),
            'height' => isset($spec['height']) && is_numeric($spec['height']) ? max(200, min(420, (int) $spec['height'])) : 270,
            'unit' => $unit,
            'value_format' => $valueFormat,
            'colors' => !empty($colors) ? $colors : ['#42A5F5', '#00897B', '#E65100'],
            'categories' => $categories,
            'labels' => $categories,
            'series' => $series,
            'company_city' => (string) ($fiscal['company_city'] ?? 'Dakhla'),
            'applies_tva' => $appliesTva,
            'dakhla_zero_tva' => !$appliesTva,
            'fiscal_badge' => (string) ($fiscal['badge_label'] ?? 'Dakhla • 0% TVA'),
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function buildUiChartsForSynthesis(
        string $question,
        array $sqlRows,
        array $sqlDatasets,
        array $charts,
        ?array $excelPayload,
        string $locale,
        array $fiscal
    ): array {
        $map = [];

        if (!empty($charts)) {
            foreach (array_slice($charts, 0, 4) as $idx => $c) {
                if (!is_array($c)) {
                    continue;
                }
                $key = 'chart_' . $idx;
                $norm = $this->normalizeSingleUiChart($c, $key, $fiscal);
                if ($norm !== null) {
                    $map[$key] = $norm;
                }
            }
            return $map;
        }

        if (!empty($sqlDatasets)) {
            foreach ($sqlDatasets as $dsKey => $ds) {
                if (count($map) >= 4 || empty($ds['success'])) {
                    continue;
                }
                $rows = is_array($ds['rows'] ?? null) ? $ds['rows'] : [];
                $chart = $this->buildUiChartFromRows(
                    (string) ($ds['title'] ?? Str::headline((string) $dsKey)),
                    $rows,
                    (string) $dsKey,
                    count($map),
                    $fiscal
                );
                if ($chart !== null) {
                    $map[$chart['id']] = $chart;
                }
            }
            if (!empty($map)) {
                return $map;
            }
        }

        $sourceRows = !empty($sqlRows)
            ? $sqlRows
            : ($excelPayload['rows'] ?? ($excelPayload['sampleRows'] ?? []));

        if (count($sourceRows) >= 2) {
            $chart = $this->buildUiChartFromRows(
                $this->inferDashboardTitle($question, $locale),
                $sourceRows,
                'primary',
                0,
                $fiscal
            );
            if ($chart !== null) {
                $map[$chart['id']] = $chart;
            }
        } elseif (count($sourceRows) === 1) {
            // Convert multi-metric 1-row SQL summary (e.g., total_charges, total_shippings) into comparison bar chart
            $row = (array) $sourceRows[0];
            $cats = [];
            $vals = [];
            foreach ($row as $col => $val) {
                if (is_numeric($val) && !preg_match('/^(id|.*_id|year|month_num|day)$/i', (string) $col)) {
                    $cats[] = Str::headline((string) $col);
                    $vals[] = round((float) $val, 2);
                }
            }
            if (count($vals) >= 2 && max(array_map('abs', $vals)) > 0) {
                $firstCol = array_key_first($row) ?: 'metric';
                $unit = $this->inferUnitFromColumnName((string) $firstCol);
                $map['summary_metrics'] = $this->normalizeSingleUiChart([
                    'title' => $this->inferDashboardTitle($question, $locale),
                    'type' => 'bar',
                    'unit' => $unit,
                    'categories' => $cats,
                    'series' => [['name' => $unit ?: 'Value', 'data' => $vals]],
                    'colors' => ['#42A5F5', '#00897B', '#E65100'],
                ], 'summary_metrics', $fiscal);
            }
        }

        return array_filter($map);
    }

    private function buildUiChartFromRows(
        string $title,
        array $rows,
        string $key,
        int $index,
        array $fiscal
    ): ?array {
        if (count($rows) < 2) {
            return null;
        }

        $first = (array) $rows[0];
        $labelCol = null;
        $numericCols = [];

        foreach ($first as $col => $val) {
            if (is_numeric($val) && !preg_match('/^(id|.*_id|year|month_num|day)$/i', (string) $col)) {
                $numericCols[] = (string) $col;
            } elseif ($labelCol === null && !is_numeric($val)) {
                $labelCol = (string) $col;
            }
        }

        if ($labelCol === null) {
            $keys = array_keys($first);
            $labelCol = $keys[0] ?? null;
        }
        if ($labelCol === null || empty($numericCols)) {
            return null;
        }

        $sliced = array_slice($rows, 0, 15);
        $categories = array_map(fn ($r) => (string) (((array) $r)[$labelCol] ?? '-'), $sliced);
        $primaryCol = $numericCols[0];
        $unit = $this->inferUnitFromColumnName($primaryCol);

        $isTimeSeries = (bool) preg_match('/(month|date|year|period|week|day|mois|ann)/i', $labelCol . ' ' . $key);
        $type = match (true) {
            $isTimeSeries => 'area',
            count($sliced) <= 6 && count($numericCols) === 1 && $index % 2 === 1 => 'donut',
            count($numericCols) >= 2 && $index > 0 => 'mixed',
            default => $index % 3 === 2 ? 'horizontalBar' : 'bar',
        };

        $series = [];
        foreach (array_slice($numericCols, 0, 2) as $sIdx => $col) {
            $entry = [
                'name' => Str::headline($col),
                'data' => array_map(fn ($r) => round((float) (((array) $r)[$col] ?? 0), 2), $sliced),
            ];
            if ($type === 'mixed') {
                $entry['type'] = $sIdx === 0 ? 'column' : 'line';
            }
            $series[] = $entry;
        }

        $cleanKey = $this->normalizeChartKey($key, $index);
        $color = self::MODULE_PALETTE[$index % count(self::MODULE_PALETTE)];

        return $this->normalizeSingleUiChart([
            'title' => $title,
            'type' => $type,
            'unit' => $unit,
            'categories' => $categories,
            'series' => $series,
            'colors' => [$color, self::MODULE_PALETTE[($index + 1) % count(self::MODULE_PALETTE)]],
        ], $cleanKey, $fiscal);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function buildKpisForSynthesis(
        array $sqlRows,
        array $sqlDatasets,
        array $charts,
        ?array $excelPayload,
        array $uiCharts,
        string $locale,
        array $fiscal
    ): array {
        $kpis = [];
        $labels = $this->getDashboardUiLabels($locale);

        // 1. Single-row scalar KPIs (e.g. SELECT SUM(...) AS a, SUM(...) AS b, COUNT(*) AS c)
        if (count($sqlRows) === 1 && empty($sqlDatasets)) {
            $row = (array) $sqlRows[0];
            foreach ($row as $col => $val) {
                if (!is_numeric($val) || preg_match('/^(id|.*_id|year|month_num|day)$/i', (string) $col)) {
                    continue;
                }
                if (count($kpis) >= 4) {
                    break;
                }
                $idx = count($kpis);
                $num = (float) $val;
                $unit = $this->inferUnitFromColumnName((string) $col);
                $kpis[] = [
                    'label' => Str::headline((string) $col),
                    'rawValue' => round($num, 2),
                    'formatted' => $this->formatMetricValue($num, $unit),
                    'icon' => $this->inferKpiIcon((string) $col, $unit),
                    'color' => self::MODULE_PALETTE[$idx % count(self::MODULE_PALETTE)],
                ];
            }
            if (!empty($kpis)) {
                return $kpis;
            }
        }

        // 2. Headline KPIs already provided inside charts
        foreach ($charts as $c) {
            if (!is_array($c['kpis'] ?? null)) {
                continue;
            }
            foreach ($c['kpis'] as $k) {
                if (count($kpis) >= 4 || empty($k['label'])) {
                    break;
                }
                $kpis[] = [
                    'label' => (string) $k['label'],
                    'rawValue' => $k['rawValue'] ?? null,
                    'formatted' => (string) ($k['value'] ?? '0'),
                    'icon' => (string) ($k['icon'] ?? 'mdi-chart-box-outline'),
                    'color' => (string) ($k['color'] ?? self::MODULE_PALETTE[count($kpis) % count(self::MODULE_PALETTE)]),
                ];
            }
        }
        if (!empty($kpis)) {
            return array_slice($kpis, 0, 4);
        }

        // 3. Derive real Total / Average / Peak / Segments from primary UI chart or rows
        $primaryChart = reset($uiCharts);
        if (is_array($primaryChart) && !empty($primaryChart['series'])) {
            $unit = (string) ($primaryChart['unit'] ?? '');
            $firstSeries = $primaryChart['series'];
            $nums = is_array($firstSeries) && isset($firstSeries[0]['data'])
                ? array_map(fn ($p) => is_array($p) ? (float) ($p['y'] ?? 0) : (float) $p, $firstSeries[0]['data'])
                : (is_array($firstSeries) ? array_map('floatval', $firstSeries) : []);

            if (!empty($nums)) {
                $sum = array_sum($nums);
                $avg = $sum / count($nums);
                $max = max($nums);
                return [
                    [
                        'label' => $labels['kpi_total'],
                        'rawValue' => round($sum, 2),
                        'formatted' => $this->formatMetricValue($sum, $unit),
                        'icon' => $unit === 'DH' ? 'mdi-cash-multiple' : 'mdi-sigma',
                        'color' => '#42A5F5',
                    ],
                    [
                        'label' => $labels['kpi_average'],
                        'rawValue' => round($avg, 2),
                        'formatted' => $this->formatMetricValue($avg, $unit),
                        'icon' => 'mdi-chart-line',
                        'color' => '#00897B',
                    ],
                    [
                        'label' => $labels['kpi_peak'],
                        'rawValue' => round($max, 2),
                        'formatted' => $this->formatMetricValue($max, $unit),
                        'icon' => 'mdi-trending-up',
                        'color' => '#E65100',
                    ],
                    [
                        'label' => $labels['kpi_records'],
                        'rawValue' => count($nums),
                        'formatted' => number_format(count($nums), 0, '.', ' '),
                        'icon' => 'mdi-counter',
                        'color' => '#4643a0',
                    ],
                ];
            }
        }

        // 4. Fallback to Excel statistics
        if ($excelPayload && is_array($excelPayload['statistics'] ?? null)) {
            foreach ($excelPayload['statistics'] as $colName => $stat) {
                if (count($kpis) >= 4 || ($stat['type'] ?? '') !== 'numeric') {
                    continue;
                }
                $sum = (float) ($stat['sum'] ?? 0);
                $unit = $this->inferUnitFromColumnName((string) $colName);
                $idx = count($kpis);
                $kpis[] = [
                    'label' => Str::headline((string) $colName),
                    'rawValue' => round($sum, 2),
                    'formatted' => $this->formatMetricValue($sum, $unit),
                    'icon' => $this->inferKpiIcon((string) $colName, $unit),
                    'color' => self::MODULE_PALETTE[$idx % count(self::MODULE_PALETTE)],
                ];
            }
        }

        return $kpis;
    }

    /**
     * @return array{0: array<int, string>, 1: array<int, array<int, mixed>>}
     */
    private function buildTableForSynthesis(
        array $sqlRows,
        array $sqlDatasets,
        array $charts,
        ?array $excelPayload
    ): array {
        $rawRows = [];
        if (!empty($sqlRows)) {
            $rawRows = array_slice($sqlRows, 0, 25);
        } elseif (!empty($sqlDatasets)) {
            foreach ($sqlDatasets as $ds) {
                if (!empty($ds['success']) && !empty($ds['rows'])) {
                    $rawRows = array_slice($ds['rows'], 0, 25);
                    break;
                }
            }
        } elseif ($excelPayload) {
            $rawRows = array_slice($excelPayload['rows'] ?? ($excelPayload['sampleRows'] ?? []), 0, 25);
        }

        if (!empty($rawRows)) {
            $first = (array) $rawRows[0];
            $cols = array_keys($first);
            $headers = array_map(fn ($c) => Str::headline((string) $c), $cols);
            $rows = [];
            foreach ($rawRows as $r) {
                $arr = (array) $r;
                $rowOut = [];
                foreach ($cols as $c) {
                    $val = $arr[$c] ?? '-';
                    $rowOut[] = is_numeric($val) ? round((float) $val, 2) : (string) $val;
                }
                $rows[] = $rowOut;
            }
            return [$headers, $rows];
        }

        // Fall back to first chart's table/series
        $firstChart = $charts[0] ?? null;
        if (is_array($firstChart)) {
            if (!empty($firstChart['table']['headers']) && !empty($firstChart['table']['rows'])) {
                return [$firstChart['table']['headers'], array_slice($firstChart['table']['rows'], 0, 25)];
            }
            $cats = $firstChart['categories'] ?? [];
            $series = $firstChart['series'] ?? [];
            if (!empty($cats) && !empty($series)) {
                $headers = ['Category'];
                foreach ($series as $s) {
                    $headers[] = is_array($s) ? (string) ($s['name'] ?? 'Value') : 'Value';
                }
                $rows = [];
                foreach (array_slice($cats, 0, 25) as $idx => $cat) {
                    $r = [(string) $cat];
                    foreach ($series as $s) {
                        $pt = is_array($s) ? ($s['data'][$idx] ?? 0) : ($s[$idx] ?? 0);
                        $r[] = is_array($pt) ? round((float) ($pt['y'] ?? 0), 2) : round((float) $pt, 2);
                    }
                    $rows[] = $r;
                }
                return [$headers, $rows];
            }
        }

        return [[], []];
    }

    private function renderSynthesizedDashboardTemplate(
        array $labels,
        bool $hasCharts,
        bool $hasTable,
        array $chartKeys
    ): string {
        $chartCards = '';
        if ($hasCharts) {
            $colsAttr = count($chartKeys) > 1 ? 'cols="12" md="6"' : 'cols="12"';
            foreach ($chartKeys as $k) {
                $chartCards .= <<<HTML
          <v-col {$colsAttr}>
            <v-card variant="outlined" class="rounded-xl pa-3 border h-100" elevation="0">
              <div class="d-flex align-center justify-space-between mb-2 ga-2">
                <div class="text-subtitle-2 font-weight-bold d-flex align-center ga-2">
                  <v-icon size="17" color="#42A5F5">mdi-chart-box-outline</v-icon>
                  <span>{{ charts['{$k}'].title }}</span>
                </div>
                <v-chip size="x-small" color="#42A5F5" variant="tonal" class="font-weight-bold">{{ charts['{$k}'].unit || fiscalBadge }}</v-chip>
              </div>
              <apexchart :type="charts['{$k}'].type" :height="charts['{$k}'].height || 270" :options="chartOptions(charts['{$k}'])" :series="charts['{$k}'].series" />
            </v-card>
          </v-col>
HTML;
            }
        }

        $tableTab = $hasTable
            ? "<v-tab value=\"table\"><v-icon start size=\"16\">mdi-table</v-icon>{$labels['tab_table']}</v-tab>"
            : '';

        $tableWindow = $hasTable ? <<<HTML
      <v-window-item value="table">
        <v-card variant="outlined" class="rounded-xl pa-3 border" elevation="0">
          <div class="d-flex align-center justify-space-between ga-2 mb-3 flex-wrap">
            <v-text-field
              v-model="state.search"
              label="{$labels['search_label']}"
              variant="outlined"
              density="compact"
              rounded
              clearable
              hide-details="auto"
              color="#42A5F5"
              prepend-inner-icon="mdi-magnify"
              style="max-width: 320px;"
            />
            <v-btn size="small" variant="tonal" color="#42A5F5" rounded="pill" prepend-icon="mdi-download" @click="exportCsv(state.headers, state.rows, 'jupiter-kpi-export.csv')">
              {$labels['export_csv']}
            </v-btn>
          </div>
          <v-table density="compact" class="rounded-lg border">
            <thead>
              <tr>
                <th v-for="(hdr, hIdx) in state.headers" :key="'h-' + hIdx" class="text-caption font-weight-bold">{{ hdr }}</th>
              </tr>
            </thead>
            <tbody>
              <tr
                v-for="(row, rIdx) in (state.search ? state.rows.filter((r) => r.join(' ').toLowerCase().includes(String(state.search).toLowerCase())) : state.rows)"
                :key="'r-' + rIdx"
              >
                <td v-for="(cell, cIdx) in row" :key="'c-' + rIdx + '-' + cIdx" class="text-caption">{{ cell }}</td>
              </tr>
            </tbody>
          </v-table>
        </v-card>
      </v-window-item>
HTML : '';

        return <<<VUE
<v-container fluid class="pa-0">
  <v-card class="rounded-xl pa-4 mb-3 text-white" style="background: linear-gradient(135deg, #1565C0 0%, #1E88E5 40%, #42A5F5 100%);" elevation="0">
    <div class="d-flex align-center justify-space-between flex-wrap ga-2">
      <div>
        <div class="text-subtitle-1 font-weight-bold d-flex align-center ga-2">
          <v-icon color="white">mdi-view-dashboard-outline</v-icon>
          <span>{{ state.headline }}</span>
        </div>
        <div class="d-flex align-center ga-2 mt-1 flex-wrap">
          <v-chip size="x-small" variant="tonal" color="white" class="font-weight-bold">{{ fiscalBadge }}</v-chip>
          <span class="text-caption" style="opacity: 0.9;">{$labels['verified_subtitle']}</span>
        </div>
      </div>
      <div class="d-flex align-center ga-2 flex-wrap">
        <v-btn size="small" variant="tonal" color="white" rounded="pill" prepend-icon="mdi-open-in-new" @click="navigateTo(state.routeTarget)">
          {$labels['open_module']}
        </v-btn>
        <v-btn size="small" variant="tonal" color="white" rounded="pill" prepend-icon="mdi-robot-outline" @click="askFollowUp(state.followUpPrompt)">
          {$labels['deep_dive']}
        </v-btn>
        <v-btn v-if="state.rows.length" size="small" variant="tonal" color="white" rounded="pill" prepend-icon="mdi-download" @click="exportCsv(state.headers, state.rows, 'jupiter-kpi-export.csv')">
          CSV
        </v-btn>
      </div>
    </div>
  </v-card>

  <v-row v-if="state.kpis.length" dense class="mb-3">
    <v-col v-for="(kpi, idx) in state.kpis" :key="'kpi-' + idx" cols="12" sm="6" md="3">
      <v-card variant="tonal" :color="kpi.color || '#42A5F5'" class="rounded-xl pa-3 border h-100" elevation="0">
        <div class="d-flex align-center justify-space-between ga-2 mb-1">
          <span class="text-caption font-weight-medium text-medium-emphasis">{{ kpi.label }}</span>
          <v-avatar size="28" :color="kpi.color || '#42A5F5'" variant="tonal">
            <v-icon size="16">{{ kpi.icon || 'mdi-chart-box-outline' }}</v-icon>
          </v-avatar>
        </div>
        <div class="text-subtitle-1 font-weight-bold d-flex align-center justify-space-between ga-1">
          <span>{{ kpi.formatted }}</span>
          <v-btn icon size="x-small" variant="text" :color="kpi.color || '#42A5F5'" @click="copyText(kpi.formatted, kpi.label)">
            <v-icon size="14">mdi-content-copy</v-icon>
          </v-btn>
        </div>
      </v-card>
    </v-col>
  </v-row>

  <v-tabs v-model="state.activeTab" color="#42A5F5" density="compact" class="mb-3">
    <v-tab value="overview"><v-icon start size="16">mdi-view-grid-outline</v-icon>{$labels['tab_overview']}</v-tab>
    {$tableTab}
  </v-tabs>

  <v-window v-model="state.activeTab">
    <v-window-item value="overview">
      <v-row dense>
        {$chartCards}
      </v-row>
    </v-window-item>
    {$tableWindow}
  </v-window>
</v-container>
VUE;
    }

    /**
     * @return array<string, string>
     */
    private function getDashboardUiLabels(string $locale): array
    {
        return match ($locale) {
            'fr' => [
                'verified_subtitle' => 'Données d\'entreprise vérifiées en direct',
                'open_module' => 'Ouvrir le module',
                'deep_dive' => 'Analyser plus en détail',
                'export_csv' => 'Exporter CSV',
                'search_label' => 'Filtrer les données',
                'tab_overview' => 'Vue d\'ensemble',
                'tab_table' => 'Tableau détaillé',
                'kpi_total' => 'Total cumulé',
                'kpi_average' => 'Moyenne',
                'kpi_peak' => 'Maximum',
                'kpi_records' => 'Catégories / Périodes',
                'follow_up_prompt' => 'Analyse les écarts clés et les principaux fournisseurs ou clients de ce tableau de bord.',
            ],
            'es' => [
                'verified_subtitle' => 'Datos de empresa verificados en vivo',
                'open_module' => 'Abrir módulo',
                'deep_dive' => 'Analizar en detalle',
                'export_csv' => 'Exportar CSV',
                'search_label' => 'Filtrar registros',
                'tab_overview' => 'Resumen',
                'tab_table' => 'Tabla detallada',
                'kpi_total' => 'Total acumulado',
                'kpi_average' => 'Promedio',
                'kpi_peak' => 'Máximo',
                'kpi_records' => 'Categorías / Períodos',
                'follow_up_prompt' => 'Analiza las variaciones clave y los principales proveedores o clientes de este panel.',
            ],
            'ar' => [
                'verified_subtitle' => 'بيانات الشركة الموثقة مباشرة',
                'open_module' => 'فتح الوحدة',
                'deep_dive' => 'تحليل أعمق',
                'export_csv' => 'تصدير CSV',
                'search_label' => 'تصفية البيانات',
                'tab_overview' => 'نظرة عامة',
                'tab_table' => 'جدول التفاصيل',
                'kpi_total' => 'الإجمالي',
                'kpi_average' => 'المتوسط',
                'kpi_peak' => 'الذروة',
                'kpi_records' => 'الفئات / الفترات',
                'follow_up_prompt' => 'حلل أبرز الفروقات وأهم الموردين أو العملاء في لوحة المؤشرات هذه.',
            ],
            default => [
                'verified_subtitle' => 'Verified live business metrics',
                'open_module' => 'Open Module',
                'deep_dive' => 'Deep Dive',
                'export_csv' => 'Export CSV',
                'search_label' => 'Filter rows',
                'tab_overview' => 'Overview',
                'tab_table' => 'Data Table',
                'kpi_total' => 'Total',
                'kpi_average' => 'Average',
                'kpi_peak' => 'Peak',
                'kpi_records' => 'Segments',
                'follow_up_prompt' => 'Break down the top variances and key suppliers or clients from this KPI dashboard.',
            ],
        };
    }

    private function inferModuleRouteFromQuestion(string $question): string
    {
        $lower = mb_strtolower($question, 'UTF-8');

        return match (true) {
            (bool) preg_match('/\b(supplier\s*invoice|facture\s*fournisseur|payment\s*order|ordre\s*de\s*paiement)\b/ui', $lower) => '/supplier_invoice/list_supplier_invoice',
            (bool) preg_match('/\b(client\s*invoice|facture\s*client|cr[eé]ance)\b/ui', $lower) => '/client_invoice/list_client_invoice',
            (bool) preg_match('/\b(production|usine|cong[eé]lation|guano|rendement)\b/ui', $lower) => '/production/list',
            (bool) preg_match('/\b(shipping|exp[eé]dition|vente|sales)\b/ui', $lower) => '/shippings/list_shipping',
            (bool) preg_match('/\b(warehouse|stock|entrep[oô]t|frigo|chambre)\b/ui', $lower) => '/warehouses',
            (bool) preg_match('/\b(workforce|quinzaine|quincena|fortnight|ouvrier|salaire)\b/ui', $lower) => '/workforce/fortnight',
            (bool) preg_match('/\b(charge|achat|purchase|d[eé]pense|supplier|fournisseur)\b/ui', $lower) => '/charges/list_charge',
            default => '/main-dashboard',
        };
    }

    private function inferDashboardTitle(string $question, string $locale): string
    {
        $clean = trim(preg_replace('/\s+/', ' ', $question) ?? '');
        $mentionsTech = (bool) preg_match('/\b(vue(?:\s*3|\.?js)?|vuetify|apexcharts?|mdi|mysql|laravel|php|pinia|vite|qwen|lm\s*studio)\b/i', $clean);
        if ($clean !== '' && !$mentionsTech && mb_strlen($clean, 'UTF-8') <= 64) {
            return Str::ucfirst($clean);
        }

        return match ($locale) {
            'fr' => 'Tableau de bord KPI Jupiter ERP',
            'es' => 'Panel de KPIs Jupiter ERP',
            'ar' => 'لوحة مؤشرات الأداء Jupiter ERP',
            default => 'Jupiter ERP KPI Dashboard',
        };
    }

    private function inferUnitFromColumnName(string $col): string
    {
        $lower = strtolower($col);
        if (preg_match('/(price|amount|total|montant|cost|paid|debt|balance|net|ht|ttc|dh|mad|revenue|margin|marge)/', $lower) && !str_contains($lower, 'weight')) {
            return 'DH';
        }
        if (preg_match('/(weight|kg|poids|ton)/', $lower)) {
            return 'KG';
        }
        if (preg_match('/(pct|percent|rate|taux|ratio|yield|rendement)/', $lower)) {
            return '%';
        }
        return '';
    }

    private function inferKpiIcon(string $col, string $unit): string
    {
        $lower = strtolower($col);
        if ($unit === 'DH') {
            return 'mdi-cash-multiple';
        }
        if ($unit === 'KG') {
            return 'mdi-scale';
        }
        if ($unit === '%') {
            return 'mdi-percent-outline';
        }
        if (str_contains($lower, 'count') || str_contains($lower, 'nbr')) {
            return 'mdi-counter';
        }
        return 'mdi-chart-box-outline';
    }

    private function formatMetricValue(float $val, string $unit): string
    {
        if ($unit === 'DH' || $unit === 'MAD') {
            return number_format($val, 2, '.', ' ') . ' ' . $unit;
        }
        if ($unit === 'KG') {
            return number_format($val, 2, '.', ' ') . ' KG';
        }
        if ($unit === '%') {
            return number_format($val, 1, '.', ' ') . '%';
        }
        if (floor($val) === $val) {
            return number_format($val, 0, '.', ' ');
        }
        return number_format($val, 2, '.', ' ');
    }

    private function buildReconstructedSfc(string $template, array $jsonMeta, string $css): string
    {
        $metaJson = json_encode($jsonMeta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) ?: '{}';
        $parts = [
            "<template>\n{$template}\n</template>",
            "<script type=\"application/json\">\n{$metaJson}\n</script>",
        ];
        if ($css !== '') {
            $parts[] = "<style scoped>\n{$css}\n</style>";
        }

        return implode("\n\n", $parts);
    }

    private function decodeJsonObject(string $raw): ?array
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return null;
        }

        $decoded = json_decode($trimmed, true);
        if (is_array($decoded)) {
            return $decoded;
        }

        $start = strpos($trimmed, '{');
        $end = strrpos($trimmed, '}');
        if ($start !== false && $end !== false && $end > $start) {
            $slice = substr($trimmed, $start, $end - $start + 1);
            $decoded = json_decode($slice, true);
            if (is_array($decoded)) {
                return $decoded;
            }
            // Strip trailing commas before closing } or ]
            $noTrailing = preg_replace('/,\s*([}\]])/', '$1', $slice);
            if (is_string($noTrailing)) {
                $decoded = json_decode($noTrailing, true);
                if (is_array($decoded)) {
                    return $decoded;
                }
            }
        }

        return null;
    }

    private function sanitizeRecursiveData(mixed $value): mixed
    {
        if (is_string($value)) {
            return preg_replace('/\bmdi-vuejs\b/i', 'mdi-view-dashboard-outline', $value) ?? $value;
        }

        if (!is_array($value)) {
            return $value;
        }

        $clean = [];
        foreach ($value as $k => $v) {
            if (is_string($k) && in_array(strtolower($k), ['__proto__', 'constructor', 'prototype'], true)) {
                continue;
            }
            $clean[$k] = $this->sanitizeRecursiveData($v);
        }

        return $clean;
    }
}
