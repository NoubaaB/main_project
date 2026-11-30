/**
 * /break-ui Worst-Case Catalog Fixture & Surface Schema for the AI Assistant.
 *
 * Usage: DEV-only (never enabled for production users unless import.meta.env.DEV
 * or explicit ?data=worst dev query param).
 *
 * Presets exported:
 *  - demo
 *  - worstCase
 *  - empty
 *  - single
 *  - thousandRows
 */

export const AI_UI_SURFACE_SCHEMA = [
  { field: 'userProfile.name', source: 'users.name', type: 'string', limit: '50 (DB & migration)', optional: false },
  { field: 'userProfile.email', source: 'users.email', type: 'string', limit: '50 (DB & migration)', optional: false },
  { field: 'conversation.title', source: 'chat_conversations.title', type: 'string', limit: '255 (DB varchar)', optional: true },
  { field: 'conversation.summary', source: 'chat_conversations.summary', type: 'text', limit: 'unbounded (TEXT)', optional: true },
  { field: 'conversation.owner_name', source: 'suppliers.name / users.name', type: 'string', limit: '100 (Controller) vs 255 (DB mismatch)', optional: false },
  { field: 'conversation.owner_email', source: 'suppliers.email / users.email', type: 'string', limit: '50 (DB) — 64-char real email overflows', optional: true },
  { field: 'message.text', source: 'chat_messages.text', type: 'longText', limit: 'unbounded (LONGTEXT) vs 1000 (ChargeController.description)', optional: false },
  { field: 'message.reasoning', source: 'chat_messages.reasoning', type: 'longText', limit: 'unbounded (LONGTEXT)', optional: true },
  { field: 'message.thinking_time', source: 'metadata.thinking_time', type: 'number (seconds)', limit: 'unbounded', optional: true },
  { field: 'message.file_name', source: 'chat_messages.file_name', type: 'string', limit: '255 (DB varchar)', optional: true },
  { field: 'message.metadata.sqlQuery', source: 'AiDatabaseService', type: 'string', limit: 'unbounded', optional: true },
  { field: 'message.metadata.rowCount', source: 'SQL result count', type: 'integer', limit: '0..1000+', optional: true },
  { field: 'amount_dh', source: 'charges.total_price / supplier_invoices.total_price', type: 'decimal(14,2) / decimal(15,2)', limit: '999999999999.99 DH (Dakhla 0% TVA)', optional: false },
  { field: 'workforce.full_name', source: 'workforces.full_name', type: 'string', limit: '255 (DB varchar)', optional: false },
];

const LONG_THOUGHT_TRACE = [
  'Step 1 — Dakhla Tax Regime Guardrail: Company operates in Dakhla-Oued Eddahab (Zone Franche / Hors Champ TVA). Confirm 0% TVA across all charges, supplier_invoices, and client_invoices (HT = Net). Never apply 20% TVA.',
  'Step 2 — Schema & Relationship Audit: Verified charges (total_price, total_weight, date, supplier_id, charge_category_id) joined to detail_charges (weight, unit_price, total_price, stockable_type = "App\\\\Models\\\\FishType") and suppliers (name, email, ice, plafond_amount).',
  'Step 3 — Multi-Script & Edge-Case Sanitization Check: Processing supplier records for Aleksandra Wiśniewska-Kowalczyk, Đặng Thị Ngọc Hân, 王秀英, نور الهدى عبد الرحمن, 👩‍💻 Priya, 🦊 Fox, and single-letter J. Preserving literal markdown/HTML tokens (<script>alert(1)</script>, **unclosed, &amp;) as inert text only.',
  'Step 4 — Balance Âgée (Loi 69-21) & Numeric Precision: Avoiding floating-point drift (0.1 + 0.2 = 0.30000000000000004 -> 0.30 DH), verifying extreme total 12,345,678.90 DH and negative credit adjustment -42.50 DH alongside 0.00 DH zero-activity rows.',
  'Step 5 — Chart & KPI Synthesis: Packaging 12-series ApexCharts specification with tabular-nums formatting, DH suffix, and read-only MySQL 8 ONLY_FULL_GROUP_BY aggregation.',
].join('\n\n');

const EXTREME_SQL_QUERY = `WITH monthly_dakhla_charges AS (
  SELECT
    DATE_FORMAT(c.date, '%Y-%m') AS period_month,
    cc.name_fr AS category_label,
    COALESCE(s.name, 'Untitled') AS supplier_name,
    COALESCE(s.email, '') AS supplier_email,
    ROUND(SUM(c.total_price), 2) AS total_ht_dh,
    0.00 AS tva_dh,
    ROUND(SUM(c.total_price), 2) AS total_net_dh,
    ROUND(SUM(c.total_weight), 2) AS total_weight_kg,
    COUNT(DISTINCT c.id) AS charge_count
  FROM charges c
  INNER JOIN charge_categories cc ON cc.id = c.charge_category_id
  LEFT JOIN suppliers s ON s.id = c.supplier_id
  WHERE c.deleted_at IS NULL
    AND c.date BETWEEN '2025-01-01' AND '2026-12-31'
  GROUP BY DATE_FORMAT(c.date, '%Y-%m'), cc.name_fr, s.name, s.email
),
supplier_aging AS (
  SELECT
    si.supplier_id,
    SUM(CASE WHEN DATEDIFF(CURRENT_DATE, si.date) <= 30 THEN si.total_price ELSE 0 END) AS bucket_0_30_dh,
    SUM(CASE WHEN DATEDIFF(CURRENT_DATE, si.date) BETWEEN 31 AND 60 THEN si.total_price ELSE 0 END) AS bucket_31_60_dh,
    SUM(CASE WHEN DATEDIFF(CURRENT_DATE, si.date) > 90 THEN si.total_price ELSE 0 END) AS bucket_gt_90_dh
  FROM supplier_invoices si
  WHERE si.deleted_at IS NULL
  GROUP BY si.supplier_id
)
SELECT
  m.period_month,
  m.category_label,
  m.supplier_name,
  m.supplier_email,
  m.total_ht_dh,
  m.tva_dh,
  m.total_net_dh,
  m.total_weight_kg,
  m.charge_count
FROM monthly_dakhla_charges m
ORDER BY m.total_net_dh DESC, m.period_month ASC
LIMIT 100`;

const PASTED_2000_CHAR_DESCRIPTION = [
  'Dakhla Zone Franche Audit Note — Detailed reconciliation across fish receptions, cold-room storage tariffs, and supplier invoices (0% TVA, HT = Net):',
  ...Array.from({ length: 18 }, (_, i) =>
    `Batch #${String(i + 1).padStart(3, '0')} [Dakhla Port -> Cold Room B${(i % 4) + 1}]: Sardine / Poulpe reception verified without TVA surcharge; net weight ${(1420.5 + i * 37.25).toFixed(2)} Kg, unit price ${(18.4 + (i % 5) * 1.15).toFixed(2)} DH/Kg.`
  ),
].join(' ').slice(0, 2040);

