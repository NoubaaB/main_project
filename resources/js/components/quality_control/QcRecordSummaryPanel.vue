<template>
  <div class="qcr-panel">
    <!-- Panel Header & Conformity Overview -->
    <div class="qcr-header d-flex align-center justify-space-between flex-wrap ga-3 mb-3">
      <div class="d-flex align-center flex-wrap ga-2">
        <div class="qcr-title-icon">
          <v-icon size="20" color="#0E7490">mdi-clipboard-check-outline</v-icon>
        </div>
        <div>
          <div class="d-flex align-center ga-2 flex-wrap">
            <span class="text-subtitle-1 font-weight-bold">{{ $t('quality_control') }}</span>
            <v-chip size="x-small" color="#0E7490" variant="tonal" class="font-weight-bold">
              {{ qualityControls.length }}
            </v-chip>
            <v-chip
              v-if="stats.avgScore !== null"
              size="x-small"
              :color="stats.overallColor"
              variant="tonal"
              class="font-weight-bold"
            >
              <v-icon start size="13">{{ stats.overallIcon }}</v-icon>
              {{ stats.avgScore }}% · {{ stats.passed }}/{{ qualityControls.length }} {{ $t('qc_pass') }}
            </v-chip>
            <v-chip
              v-if="stats.pendingApproval > 0"
              size="x-small"
              color="warning"
              variant="tonal"
              class="font-weight-bold"
            >
              <v-icon start size="12">mdi-clock-outline</v-icon>
              {{ stats.pendingApproval }} {{ $t('qc_approval_pending') }}
            </v-chip>
            <v-chip
              v-if="stats.criticalCount > 0"
              size="x-small"
              color="error"
              variant="flat"
              class="font-weight-bold"
            >
              <v-icon start size="12">mdi-shield-alert</v-icon>
              {{ stats.criticalCount }} {{ $t('qc_critical_ccp') }}
            </v-chip>
          </div>
        </div>
      </div>

      <div class="d-flex align-center ga-2 flex-wrap">
        <v-btn
          v-if="qualityControls.length > 0"
          size="small"
          variant="tonal"
          color="#0E7490"
          rounded="pill"
          prepend-icon="mdi-printer-outline"
          class="text-none font-weight-medium"
          @click="$emit('print-all')"
        >
          {{ qualityControls.length > 1 ? $t('qc_print_all_certificates') : $t('qc_print_certificate') }}
        </v-btn>
        <v-btn
          v-if="canCreate"
          size="small"
          variant="flat"
          color="#0E7490"
          rounded="pill"
          prepend-icon="mdi-plus"
          class="text-none font-weight-bold text-white"
          @click="$emit('create')"
        >
          {{ $t('qc_new_inspection') }}
        </v-btn>
      </div>
    </div>

    <!-- Theme-Adaptive Skeleton State -->
    <v-row v-if="loading" dense>
      <v-col v-for="n in 2" :key="'qcr-skel-' + n" cols="12" lg="6">
        <div class="qcr-card">
          <!-- Top Identity & Verdict Strip -->
          <div class="d-flex align-start justify-space-between flex-wrap ga-2 mb-3">
            <div class="d-flex flex-column ga-1" style="min-width: 0; flex: 1 1 200px;">
              <div class="d-flex align-center flex-wrap ga-2">
                <div class="skel-bone skel-pill" style="width: 82px; height: 20px;"></div>
                <div class="skel-bone" style="width: 120px; height: 16px;"></div>
                <div class="skel-bone skel-pill" style="width: 64px; height: 20px;"></div>
              </div>
              <div class="d-flex align-center flex-wrap ga-3 mt-1">
                <div class="skel-bone" style="width: 68px; height: 12px;"></div>
                <div class="skel-bone" style="width: 58px; height: 12px;"></div>
                <div class="skel-bone" style="width: 54px; height: 12px;"></div>
              </div>
            </div>

            <div class="d-flex align-center flex-wrap ga-1 justify-end flex-shrink-0">
              <div class="skel-bone skel-pill" style="width: 86px; height: 22px;"></div>
              <div class="skel-bone skel-pill" style="width: 64px; height: 22px;"></div>
            </div>
          </div>

          <!-- Inspector & Date Info Strip -->
          <div class="qcr-info-strip d-flex align-center justify-space-between flex-wrap ga-2 mb-3">
            <div class="d-flex align-center flex-wrap ga-4">
              <div class="skel-bone" style="width: 112px; height: 12px;"></div>
              <div class="skel-bone" style="width: 96px; height: 12px;"></div>
            </div>
            <div class="skel-bone skel-pill" style="width: 72px; height: 20px;"></div>
          </div>

          <!-- Parameter Pills Row -->
          <div class="d-flex flex-wrap ga-2 mb-3">
            <div class="skel-bone skel-pill" style="width: 96px; height: 22px;"></div>
            <div class="skel-bone skel-pill" style="width: 108px; height: 22px;"></div>
            <div class="skel-bone skel-pill" style="width: 88px; height: 22px;"></div>
          </div>

          <!-- Card Action Footer -->
          <div class="qcr-footer d-flex align-center justify-space-between flex-wrap ga-2 pt-2 mt-1">
            <div class="skel-bone" style="width: 126px; height: 12px;"></div>
            <div class="d-flex align-center ga-1">
              <div class="skel-bone skel-circle" style="width: 28px; height: 28px;"></div>
              <div class="skel-bone skel-circle" style="width: 28px; height: 28px;"></div>
            </div>
          </div>
        </div>
      </v-col>
    </v-row>

    <!-- Empty State -->
    <div v-else-if="qualityControls.length === 0" class="qcr-empty-state">
      <div class="qcr-empty-icon mb-2">
        <v-icon size="32" color="#0E7490">mdi-clipboard-text-search-outline</v-icon>
      </div>
      <div class="text-body-2 font-weight-medium text-medium-emphasis">
        {{ $t('qc_no_record') }}
      </div>
      <v-btn
        v-if="canCreate"
        size="small"
        variant="tonal"
        color="#0E7490"
        rounded="pill"
        prepend-icon="mdi-plus"
        class="mt-3 text-none font-weight-bold"
        @click="$emit('create')"
      >
        {{ $t('qc_new_inspection') }}
      </v-btn>
    </div>

    <!-- Inspection Cards Grid -->
    <v-row v-else dense>
      <v-col
        v-for="qc in qualityControls"
        :key="qc.id"
        cols="12"
        :lg="qualityControls.length > 1 ? 6 : 12"
      >
        <div
          class="qcr-card"
          :class="{ 'qcr-card--clickable': canEdit }"
          :style="{ borderLeftColor: cardAccentColor(qc) }"
          @click="canEdit && $emit('edit', qc.id)"
        >
          <!-- Top Identity & Verdict Strip -->
          <div class="d-flex align-start justify-space-between flex-wrap ga-2 mb-3">
            <div class="d-flex flex-column ga-1" style="min-width: 0;">
              <div class="d-flex align-center flex-wrap ga-2">
                <v-chip
                  size="x-small"
                  color="#0E7490"
                  variant="tonal"
                  class="font-weight-bold qcr-mono"
                >
                  {{ qc.reference_code || ('QC #' + qc.id) }}
                </v-chip>
                <span class="qcr-species-title text-truncate">
                  {{ qc.species || $t('quality_control') }}
                </span>
                <v-chip
                  v-if="qc.storage_type"
                  size="x-small"
                  variant="outlined"
                  color="#0E7490"
                  class="font-weight-medium"
                >
                  <v-icon start size="12">{{ storageIcon(qc.storage_type) }}</v-icon>
                  {{ $t('qc_' + qc.storage_type) }}
                </v-chip>
              </div>

              <div class="qcr-meta-row d-flex align-center flex-wrap ga-3 text-medium-emphasis">
                <span v-if="qc.lot_id">
                  <v-icon size="14" class="mr-1">mdi-identifier</v-icon>{{ qc.lot_id }}
                </span>
                <span v-if="qc.quantity_kg != null && qc.quantity_kg !== ''">
                  <v-icon size="14" class="mr-1">mdi-weight-kilogram</v-icon>{{ main.formatDisplayNumber(qc.quantity_kg) }} Kg
                </span>
                <span v-if="qc.inspection_type">
                  <v-icon size="14" class="mr-1">mdi-clipboard-pulse-outline</v-icon>{{ $t('qc_' + qc.inspection_type) }}
                </span>
                <span v-if="qc.temperature != null && qc.temperature !== ''">
                  <v-icon size="14" class="mr-1" color="#0E7490">mdi-thermometer</v-icon>
                  <strong>{{ qc.temperature }}°C</strong>
                </span>
              </div>
            </div>

            <!-- Score Gauge & Status Chips -->
            <div class="d-flex align-center flex-wrap ga-1 justify-end">
              <v-chip
                size="small"
                :color="conformityColor(qc)"
                variant="flat"
                class="font-weight-bold text-white"
              >
                <v-icon start size="15">{{ conformityIcon(qc) }}</v-icon>
                <span v-if="qc.conformity_score != null">{{ formatScore(qc.conformity_score) }}% · </span>
                {{ $t('qc_conformity_' + (qc.conformity_status || 'pending')) }}
              </v-chip>

              <v-chip
                v-if="qc.overall_grade"
                size="small"
                :color="gradeColor(qc.overall_grade)"
                variant="tonal"
                class="font-weight-bold"
              >
                <v-icon start size="14">{{ gradeIcon(qc.overall_grade) }}</v-icon>
                {{ $t('qc_grade_' + qc.overall_grade) }}
              </v-chip>

              <v-chip
                v-if="qc.decision"
                size="small"
                :color="decisionColor(qc.decision)"
                variant="outlined"
                class="font-weight-bold"
              >
                {{ $t('qc_decision_' + qc.decision) }}
              </v-chip>
            </div>
          </div>

          <!-- Inspector & Date Row -->
          <div class="qcr-info-strip d-flex align-center justify-space-between flex-wrap ga-2 mb-3">
            <div class="d-flex align-center flex-wrap ga-4">
              <div class="d-flex align-center ga-1">
                <v-icon size="15" color="#0E7490">mdi-account-hard-hat</v-icon>
                <span class="qcr-info-label">{{ $t('qc_inspector') }}:</span>
                <span class="qcr-info-val">{{ qc.inspector_name || qc.creator?.name || '—' }}</span>
              </div>
              <div class="d-flex align-center ga-1">
                <v-icon size="15" color="#0E7490">mdi-calendar-check</v-icon>
                <span class="qcr-info-label">{{ $t('qc_inspection_date') }}:</span>
                <span class="qcr-info-val">{{ formatDate(qc.inspection_date) }}</span>
              </div>
            </div>

            <div class="d-flex align-center ga-2">
              <v-chip
                size="x-small"
                :color="approvalColor(qc.approval_status)"
                variant="tonal"
                class="font-weight-bold"
              >
                {{ $t('qc_approval_' + (qc.approval_status || 'pending')) }}
              </v-chip>
              <v-chip
                v-if="qc.reinspection_required"
                size="x-small"
                color="warning"
                variant="flat"
                class="font-weight-bold"
              >
                <v-icon start size="12">mdi-refresh-circle</v-icon>
                {{ $t('qc_reinspection_required') }}
              </v-chip>
            </div>
          </div>

          <!-- Key Evaluated Parameters Pills (Readable 12px–13px, Prioritizing Failed/Warning/Key Criteria) -->
          <div v-if="getParameterPills(qc).length > 0" class="mb-3">
            <div class="d-flex flex-wrap ga-2">
              <div
                v-for="pill in visiblePills(qc)"
                :key="pill.key"
                class="qcr-param-pill"
                :class="'qcr-param-pill--' + pill.status"
              >
                <v-icon size="14" :color="pillIconColor(pill.status)" class="flex-shrink-0">
                  {{ pillIcon(pill) }}
                </v-icon>
                <span class="qcr-param-pill-name">{{ pill.label }}:</span>
                <span class="qcr-param-pill-val">{{ pill.value }}</span>
                <v-icon v-if="pill.isCriticalBreach" size="13" color="error" class="ml-1">
                  mdi-shield-alert
                </v-icon>
              </div>

              <button
                v-if="getParameterPills(qc).length > 8"
                type="button"
                class="qcr-more-btn"
                @click.stop="toggleExpand(qc.id)"
              >
                {{ expandedCards[qc.id]
                  ? '−'
                  : ('+' + (getParameterPills(qc).length - 8) + ' ' + $t('more')) }}
              </button>
            </div>
          </div>

          <!-- Critical Breach Banner -->
          <div v-if="qc.critical_failed" class="qcr-alert qcr-alert--error mb-2">
            <v-icon size="16" color="error" class="flex-shrink-0">mdi-shield-alert-outline</v-icon>
            <span>{{ $t('qc_critical_breach_alert') }}</span>
          </div>

          <!-- Corrective Action Banner -->
          <div v-if="qc.corrective_action" class="qcr-alert qcr-alert--warning mb-2">
            <v-icon size="16" color="warning" class="flex-shrink-0">mdi-wrench-clock</v-icon>
            <div>
              <strong>{{ $t('qc_corrective_action') }}:</strong>
              {{ qc.corrective_action }}
            </div>
          </div>

          <!-- Notes -->
          <div v-if="qc.notes" class="qcr-notes text-medium-emphasis mb-2">
            <v-icon size="14" class="mr-1">mdi-note-text-outline</v-icon>
            {{ qc.notes }}
          </div>

          <!-- Card Action Footer -->
          <div class="qcr-footer d-flex align-center justify-space-between flex-wrap ga-2 pt-2 mt-1">
            <div class="qcr-approver-meta text-medium-emphasis">
              <span v-if="qc.approver?.name">
                <v-icon size="14" color="success" class="mr-1">mdi-account-check-outline</v-icon>
                {{ $t('qc_approved_by') }}: <strong>{{ qc.approver.name }}</strong>
              </span>
              <span v-else-if="qc.evaluated_params_count > 0">
                <v-icon size="14" color="#0E7490" class="mr-1">mdi-format-list-checks</v-icon>
                {{ qc.evaluated_params_count }} {{ $t('qc_evaluated_criteria') }}
              </span>
            </div>

            <div class="d-flex align-center flex-wrap ga-1" @click.stop>
              <template v-if="canApprove">
                <v-btn
                  v-if="qc.approval_status !== 'approved'"
                  size="x-small"
                  variant="tonal"
                  color="success"
                  rounded="pill"
                  prepend-icon="mdi-check-circle-outline"
                  class="text-none font-weight-bold"
                  @click="$emit('approve', qc)"
                >
                  {{ $t('qc_quick_approve') }}
                </v-btn>
                <v-btn
                  v-if="qc.approval_status !== 'needs_reinspection'"
                  size="x-small"
                  variant="tonal"
                  color="warning"
                  rounded="pill"
                  prepend-icon="mdi-refresh"
                  class="text-none font-weight-bold"
                  @click="$emit('reinspection', qc)"
                >
                  {{ $t('qc_request_reinspection') }}
                </v-btn>
                <v-btn
                  v-if="qc.approval_status !== 'rejected'"
                  size="x-small"
                  variant="tonal"
                  color="error"
                  rounded="pill"
                  prepend-icon="mdi-close-circle-outline"
                  class="text-none font-weight-bold"
                  @click="$emit('reject', qc)"
                >
                  {{ $t('qc_quick_reject') }}
                </v-btn>
              </template>

              <v-tooltip :text="$t('qc_print_certificate')" location="top">
                <template #activator="{ props: tipProps }">
                  <v-btn
                    v-bind="tipProps"
                    icon
                    size="28"
                    variant="tonal"
                    color="#0E7490"
                    @click="$emit('print', qc)"
                  >
                    <v-icon size="15">mdi-printer-outline</v-icon>
                  </v-btn>
                </template>
              </v-tooltip>

              <v-tooltip v-if="canEdit" :text="$t('edit')" location="top">
                <template #activator="{ props: tipProps }">
                  <v-btn
                    v-bind="tipProps"
                    icon
                    size="28"
                    variant="flat"
                    color="#0E7490"
                    class="text-white"
                    @click="$emit('edit', qc.id)"
                  >
                    <v-icon size="15">mdi-pencil-outline</v-icon>
                  </v-btn>
                </template>
              </v-tooltip>
            </div>
          </div>
        </div>
      </v-col>
    </v-row>
  </div>
