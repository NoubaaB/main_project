<template>
  <!-- Hidden DOM certificate representation (supports both ref.print() iframe printing and v-print directive) -->
  <div style="display: none" aria-hidden="true">
    <div :id="resolvedPrintId" ref="printContainer" class="qcp-root">
      <div
        v-for="(qc, qcIdx) in resolvedRecords"
        :key="qc.id || qcIdx"
        class="qcp-page"
        :class="{ 'qcp-page-break': qcIdx > 0 }"
      >
        <!-- Certificate Header Band -->
        <div class="qcp-header">
          <div class="qcp-brand">
            <img :src="logoUrl" alt="Company Logo" class="qcp-logo" />
            <div class="qcp-company-meta">
              <div v-if="companyName" class="qcp-company-name">{{ companyName }}</div>
              <div v-if="companyAddress" class="qcp-company-line">{{ companyAddress }}</div>
              <div v-if="companyFiscalLine" class="qcp-company-line">{{ companyFiscalLine }}</div>
            </div>
          </div>

          <div class="qcp-title-block">
            <div class="qcp-title">{{ $t('qc_certificate_title') }}</div>
            <div class="qcp-standard">
              {{ qualitySettings.regulatory_standard_label || 'EU Reg. 103/76 & HACCP Cold-Chain' }}
            </div>
            <div v-if="qualitySettings.sanitary_approval_number" class="qcp-sanitary-badge">
              {{ $t('qc_sanitary_approval_no') }}: {{ qualitySettings.sanitary_approval_number }}
            </div>
          </div>

          <div class="qcp-doc-meta">
            <div class="qcp-ref-pill">{{ qc.reference_code || ('QC #' + (qc.id || '—')) }}</div>
            <div class="qcp-doc-line">
              <strong>{{ $t('date') }}:</strong> {{ formatDate(qc.inspection_date) }}
            </div>
            <div class="qcp-doc-line">
              <strong>{{ $t('qc_source_module') }}:</strong> {{ resolveSourceBadge(qc) }}
            </div>
            <div
              class="qcp-stamp"
              :style="conformityStampStyle(qc)"
            >
              {{ conformityLabel(qc) }}
              <span v-if="qc.conformity_score != null"> · {{ formatScore(qc.conformity_score) }}%</span>
            </div>
          </div>
        </div>

        <div class="qcp-accent-bar"></div>

        <!-- Optional Configured Certificate Header Note -->
        <div v-if="headerNote" class="qcp-note-banner">
          {{ headerNote }}
        </div>

        <!-- Lot & Inspection Metadata Grid -->
        <div class="qcp-section">
          <div class="qcp-section-title">{{ $t('qc_lot_context') }}</div>
          <table class="qcp-info-table">
            <tbody>
              <tr>
                <td class="qcp-label">{{ $t('qc_reference_code') }}</td>
                <td class="qcp-val qcp-mono">{{ qc.reference_code || ('QC #' + (qc.id || '—')) }}</td>
                <td class="qcp-label">{{ $t('qc_lot_id') }}</td>
                <td class="qcp-val">{{ qc.lot_id || '—' }}</td>
              </tr>
              <tr>
                <td class="qcp-label">{{ $t('qc_species') }}</td>
                <td class="qcp-val"><strong>{{ qc.species || '—' }}</strong></td>
                <td class="qcp-label">{{ $t('qc_quantity_kg') }}</td>
                <td class="qcp-val">{{ qc.quantity_kg != null && qc.quantity_kg !== '' ? formatNumber(qc.quantity_kg) + ' Kg' : '—' }}</td>
              </tr>
              <tr>
                <td class="qcp-label">{{ $t('qc_storage_type') }}</td>
                <td class="qcp-val">{{ qc.storage_type ? $t('qc_' + qc.storage_type) : '—' }}</td>
                <td class="qcp-label">{{ $t('qc_inspection_type') }}</td>
                <td class="qcp-val">{{ qc.inspection_type ? $t('qc_' + qc.inspection_type) : '—' }}</td>
              </tr>
              <tr>
                <td class="qcp-label">{{ $t('qc_catch_date') }}</td>
                <td class="qcp-val">{{ formatDate(qc.catch_date) }}</td>
                <td class="qcp-label">{{ $t('qc_inspection_date') }}</td>
                <td class="qcp-val">{{ formatDate(qc.inspection_date) }}</td>
              </tr>
              <tr>
                <td class="qcp-label">{{ $t('qc_inspector') }}</td>
                <td class="qcp-val">{{ qc.inspector_name || qc.creator?.name || '—' }}</td>
                <td class="qcp-label">{{ $t('qc_temperature') }}</td>
                <td class="qcp-val">{{ qc.temperature != null && qc.temperature !== '' ? qc.temperature + ' °C' : '—' }}</td>
              </tr>
              <tr v-if="qc.template">
                <td class="qcp-label">{{ $t('qc_template_select') }}</td>
                <td class="qcp-val" colspan="3">{{ getLocalized(qc.template, 'name') }}</td>
              </tr>
            </tbody>
          </table>
        </div>

        <!-- Evaluated Parameters Table -->
        <div class="qcp-section">
          <div class="qcp-section-title">
            {{ $t('qc_evaluated_criteria') }} ({{ getPrintableRows(qc).length }})
          </div>
          <table class="qcp-items-table">
            <thead>
              <tr>
                <th style="width: 34px; text-align: center;">#</th>
                <th style="width: 26%;">{{ $t('qc_criteria') }}</th>
                <th style="width: 17%;">{{ $t('qc_parameter_category') }}</th>
                <th style="width: 16%;">{{ $t('qc_value') }}</th>
                <th style="width: 18%;">{{ $t('qc_thresholds') }}</th>
                <th style="width: 12%; text-align: center;">{{ $t('status') }}</th>
                <th>{{ $t('qc_notes') }}</th>
              </tr>
            </thead>
            <tbody>
              <tr
                v-for="(row, rIdx) in getPrintableRows(qc)"
                :key="row.key || rIdx"
                :class="{
                  'qcp-row-fail': row.status === 'fail',
                  'qcp-row-warn': row.status === 'warning',
                }"
              >
                <td style="text-align: center; color: #64748B;">{{ rIdx + 1 }}</td>
                <td>
                  <span class="qcp-param-name">{{ row.label }}</span>
                  <span v-if="row.isCritical" class="qcp-ccp-tag">CCP</span>
                </td>
                <td class="qcp-muted">{{ row.categoryLabel }}</td>
                <td class="qcp-val-cell">{{ row.observedDisplay }}</td>
                <td class="qcp-muted">{{ row.targetDisplay }}</td>
                <td style="text-align: center;">
                  <span class="qcp-status-pill" :class="'qcp-status-' + row.status">
                    {{ row.statusLabel }}
                  </span>
                </td>
                <td class="qcp-muted">{{ row.notes || '—' }}</td>
              </tr>
              <tr v-if="getPrintableRows(qc).length === 0">
                <td colspan="7" style="text-align: center; padding: 14px; color: #64748B;">
                  {{ $t('no_data_available') }}
                </td>
              </tr>
            </tbody>
          </table>
        </div>

        <!-- Conclusion Summary Strip -->
        <div class="qcp-summary-grid">
          <div class="qcp-summary-box">
            <div class="qcp-summary-label">{{ $t('qc_overall_grade') }}</div>
            <div class="qcp-summary-val" :style="{ color: gradeColor(qc.overall_grade) }">
              {{ qc.overall_grade ? $t('qc_grade_' + qc.overall_grade) : '—' }}
            </div>
          </div>
          <div class="qcp-summary-box">
            <div class="qcp-summary-label">{{ $t('qc_conformity_score') }}</div>
            <div class="qcp-summary-val" :style="{ color: conformityColor(qc.conformity_status) }">
              {{ qc.conformity_score != null ? formatScore(qc.conformity_score) + '%' : '—' }}
            </div>
          </div>
          <div class="qcp-summary-box">
            <div class="qcp-summary-label">{{ $t('qc_decision') }}</div>
            <div class="qcp-summary-val" :style="{ color: decisionColor(qc.decision) }">
              {{ qc.decision ? $t('qc_decision_' + qc.decision) : '—' }}
            </div>
          </div>
          <div class="qcp-summary-box">
            <div class="qcp-summary-label">{{ $t('qc_approval_status') }}</div>
            <div class="qcp-summary-val" :style="{ color: approvalColor(qc.approval_status) }">
              {{ $t('qc_approval_' + (qc.approval_status || 'pending')) }}
            </div>
            <div v-if="qc.approver?.name" class="qcp-summary-sub">
              {{ qc.approver.name }}
              <span v-if="qc.approved_at"> · {{ formatDate(qc.approved_at) }}</span>
            </div>
          </div>
        </div>

        <!-- Critical Breach / Re-inspection Banner -->
        <div v-if="qc.critical_failed || qc.reinspection_required" class="qcp-alert-row">
          <span v-if="qc.critical_failed" class="qcp-alert-pill qcp-alert-danger">
            {{ $t('qc_critical_breach_alert') }}
          </span>
          <span v-if="qc.reinspection_required" class="qcp-alert-pill qcp-alert-warn">
            {{ $t('qc_reinspection_required') }}
          </span>
        </div>

        <!-- Notes & Corrective Action -->
        <div v-if="qc.notes || qc.corrective_action" class="qcp-remarks">
          <div v-if="qc.corrective_action" class="qcp-remark-box qcp-remark-ca">
            <div class="qcp-remark-title">{{ $t('qc_corrective_action') }}</div>
            <div class="qcp-remark-body">{{ qc.corrective_action }}</div>
          </div>
          <div v-if="qc.notes" class="qcp-remark-box">
            <div class="qcp-remark-title">{{ $t('qc_notes') }}</div>
            <div class="qcp-remark-body">{{ qc.notes }}</div>
          </div>
        </div>

        <!-- Optional Configured Footer Note -->
        <div v-if="footerNote" class="qcp-footer-note">
          {{ footerNote }}
        </div>

        <!-- Signature Blocks -->
        <div v-if="qualitySettings.show_signature_blocks !== false" class="qcp-signatures">
          <div class="qcp-sig-col">
            <div class="qcp-sig-space"></div>
            <div class="qcp-sig-line"></div>
            <div class="qcp-sig-title">{{ $t('qc_inspector_signature') }}</div>
            <div class="qcp-sig-meta">
              {{ qc.inspector_name || qc.creator?.name || '—' }} · {{ formatDate(qc.inspection_date) }}
            </div>
          </div>
          <div class="qcp-sig-col">
            <div class="qcp-sig-space"></div>
            <div class="qcp-sig-line"></div>
            <div class="qcp-sig-title">{{ $t('qc_supervisor_signature') }}</div>
            <div class="qcp-sig-meta">
              {{ qc.approver?.name || '—' }}
              <span v-if="qc.approved_at"> · {{ formatDate(qc.approved_at) }}</span>
            </div>
          </div>
        </div>

        <!-- Printed Footer -->
        <div class="qcp-footer">
          <span>{{ companyName || 'BluePrintFish' }} — {{ $t('qc_certificate_title') }}</span>
          <span v-if="resolvedRecords.length > 1" class="qcp-batch-badge">
            {{ $t('qc_batch_certificate_page', { current: qcIdx + 1, total: resolvedRecords.length }) }}
            · {{ qc.reference_code || ('QC #' + (qc.id || (qcIdx + 1))) }}
          </span>
          <span>{{ $t('qc_printed_on') }}: {{ formatDateTime(new Date()) }}</span>
        </div>
      </div>
    </div>
  </div>