function buildWorstCaseExcelColumns() {
  return [
    { name: 'id', type: 'numeric', totalCount: 25, nonNullCount: 25, nullCount: 0, fillRate: 100, uniqueCount: 25, isCurrencyLike: false, isWeightLike: false, sum: 325, avg: 13, min: 1, max: 25, median: 13, zeroCount: 0, negativeCount: 0, topValues: [], distribution: [{ label: '1 - 25', min: 1, max: 25, count: 25, percentage: 100 }] },
    { name: 'supplier_name', type: 'categorical', totalCount: 25, nonNullCount: 23, nullCount: 2, fillRate: 92, uniqueCount: 18, isCurrencyLike: false, isWeightLike: false, sum: null, avg: null, min: null, max: null, median: null, zeroCount: 0, negativeCount: 0, topValues: [{ value: 'Aleksandra Wiśniewska-Kowalczyk', count: 2, percentage: 8.7 }, { value: 'Đặng Thị Ngọc Hân', count: 2, percentage: 8.7 }, { value: 'نور الهدى عبد الرحمن', count: 2, percentage: 8.7 }], distribution: [] },
    { name: 'contact_email', type: 'categorical', totalCount: 25, nonNullCount: 22, nullCount: 3, fillRate: 88, uniqueCount: 16, isCurrencyLike: false, isWeightLike: false, sum: null, avg: null, min: null, max: null, median: null, zeroCount: 0, negativeCount: 0, topValues: [{ value: 'bartholomew.fitzgerald@northwind-industries-holdings.example.com', count: 2, percentage: 9.1 }, { value: 'a@b.co', count: 2, percentage: 9.1 }], distribution: [] },
    { name: 'category_label', type: 'categorical', totalCount: 25, nonNullCount: 24, nullCount: 1, fillRate: 96, uniqueCount: 10, isCurrencyLike: false, isWeightLike: false, sum: null, avg: null, min: null, max: null, median: null, zeroCount: 0, negativeCount: 0, topValues: [{ value: 'Paramètres de confidentialité et de sécurité', count: 4, percentage: 16.7 }, { value: 'Benachrichtigungseinstellungen', count: 3, percentage: 12.5 }], distribution: [] },
    { name: 'amount_ht_dh', type: 'numeric', totalCount: 25, nonNullCount: 24, nullCount: 1, fillRate: 96, uniqueCount: 20, isCurrencyLike: true, isWeightLike: false, sum: 12845636.7, avg: 535234.86, min: -42.5, max: 12345678.9, median: 1284, zeroCount: 2, negativeCount: 1, topValues: [], distribution: [{ label: '-42.5 - 0', min: -42.5, max: 0, count: 4, percentage: 16.7 }, { label: '0.3 - 1284', min: 0.3, max: 1284, count: 19, percentage: 79.2 }, { label: '12345678.9', min: 12345678.9, max: 12345678.9, count: 1, percentage: 4.1 }] },
    { name: 'tva_rate_dakhla', type: 'numeric', totalCount: 25, nonNullCount: 25, nullCount: 0, fillRate: 100, uniqueCount: 1, isCurrencyLike: false, isWeightLike: false, sum: 0, avg: 0, min: 0, max: 0, median: 0, zeroCount: 25, negativeCount: 0, topValues: [], distribution: [{ label: '0', min: 0, max: 0, count: 25, percentage: 100 }] },
    { name: 'net_weight_kg', type: 'numeric', totalCount: 25, nonNullCount: 23, nullCount: 2, fillRate: 92, uniqueCount: 19, isCurrencyLike: false, isWeightLike: true, sum: 1048294.5, avg: 45578.02, min: 0, max: 1000000, median: 1284, zeroCount: 1, negativeCount: 0, topValues: [], distribution: [{ label: '0 - 1000000', min: 0, max: 1000000, count: 23, percentage: 100 }] },
    { name: 'fill_pct', type: 'numeric', totalCount: 25, nonNullCount: 24, nullCount: 1, fillRate: 96, uniqueCount: 14, isCurrencyLike: false, isWeightLike: false, sum: 1842, avg: 76.75, min: -3, max: 142, median: 88, zeroCount: 1, negativeCount: 1, topValues: [], distribution: [{ label: '-3 - 142', min: -3, max: 142, count: 24, percentage: 100 }] },
    { name: 'tracking_ref', type: 'categorical', totalCount: 25, nonNullCount: 25, nullCount: 0, fillRate: 100, uniqueCount: 24, isCurrencyLike: false, isWeightLike: false, sum: null, avg: null, min: null, max: null, median: null, zeroCount: 0, negativeCount: 0, topValues: [{ value: '9f8e7d6c-5b4a-4c3d-8e2f-1a0b9c8d7e6f', count: 2, percentage: 8 }], distribution: [] },
    { name: 'notes_raw', type: 'categorical', totalCount: 25, nonNullCount: 21, nullCount: 4, fillRate: 84, uniqueCount: 18, isCurrencyLike: false, isWeightLike: false, sum: null, avg: null, min: null, max: null, median: null, zeroCount: 0, negativeCount: 0, topValues: [{ value: '<script>alert(1)</script>', count: 2, percentage: 9.5 }, { value: '**unclosed', count: 2, percentage: 9.5 }], distribution: [] },
    { name: 'recorded_at', type: 'date', totalCount: 25, nonNullCount: 25, nullCount: 0, fillRate: 100, uniqueCount: 12, isCurrencyLike: false, isWeightLike: false, sum: null, avg: null, min: '1970-01-01', max: '2027-03-15', median: '2026-11-25', zeroCount: 0, negativeCount: 0, topValues: [{ value: '2025-12-31T23:30:00-08:00', count: 2, percentage: 8 }], distribution: [] },
    { name: 'status', type: 'categorical', totalCount: 25, nonNullCount: 25, nullCount: 0, fillRate: 100, uniqueCount: 5, isCurrencyLike: false, isWeightLike: false, sum: null, avg: null, min: null, max: null, median: null, zeroCount: 0, negativeCount: 0, topValues: [{ value: 'Invitation expired 12 days ago', count: 5, percentage: 20 }, { value: 'active', count: 10, percentage: 40 }], distribution: [] },
  ];
}

function buildWorstCaseExcelRows() {
  return [
    {
      id: 1,
      supplier_name: 'Aleksandra Wiśniewska-Kowalczyk',
      contact_email: 'bartholomew.fitzgerald@northwind-industries-holdings.example.com',
      category_label: 'Paramètres de confidentialité et de sécurité',
      amount_ht_dh: 12345678.9,
      tva_rate_dakhla: 0,
      net_weight_kg: 1000000,
      fill_pct: '142%',
      tracking_ref: '9f8e7d6c-5b4a-4c3d-8e2f-1a0b9c8d7e6f',
      notes_raw: '<script>alert(1)</script>',
      recorded_at: '2025-12-31T23:30:00-08:00',
      status: 'Invitation expired 12 days ago',
    },
    {
      id: 2,
      supplier_name: 'Đặng Thị Ngọc Hân',
      contact_email: 'first.last+billing-notifications@example.com',
      category_label: 'Benachrichtigungseinstellungen',
      amount_ht_dh: -42.5,
      tva_rate_dakhla: 0,
      net_weight_kg: 1284,
      fill_pct: '-3%',
      tracking_ref: 'IMG_20250914_183022_HDR_portrait_edited_edited.HEIC',
      notes_raw: '**unclosed &amp; literal **bold**',
      recorded_at: '1970-01-01T00:00:00Z',
      status: 'active',
    },
    {
      id: 3,
      supplier_name: 'نور الهدى عبد الرحمن',
      contact_email: 'ops@sub.department.region.example.co.uk',
      category_label: 'customer-feedback-from-enterprise-onboarding-dakhla-export',
      amount_ht_dh: 0.1 + 0.2,
      tva_rate_dakhla: 0,
      net_weight_kg: 0,
      fill_pct: '0%',
      tracking_ref: 'DKH-2026-RTL-003',
      notes_raw: 'تصدير الداخلة 0% ضريبة القيمة المضافة — HT = Net',
      recorded_at: '2026-11-25T12:00:00Z',
      status: 'invited',
    },
    {
      id: 4,
      supplier_name: '王秀英',
      contact_email: 'a@b.co',
      category_label: 'Poisson Frais (Dakhla)',
      amount_ht_dh: 0,
      tva_rate_dakhla: 0,
      net_weight_kg: 450.75,
      fill_pct: '100%',
      tracking_ref: 'DKH-CJK-004',
      notes_raw: 'Line one\nLine two',
      recorded_at: '2027-03-15T10:00:00Z',
      status: 'expired',
    },
    {
      id: 5,
      supplier_name: '👩‍💻 Priya',
      contact_email: 'priya.ops@example.org',
      category_label: 'Untitled',
      amount_ht_dh: 89450.25,
      tva_rate_dakhla: 0,
      net_weight_kg: 5210,
      fill_pct: '98%',
      tracking_ref: 'DKH-ZWJ-005',
      notes_raw: '<img src=x onerror="alert(1)">',
      recorded_at: '2026-11-24T09:15:00Z',
      status: 'suspended',
    },
    {
      id: 6,
      supplier_name: '🦊 Fox',
      contact_email: null,
      category_label: '',
      amount_ht_dh: null,
      tva_rate_dakhla: 0,
      net_weight_kg: undefined,
      fill_pct: 'NaN',
      tracking_ref: 'DKH-EMOJI-006',
      notes_raw: '   ',
      recorded_at: '2026-11-23T08:00:00Z',
      status: 'active',
    },
    {
      id: 7,
      supplier_name: 'J',
      contact_email: 'j@example.test',
      category_label: 'Senior Product Design Engineer, Platform Infrastructure & Dakhla Cold-Chain ERP',
      amount_ht_dh: 1284,
      tva_rate_dakhla: 0,
      net_weight_kg: 1284,
      fill_pct: '50%',
      tracking_ref: 'DKH-MIN-007',
      notes_raw: 'Single-letter name click target & initials fallback',
      recorded_at: '2026-11-22T14:30:00Z',
      status: 'active',
    },
    {
      id: 8,
      supplier_name: 'Christopher Alexander Montgomery III',
      contact_email: 'chris.montgomery@example.com',
      category_label: 'Logistique & Transport Frigorifique',
      amount_ht_dh: 342190.8,
      tva_rate_dakhla: 0,
      net_weight_kg: 19200,
      fill_pct: '91%',
      tracking_ref: 'DKH-SUFFIX-008',
      notes_raw: 'NaN / undefined defensive formatting guard',
      recorded_at: '2026-11-21T16:45:00Z',
      status: 'active',
    },
    {
      id: 9,
      supplier_name: "Seán O'Brien-Ó Súilleabháin",
      contact_email: 'sean.obrien@example.com',
      category_label: 'Glace & Emballage Export',
      amount_ht_dh: 12450,
      tva_rate_dakhla: 0,
      net_weight_kg: 800,
      fill_pct: '76%',
      tracking_ref: 'DKH-APO-009',
      notes_raw: "Apostrophe & O'Brien escaping verification",
      recorded_at: '2026-11-20T11:20:00Z',
      status: 'invited',
    },
    {
      id: 10,
      supplier_name: '  Sam   Lee ',
      contact_email: 'sam.lee@example.com',
      category_label: 'Manutention Port Dakhla',
      amount_ht_dh: 50000,
      tva_rate_dakhla: 0,
      net_weight_kg: 2400,
      fill_pct: '84%',
      tracking_ref: 'DKH-TRIM-010',
      notes_raw: 'Leading/trailing spaces test',
      recorded_at: '2026-11-19T10:10:00Z',
      status: 'active',
    },
  ];
}