</template>

<script>
import { useMain } from '@/stores/Main';
import { useQualityControl } from '@/stores/QualityControl';
import {
  GRADE_COLORS,
  GRADE_ICONS,
  DECISION_COLORS,
  APPROVAL_COLORS,
  CONFORMITY_COLORS,
  CONFORMITY_ICONS,
  getLocalizedParamField,
} from '@/utils/qcEvaluation';

const LEGACY_EU_KEYS = [
  'skin_grade',
  'eye_grade',
  'gills_grade',
  'abdomen_grade',
  'backbone_grade',
  'organs_grade',
  'texture_grade',
  'odor_grade',
];

export default {
  name: 'QcRecordSummaryPanel',
  props: {
    sourceType: { type: String, default: 'production' },
    sourceRecord: { type: Object, default: null },
    qualityControls: { type: Array, default: () => [] },
    loading: { type: Boolean, default: false },
    canCreate: { type: Boolean, default: false },
    canApprove: { type: Boolean, default: false },
    canEdit: { type: Boolean, default: false },
  },
  emits: ['create', 'edit', 'approve', 'reject', 'reinspection', 'print', 'print-all'],
  data() {
    return {
      expandedCards: {},
    };
  },
  computed: {
    main() {
      return useMain();
    },
    qcStore() {
      return useQualityControl();
    },
    lang() {
      return this.main.lang?.code || 'fr';
    },
    intlLocale() {
      const map = { fr: 'fr-FR', en: 'en-GB', es: 'es-ES' };
      return map[this.lang] || 'fr-FR';
    },
    stats() {
      const list = Array.isArray(this.qualityControls) ? this.qualityControls : [];
      if (list.length === 0) {
        return {
          passed: 0,
          pendingApproval: 0,
          criticalCount: 0,
          avgScore: null,
          overallColor: '#0E7490',
          overallIcon: 'mdi-clipboard-check-outline',
        };
      }
      let passed = 0;
      let failed = 0;
      let pendingApproval = 0;
      let criticalCount = 0;
      const scores = [];

      list.forEach(qc => {
        if (qc.conformity_status === 'pass' || qc.decision === 'accepted' || qc.decision === 'accepted_premium') {
          passed += 1;
        }
        if (qc.conformity_status === 'fail' || qc.decision === 'rejected') {
          failed += 1;
        }
        if (!qc.approval_status || qc.approval_status === 'pending' || qc.approval_status === 'needs_reinspection') {
          pendingApproval += 1;
        }
        if (qc.critical_failed) {
          criticalCount += 1;
        }
        if (qc.conformity_score !== null && qc.conformity_score !== undefined && Number.isFinite(Number(qc.conformity_score))) {
          scores.push(Number(qc.conformity_score));
        }
      });

      const avgScore = scores.length
        ? Math.round((scores.reduce((s, v) => s + v, 0) / scores.length) * 10) / 10
        : null;
      const overallColor = failed > 0 ? 'error' : passed === list.length ? 'success' : 'warning';
      const overallIcon = failed > 0 ? 'mdi-alert-circle' : passed === list.length ? 'mdi-check-circle' : 'mdi-alert-outline';
      return { passed, pendingApproval, criticalCount, avgScore, overallColor, overallIcon };
    },
  },
  methods: {
    formatDate(val) {
      if (!val) return '—';
      const d = new Date(val);
      if (Number.isNaN(d.getTime())) return String(val).substring(0, 10);
      try {
        return new Intl.DateTimeFormat(this.intlLocale, {
          year: 'numeric',
          month: 'short',
          day: '2-digit',
        }).format(d);
      } catch (_) {
        return String(val).substring(0, 10);
      }
    },
    formatScore(val) {
      const n = Number(val);
      return Number.isFinite(n) ? Math.round(n * 10) / 10 : 0;
    },
    storageIcon(st) {
      if (st === 'frozen') return 'mdi-snowflake';
      if (st === 'chilled') return 'mdi-thermometer-low';
      return 'mdi-water-outline';
    },
    gradeColor(g) {
      return (g && GRADE_COLORS[g]) || '#64748B';
    },
    gradeIcon(g) {
      return (g && GRADE_ICONS[g]) || 'mdi-check-circle-outline';
    },
    decisionColor(d) {
      return (d && DECISION_COLORS[d]) || '#64748B';
    },
    approvalColor(a) {
      return APPROVAL_COLORS[a || 'pending'] || '#D97706';
    },
    conformityColor(qc) {
      const st = qc?.conformity_status || 'pending';
      return CONFORMITY_COLORS[st] || '#0E7490';
    },
    conformityIcon(qc) {
      const st = qc?.conformity_status || 'pending';
      return CONFORMITY_ICONS[st] || 'mdi-clock-outline';
    },
    cardAccentColor(qc) {
      const st = qc?.conformity_status;
      if (st === 'fail') return '#DC2626';
      if (st === 'warning') return '#D97706';
      if (st === 'pass') return '#059669';
      return '#0E7490';
    },
    toggleExpand(id) {
      this.expandedCards[id] = !this.expandedCards[id];
    },
    pillIconColor(status) {
      if (status === 'fail') return 'error';
      if (status === 'warning') return 'warning';
      if (status === 'pass') return 'success';
      return 'grey';
    },
    pillIcon(pill) {
      if (pill.status === 'fail') return 'mdi-close-circle';
      if (pill.status === 'warning') return 'mdi-alert-circle';
      if (pill.status === 'pass') return 'mdi-check-circle';
      return 'mdi-minus-circle-outline';
    },
    formatItemValue(item, param) {
      const type = item.parameter_type || param?.input_type || '';
      const unit = item.unit || param?.unit || '';
      if (type === 'eu_grade' && item.value) {
        const key = 'qc_grade_' + String(item.value).toLowerCase();
        return this.$te(key) ? this.$t(key) : item.value;
      }
      if (type === 'boolean') {
        if (item.boolean_value === true || item.value === 'true' || item.value === 'pass' || item.value === '1') {
          return this.$t('qc_pass');
        }
        if (item.boolean_value === false || item.value === 'false' || item.value === 'fail' || item.value === '0') {
          return this.$t('qc_fail');
        }
        return this.$t('qc_n_a');
      }
      if (type === 'numeric_range') {
        const raw = item.numeric_value ?? item.value;
        if (raw === null || raw === undefined || raw === '') return '—';
        return unit ? `${raw}${unit}` : String(raw);
      }
      if (type === 'score_scale') {
        const raw = item.numeric_value ?? item.value;
        if (raw === null || raw === undefined || raw === '') return '—';
        const sMax = param?.scale_max ?? 5;
        return `${raw}/${sMax}`;
      }
      if (type === 'select' && item.value && Array.isArray(param?.options)) {
        const opt = param.options.find(o => String(o.value) === String(item.value));
        if (opt) return getLocalizedParamField(opt, 'label', this.lang) || opt.value;
      }
      return item.value ? (unit ? `${item.value} ${unit}` : String(item.value)) : '—';
    },
    getParameterPills(qc) {
      const paramsById = this.qcStore.parametersById || {};
      const items = Array.isArray(qc?.items) ? qc.items : [];
      const pills = [];

      if (items.length > 0) {
        const rank = { fail: 0, warning: 1, pass: 2, n_a: 3 };
        items.forEach((it, idx) => {
          const param = it.parameter || paramsById[it.quality_parameter_id] || null;
          const status = it.status || (it.result === 'pass' ? 'pass' : it.result === 'fail' ? 'fail' : 'n_a');
          if (status === 'n_a' && !it.value && it.numeric_value == null && it.boolean_value == null) return;
          pills.push({
            key: it.id || it.parameter_code || idx,
            label: (param ? getLocalizedParamField(param, 'name', this.lang) : '') || it.check_name || it.parameter_code || '—',
            value: this.formatItemValue(it, param),
            status,
            isCriticalBreach: Boolean(it.is_critical_breach),
            priority: (it.is_critical_breach ? -1 : (rank[status] ?? 3)),
          });
        });
        pills.sort((a, b) => a.priority - b.priority);
        return pills;
      }

      // Fallback for legacy EU-only rows
      LEGACY_EU_KEYS.forEach(k => {
        if (qc && qc[k]) {
          const g = String(qc[k]).toLowerCase();
          const status = g === 'non_admis' ? 'fail' : g === 'b' ? 'warning' : 'pass';
          pills.push({
            key: k,
            label: this.$t('qc_' + k),
            value: this.$t('qc_grade_' + g),
            status,
            isCriticalBreach: g === 'non_admis',
            priority: status === 'fail' ? 0 : status === 'warning' ? 1 : 2,
          });
        }
      });
      pills.sort((a, b) => a.priority - b.priority);
      return pills;
    },
    visiblePills(qc) {
      const all = this.getParameterPills(qc);
      if (this.expandedCards[qc.id]) return all;
      return all.slice(0, 8);
    },
  },
};
</script>