</template>

<script>
import { useMain } from '@/stores/Main';
import { useCompanySettings } from '@/stores/CompanySettings';
import { useQualityControl } from '@/stores/QualityControl';
import {
  GRADE_COLORS,
  DECISION_COLORS,
  APPROVAL_COLORS,
  CONFORMITY_COLORS,
  getLocalizedParamField,
} from '@/utils/qcEvaluation';

let _instanceSeq = 0;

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

const PRINT_STYLES = `
  @page { size: A4; margin: 11mm; }
  * { box-sizing: border-box; }
  html, body {
    margin: 0;
    padding: 0;
    background: #ffffff;
    color: #0f172a;
    font-family: 'Segoe UI', 'Inter', Arial, sans-serif;
    font-size: 11.5px;
    line-height: 1.42;
    -webkit-print-color-adjust: exact !important;
    print-color-adjust: exact !important;
  }
  .qcp-page { padding: 4px 2px; max-width: 100%; }
  .qcp-page-break { page-break-before: always; break-before: page; }
  .qcp-header {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: 14px;
    margin-bottom: 10px;
  }
  .qcp-brand { display: flex; align-items: flex-start; gap: 10px; max-width: 34%; }
  .qcp-logo { height: 46px; width: auto; max-width: 96px; object-fit: contain; }
  .qcp-company-name { font-size: 12px; font-weight: 800; color: #164E63; }
  .qcp-company-line { font-size: 9.5px; color: #475569; line-height: 1.3; }
  .qcp-title-block { text-align: center; flex: 1; }
  .qcp-title { font-size: 16px; font-weight: 800; color: #164E63; letter-spacing: 0.3px; text-transform: uppercase; }
  .qcp-standard { font-size: 10.5px; font-weight: 600; color: #0E7490; margin-top: 2px; }
  .qcp-sanitary-badge {
    display: inline-block;
    margin-top: 4px;
    padding: 2px 8px;
    border-radius: 999px;
    background: #ECFEFF;
    border: 1px solid #A5F3FC;
    color: #164E63;
    font-size: 9.5px;
    font-weight: 700;
  }
  .qcp-doc-meta { text-align: right; min-width: 165px; }
  .qcp-ref-pill {
    display: inline-block;
    font-family: 'Consolas', 'Courier New', monospace;
    font-size: 11px;
    font-weight: 800;
    color: #ffffff;
    background: #0E7490;
    padding: 3px 9px;
    border-radius: 6px;
    margin-bottom: 4px;
  }
  .qcp-doc-line { font-size: 10px; color: #334155; }
  .qcp-stamp {
    display: inline-block;
    margin-top: 5px;
    padding: 3px 9px;
    border-radius: 999px;
    font-size: 10px;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.4px;
    border: 1px solid currentColor;
  }
  .qcp-accent-bar {
    height: 3px;
    background: linear-gradient(90deg, #164E63 0%, #0E7490 50%, #06B6D4 100%);
    border-radius: 3px;
    margin: 8px 0 12px;
  }
  .qcp-note-banner {
    background: #F0F9FF;
    border-left: 3px solid #0E7490;
    padding: 7px 10px;
    border-radius: 4px;
    color: #1E293B;
    font-size: 10.5px;
    margin-bottom: 12px;
  }
  .qcp-section { margin-bottom: 12px; }
  .qcp-section-title {
    font-size: 11px;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.5px;
    color: #164E63;
    border-bottom: 1.5px solid #CFFAFE;
    padding-bottom: 4px;
    margin-bottom: 7px;
  }
  .qcp-info-table { width: 100%; border-collapse: collapse; }
  .qcp-info-table td { padding: 5px 8px; border: 1px solid #E2E8F0; vertical-align: middle; }
  .qcp-label {
    width: 17%;
    background: #F8FAFC;
    font-size: 9.5px;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.35px;
    color: #475569;
  }
  .qcp-val { width: 33%; font-size: 11px; color: #0F172A; }
  .qcp-mono { font-family: 'Consolas', 'Courier New', monospace; font-weight: 700; color: #0E7490; }
  .qcp-items-table { width: 100%; border-collapse: collapse; }
  .qcp-items-table th {
    background: #164E63;
    color: #ffffff;
    font-size: 9.5px;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.4px;
    padding: 6px 7px;
    text-align: left;
    border: 1px solid #164E63;
  }
  .qcp-items-table td {
    padding: 5px 7px;
    border: 1px solid #E2E8F0;
    font-size: 10.5px;
    vertical-align: middle;
  }
  .qcp-items-table tbody tr:nth-child(even) { background: #F8FAFC; }
  .qcp-row-fail { background: #FEF2F2 !important; }
  .qcp-row-warn { background: #FFFBEB !important; }
  .qcp-param-name { font-weight: 700; color: #0F172A; }
  .qcp-ccp-tag {
    display: inline-block;
    margin-left: 4px;
    padding: 1px 4px;
    border-radius: 4px;
    background: #DC2626;
    color: #ffffff;
    font-size: 8px;
    font-weight: 800;
    vertical-align: middle;
  }
  .qcp-val-cell { font-weight: 700; color: #0F172A; }
  .qcp-muted { color: #475569; font-size: 10px; }
  .qcp-status-pill {
    display: inline-block;
    padding: 2px 7px;
    border-radius: 999px;
    font-size: 9.5px;
    font-weight: 700;
    text-transform: uppercase;
  }
  .qcp-status-pass { background: #DCFCE7; color: #166534; }
  .qcp-status-warning { background: #FEF3C7; color: #92400E; }
  .qcp-status-fail { background: #FEE2E2; color: #991B1B; }
  .qcp-status-n_a { background: #F1F5F9; color: #64748B; }
  .qcp-summary-grid {
    display: grid;
    grid-template-columns: repeat(4, 1fr);
    gap: 8px;
    margin: 12px 0;
  }
  .qcp-summary-box {
    border: 1px solid #CBD5E1;
    background: #F8FAFC;
    border-radius: 8px;
    padding: 8px 10px;
    text-align: center;
  }
  .qcp-summary-label {
    font-size: 9px;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.4px;
    color: #64748B;
  }
  .qcp-summary-val { font-size: 14px; font-weight: 800; margin-top: 3px; }
  .qcp-summary-sub { font-size: 9px; color: #475569; margin-top: 2px; }
  .qcp-alert-row { display: flex; flex-wrap: wrap; gap: 8px; margin-bottom: 10px; }
  .qcp-alert-pill {
    padding: 4px 10px;
    border-radius: 6px;
    font-size: 10px;
    font-weight: 700;
  }
  .qcp-alert-danger { background: #FEE2E2; color: #991B1B; border: 1px solid #FCA5A5; }
  .qcp-alert-warn { background: #FEF3C7; color: #92400E; border: 1px solid #FCD34D; }
  .qcp-remarks { display: flex; flex-direction: column; gap: 8px; margin-bottom: 10px; }
  .qcp-remark-box {
    border: 1px solid #CBD5E1;
    background: #F8FAFC;
    border-radius: 6px;
    padding: 7px 10px;
  }
  .qcp-remark-ca {
    border-color: #F59E0B;
    background: #FFFBEB;
  }
  .qcp-remark-title {
    font-size: 9.5px;
    font-weight: 800;
    text-transform: uppercase;
    color: #334155;
    margin-bottom: 2px;
  }
  .qcp-remark-body { font-size: 11px; color: #0F172A; white-space: pre-wrap; }
  .qcp-footer-note {
    font-size: 9.5px;
    color: #475569;
    font-style: italic;
    border-top: 1px dashed #CBD5E1;
    padding-top: 6px;
    margin-top: 8px;
  }
  .qcp-signatures {
    display: flex;
    justify-content: space-between;
    gap: 48px;
    margin-top: 22px;
  }
  .qcp-sig-col { flex: 1; text-align: center; }
  .qcp-sig-space { height: 34px; }
  .qcp-sig-line { border-bottom: 1px solid #334155; margin-bottom: 5px; }
  .qcp-sig-title {
    font-size: 10px;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.4px;
    color: #334155;
  }
  .qcp-sig-meta { font-size: 9.5px; color: #64748B; margin-top: 2px; }
  .qcp-footer {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 8px;
    margin-top: 14px;
    padding-top: 6px;
    border-top: 1px solid #E2E8F0;
    font-size: 9px;
    color: #64748B;
  }
  .qcp-batch-badge {
    display: inline-block;
    padding: 1.5px 8px;
    border-radius: 999px;
    background: #ECFEFF;
    border: 1px solid #A5F3FC;
    color: #164E63;
    font-family: 'Consolas', 'Courier New', monospace;
    font-size: 9px;
    font-weight: 700;
    white-space: nowrap;
  }
`;