function buildTwelveSeriesChart() {
  const categories = [
    'Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun',
    'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec',
  ];
  const seriesNames = [
    'Aleksandra Wiśniewska-Kowalczyk (HT)',
    'Đặng Thị Ngọc Hân (Sardine)',
    'نور الهدى عبد الرحمن (Poulpe)',
    'Paramètres de confidentialité et de sécurité',
    'Benachrichtigungseinstellungen',
    '👩‍💻 Priya Cold-Room B1',
    '🦊 Fox Logistics Dakhla',
    '王秀英 Export Lot',
    'J (Single-Letter Supplier)',
    '0% TVA Credit Adjustments (-42.50 DH)',
    'Glace & Emballage (PCGM 612)',
    'Transport Frigorifique (PCGM 614)',
  ];

  const series = seriesNames.map((name, idx) => ({
    name,
    data: categories.map((_, mIdx) => {
      if (idx === 0 && mIdx === 11) return 12345678.9;
      if (idx === 9 && mIdx === 5) return -42.5;
      if (idx === 8 && mIdx === 2) return 0;
      if (idx === 7 && mIdx === 3) return Number((0.1 + 0.2).toFixed(2));
      return Math.round((18500 + idx * 7420 + ((mIdx * 3190) % 24000)) * 100) / 100;
    }),
  }));

  const rows = buildWorstCaseExcelRows().map((r) => [
    r.id,
    r.supplier_name,
    r.contact_email || '—',
    r.category_label || 'Untitled',
    r.amount_ht_dh === null || r.amount_ht_dh === undefined ? '—' : `${r.amount_ht_dh} DH`,
    '0% TVA',
    r.notes_raw,
  ]);

  return {
    title: 'Paramètres de confidentialité et de sécurité — Dakhla 12-Series Charges (HT · 0% TVA)',
    subtitle: 'bartholomew.fitzgerald@northwind-industries-holdings.example.com · Benachrichtigungseinstellungen',
    type: 'line',
    categories,
    series,
    currency: 'DH',
    is_currency: true,
    dakhla_zero_tva: true,
    kpis: [
      { label: 'Total Charges (HT)', value: '12,345,678.90 DH', rawValue: 12345678.9, icon: 'mdi-cash-multiple', color: '#42A5F5' },
      { label: 'Credit Adjustment', value: '-42.50 DH', rawValue: -42.5, icon: 'mdi-cash-minus', color: '#EF4444' },
      { label: 'Dakhla TVA Applied', value: '0.00 DH', rawValue: 0, icon: 'mdi-percent-outline', color: '#10B981' },
      { label: 'Float Guard (0.1+0.2)', value: '0.30 DH', rawValue: 0.1 + 0.2, icon: 'mdi-calculator-variant', color: '#F59E0B' },
      { label: 'Active Lots', value: '1,284', rawValue: 1284, icon: 'mdi-package-variant-closed', color: '#1565C0' },
      { label: 'Cold Room Load', value: '142%', rawValue: 142, icon: 'mdi-snowflake-alert', color: '#8B5CF6' },
    ],
    table: {
      headers: ['ID', 'Supplier', 'Email', 'Category', 'Amount (HT)', 'TVA', 'Raw Note (Escaped)'],
      rows,
    },
  };
}

function buildDemo2026KpisUiBlock() {
  const kpiCards = [
    { label: 'Total Charges (HT)', value: 7845200, formatted: '7,845,200.00 DH', delta: '+8.4% YoY', icon: 'mdi-cash-multiple', color: '#42A5F5' },
    { label: 'Production Volume', value: 1482500, formatted: '1,482,500 Kg', delta: '+12.1% YoY', icon: 'mdi-fish', color: '#00897B' },
    { label: 'Export Shipments', value: 11240000, formatted: '11,240,000.00 DH', delta: '+15.6% YoY', icon: 'mdi-ferry', color: '#4643a0' },
    { label: 'Dakhla TVA Applied', value: 0, formatted: '0.00 DH (0% TVA)', delta: 'Zone Franche', icon: 'mdi-shield-check-outline', color: '#10B981' },
  ];
  const categoryRows = [
    { category: 'Poisson Frais (PCGM 611)', amount: 4680000, weight: 985000, share: 59.7 },
    { category: 'Main-d\'œuvre Quinzaine (617)', amount: 1425200, weight: 0, share: 18.2 },
    { category: 'Glace & Emballage (612)', amount: 980000, weight: 312000, share: 12.5 },
    { category: 'Transport Frigorifique (614)', amount: 760000, weight: 185500, share: 9.6 },
  ];
  return {
    id: 'ui-demo-2026-kpis',
    title: 'Dakhla 2026 Yearly KPIs Executive Dashboard (0% TVA)',
    subtitle: 'Interactive Vue 3 + Vuetify 3 + ApexCharts summary · HT = Net',
    icon: 'mdi-view-dashboard-variant-outline',
    synthesized: false,
    state: {
      activeTab: 'overview',
      selectedPeriod: '2026',
      kpiCards,
      categoryRows,
    },
    charts: {
      yearlyKpiTrend: {
        type: 'area',
        height: 265,
        title: '2026 Monthly Charges vs Export Revenue (DH · 0% TVA)',
        unit: 'DH',
        value_format: 'currency',
        categories: ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'],
        series: [
          { name: 'Export Shipments (DH)', data: [720000, 765000, 810000, 845000, 890000, 940000, 985000, 1020000, 1015000, 1050000, 1085000, 1115000] },
          { name: 'Operational Charges HT (DH)', data: [510000, 540000, 585000, 602000, 635000, 668000, 690000, 712000, 698000, 725000, 738000, 742200] },
        ],
      },
      categoryAllocation: {
        type: 'donut',
        height: 250,
        title: '2026 Cost Share by PCGM Category (DH)',
        unit: 'DH',
        value_format: 'currency',
        categories: ['Poisson Frais', 'Main-d\'œuvre', 'Glace & Emballage', 'Transport Frigo'],
        series: [{ name: 'Montant HT (DH)', data: [4680000, 1425200, 980000, 760000] }],
      },
    },
    template: `
      <div class="ai-kpi-dashboard">
        <v-row dense class="mb-3">
          <v-col
            v-for="(kpi, idx) in state.kpiCards"
            :key="'dkpi-' + idx"
            cols="12"
            sm="6"
            md="3"
          >
            <v-card variant="tonal" :color="kpi.color" rounded="xl" class="pa-3 h-100 border">
              <div class="d-flex align-center justify-space-between ga-2 mb-1">
                <span class="text-caption font-weight-bold text-medium-emphasis">{{ kpi.label }}</span>
                <v-avatar size="28" :color="kpi.color" variant="flat">
                  <v-icon size="16" color="white">{{ kpi.icon }}</v-icon>
                </v-avatar>
              </div>
              <div class="text-subtitle-1 font-weight-bold tabular-nums">{{ kpi.formatted }}</div>
              <v-chip size="x-small" :color="kpi.color" variant="tonal" class="mt-1 font-weight-bold">
                {{ kpi.delta }}
              </v-chip>
            </v-card>
          </v-col>
        </v-row>

        <v-tabs v-model="state.activeTab" color="#42A5F5" density="compact" class="mb-2 border-b">
          <v-tab value="overview" class="text-none">
            <v-icon start size="16">mdi-chart-areaspline</v-icon>
            2026 Monthly KPIs
          </v-tab>
          <v-tab value="breakdown" class="text-none">
            <v-icon start size="16">mdi-chart-donut</v-icon>
            Category Breakdown
          </v-tab>
          <v-tab value="actions" class="text-none">
            <v-icon start size="16">mdi-lightning-bolt-outline</v-icon>
            ERP Shortcuts
          </v-tab>
        </v-tabs>

        <v-window v-model="state.activeTab">
          <v-window-item value="overview">
            <v-card variant="outlined" rounded="xl" class="pa-3">
              <div class="d-flex align-center justify-space-between ga-2 mb-2 flex-wrap">
                <span class="text-caption font-weight-bold text-charge">{{ charts.yearlyKpiTrend.title }}</span>
                <v-chip size="x-small" color="#42A5F5" variant="tonal">{{ fiscalBadge || 'Dakhla · 0% TVA' }}</v-chip>
              </div>
              <apexchart
                :type="charts.yearlyKpiTrend.type"
                :height="charts.yearlyKpiTrend.height || 260"
                :options="chartOptions(charts.yearlyKpiTrend)"
                :series="charts.yearlyKpiTrend.series"
              />
            </v-card>
          </v-window-item>

          <v-window-item value="breakdown">
            <v-row dense>
              <v-col cols="12" md="5">
                <v-card variant="outlined" rounded="xl" class="pa-3 h-100">
                  <apexchart
                    :type="charts.categoryAllocation.type"
                    :height="charts.categoryAllocation.height || 250"
                    :options="chartOptions(charts.categoryAllocation)"
                    :series="charts.categoryAllocation.series"
                  />
                </v-card>
              </v-col>
              <v-col cols="12" md="7">
                <v-card variant="outlined" rounded="xl" class="pa-2 h-100">
                  <v-table density="compact">
                    <thead>
                      <tr>
                        <th class="text-caption font-weight-bold">Category</th>
                        <th class="text-caption font-weight-bold text-end">Amount HT</th>
                        <th class="text-caption font-weight-bold text-end">Share</th>
                      </tr>
                    </thead>
                    <tbody>
                      <tr v-for="(row, rIdx) in state.categoryRows" :key="'cat-r-' + rIdx">
                        <td class="text-caption font-weight-medium">{{ row.category }}</td>
                        <td class="text-caption text-end tabular-nums">{{ formatCurrency(row.amount, 'DH') }}</td>
                        <td class="text-caption text-end tabular-nums">
                          <v-chip size="x-small" color="#42A5F5" variant="tonal">{{ formatPercent(row.share) }}</v-chip>
                        </td>
                      </tr>
                    </tbody>
                  </v-table>
                </v-card>
              </v-col>
            </v-row>
          </v-window-item>

          <v-window-item value="actions">
            <v-card variant="outlined" rounded="xl" class="pa-3">
              <div class="text-caption text-medium-emphasis mb-3">
                Jump straight to ERP modules, export 2026 KPIs, or trigger a deeper AI breakdown:
              </div>
              <div class="d-flex flex-wrap ga-2">
                <v-btn
                  size="small"
                  color="#42A5F5"
                  variant="flat"
                  rounded="lg"
                  class="text-white text-none font-weight-bold"
                  prepend-icon="mdi-receipt-text-outline"
                  @click="navigateTo('/charges/list_charge')"
                >
                  Open Charges Ledger
                </v-btn>
                <v-btn
                  size="small"
                  color="#00897B"
                  variant="tonal"
                  rounded="lg"
                  class="text-none font-weight-bold"
                  prepend-icon="mdi-factory"
                  @click="navigateTo('/production/list')"
                >
                  Production Lots
                </v-btn>
                <v-btn
                  size="small"
                  color="#42A5F5"
                  variant="tonal"
                  rounded="lg"
                  class="text-none font-weight-bold"
                  prepend-icon="mdi-robot-outline"
                  @click="askFollowUp('Break down Q4 2026 supplier charges by fish species (0% TVA)')"
                >
                  Analyze Q4 by Species
                </v-btn>
                <v-btn
                  size="small"
                  color="#42A5F5"
                  variant="outlined"
                  rounded="lg"
                  class="text-none font-weight-bold"
                  prepend-icon="mdi-content-copy"
                  @click="copyText('2026 KPIs: Charges 7,845,200 DH | Production 1,482,500 Kg | Exports 11,240,000 DH (0% TVA)', '2026 KPI Summary')"
                >
                  Copy KPI Summary
                </v-btn>
                <v-btn
                  size="small"
                  color="#42A5F5"
                  variant="outlined"
                  rounded="lg"
                  class="text-none font-weight-bold"
                  prepend-icon="mdi-download"
                  @click="exportCsv(['Category', 'Amount HT (DH)', 'Weight (Kg)', 'Share (%)'], state.categoryRows.map(r => [r.category, r.amount, r.weight, r.share]), 'dakhla_2026_kpis')"
                >
                  Export CSV
                </v-btn>
              </div>
            </v-card>
          </v-window-item>
        </v-window>
      </div>
    `,
    styles: `
      .ai-kpi-dashboard {
        width: 100%;
        min-width: 0;
      }
      .text-charge {
        color: #42A5F5;
      }
    `,
  };
}