<style scoped>
.qcr-panel {
  font-family: 'Inter', sans-serif;
}
.qcr-title-icon {
  width: 34px;
  height: 34px;
  border-radius: 10px;
  background: rgba(14, 116, 144, 0.12);
  border: 1px solid rgba(14, 116, 144, 0.22);
  display: inline-flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
}
.qcr-empty-state {
  text-align: center;
  padding: 28px 20px;
  border-radius: 16px;
  border: 1.5px dashed rgba(14, 116, 144, 0.32);
  background: rgba(14, 116, 144, 0.04);
}
.qcr-empty-icon {
  width: 56px;
  height: 56px;
  border-radius: 16px;
  background: rgba(14, 116, 144, 0.1);
  display: inline-flex;
  align-items: center;
  justify-content: center;
}
.qcr-card {
  padding: 16px 18px;
  border-radius: 16px;
  background: rgb(var(--v-theme-surface));
  border: 1px solid rgba(var(--v-border-color), 0.14);
  border-left: 4px solid #0E7490;
  transition: border-color 0.18s ease, box-shadow 0.18s ease, transform 0.18s ease;
  height: 100%;
  display: flex;
  flex-direction: column;
}
.qcr-card--clickable {
  cursor: pointer;
}
.qcr-card--clickable:hover {
  border-color: rgba(14, 116, 144, 0.45);
  box-shadow: 0 6px 20px rgba(14, 116, 144, 0.1);
  transform: translateY(-1px);
}
.qcr-mono {
  font-family: 'Consolas', 'Courier New', monospace;
  letter-spacing: 0.2px;
}
.qcr-species-title {
  font-size: 15px;
  font-weight: 700;
  line-height: 1.3;
}
.qcr-meta-row {
  font-size: 12.5px;
  line-height: 1.4;
}
.qcr-info-strip {
  padding: 8px 12px;
  border-radius: 10px;
  background: rgba(var(--v-theme-on-surface), 0.03);
  border: 1px solid rgba(var(--v-border-color), 0.09);
  font-size: 12.5px;
}
.qcr-info-label {
  color: rgba(var(--v-theme-on-surface), 0.62);
  font-weight: 500;
}
.qcr-info-val {
  font-weight: 700;
}
.qcr-param-pill {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  padding: 4px 10px;
  border-radius: 999px;
  font-size: 12.5px;
  line-height: 1.35;
  border: 1px solid rgba(var(--v-border-color), 0.14);
  background: rgba(var(--v-theme-on-surface), 0.035);
}
.qcr-param-pill--pass {
  border-color: rgba(5, 150, 105, 0.28);
  background: rgba(5, 150, 105, 0.08);
}
.qcr-param-pill--warning {
  border-color: rgba(217, 119, 6, 0.34);
  background: rgba(217, 119, 6, 0.1);
}
.qcr-param-pill--fail {
  border-color: rgba(220, 38, 38, 0.36);
  background: rgba(220, 38, 38, 0.1);
}
.qcr-param-pill-name {
  color: rgba(var(--v-theme-on-surface), 0.72);
  font-weight: 500;
}
.qcr-param-pill-val {
  font-weight: 700;
}
.qcr-more-btn {
  border: 1px dashed rgba(14, 116, 144, 0.45);
  background: rgba(14, 116, 144, 0.08);
  color: #0E7490;
  border-radius: 999px;
  padding: 3px 10px;
  font-size: 12px;
  font-weight: 700;
  cursor: pointer;
  transition: background 0.15s ease;
}
.qcr-more-btn:hover {
  background: rgba(14, 116, 144, 0.16);
}
.qcr-alert {
  display: flex;
  align-items: flex-start;
  gap: 8px;
  padding: 8px 12px;
  border-radius: 10px;
  font-size: 12.5px;
  line-height: 1.4;
}
.qcr-alert--error {
  background: rgba(220, 38, 38, 0.1);
  border: 1px solid rgba(220, 38, 38, 0.28);
}
.qcr-alert--warning {
  background: rgba(217, 119, 6, 0.1);
  border: 1px solid rgba(217, 119, 6, 0.3);
}
.qcr-notes {
  font-size: 12.5px;
  line-height: 1.4;
}
.qcr-footer {
  margin-top: auto;
  border-top: 1px solid rgba(var(--v-border-color), 0.1);
}
.qcr-approver-meta {
  font-size: 12px;
}
</style>