export default {
  name: 'QcCertificatePrint',
  props: {
    records: { type: Array, default: () => [] },
    qualityControls: { type: Array, default: () => [] },
    record: { type: Object, default: null },
    sourceType: { type: String, default: '' },
    sourceRecord: { type: Object, default: null },
    sourceLabel: { type: String, default: '' },
    printId: { type: String, default: '' },
    elementId: { type: String, default: '' },
  },
  data() {
    _instanceSeq += 1;
    return {
      instanceUid: _instanceSeq,
      overrideRecords: null,
    };
  },
  computed: {
    main() {
      return useMain();
    },
    companySettings() {
      return useCompanySettings();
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
    resolvedPrintId() {
      return this.printId || this.elementId || `qc-certificate-print-${this.instanceUid}`;
    },
    resolvedRecords() {
      if (Array.isArray(this.overrideRecords) && this.overrideRecords.length > 0) {
        return this.overrideRecords.filter(Boolean);
      }
      if (Array.isArray(this.qualityControls) && this.qualityControls.length > 0) {
        return this.qualityControls.filter(Boolean);
      }
      if (Array.isArray(this.records) && this.records.length > 0) {
        return this.records.filter(Boolean);
      }
      if (this.record) {
        return [this.record];
      }
      return [];
    },
    qualitySettings() {
      return this.qcStore.effectiveSettings || this.qcStore.settings || {};
    },
    logoUrl() {
      if (this.companySettings.logoInvoiceUrl) {
        return this.companySettings.logoInvoiceUrl;
      }
      return new URL('/storage/images/logo_login.png', window.location.origin).href;
    },
    companyName() {
      return this.companySettings.companyName || '';
    },
    companyAddress() {
      return this.companySettings.companyAddress || this.companySettings.companyOrigin || '';
    },
    companyFiscalLine() {
      const parts = [];
      if (this.companySettings.rc) parts.push(`RC: ${this.companySettings.rc}`);
      if (this.companySettings.ice) parts.push(`ICE: ${this.companySettings.ice}`);
      if (this.companySettings.phoneNumber) parts.push(`Tel: ${this.companySettings.phoneNumber}`);
      return parts.join(' · ');
    },
    headerNote() {
      return getLocalizedParamField(this.qualitySettings, 'certificate_header_note', this.lang) || '';
    },
    footerNote() {
      return getLocalizedParamField(this.qualitySettings, 'certificate_footer_note', this.lang) || '';
    },
  },
  methods: {
    getLocalized(obj, field) {
      if (!obj) return '';
      return getLocalizedParamField(obj, field, this.lang) || '';
    },
    formatDate(val) {
      if (!val) return '—';
      const d = new Date(val);
      if (Number.isNaN(d.getTime())) return String(val).substring(0, 10);
      try {
        return new Intl.DateTimeFormat(this.intlLocale, {
          year: 'numeric',
          month: '2-digit',
          day: '2-digit',
        }).format(d);
      } catch (_) {
        return String(val).substring(0, 10);
      }
    },
    formatDateTime(val) {
      const d = val instanceof Date ? val : new Date(val);
      if (Number.isNaN(d.getTime())) return '—';
      try {
        return new Intl.DateTimeFormat(this.intlLocale, {
          year: 'numeric',
          month: '2-digit',
          day: '2-digit',
          hour: '2-digit',
          minute: '2-digit',
        }).format(d);
      } catch (_) {
        return d.toLocaleString();
      }
    },
    formatNumber(val) {
      const n = Number(val);
      if (!Number.isFinite(n)) return String(val);
      try {
        return new Intl.NumberFormat(this.intlLocale, {
          minimumFractionDigits: 0,
          maximumFractionDigits: 2,
        }).format(n);
      } catch (_) {
        return String(n);
      }
    },
    formatScore(val) {
      const n = Number(val);
      if (!Number.isFinite(n)) return '0';
      return Math.round(n * 10) / 10;
    },
    formatTrackingNumber(raw) {
      if (Array.isArray(raw)) {
        return raw.map(v => String(v ?? '').trim()).filter(Boolean).join(', ');
      }
      if (typeof raw === 'string') {
        const trimmed = raw.trim();
        if (!trimmed) return '';
        if (trimmed.startsWith('[')) {
          try {
            const parsed = JSON.parse(trimmed);
            if (Array.isArray(parsed)) {
              return parsed.map(v => String(v ?? '').trim()).filter(Boolean).join(', ');
            }
          } catch (_) {
            // keep raw string
          }
        }
        return trimmed;
      }
      return '';
    },
    resolveSourceBadge(qc) {
      if (this.sourceLabel) return this.sourceLabel;
      const type = qc.source_type || this.sourceType || (qc.production_id ? 'production' : qc.charge_id ? 'charge' : qc.shipping_id ? 'shipping' : 'standalone');
      const id = qc.production_id || qc.charge_id || qc.shipping_id || this.sourceRecord?.id || null;
      const label = this.$t('qc_source_' + type);

      let tracking = '';
      if (type === 'production') {
        const prod = qc.production || (this.sourceType === 'production' ? this.sourceRecord : null);
        tracking = this.formatTrackingNumber(prod?.production_tracking_number)
          || this.formatTrackingNumber(prod?.reception_tracking_number);
      } else if (type === 'charge') {
        const ch = qc.charge || (this.sourceType === 'charge' ? this.sourceRecord : null);
        tracking = this.formatTrackingNumber(ch?.reception_tracking_number);
      } else if (type === 'shipping') {
        const sh = qc.shipping || (this.sourceType === 'shipping' ? this.sourceRecord : null);
        tracking = this.formatTrackingNumber(sh?.shipping_tracking_number);
      }

      if (id && tracking) return `${label} #${id} (${tracking})`;
      if (tracking) return `${label} (${tracking})`;
      return id ? `${label} #${id}` : label;
    },
    gradeColor(g) {
      return (g && GRADE_COLORS[g]) || '#64748B';
    },
    decisionColor(d) {
      return (d && DECISION_COLORS[d]) || '#64748B';
    },
    approvalColor(a) {
      return APPROVAL_COLORS[a || 'pending'] || '#64748B';
    },
    conformityColor(s) {
      return CONFORMITY_COLORS[s || 'pending'] || '#64748B';
    },
    conformityLabel(qc) {
      const st = qc.conformity_status || 'pending';
      return this.$t('qc_conformity_' + st);
    },
    conformityStampStyle(qc) {
      const st = qc.conformity_status || 'pending';
      const palette = {
        pass: { color: '#166534', background: '#DCFCE7', borderColor: '#86EFAC' },
        warning: { color: '#92400E', background: '#FEF3C7', borderColor: '#FCD34D' },
        fail: { color: '#991B1B', background: '#FEE2E2', borderColor: '#FCA5A5' },
        pending: { color: '#475569', background: '#F1F5F9', borderColor: '#CBD5E1' },
      };
      return palette[st] || palette.pending;
    },
    formatThreshold(snapshot, param) {
      const src = snapshot && typeof snapshot === 'object' ? { ...(param || {}), ...snapshot } : (param || {});
      const type = src.input_type || src.parameter_type || '';
      const unit = src.unit ? ` ${src.unit}` : '';
      if (type === 'numeric_range') {
        const hasMin = src.min_value !== null && src.min_value !== undefined && src.min_value !== '';
        const hasMax = src.max_value !== null && src.max_value !== undefined && src.max_value !== '';
        if (hasMin && hasMax) return `${src.min_value} .. ${src.max_value}${unit}`;
        if (hasMin) return `≥ ${src.min_value}${unit}`;
        if (hasMax) return `≤ ${src.max_value}${unit}`;
        return '—';
      }
      if (type === 'eu_grade') {
        return `${this.$t('qc_grade_extra')} / ${this.$t('qc_grade_a')}`;
      }
      if (type === 'boolean') {
        return src.expected_boolean === false ? this.$t('qc_fail') : this.$t('qc_pass');
      }
      if (type === 'score_scale') {
        const sMin = src.scale_min ?? 1;
        const sMax = src.scale_max ?? 5;
        return `${sMin} – ${sMax}`;
      }
      return '—';
    },
    formatObserved(item, param) {
      const type = item.parameter_type || param?.input_type || '';
      const unit = item.unit || param?.unit || '';
      if (type === 'eu_grade' && item.value) {
        const gKey = 'qc_grade_' + String(item.value).toLowerCase();
        return this.$te(gKey) ? this.$t(gKey) : item.value;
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
        const raw = item.numeric_value !== null && item.numeric_value !== undefined && item.numeric_value !== ''
          ? item.numeric_value
          : item.value;
        if (raw === null || raw === undefined || raw === '') return '—';
        return unit ? `${raw} ${unit}` : String(raw);
      }
      if (type === 'score_scale') {
        const raw = item.numeric_value ?? item.value;
        if (raw === null || raw === undefined || raw === '') return '—';
        const sMax = param?.scale_max ?? item.threshold_snapshot?.scale_max ?? 5;
        return `${raw} / ${sMax}`;
      }
      if (type === 'select' && item.value && Array.isArray(param?.options)) {
        const opt = param.options.find(o => String(o.value) === String(item.value));
        if (opt) {
          return getLocalizedParamField(opt, 'label', this.lang) || opt.value;
        }
      }
      if (item.value !== null && item.value !== undefined && item.value !== '') {
        return unit ? `${item.value} ${unit}` : String(item.value);
      }
      return '—';
    },
    getPrintableRows(qc) {
      const paramsById = this.qcStore.parametersById || {};
      const items = Array.isArray(qc?.items) ? qc.items : [];

      if (items.length > 0) {
        return [...items]
          .filter(it => {
            const p = it.parameter || paramsById[it.quality_parameter_id];
            return !p || p.show_on_certificate !== false;
          })
          .sort((a, b) => Number(a.display_order || 0) - Number(b.display_order || 0))
          .map((it, idx) => {
            const param = it.parameter || paramsById[it.quality_parameter_id] || null;
            const status = it.status || (it.result === 'pass' ? 'pass' : it.result === 'fail' ? 'fail' : 'n_a');
            const category = param?.category || it.threshold_snapshot?.category || 'custom';
            const catKey = 'qc_cat_' + category;
            const statusKeyMap = {
              pass: 'qc_pass',
              warning: 'qc_conformity_warning',
              fail: 'qc_fail',
              n_a: 'qc_n_a',
            };
            return {
              key: it.id || it.parameter_code || idx,
              label: (param ? getLocalizedParamField(param, 'name', this.lang) : '') || it.check_name || it.parameter_code || '—',
              categoryLabel: this.$te(catKey) ? this.$t(catKey) : category,
              observedDisplay: this.formatObserved(it, param),
              targetDisplay: this.formatThreshold(it.threshold_snapshot, param),
              status,
              statusLabel: this.$t(statusKeyMap[status] || 'qc_n_a'),
              isCritical: Boolean(it.is_critical_breach || param?.is_critical),
              notes: it.notes || '',
            };
          });
      }

      // Fallback for legacy EU 103/76 records without normalized items[]
      const rows = [];
      if (qc?.temperature != null && qc.temperature !== '') {
        rows.push({
          key: 'legacy_temp',
          label: this.$t('qc_temperature'),
          categoryLabel: this.$t('qc_cat_thermal'),
          observedDisplay: `${qc.temperature} °C`,
          targetDisplay: '—',
          status: 'pass',
          statusLabel: this.$t('qc_pass'),
          isCritical: false,
          notes: '',
        });
      }
      LEGACY_EU_KEYS.forEach(k => {
        if (qc && qc[k]) {
          const val = String(qc[k]).toLowerCase();
          const st = val === 'non_admis' ? 'fail' : val === 'b' ? 'warning' : 'pass';
          const statusKeyMap = { pass: 'qc_pass', warning: 'qc_conformity_warning', fail: 'qc_fail' };
          rows.push({
            key: k,
            label: this.$t('qc_' + k),
            categoryLabel: this.$t('qc_cat_organoleptic'),
            observedDisplay: this.$t('qc_grade_' + val),
            targetDisplay: `${this.$t('qc_grade_extra')} / ${this.$t('qc_grade_a')}`,
            status: st,
            statusLabel: this.$t(statusKeyMap[st]),
            isCritical: val === 'non_admis',
            notes: '',
          });
        }
      });
      return rows;
    },
    escapeHtml(str) {
      return String(str ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;');
    },
    async ensurePrintDependenciesHydrated() {
      const hydrations = [];
      const hasCompanySettings =
        this.companySettings?.settings &&
        Object.keys(this.companySettings.settings).length > 0;
      if (!hasCompanySettings && typeof this.companySettings?.fetchSettings === 'function') {
        hydrations.push(this.companySettings.fetchSettings().catch(() => {}));
      }
      if (typeof this.qcStore?.fetchSettings === 'function') {
        hydrations.push(this.qcStore.fetchSettings().catch(() => {}));
      }
      if (typeof this.qcStore?.fetchParameters === 'function') {
        hydrations.push(this.qcStore.fetchParameters().catch(() => {}));
      }
      if (hydrations.length > 0) {
        await Promise.all(hydrations);
      }
    },
    async printAll() {
      return this.print(null);
    },
    async print(recordsOverride = null) {
      if (recordsOverride !== null && recordsOverride !== undefined) {
        const normalized = Array.isArray(recordsOverride)
          ? recordsOverride.filter(Boolean)
          : [recordsOverride];
        if (normalized.length === 0) return;
        this.overrideRecords = normalized;
      } else {
        this.overrideRecords = null;
      }

      if (this.resolvedRecords.length === 0) return;

      await this.ensurePrintDependenciesHydrated();
      await this.$nextTick();

      const el = this.$refs.printContainer;
      if (!el || this.resolvedRecords.length === 0) return;

      const baseTitle = this.$t('qc_certificate_title');
      const docTitle = this.resolvedRecords.length > 1
        ? `${baseTitle} (${this.resolvedRecords.length})`
        : (this.resolvedRecords[0]?.reference_code ? `${baseTitle} - ${this.resolvedRecords[0].reference_code}` : baseTitle);

      const htmlDoc = `<!DOCTYPE html>
<html lang="${this.escapeHtml(this.lang)}">
<head>
  <meta charset="utf-8" />
  <title>${this.escapeHtml(docTitle)}</title>
  <style>${PRINT_STYLES}</style>
</head>
<body>${el.innerHTML}</body>
</html>`;

      const currentOverride = this.overrideRecords;

      try {
        const iframe = document.createElement('iframe');
        iframe.style.position = 'fixed';
        iframe.style.right = '0';
        iframe.style.bottom = '0';
        iframe.style.width = '0';
        iframe.style.height = '0';
        iframe.style.border = '0';
        iframe.style.visibility = 'hidden';
        document.body.appendChild(iframe);

        const doc = iframe.contentWindow?.document;
        if (!doc) {
          if (iframe.parentNode) iframe.parentNode.removeChild(iframe);
          if (this.overrideRecords === currentOverride) this.overrideRecords = null;
          window.print();
          return;
        }
        doc.open();
        doc.write(htmlDoc);
        doc.close();

        let cleaned = false;
        let fallbackTimer = null;

        const cleanup = () => {
          if (cleaned) return;
          cleaned = true;
          if (fallbackTimer) {
            clearTimeout(fallbackTimer);
            fallbackTimer = null;
          }
          try {
            if (iframe.contentWindow) {
              iframe.contentWindow.onafterprint = null;
            }
          } catch (_) {
            // ignore teardown errors
          }
          if (iframe.parentNode) {
            iframe.parentNode.removeChild(iframe);
          }
          if (this.overrideRecords === currentOverride) {
            this.overrideRecords = null;
          }
        };

        await new Promise((resolve) => {
          const triggerPrint = () => {
            try {
              const win = iframe.contentWindow;
              if (!win) {
                cleanup();
                window.print();
                resolve();
                return;
              }
              win.onafterprint = cleanup;
              win.focus();
              win.print();
            } catch (_) {
              window.print();
            } finally {
              if (!cleaned) {
                fallbackTimer = setTimeout(cleanup, 5000);
              }
              resolve();
            }
          };

          const imgs = doc.querySelectorAll('img');
          if (imgs.length === 0) {
            setTimeout(triggerPrint, 120);
          } else {
            let pending = imgs.length;
            let fired = false;
            const done = () => {
              pending -= 1;
              if (pending <= 0 && !fired) {
                fired = true;
                setTimeout(triggerPrint, 80);
              }
            };
            imgs.forEach(img => {
              if (img.complete) {
                done();
              } else {
                img.addEventListener('load', done, { once: true });
                img.addEventListener('error', done, { once: true });
              }
            });
            setTimeout(() => {
              if (!fired) {
                fired = true;
                triggerPrint();
              }
            }, 1500);
          }
        });
      } catch (e) {
        console.error('[QcCertificatePrint] Print failed:', e);
        if (this.overrideRecords === currentOverride) {
          this.overrideRecords = null;
        }
      }
    },
  },
};
</script>

<style>
@media print {
  .qcp-root { display: block !important; }
}
</style>