function buildWorstCaseUiBlock() {
  const worstKpis = [
    { label: 'Max Charge (Aleksandra Wiśniewska-Kowalczyk)', value: '12,345,678.90 DH', icon: 'mdi-cash-multiple', color: '#42A5F5' },
    { label: 'Credit Note Adjustment', value: '-42.50 DH', icon: 'mdi-cash-minus', color: '#EF4444' },
    { label: 'Dakhla 0% TVA (نور الهدى عبد الرحمن)', value: '0.00 DH', icon: 'mdi-shield-check-outline', color: '#10B981' },
    { label: 'Cold Room Load (👩‍💻 Priya)', value: '142%', icon: 'mdi-snowflake-alert', color: '#8B5CF6' },
  ];
  const worstRows = [
    { supplier: 'Aleksandra Wiśniewska-Kowalczyk', email: 'bartholomew.fitzgerald@northwind-industries-holdings.example.com', amount: 12345678.9, status: 'Active' },
    { supplier: 'Đặng Thị Ngọc Hân', email: 'first.last+billing-notifications@example.com', amount: -42.5, status: 'Credit' },
    { supplier: 'نور الهدى عبد الرحمن', email: 'ops@sub.department.region.example.co.uk', amount: 0.3, status: 'Verified 0% TVA' },
    { supplier: '王秀英 · J', email: 'a@b.co', amount: 0, status: 'Zero Activity' },
  ];
  return {
    id: 'ui-worst-case-stress',
    title: 'Paramètres de confidentialité et de sécurité — Worst-Case Vue UI Stress Test (0% TVA)',
    subtitle: 'Benachrichtigungseinstellungen · Multi-script LTR/RTL · Light & Dark adaptive',
    icon: 'mdi-vuejs',
    synthesized: false,
    state: {
      activeTab: 'kpis',
      worstKpis,
      worstRows,
    },
    charts: {
      yearlyStressChart: {
        type: 'bar',
        height: 255,
        title: '2026 Extreme Variance KPIs (DH · 0% TVA)',
        unit: 'DH',
        value_format: 'currency',
        categories: ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'],
        series: [
          { name: 'Aleksandra Wiśniewska-Kowalczyk', data: [420000, 510000, 0, 620000, 740000, 890000, 910000, 1020000, 1140000, 1280000, 1450000, 12345678.9] },
          { name: 'Credit Adjustments (-42.50 DH)', data: [12000, 15000, 0.3, 18000, 21000, -42.5, 24000, 28000, 31000, 35000, 39000, 44000] },
        ],
      },
    },
    template: `
      <div class="ai-worst-ui">
        <v-row dense class="mb-3">
          <v-col v-for="(item, idx) in state.worstKpis" :key="'wk-' + idx" cols="12" sm="6">
            <v-card variant="tonal" :color="item.color" rounded="xl" class="pa-3 h-100 border">
              <div class="d-flex align-start justify-space-between ga-2">
                <div style="min-width: 0; flex: 1 1 auto;">
                  <div class="text-caption font-weight-bold text-medium-emphasis ai-wrap-anywhere" dir="auto">{{ item.label }}</div>
                  <div class="text-subtitle-2 font-weight-bold tabular-nums mt-1 ai-wrap-anywhere">{{ item.value }}</div>
                </div>
                <v-icon size="20" :color="item.color" class="flex-shrink-0">{{ item.icon }}</v-icon>
              </div>
            </v-card>
          </v-col>
        </v-row>

        <v-tabs v-model="state.activeTab" color="#42A5F5" density="compact" class="mb-2 border-b">
          <v-tab value="kpis" class="text-none">
            <v-icon start size="15">mdi-chart-bar</v-icon>
            Yearly KPI Stress
          </v-tab>
          <v-tab value="ledger" class="text-none">
            <v-icon start size="15">mdi-table-alert</v-icon>
            Long Email & RTL Grid
          </v-tab>
        </v-tabs>

        <v-window v-model="state.activeTab">
          <v-window-item value="kpis">
            <v-card variant="outlined" rounded="xl" class="pa-3">
              <apexchart
                :type="charts.yearlyStressChart.type"
                :height="charts.yearlyStressChart.height || 255"
                :options="chartOptions(charts.yearlyStressChart)"
                :series="charts.yearlyStressChart.series"
              />
              <div class="d-flex flex-wrap ga-2 mt-3">
                <v-btn
                  size="x-small"
                  color="#42A5F5"
                  variant="flat"
                  rounded="lg"
                  class="text-white text-none font-weight-bold"
                  prepend-icon="mdi-open-in-new"
                  @click="navigateTo('/charges/list_charge')"
                >
                  Navigate Charges
                </v-btn>
                <v-btn
                  size="x-small"
                  color="#42A5F5"
                  variant="tonal"
                  rounded="lg"
                  class="text-none font-weight-bold"
                  prepend-icon="mdi-refresh"
                  @click="askFollowUp('Verify 0% TVA balance for Aleksandra Wiśniewska-Kowalczyk')"
                >
                  Follow-up Check
                </v-btn>
              </div>
            </v-card>
          </v-window-item>
          <v-window-item value="ledger">
            <v-card variant="outlined" rounded="xl" class="pa-2">
              <v-table density="compact">
                <thead>
                  <tr>
                    <th class="text-caption font-weight-bold">Supplier</th>
                    <th class="text-caption font-weight-bold">Email</th>
                    <th class="text-caption font-weight-bold text-end">Amount (HT)</th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-for="(r, rIdx) in state.worstRows" :key="'wr-' + rIdx">
                    <td class="text-caption ai-wrap-anywhere" dir="auto">{{ r.supplier }}</td>
                    <td class="text-caption ai-wrap-anywhere">{{ r.email }}</td>
                    <td class="text-caption text-end tabular-nums text-no-wrap">{{ formatCurrency(r.amount, 'DH') }}</td>
                  </tr>
                </tbody>
              </v-table>
            </v-card>
          </v-window-item>
        </v-window>
      </div>
    `,
    styles: `
      .ai-worst-ui {
        width: 100%;
        min-width: 0;
      }
      .ai-wrap-anywhere {
        overflow-wrap: anywhere;
        word-break: normal;
      }
    `,
  };
}

function buildThousandDatasetRows(total = 1284) {
  const names = [
    'Pêcheries du Sud Dakhla',
    'Aleksandra Wiśniewska-Kowalczyk',
    'Đặng Thị Ngọc Hân',
    'نور الهدى عبد الرحمن',
    'Atlantique Froid SARL',
    '王秀英',
    '👩‍💻 Priya',
    'J',
  ];
  const categories = [
    'Poisson Frais (PCGM 611)',
    'Carburant & Glace (PCGM 612)',
    'Transport Frigorifique (PCGM 614)',
    'Manutention Portuaire (PCGM 617)',
  ];
  const rows = [];
  for (let i = 1; i <= total; i++) {
    const amount = i === 1 ? 12345678.9 : i === 2 ? -42.5 : i === 3 ? 0 : Math.round((450 + ((i * 137.45) % 48000)) * 100) / 100;
    rows.push({
      id: i,
      supplier_name: names[i % names.length],
      category_label: categories[i % categories.length],
      amount_ht_dh: amount,
      tva_rate_dakhla: 0,
      net_weight_kg: Math.round((120 + ((i * 53.2) % 3500)) * 100) / 100,
      recorded_at: `2026-${String(((i - 1) % 12) + 1).padStart(2, '0')}-${String(((i - 1) % 28) + 1).padStart(2, '0')}`,
      status: i % 15 === 0 ? 'Invitation expired 12 days ago' : 'active',
    });
  }
  return rows;
}

export const demo = {
  userProfile: {
    name: 'Karim Benali',
    email: 'karim.benali@villamar.example.com',
  },
  conversations: [
    {
      id: 'conv-demo-1',
      title: 'Monthly Dakhla Charges (HT · 0% TVA)',
      summary: 'Breakdown of PCGM Classe 61 operational charges without TVA.',
      last_message_at: '2026-11-25T11:30:00Z',
      updated_at: '2026-11-25T11:30:00Z',
      message_count: 4,
      owner_name: 'Karim Benali',
      owner_email: 'karim.benali@villamar.example.com',
    },
    {
      id: 'conv-demo-2',
      title: 'Warehouse Cold Room Balances',
      summary: 'Active sardine and octopus stock across Dakhla warehouses.',
      last_message_at: '2026-11-24T16:10:00Z',
      updated_at: '2026-11-24T16:10:00Z',
      message_count: 4,
      owner_name: 'Salma El Idrissi',
      owner_email: 'salma@villamar.example.com',
    },
    {
      id: 'conv-demo-3',
      title: 'Supplier Debt Aging (Loi 69-21)',
      summary: '0-30d, 31-60d, 61-90d, and >90d supplier invoice aging.',
      last_message_at: '2026-11-23T09:45:00Z',
      updated_at: '2026-11-23T09:45:00Z',
      message_count: 6,
      owner_name: 'Karim Benali',
      owner_email: 'karim.benali@villamar.example.com',
    },
  ],
  activeConversationId: 'conv-demo-1',
  messages: [
    {
      id: 101,
      conversation_id: 'conv-demo-1',
      role: 'user',
      text: 'Show monthly Dakhla charges breakdown by category (0% TVA) and propose adding today\'s ice charge.',
      reasoning: null,
      thinking_time: null,
      reply_to_id: null,
      reply_to: null,
      file_name: 'Dakhla_Charges_Nov_2026.xlsx',
      reaction: null,
      created_at: '2026-11-25T11:29:40Z',
      author_name: 'Karim Benali',
      author_email: 'karim.benali@villamar.example.com',
      metadata: { dakhla_zero_tva: true },
    },
    {
      id: 102,
      conversation_id: 'conv-demo-1',
      role: 'agent',
      text: 'Here is the November 2026 Dakhla charge breakdown (**0% TVA — HT = Net**):\n\n- **Poisson Frais (611)**: 485,200.00 DH\n- **Glace & Emballage (612)**: 64,800.00 DH\n- **Transport Frigorifique (614)**: 41,500.00 DH\n- **Main-d\'œuvre Quinzaine (617)**: 118,450.00 DH\n\nTotal net charges: **709,950.00 DH** (no TVA applied in Dakhla).',
      reasoning: 'Verified Dakhla fiscal rule: 0% TVA (HT = Net). Aggregated `charges` joined with `charge_categories` for November 2026 using MySQL 8 ONLY_FULL_GROUP_BY.',
      thinking_time: 3.4,
      reply_to_id: 101,
      reply_to: {
        id: 101,
        author_name: 'Karim Benali',
        text: 'Show monthly Dakhla charges breakdown by category (0% TVA)...',
      },
      file_name: null,
      reaction: 'like',
      created_at: '2026-11-25T11:29:44Z',
      author_name: 'Qwen 3.8 ERP AI',
      author_email: 'ai@villamar.example.com',
      metadata: {
        model: 'qwen/qwen3.8-27b',
        thinking_level: 'medium',
        thinking_time: 3.4,
        dakhla_zero_tva: true,
        sqlQuery: "SELECT cc.name_fr AS category, ROUND(SUM(c.total_price), 2) AS total_ht_dh FROM charges c JOIN charge_categories cc ON cc.id = c.charge_category_id WHERE c.deleted_at IS NULL AND c.date >= '2026-11-01' GROUP BY cc.name_fr ORDER BY total_ht_dh DESC LIMIT 100",
        dataFound: true,
        rowCount: 4,
        charts: [
          {
            title: 'Dakhla Charges by Category (HT · 0% TVA)',
            subtitle: 'November 2026 · Dirhams (DH)',
            type: 'horizontalBar',
            layout: 'full',
            categories: ['Poisson Frais', 'Main-d\'œuvre', 'Glace & Emballage', 'Transport'],
            series: [{ name: 'Montant HT (DH)', data: [485200, 118450, 64800, 41500] }],
            currency: 'DH',
            value_format: 'currency',
            is_currency: true,
            dakhla_zero_tva: true,
            insight: 'Poisson Frais accounts for 68.3% of total November charges (485,200.00 DH HT).',
            kpis: [
              { label: 'Total HT (0% TVA)', value: '709,950.00 DH', rawValue: 709950, icon: 'mdi-cash-multiple', color: '#42A5F5' },
              { label: 'Categories', value: '4', rawValue: 4, icon: 'mdi-tag-multiple', color: '#1565C0' },
              { label: 'TVA Rate', value: '0%', rawValue: 0, icon: 'mdi-shield-check-outline', color: '#10B981' },
              { label: 'Average / Category', value: '177,487.50 DH', rawValue: 177487.5, icon: 'mdi-chart-line', color: '#0D47A1' },
            ],
            table: {
              headers: ['Category', 'Amount HT (DH)', 'TVA'],
              rows: [
                ['Poisson Frais', '485,200.00 DH', '0%'],
                ['Main-d\'œuvre', '118,450.00 DH', '0%'],
                ['Glace & Emballage', '64,800.00 DH', '0%'],
                ['Transport', '41,500.00 DH', '0%'],
              ],
            },
          },
          {
            title: 'Monthly Spend vs Tonnage Trend',
            subtitle: 'Amount HT (DH) vs Weight (Kg)',
            type: 'mixed',
            layout: 'half',
            categories: ['Jul', 'Aug', 'Sep', 'Oct', 'Nov'],
            series: [
              { name: 'Charges HT (DH)', type: 'column', data: [420000, 495000, 530000, 615000, 709950] },
              { name: 'Weight (Kg)', type: 'line', data: [22400, 25100, 27900, 32600, 38400] },
            ],
            currency: 'DH',
            value_format: 'currency',
            insight: 'Charges and received volume scaled together +69% between July and November.',
          },
          {
            title: 'Cost Allocation Share',
            subtitle: 'PCGM Classe 61 Breakdown',
            type: 'donut',
            layout: 'half',
            categories: ['Poisson Frais', 'Main-d\'œuvre', 'Glace & Emballage', 'Transport'],
            series: [{ name: 'Share (DH)', data: [485200, 118450, 64800, 41500] }],
            currency: 'DH',
            value_format: 'currency',
            insight: 'Non-fish cold logistics represents 31.7% of monthly operating spend.',
          },
        ],
        chart: {
          title: 'Dakhla Charges by Category (HT · 0% TVA)',
          subtitle: 'November 2026 · Dirhams (DH)',
          type: 'horizontalBar',
          categories: ['Poisson Frais', 'Main-d\'œuvre', 'Glace & Emballage', 'Transport'],
          series: [{ name: 'Montant HT (DH)', data: [485200, 118450, 64800, 41500] }],
          currency: 'DH',
          is_currency: true,
          dakhla_zero_tva: true,
          kpis: [
            { label: 'Total HT (0% TVA)', value: '709,950.00 DH', rawValue: 709950, icon: 'mdi-cash-multiple', color: '#42A5F5' },
            { label: 'Categories', value: '4', rawValue: 4, icon: 'mdi-tag-multiple', color: '#1565C0' },
            { label: 'TVA Rate', value: '0%', rawValue: 0, icon: 'mdi-shield-check-outline', color: '#10B981' },
            { label: 'Average / Category', value: '177,487.50 DH', rawValue: 177487.5, icon: 'mdi-chart-line', color: '#0D47A1' },
          ],
          table: {
            headers: ['Category', 'Amount HT (DH)', 'TVA'],
            rows: [
              ['Poisson Frais', '485,200.00 DH', '0%'],
              ['Main-d\'œuvre', '118,450.00 DH', '0%'],
              ['Glace & Emballage', '64,800.00 DH', '0%'],
              ['Transport', '41,500.00 DH', '0%'],
            ],
          },
        },
        action: {
          id: 'act-demo-1',
          type: 'insert',
          table: 'charges',
          model: 'Charge',
          records: [{ date: '2026-11-25', charge_category_id: 2, total_price: 4200, total_weight: 1500, description: 'Glace écaille lot port Dakhla (0% TVA)' }],
          where: {},
          summary: 'Insert ice charge of 4,200.00 DH (HT · 0% TVA) into charges',
          requires_confirmation: true,
          status: 'pending',
          execution_result: null,
        },
      },
    },
    {
      id: 103,
      conversation_id: 'conv-demo-1',
      role: 'user',
      text: 'Build an interactive 2026 KPIs Dashboard (Vue + ApexCharts) showing charges, production tonnage, exports, and quick navigation actions (0% TVA).',
      reasoning: null,
      thinking_time: null,
      reply_to_id: null,
      reply_to: null,
      file_name: null,
      reaction: null,
      created_at: '2026-11-25T11:30:05Z',
      author_name: 'Karim Benali',
      author_email: 'karim.benali@villamar.example.com',
      metadata: { dakhla_zero_tva: true },
    },
    {
      id: 104,
      conversation_id: 'conv-demo-1',
      role: 'agent',
      text: 'Here is your interactive **2026 Dakhla KPIs Executive Dashboard** (**0% TVA · HT = Net**) built with native Vuetify 3 KPI cards, tabs, ERP shortcut actions, and ApexCharts trends.',
      reasoning: 'Detected vue_dashboard intent. Synthesized native Vue 3 + Vuetify 3 + ApexCharts UI block with 2026 KPI cards, monthly trend, category breakdown, and ERP action shortcuts.',
      thinking_time: 2.1,
      reply_to_id: 103,
      reply_to: {
        id: 103,
        author_name: 'Karim Benali',
        text: 'Build an interactive 2026 KPIs Dashboard (Vue + ApexCharts)...',
      },
      file_name: null,
      reaction: 'love',
      created_at: '2026-11-25T11:30:09Z',
      author_name: 'Qwen 3.8 ERP AI',
      author_email: 'ai@villamar.example.com',
      metadata: {
        model: 'qwen/qwen3.8-27b',
        thinking_level: 'high',
        thinking_time: 2.1,
        dakhla_zero_tva: true,
        ui_intent: 'vue_dashboard',
        suppress_duplicate_charts: true,
        ui_blocks: [buildDemo2026KpisUiBlock()],
      },
    },
  ],
  attachedExcel: {
    filename: 'Dakhla_Charges_Nov_2026.xlsx',
    sheetName: 'Charges_HT',
    sheets: ['Charges_HT'],
    totalSheetCount: 1,
    rowCount: 24,
    columnCount: 5,
    numericCount: 3,
    categoricalCount: 2,
    columns: [
      { name: 'category', type: 'categorical', totalCount: 24, nonNullCount: 24, nullCount: 0, fillRate: 100, uniqueCount: 4, isCurrencyLike: false, isWeightLike: false, sum: null, avg: null, min: null, max: null, median: null, zeroCount: 0, negativeCount: 0, topValues: [{ value: 'Poisson Frais', count: 10, percentage: 41.7 }], distribution: [] },
      { name: 'supplier', type: 'categorical', totalCount: 24, nonNullCount: 24, nullCount: 0, fillRate: 100, uniqueCount: 6, isCurrencyLike: false, isWeightLike: false, sum: null, avg: null, min: null, max: null, median: null, zeroCount: 0, negativeCount: 0, topValues: [{ value: 'Pêcheries Dakhla', count: 8, percentage: 33.3 }], distribution: [] },
      { name: 'weight_kg', type: 'numeric', totalCount: 24, nonNullCount: 24, nullCount: 0, fillRate: 100, uniqueCount: 18, isCurrencyLike: false, isWeightLike: true, sum: 38400, avg: 1600, min: 450, max: 4200, median: 1500, zeroCount: 0, negativeCount: 0, topValues: [], distribution: [{ label: '450 - 4200', min: 450, max: 4200, count: 24, percentage: 100 }] },
      { name: 'amount_ht_dh', type: 'numeric', totalCount: 24, nonNullCount: 24, nullCount: 0, fillRate: 100, uniqueCount: 22, isCurrencyLike: true, isWeightLike: false, sum: 709950, avg: 29581.25, min: 3200, max: 112000, median: 22400, zeroCount: 0, negativeCount: 0, topValues: [], distribution: [{ label: '3200 - 112000', min: 3200, max: 112000, count: 24, percentage: 100 }] },
      { name: 'tva_dh', type: 'numeric', totalCount: 24, nonNullCount: 24, nullCount: 0, fillRate: 100, uniqueCount: 1, isCurrencyLike: true, isWeightLike: false, sum: 0, avg: 0, min: 0, max: 0, median: 0, zeroCount: 24, negativeCount: 0, topValues: [], distribution: [{ label: '0', min: 0, max: 0, count: 24, percentage: 100 }] },
    ],
    statistics: {
      totalRows: 24,
      totalColumns: 5,
      numericColumns: 3,
      categoricalColumns: 2,
      overallFillRate: 100,
    },
    accountingCues: {
      detectedCurrency: 'DH',
      hasTvaColumn: true,
      dakhlaZeroTva: true,
      dakhla_zero_tva: true,
      currency: 'DH',
      tva_rate: 0,
      keywords: ['HT', '0% TVA', 'DH', 'Charges'],
    },
    summaryText: '24 rows · 5 columns · Total 709,950.00 DH (HT · 0% TVA)',
    sampleRows: [
      { category: 'Poisson Frais', supplier: 'Pêcheries Dakhla', weight_kg: 4200, amount_ht_dh: 112000, tva_dh: 0 },
      { category: 'Glace & Emballage', supplier: 'Froid Saharien', weight_kg: 1500, amount_ht_dh: 4200, tva_dh: 0 },
    ],
    previewRows: [
      { category: 'Poisson Frais', supplier: 'Pêcheries Dakhla', weight_kg: 4200, amount_ht_dh: 112000, tva_dh: 0 },
      { category: 'Glace & Emballage', supplier: 'Froid Saharien', weight_kg: 1500, amount_ht_dh: 4200, tva_dh: 0 },
    ],
  },
};

export const worstCase = {
  userProfile: {
    name: 'Aleksandra Wiśniewska-Kowalczyk',
    email: 'bartholomew.fitzgerald@northwind-industries-holdings.example.com',
  },
  conversations: [
    {
      id: 'conv-worst-1',
      title: 'Paramètres de confidentialité et de sécurité — Benachrichtigungseinstellungen <script>alert(1)</script> **unclosed &amp;',
      summary: 'Aleksandra Wiśniewska-Kowalczyk · bartholomew.fitzgerald@northwind-industries-holdings.example.com · 12,345,678.90 DH',
      last_message_at: '2025-12-31T23:30:00-08:00',
      updated_at: '2025-12-31T23:30:00-08:00',
      message_count: 1284,
      owner_name: 'Aleksandra Wiśniewska-Kowalczyk',
      owner_email: 'bartholomew.fitzgerald@northwind-industries-holdings.example.com',
    },
    {
      id: 'conv-worst-2',
      title: 'Đặng Thị Ngọc Hân — نور الهدى عبد الرحمن — 王秀英',
      summary: 'Mixed RTL + stacked Vietnamese diacritics + CJK with 0% TVA check',
      last_message_at: '1970-01-01T00:00:00Z',
      updated_at: '1970-01-01T00:00:00Z',
      message_count: 1,
      owner_name: 'Đặng Thị Ngọc Hân',
      owner_email: 'first.last+billing-notifications@example.com',
    },
    {
      id: 'conv-worst-3',
      title: '👩‍💻 Priya · 🦊 Fox · J',
      summary: 'Emoji ZWJ sequence, surrogate-pair start, and 1-letter name',
      last_message_at: '2027-03-15T10:00:00Z',
      updated_at: '2027-03-15T10:00:00Z',
      message_count: 0,
      owner_name: '👩‍💻 Priya',
      owner_email: 'a@b.co',
    },
    {
      id: 'conv-worst-4',
      title: '   ',
      summary: 'Line one\nLine two — missing/whitespace title check',
      last_message_at: '2026-11-25T10:00:00Z',
      updated_at: '2026-11-25T10:00:00Z',
      message_count: 1000000,
      owner_name: null,
      owner_email: 'ops@sub.department.region.example.co.uk',
    },
    {
      id: 'conv-worst-5',
      title: 'Christopher Alexander Montgomery III — Invitation expired 12 days ago',
      summary: 'customer-feedback-from-enterprise-onboarding-dakhla-export',
      last_message_at: '2026-11-20T08:00:00Z',
      updated_at: '2026-11-20T08:00:00Z',
      message_count: 40,
      owner_name: 'Christopher Alexander Montgomery III',
      owner_email: 'chris.montgomery@example.com',
    },
  ],
  activeConversationId: 'conv-worst-1',
  messages: [
    {
      id: 9001,
      conversation_id: 'conv-worst-1',
      role: 'user',
      text: [
        'Audit `https://example.com/workspaces/dakhla-fish/projects/q3-audit/reports/9f8e7d6c-5b4a-4c3d-8e2f-1a0b9c8d7e6f?tab=charges&regime=ht-0-tva&filter=unresolved` for **Aleksandra Wiśniewska-Kowalczyk**, **Đặng Thị Ngọc Hân**, **王秀英**, **نور الهدى عبد الرحمن**, **👩‍💻 Priya**, **🦊 Fox**, and **J**.',
        '',
        'Literal XSS checks (must remain escaped text): <script>alert(1)</script> | <img src=x onerror="alert(1)"> | **unclosed | &amp;',
        '',
        'Check extreme amounts: `12345678.90 DH`, `-42.50 DH`, `0`, and `0.1+0.2` (`' + (0.1 + 0.2) + '`).',
        '',
        PASTED_2000_CHAR_DESCRIPTION,
      ].join('\n'),
      reasoning: null,
      thinking_time: null,
      reply_to_id: null,
      reply_to: null,
      file_name: 'Q3 Board Deck — FINAL (revised) v12 [approved by legal] — Dakhla Zone Franche Export.xlsx',
      reaction: null,
      created_at: '2025-12-31T23:30:00-08:00',
      author_name: 'Aleksandra Wiśniewska-Kowalczyk',
      author_email: 'bartholomew.fitzgerald@northwind-industries-holdings.example.com',
      metadata: {
        dakhla_zero_tva: true,
        excel_filename: 'Q3 Board Deck — FINAL (revised) v12 [approved by legal] — Dakhla Zone Franche Export.xlsx',
      },
    },
    {
      id: 9002,
      conversation_id: 'conv-worst-1',
      role: 'agent',
      text: [
        '### Dakhla Audit Summary (0% TVA · HT = Net)',
        '',
        '1. **Supplier Contact**: `bartholomew.fitzgerald@northwind-industries-holdings.example.com` (exceeds `suppliers.email` 50-char limit in schema!).',
        '2. **Multi-script Entities**: Đặng Thị Ngọc Hân | 王秀英 | نور الهدى عبد الرحمن | 👩‍💻 Priya | 🦊 Fox | J | Seán O\'Brien-Ó Súilleabháin.',
        '3. **Compound Labels**: `Paramètres de confidentialité et de sécurité`, `Benachrichtigungseinstellungen`.',
        '4. **Extreme DH Amounts (0% TVA)**: **12,345,678.90 DH** max charge, **-42.50 DH** credit, **0.00 DH** zero row, float check `' + (0.1 + 0.2) + '` -> rounded **0.30 DH**.',
        '5. **Literal Safety Strings**: `<script>alert(1)</script>`, `**unclosed`, `&amp;`.',
        '6. **Source URL**: https://example.com/workspaces/dakhla-fish/projects/q3-audit/reports/9f8e7d6c-5b4a-4c3d-8e2f-1a0b9c8d7e6f?tab=charges&regime=ht-0-tva&filter=unresolved',
      ].join('\n'),
      reasoning: LONG_THOUGHT_TRACE,
      thinking_time: 1284,
      reply_to_id: 9001,
      reply_to: {
        id: 9001,
        author_name: 'Aleksandra Wiśniewska-Kowalczyk (bartholomew.fitzgerald@northwind-industries-holdings.example.com)',
        text: 'Audit https://example.com/workspaces/dakhla-fish/projects/q3-audit/reports/9f8e7d6c-5b4a-4c3d-8e2f-1a0b9c8d7e6f?tab=charges <script>alert(1)</script>',
      },
      file_name: null,
      reaction: 'love',
      created_at: '2026-11-25T12:00:00Z',
      author_name: 'Qwen 3.8 ERP AI',
      author_email: 'ai@villamar.example.com',
      metadata: {
        model: 'qwen/qwen3.8-27b',
        thinking_level: 'high',
        thinking_time: 1284,
        dakhla_zero_tva: true,
        sqlQuery: EXTREME_SQL_QUERY,
        dataFound: true,
        rowCount: 1284,
        chart: buildTwelveSeriesChart(),
        action: {
          id: 'act-worst-pending',
          type: 'update',
          table: 'charges',
          model: 'Charge',
          records: [
            {
              id: 9991,
              supplier_name: 'Aleksandra Wiśniewska-Kowalczyk',
              email: 'bartholomew.fitzgerald@northwind-industries-holdings.example.com',
              total_price: 12345678.9,
              tva_amount: 0,
              description: '<script>alert(1)</script> **unclosed &amp; Paramètres de confidentialité et de sécurité',
            },
          ],
          where: { id: 9991 },
          summary: 'Update Dakhla charge #9991 for Aleksandra Wiśniewska-Kowalczyk (12,345,678.90 DH · 0% TVA) — Benachrichtigungseinstellungen',
          requires_confirmation: true,
          status: 'pending',
          execution_result: null,
        },
      },
    },
    {
      id: 9003,
      conversation_id: 'conv-worst-1',
      role: 'agent',
      text: 'نور الهدى عبد الرحمن — Executed test action & verified RTL alignment with 0.00 DH TVA and -42.50 DH credit note.',
      reasoning: 'RTL Arabic response verification with short trace and already-executed CRUD status card.',
      thinking_time: 1,
      reply_to_id: 9002,
      reply_to: {
        id: 9002,
        author_name: 'Qwen 3.8 ERP AI',
        text: 'Dakhla Audit Summary (0% TVA · HT = Net)',
      },
      file_name: 'IMG_20250914_183022_HDR_portrait_edited_edited.HEIC',
      reaction: 'dislike',
      created_at: '1970-01-01T00:00:00Z',
      author_name: 'نور الهدى عبد الرحمن',
      author_email: 'a@b.co',
      metadata: {
        model: 'qwen/qwen3.8-27b',
        thinking_level: 'low',
        thinking_time: 1,
        dakhla_zero_tva: true,
        sqlQuery: 'SELECT id, name, email FROM suppliers WHERE active_status = 1 LIMIT 1',
        dataFound: false,
        rowCount: 0,
        chart: null,
        action: {
          id: 'act-worst-executed',
          type: 'insert',
          table: 'suppliers',
          model: 'Supplier',
          records: [
            {
              name: 'Đặng Thị Ngọc Hân',
              email: 'first.last+billing-notifications@example.com',
              description: '&amp; **unclosed',
            },
          ],
          where: {},
          summary: 'Created supplier Đặng Thị Ngọc Hân (0% TVA regime)',
          requires_confirmation: true,
          executed: true,
          status: 'executed',
          execution_result: {
            success: true,
            affected_count: 1,
            record_id: 4042,
            summary_fields: {
              name: 'Đặng Thị Ngọc Hân',
              email: 'first.last+billing-notifications@example.com',
              regime: 'Dakhla 0% TVA',
            },
          },
        },
      },
    },
    {
      id: 9004,
      conversation_id: 'conv-worst-1',
      role: 'agent',
      text: 'Interactive **Vue 3 + Vuetify 3 + ApexCharts** stress fixture (**0% TVA**) verifying long labels, RTL Arabic, extreme currency variances, and Light/Dark theme contrast.',
      reasoning: 'Worst-case UI block stress test for AiVueRenderer and aiVueCompiler.',
      thinking_time: 4.2,
      reply_to_id: 9001,
      reply_to: {
        id: 9001,
        author_name: 'Aleksandra Wiśniewska-Kowalczyk',
        text: 'Audit extreme amounts & multi-script entities...',
      },
      file_name: null,
      reaction: null,
      created_at: '2026-11-25T12:05:00Z',
      author_name: 'Qwen 3.8 ERP AI',
      author_email: 'ai@villamar.example.com',
      metadata: {
        model: 'qwen/qwen3.8-27b',
        thinking_level: 'high',
        thinking_time: 4.2,
        dakhla_zero_tva: true,
        ui_intent: 'vue_dashboard',
        suppress_duplicate_charts: true,
        ui_blocks: [buildWorstCaseUiBlock()],
      },
    },
  ],
  attachedExcel: {
    filename: 'Q3 Board Deck — FINAL (revised) v12 [approved by legal] — Dakhla Zone Franche Export.xlsx',
    sheetName: 'Paramètres_Confidentialité_HT_0_TVA',
    sheets: ['Paramètres_Confidentialité_HT_0_TVA'],
    totalSheetCount: 1,
    rowCount: 1284,
    columnCount: 12,
    numericCount: 5,
    categoricalCount: 7,
    columns: buildWorstCaseExcelColumns(),
    statistics: {
      totalRows: 1284,
      totalColumns: 12,
      numericColumns: 5,
      categoricalColumns: 6,
      dateColumns: 1,
      overallFillRate: 95.33,
    },
    accountingCues: {
      detectedCurrency: 'DH',
      hasTvaColumn: true,
      dakhlaZeroTva: true,
      dakhla_zero_tva: true,
      currency: 'DH',
      tva_rate: 0,
      keywords: ['HT', '0% TVA', 'Dakhla Zone Franche', '12345678.90 DH', '-42.50 DH'],
    },
    summaryText: '1,284 rows · 12 columns · Max 12,345,678.90 DH · Min -42.50 DH · 0% TVA',
    sampleRows: buildWorstCaseExcelRows(),
    previewRows: buildWorstCaseExcelRows(),
  },
};

export const empty = {
  userProfile: {
    name: 'J',
    email: 'a@b.co',
  },
  conversations: [],
  activeConversationId: null,
  messages: [],
  attachedExcel: null,
};

export const single = {
  userProfile: {
    name: 'J',
    email: 'a@b.co',
  },
  conversations: [
    {
      id: 'conv-single-1',
      title: '1 Dakhla Charge (HT · 0% TVA)',
      summary: 'Single item pluralization check (1 message, 1 row, 1 KPI).',
      last_message_at: '2026-11-25T12:00:00Z',
      updated_at: '2026-11-25T12:00:00Z',
      message_count: 1,
      owner_name: 'J',
      owner_email: 'a@b.co',
    },
  ],
  activeConversationId: 'conv-single-1',
  messages: [
    {
      id: 1,
      conversation_id: 'conv-single-1',
      role: 'agent',
      text: 'Found **1** matching charge in Dakhla (`1,284.00 DH` HT · **0% TVA**).',
      reasoning: 'Single query executed against charges with LIMIT 1.',
      thinking_time: 1,
      reply_to_id: null,
      reply_to: null,
      file_name: 'single_row_dakhla.xlsx',
      reaction: null,
      created_at: '2026-11-25T12:00:00Z',
      author_name: 'J',
      author_email: 'a@b.co',
      metadata: {
        model: 'qwen/qwen3.8-27b',
        thinking_level: 'low',
        thinking_time: 1,
        dakhla_zero_tva: true,
        sqlQuery: 'SELECT id, total_price, 0 AS tva FROM charges WHERE deleted_at IS NULL LIMIT 1',
        dataFound: true,
        rowCount: 1,
        chart: {
          title: 'Single Dakhla Charge (0% TVA)',
          type: 'bar',
          categories: ['Poisson Frais'],
          series: [{ name: 'Montant HT (DH)', data: [1284] }],
          currency: 'DH',
          is_currency: true,
          dakhla_zero_tva: true,
          kpis: [
            { label: 'Total HT', value: '1,284.00 DH', rawValue: 1284, icon: 'mdi-cash', color: '#42A5F5' },
          ],
          table: {
            headers: ['Category', 'Amount HT (DH)'],
            rows: [['Poisson Frais', '1,284.00 DH']],
          },
        },
        action: {
          id: 'act-single-1',
          type: 'update',
          table: 'charges',
          model: 'Charge',
          records: [{ id: 1, total_price: 1284 }],
          where: { id: 1 },
          summary: 'Verify 1 charge record (1,284.00 DH HT · 0% TVA)',
          requires_confirmation: true,
          status: 'pending',
          execution_result: null,
        },
      },
    },
  ],
  attachedExcel: {
    filename: 'single_row_dakhla.xlsx',
    sheetName: 'Sheet1',
    sheets: ['Sheet1'],
    totalSheetCount: 1,
    rowCount: 1,
    columnCount: 1,
    numericCount: 1,
    categoricalCount: 0,
    columns: [
      { name: 'amount_ht_dh', type: 'numeric', totalCount: 1, nonNullCount: 1, nullCount: 0, fillRate: 100, uniqueCount: 1, isCurrencyLike: true, isWeightLike: false, sum: 1284, avg: 1284, min: 1284, max: 1284, median: 1284, zeroCount: 0, negativeCount: 0, topValues: [], distribution: [{ label: '1284', min: 1284, max: 1284, count: 1, percentage: 100 }] },
    ],
    statistics: {
      totalRows: 1,
      totalColumns: 1,
      numericColumns: 1,
      categoricalColumns: 0,
      overallFillRate: 100,
    },
    accountingCues: {
      detectedCurrency: 'DH',
      hasTvaColumn: false,
      dakhlaZeroTva: true,
      dakhla_zero_tva: true,
      currency: 'DH',
      tva_rate: 0,
      keywords: ['HT', '0% TVA'],
    },
    summaryText: '1 row · 1 column · 1,284.00 DH',
    sampleRows: [{ amount_ht_dh: 1284 }],
    previewRows: [{ amount_ht_dh: 1284 }],
  },
};

const THOUSAND_ROWS_DATA = buildThousandDatasetRows(1284);

export const thousandRows = {
  userProfile: {
    name: 'Dakhla Stress Tester',
    email: 'stress.test@villamar.example.com',
  },
  conversations: Array.from({ length: 45 }, (_, idx) => ({
    id: `conv-1k-${idx + 1}`,
    title: idx === 0 ? '1,284-Row Dakhla Ledger & Scroll Benchmark (0% TVA)' : `Dakhla Ledger Batch #${idx + 1}`,
    summary: `Stress test conversation ${idx + 1} of 45`,
    last_message_at: '2026-11-25T11:00:00Z',
    updated_at: '2026-11-25T11:00:00Z',
    message_count: idx === 0 ? 1284 : (idx + 1) * 3,
    owner_name: idx % 2 === 0 ? 'Aleksandra Wiśniewska-Kowalczyk' : 'Karim Benali',
    owner_email: 'stress.test@villamar.example.com',
  })),
  activeConversationId: 'conv-1k-1',
  messages: [
    ...Array.from({ length: 118 }, (_, i) => ({
      id: 5000 + i,
      conversation_id: 'conv-1k-1',
      role: i % 2 === 0 ? 'user' : 'agent',
      text: i % 2 === 0
        ? `Check ledger slice #${i + 1} (HT · 0% TVA)`
        : `Slice #${i + 1}: verified **${((i + 1) * 1284).toLocaleString('en-US')}.00 DH** HT (0% TVA).`,
      reasoning: i % 2 === 1 ? `Verified slice #${i + 1} with 0% TVA.` : null,
      thinking_time: i % 2 === 1 ? 1.2 : null,
      reply_to_id: null,
      reply_to: null,
      file_name: null,
      reaction: null,
      created_at: '2026-11-25T10:00:00Z',
      author_name: i % 2 === 0 ? 'Dakhla Stress Tester' : 'Qwen 3.8 ERP AI',
      author_email: 'stress.test@villamar.example.com',
      metadata: { dakhla_zero_tva: true },
    })),
    {
      id: 6284,
      conversation_id: 'conv-1k-1',
      role: 'agent',
      text: 'Loaded **1,284** Dakhla charge records (**0% TVA · HT = Net**). Pagination / virtualization must keep scrolling smooth without DOM stutter.',
      reasoning: 'Fetched 1,284 rows across Dakhla suppliers and cold rooms with 0% TVA enforcement.',
      thinking_time: 6.8,
      reply_to_id: null,
      reply_to: null,
      file_name: 'Dakhla_1284_Rows_Ledger.xlsx',
      reaction: null,
      created_at: '2026-11-25T11:00:00Z',
      author_name: 'Qwen 3.8 ERP AI',
      author_email: 'ai@villamar.example.com',
      metadata: {
        model: 'qwen/qwen3.8-27b',
        thinking_level: 'medium',
        thinking_time: 6.8,
        dakhla_zero_tva: true,
        sqlQuery: 'SELECT id, supplier_id, total_price, total_weight, date FROM charges WHERE deleted_at IS NULL ORDER BY date DESC LIMIT 1284',
        dataFound: true,
        rowCount: 1284,
        chart: {
          title: '1,284-Row Dakhla Charges Summary (0% TVA)',
          type: 'area',
          categories: ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'],
          series: [{ name: 'Charges HT (DH)', data: [128400, 145200, 162100, 139800, 188400, 210500, 195300, 224100, 241800, 268900, 294500, 312400] }],
          currency: 'DH',
          is_currency: true,
          dakhla_zero_tva: true,
          kpis: [
            { label: 'Total Rows', value: '1,284', rawValue: 1284, icon: 'mdi-table-large', color: '#42A5F5' },
            { label: 'Peak Charge', value: '12,345,678.90 DH', rawValue: 12345678.9, icon: 'mdi-cash-multiple', color: '#1565C0' },
            { label: 'TVA Applied', value: '0.00 DH', rawValue: 0, icon: 'mdi-percent-outline', color: '#10B981' },
          ],
          table: {
            headers: ['ID', 'Supplier', 'Category', 'Amount HT (DH)', 'TVA', 'Weight (Kg)', 'Date'],
            rows: THOUSAND_ROWS_DATA.map((r) => [
              r.id,
              r.supplier_name,
              r.category_label,
              `${r.amount_ht_dh.toFixed(2)} DH`,
              '0%',
              r.net_weight_kg,
              r.recorded_at,
            ]),
          },
        },
        action: null,
      },
    },
  ],
  attachedExcel: {
    filename: 'Dakhla_1284_Rows_Ledger.xlsx',
    sheetName: 'Ledger_1284',
    sheets: ['Ledger_1284'],
    totalSheetCount: 1,
    rowCount: 1284,
    columnCount: 8,
    numericCount: 4,
    categoricalCount: 4,
    columns: [
      { name: 'id', type: 'numeric', totalCount: 1284, nonNullCount: 1284, nullCount: 0, fillRate: 100, uniqueCount: 1284, isCurrencyLike: false, isWeightLike: false, sum: 824970, avg: 642.5, min: 1, max: 1284, median: 642.5, zeroCount: 0, negativeCount: 0, topValues: [], distribution: [{ label: '1 - 1284', min: 1, max: 1284, count: 1284, percentage: 100 }] },
      { name: 'supplier_name', type: 'categorical', totalCount: 1284, nonNullCount: 1284, nullCount: 0, fillRate: 100, uniqueCount: 8, isCurrencyLike: false, isWeightLike: false, sum: null, avg: null, min: null, max: null, median: null, zeroCount: 0, negativeCount: 0, topValues: [{ value: 'Pêcheries du Sud Dakhla', count: 161, percentage: 12.5 }], distribution: [] },
      { name: 'category_label', type: 'categorical', totalCount: 1284, nonNullCount: 1284, nullCount: 0, fillRate: 100, uniqueCount: 4, isCurrencyLike: false, isWeightLike: false, sum: null, avg: null, min: null, max: null, median: null, zeroCount: 0, negativeCount: 0, topValues: [{ value: 'Poisson Frais (PCGM 611)', count: 321, percentage: 25 }], distribution: [] },
      { name: 'amount_ht_dh', type: 'numeric', totalCount: 1284, nonNullCount: 1284, nullCount: 0, fillRate: 100, uniqueCount: 1200, isCurrencyLike: true, isWeightLike: false, sum: 43125480.25, avg: 33586.82, min: -42.5, max: 12345678.9, median: 24100.5, zeroCount: 1, negativeCount: 1, topValues: [], distribution: [{ label: '-42.5 - 12345678.9', min: -42.5, max: 12345678.9, count: 1284, percentage: 100 }] },
      { name: 'tva_rate_dakhla', type: 'numeric', totalCount: 1284, nonNullCount: 1284, nullCount: 0, fillRate: 100, uniqueCount: 1, isCurrencyLike: false, isWeightLike: false, sum: 0, avg: 0, min: 0, max: 0, median: 0, zeroCount: 1284, negativeCount: 0, topValues: [], distribution: [{ label: '0', min: 0, max: 0, count: 1284, percentage: 100 }] },
      { name: 'net_weight_kg', type: 'numeric', totalCount: 1284, nonNullCount: 1284, nullCount: 0, fillRate: 100, uniqueCount: 980, isCurrencyLike: false, isWeightLike: true, sum: 2398412.6, avg: 1867.92, min: 120, max: 3620, median: 1840, zeroCount: 0, negativeCount: 0, topValues: [], distribution: [{ label: '120 - 3620', min: 120, max: 3620, count: 1284, percentage: 100 }] },
      { name: 'recorded_at', type: 'date', totalCount: 1284, nonNullCount: 1284, nullCount: 0, fillRate: 100, uniqueCount: 336, isCurrencyLike: false, isWeightLike: false, sum: null, avg: null, min: '2026-01-01', max: '2026-12-28', median: '2026-06-15', zeroCount: 0, negativeCount: 0, topValues: [], distribution: [] },
      { name: 'status', type: 'categorical', totalCount: 1284, nonNullCount: 1284, nullCount: 0, fillRate: 100, uniqueCount: 2, isCurrencyLike: false, isWeightLike: false, sum: null, avg: null, min: null, max: null, median: null, zeroCount: 0, negativeCount: 0, topValues: [{ value: 'active', count: 1199, percentage: 93.4 }], distribution: [] },
    ],
    statistics: {
      totalRows: 1284,
      totalColumns: 8,
      numericColumns: 4,
      categoricalColumns: 3,
      dateColumns: 1,
      overallFillRate: 100,
    },
    accountingCues: {
      detectedCurrency: 'DH',
      hasTvaColumn: true,
      dakhlaZeroTva: true,
      dakhla_zero_tva: true,
      currency: 'DH',
      tva_rate: 0,
      keywords: ['HT', '0% TVA', '1,284 rows', 'DH'],
    },
    summaryText: '1,284 rows · 8 columns · Total 43,125,480.25 DH (HT · 0% TVA)',
    sampleRows: THOUSAND_ROWS_DATA.slice(0, 50),
    previewRows: THOUSAND_ROWS_DATA,
  },
};

export const AI_FIXTURE_PRESETS = {
  demo,
  worstCase,
  empty,
  single,
  thousandRows,
};

export function getAiFixturePreset(name = 'demo') {
  return AI_FIXTURE_PRESETS[name] || demo;
}

export default AI_FIXTURE_PRESETS;
