<template>
  <div
    class="po-a4-sheet"
    :class="{ 'po-page-break': pageBreak }"
  >
    <!-- Subtle Watermark Logo -->
    <img
      v-if="showBgImage && watermarkLogoUrl"
      :src="watermarkLogoUrl"
      alt=""
      class="po-watermark"
    />

    <div class="po-sheet-inner">
      <!-- TOP ACCENT BAR -->
      <div class="po-top-bar"></div>

      <!-- 1. COMPANY LEGAL HEADER + ORDER HEADER -->
      <header class="po-header">
        <div class="po-company-block">
          <div class="po-logo-wrap" v-if="companyLogoUrl">
            <img :src="companyLogoUrl" alt="Company Logo" class="po-logo-img" />
          </div>
          <div class="po-company-meta">
            <div class="po-company-name">
              {{ companySettings.company_name || order.payer_company_name || $t('company_name') }}
            </div>
            <div v-if="companySettings.company_address" class="po-company-line">
              {{ companySettings.company_address }}
              <span v-if="companyCity"> &bull; {{ companyCity }}</span>
            </div>
            <div class="po-company-legal-tags">
              <span v-if="companySettings.capital">{{ $t('capital') }}: {{ companySettings.capital }} MAD</span>
              <span v-if="companySettings.rc">RC: {{ companySettings.rc }}</span>
              <span v-if="companySettings.ice">ICE: {{ companySettings.ice }}</span>
              <span v-if="companySettings.tva_number">IF: {{ companySettings.tva_number }}</span>
              <span v-if="companySettings.cnss">CNSS: {{ companySettings.cnss }}</span>
            </div>
            <div class="po-company-contact" v-if="companySettings.phone_number || companySettings.email">
              <span v-if="companySettings.phone_number">{{ $t('phone_number') }}: {{ companySettings.phone_number }}</span>
              <span v-if="companySettings.phone_number && companySettings.email"> &bull; </span>
              <span v-if="companySettings.email">{{ companySettings.email }}</span>
            </div>
          </div>
        </div>

        <div class="po-doc-badge-col">
          <div class="po-ref-box">
            <div class="po-ref-caption">{{ $t('order_number') }}</div>
            <div class="po-ref-number fnm-currency-num">{{ order.order_number || ('#' + order.id) }}</div>
            <div class="po-status-stamp" :class="'po-status--' + (order.status || 'issued')">
              {{ $t(order.status || 'issued') }}
            </div>
          </div>
          <div v-if="showQrCode" class="po-qr-box" v-html="qrSvgHtml"></div>
        </div>
      </header>

      <!-- 2. DOCUMENT TITLE BANNER -->
      <div class="po-title-banner">
        <div class="po-title-main">{{ $t('payment_order_document_title') }}</div>
        <div class="po-title-sub">{{ $t('payment_order_document_subtitle') }}</div>
      </div>

      <!-- 3. METADATA STRIP (Issue Date, Execution Date, City, Method, Currency, Charge Bearer) -->
      <div class="po-meta-strip">
        <div class="po-meta-cell">
          <span class="po-meta-lbl">{{ $t('city') }}</span>
          <strong class="po-meta-val">{{ order.city || companyCity || '-' }}</strong>
        </div>
        <div class="po-meta-cell">
          <span class="po-meta-lbl">{{ $t('issue_date') }}</span>
          <strong class="po-meta-val fnm-currency-num">{{ formatDate(order.date) }}</strong>
        </div>
        <div class="po-meta-cell">
          <span class="po-meta-lbl">{{ $t('execution_date') }}</span>
          <strong class="po-meta-val fnm-currency-num">{{ order.execution_date ? formatDate(order.execution_date) : formatDate(order.date) }}</strong>
        </div>
        <div class="po-meta-cell">
          <span class="po-meta-lbl">{{ $t('payment_method') }}</span>
          <strong class="po-meta-val">{{ paymentMethodLabel(order.payment_method) }}</strong>
        </div>
        <div class="po-meta-cell">
          <span class="po-meta-lbl">{{ $t('currency') }}</span>
          <strong class="po-meta-val fnm-currency-num">{{ order.currency || 'MAD' }}</strong>
        </div>
        <div class="po-meta-cell">
          <span class="po-meta-lbl">{{ $t('charge_bearer') }}</span>
          <strong class="po-meta-val fnm-currency-num">{{ order.charge_bearer || 'SHA' }}</strong>
        </div>
      </div>

      <!-- 4. SIDE-BY-SIDE PAYER (DÉBIT) & BENEFICIARY (CRÉDIT) CARDS -->
      <div v-if="showBankDetails" class="po-parties-grid">
        <!-- Payer / Donneur d'Ordre (Débit) -->
        <div class="po-party-card po-party-debit">
          <div class="po-party-hdr">
            <span class="po-party-pill po-pill-debit">{{ $t('debit_account') }}</span>
            <span class="po-party-role">{{ $t('payer_donneur_ordre') }}</span>
          </div>
          <div class="po-party-name">{{ order.payer_company_name || companySettings.company_name || '-' }}</div>
          <div class="po-bank-rows">
            <div class="po-bank-row">
              <span class="po-bank-key">{{ $t('bank_name') }}:</span>
              <span class="po-bank-val">{{ order.payer_bank_name || companySettings.bank_name || '-' }}</span>
            </div>
            <div class="po-bank-row">
              <span class="po-bank-key">{{ $t('bank_agency') }}:</span>
              <span class="po-bank-val">{{ order.payer_bank_agency || companySettings.bank_agency || '-' }}</span>
            </div>
            <div class="po-rib-highlight">
              <span class="po-rib-tag">RIB</span>
              <span class="po-rib-digits fnm-currency-num">{{ formatRib(order.payer_rib || companySettings.bank_account_number) }}</span>
            </div>
            <div class="po-bank-row-pair">
              <div class="po-bank-row">
                <span class="po-bank-key">{{ $t('iban') }}:</span>
                <span class="po-bank-val fnm-currency-num">{{ order.payer_iban || companySettings.iban || '-' }}</span>
              </div>
              <div class="po-bank-row">
                <span class="po-bank-key">SWIFT/BIC:</span>
                <span class="po-bank-val fnm-currency-num">{{ order.payer_swift || companySettings.swift_code || '-' }}</span>
              </div>
            </div>
          </div>
        </div>

        <!-- Beneficiary / Fournisseur (Crédit) -->
        <div class="po-party-card po-party-credit">
          <div class="po-party-hdr">
            <span class="po-party-pill po-pill-credit">{{ $t('credit_account') }}</span>
            <span class="po-party-role">{{ $t('beneficiary_supplier') }}</span>
          </div>
          <div class="po-party-name">{{ order.beneficiary_name || order.supplier?.name || '-' }}</div>
          <div class="po-beneficiary-sub" v-if="order.beneficiary_ice || order.beneficiary_address">
            <span v-if="order.beneficiary_ice"><strong>ICE:</strong> {{ order.beneficiary_ice }}</span>
            <span v-if="order.beneficiary_ice && order.beneficiary_address"> &bull; </span>
            <span v-if="order.beneficiary_address">{{ order.beneficiary_address }}</span>
          </div>
          <div class="po-bank-rows">
            <div class="po-bank-row">
              <span class="po-bank-key">{{ $t('bank_name') }}:</span>
              <span class="po-bank-val">{{ order.beneficiary_bank_name || order.supplier?.bank_name || '-' }}</span>
            </div>
            <div class="po-bank-row">
              <span class="po-bank-key">{{ $t('bank_agency') }}:</span>
              <span class="po-bank-val">{{ order.beneficiary_bank_agency || order.supplier?.bank_agency || '-' }}</span>
            </div>
            <div class="po-rib-highlight po-rib-credit">
              <span class="po-rib-tag po-rib-tag-credit">RIB</span>
              <span class="po-rib-digits fnm-currency-num">{{ formatRib(order.beneficiary_rib || order.supplier?.rib) }}</span>
            </div>
            <div class="po-bank-row-pair">
              <div class="po-bank-row">
                <span class="po-bank-key">{{ $t('iban') }}:</span>
                <span class="po-bank-val fnm-currency-num">{{ order.beneficiary_iban || order.supplier?.iban || '-' }}</span>
              </div>
              <div class="po-bank-row">
                <span class="po-bank-key">SWIFT/BIC:</span>
                <span class="po-bank-val fnm-currency-num">{{ order.beneficiary_swift || order.supplier?.swift_code || '-' }}</span>
              </div>
            </div>
          </div>
        </div>
      </div>

      <!-- 5. INVOICES SETTLED TABLE -->
      <div v-if="showInvoicesTable" class="po-invoices-section">
        <div class="po-section-title">
          <span>{{ $t('settled_invoices_breakdown') }}</span>
          <span class="po-section-count fnm-currency-num">{{ invoiceRows.length }} {{ $t('invoices') }}</span>
        </div>
        <table class="po-table">
          <thead>
            <tr>
              <th class="text-center" style="width: 34px;">#</th>
              <th class="text-left">{{ $t('invoice_n°') }}</th>
              <th class="text-center">{{ $t('invoice_date') }}</th>
              <th class="text-center">{{ $t('due_date') }}</th>
              <th class="text-right">{{ $t('invoice_ttc') }}</th>
              <th class="text-right">{{ $t('amount_ordered') }}</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="(inv, idx) in invoiceRows" :key="inv.id || inv.supplier_invoice_id || idx">
              <td class="text-center fnm-currency-num">{{ idx + 1 }}</td>
              <td class="text-left font-weight-bold fnm-currency-num">{{ inv.invoice_reference || ('#' + inv.supplier_invoice_id) }}</td>
              <td class="text-center fnm-currency-num">{{ inv.invoice_date ? formatDate(inv.invoice_date) : '-' }}</td>
              <td class="text-center fnm-currency-num">{{ inv.invoice_due_date ? formatDate(inv.invoice_due_date) : '-' }}</td>
              <td class="text-right fnm-currency-num">{{ main.formatDisplayNumber(inv.invoice_total_ttc || 0) }} {{ order.currency || 'MAD' }}</td>
              <td class="text-right font-weight-bold fnm-currency-num">{{ main.formatDisplayNumber(inv.allocated_amount || 0) }} {{ order.currency || 'MAD' }}</td>
            </tr>
            <tr v-if="!invoiceRows.length">
              <td colspan="6" class="text-center po-empty-row">
                {{ order.motif || $t('direct_payment_order_no_invoices') }}
              </td>
            </tr>
          </tbody>
        </table>
      </div>

      <!-- 6. NUMERIC TOTAL BOX + AMOUNT IN WORDS -->
      <div class="po-amount-summary-grid">
        <div class="po-words-box">
          <div class="po-words-label">{{ $t('arrete_a_la_somme_de') }} :</div>
          <div class="po-words-text">{{ resolvedAmountInWords }}</div>
        </div>
        <div class="po-total-box">
          <div class="po-total-label">{{ $t('net_amount_to_transfer') }}</div>
          <div class="po-total-value fnm-currency-num">
            {{ main.formatDisplayNumber(order.total_amount || 0) }}
            <span class="po-total-currency">{{ order.currency || 'MAD' }}</span>
          </div>
        </div>
      </div>

      <!-- 7. MOTIF & NOTES -->
      <div class="po-motif-box">
        <div class="po-motif-row">
          <span class="po-motif-key">{{ $t('motif') }} :</span>
          <span class="po-motif-val">{{ order.motif || '-' }}</span>
        </div>
        <div v-if="order.notes" class="po-notes-row">
          <span class="po-motif-key">{{ $t('notes') }} :</span>
          <span class="po-notes-val">{{ order.notes }}</span>
        </div>
      </div>

      <!-- 8. DUAL SIGNATURE BOXES -->
      <div class="po-signatures-grid">
        <div class="po-sign-box">
          <div class="po-sign-title">{{ $t('signature_cachet_donneur_ordre') }}</div>
          <div class="po-sign-sub">
            {{ order.approved_by || companySettings.director_name || $t('director') }}
          </div>
          <div class="po-sign-space"></div>
          <div class="po-sign-line"></div>
          <div class="po-sign-caption">{{ $t('date_signature_stamp') }}</div>
        </div>

        <div class="po-sign-box">
          <div class="po-sign-title">{{ $t('visa_tresorerie_banque') }}</div>
          <div class="po-sign-sub">{{ order.payer_bank_name || companySettings.bank_name || $t('bank_visa') }}</div>
          <div class="po-sign-space"></div>
          <div class="po-sign-line"></div>
          <div class="po-sign-caption">{{ $t('bank_reception_visa') }}</div>
        </div>
      </div>

      <!-- 9. LEGAL FOOTER -->
      <footer class="po-legal-footer">
        <div class="po-footer-company">
          <strong>{{ companySettings.company_name || order.payer_company_name || '' }}</strong>
          <span v-if="companySettings.company_address"> &mdash; {{ companySettings.company_address }}</span>
        </div>
        <div class="po-footer-ids">
          <span v-if="companySettings.capital">{{ $t('capital') }}: {{ companySettings.capital }} MAD</span>
          <span v-if="companySettings.rc"> &bull; RC: {{ companySettings.rc }}</span>
          <span v-if="companySettings.ice"> &bull; ICE: {{ companySettings.ice }}</span>
          <span v-if="companySettings.tva_number"> &bull; IF: {{ companySettings.tva_number }}</span>
          <span v-if="companySettings.cnss"> &bull; CNSS: {{ companySettings.cnss }}</span>
        </div>
      </footer>
    </div>
  </div>
</template>

<script>
import { QRCodeSVG } from '@cheprasov/qrcode';
import { useMain } from '@/stores/Main';
import { useCompanySettings } from '@/stores/CompanySettings';
import numberToFrenchWords from '@/utils/numberToFrenchWords';

export default {
  name: 'DisplayPaymentOrder',
  props: {
    order: { type: Object, required: true },
    pageBreak: { type: Boolean, default: false },
    showQrCode: { type: Boolean, default: true },
    showBgImage: { type: Boolean, default: true },
    showBankDetails: { type: Boolean, default: true },
    showInvoicesTable: { type: Boolean, default: true },
  },
  computed: {
    main() { return useMain(); },
    csStore() { return useCompanySettings(); },
    companySettings() { return this.csStore.settings || {}; },
    companyCity() {
      return this.csStore.companyCity || this.companySettings.company_city || this.companySettings.company_origin || '';
    },
    companyLogoUrl() {
      const cs = this.companySettings;
      if (cs.logo_invoice_url) return cs.logo_invoice_url;
      if (cs.invoice_header_image_url) return cs.invoice_header_image_url;
      if (cs.logo_invoice_path) return `/storage/${cs.logo_invoice_path}`;
      if (cs.invoice_header_image_path) return `/storage/${cs.invoice_header_image_path}`;
      return '/storage/images/invoice_title.png';
    },
    watermarkLogoUrl() {
      const cs = this.companySettings;
      if (cs.logo_invoice_body_url) return cs.logo_invoice_body_url;
      if (cs.logo_invoice_url) return cs.logo_invoice_url;
      if (cs.logo_invoice_body_path) return `/storage/${cs.logo_invoice_body_path}`;
      if (cs.logo_invoice_path) return `/storage/${cs.logo_invoice_path}`;
      return '';
    },
    invoiceRows() {
      const raw = (this.order?.invoice_items && this.order.invoice_items.length)
        ? this.order.invoice_items
        : (this.order?.invoices || []);
      return raw.map(item => {
        const p = item.pivot || item;
        const inv = item.supplier_invoice || item;
        const ref = p.invoice_reference
          || (Array.isArray(inv.tracking_numbers) ? inv.tracking_numbers.join(', ') : inv.tracking_numbers)
          || `#${p.supplier_invoice_id || inv.id || ''}`;
        return {
          ...item,
          invoice_reference: ref,
          invoice_date: p.invoice_date || inv.date || '',
          invoice_due_date: p.invoice_due_date || inv.effective_due_date || inv.due_date || '',
          invoice_total_ttc: Number(p.invoice_total_ttc ?? inv.total_ttc ?? inv.total_price ?? 0),
          allocated_amount: Number(p.allocated_amount ?? 0),
        };
      });
    },
    resolvedAmountInWords() {
      if (this.order?.amount_in_words) return this.order.amount_in_words;
      return numberToFrenchWords(Number(this.order?.total_amount || 0), this.order?.currency || 'MAD');
    },
    qrSvgHtml() {
      const payload = JSON.stringify({
        op: this.order?.order_number || this.order?.id,
        date: (this.order?.date || '').slice(0, 10),
        amt: Number(this.order?.total_amount || 0).toFixed(2),
        cur: this.order?.currency || 'MAD',
        ben: this.order?.beneficiary_name || '',
        rib: this.order?.beneficiary_rib || '',
      });
      const svg = new QRCodeSVG(payload, {
        level: 'M',
        padding: 1,
        fgColor: '#E65100',
      });
      return svg.toString();
    },
  },
  mounted() {
    if (!this.companySettings.company_name && !this.companySettings.logo_invoice_url) {
      this.csStore.fetchSettings();
    }
  },
  methods: {
    formatDate(val) {
      if (!val) return '-';
      return this.main.formateDate(val);
    },
    formatRib(rib) {
      const clean = String(rib || '').replace(/\s+/g, '');
      if (!clean) return '-';
      if (clean.length === 24) {
        return `${clean.slice(0, 3)} ${clean.slice(3, 6)} ${clean.slice(6, 22)} ${clean.slice(22, 24)}`;
      }
      return clean.replace(/(.{4})/g, '$1 ').trim();
    },
    paymentMethodLabel(method) {
      const map = {
        virement_bancaire: this.$t('method_virement_bancaire'),
        virement_instantane: this.$t('method_virement_instantane'),
        cheque: this.$t('method_cheque'),
        effet_commerce: this.$t('method_effet_commerce'),
        mis_a_disposition: this.$t('method_mis_a_disposition'),
      };
      return map[method] || method || this.$t('method_virement_bancaire');
    },
  },
};
</script>

<style scoped>
.po-a4-sheet {
  width: var(--invoice-width, 21cm);
  min-height: var(--invoice-height, 29.7cm);
  background: #ffffff;
  color: #0f172a;
  position: relative;
  box-sizing: border-box;
  margin: 0 auto 18px auto;
  box-shadow: 0 8px 32px rgba(15, 23, 42, 0.12);
  border-radius: 4px;
  overflow: hidden;
  font-family: 'Inter', 'Segoe UI', Arial, sans-serif;
  -webkit-print-color-adjust: exact !important;
  print-color-adjust: exact !important;
}

.po-page-break {
  page-break-before: always;
  break-before: page;
}

.po-watermark {
  position: absolute;
  top: 52%;
  left: 50%;
  transform: translate(-50%, -50%);
  width: 56%;
  max-height: 56%;
  object-fit: contain;
  opacity: 0.055;
  pointer-events: none;
  z-index: 0;
}

.po-sheet-inner {
  position: relative;
  z-index: 1;
  min-height: var(--invoice-height, 29.7cm);
  padding: 0 14mm 10mm 14mm;
  display: flex;
  flex-direction: column;
  justify-content: space-between;
  box-sizing: border-box;
}

.po-top-bar {
  height: 7px;
  margin: 0 -14mm 12px -14mm;
  background: linear-gradient(90deg, #E65100 0%, #F57C00 55%, #FFB74D 100%);
}

/* Header */
.po-header {
  display: flex;
  justify-content: space-between;
  align-items: flex-start;
  gap: 14px;
  padding-bottom: 10px;
  border-bottom: 1.5px solid #e2e8f0;
}
.po-company-block {
  display: flex;
  align-items: flex-start;
  gap: 12px;
  flex: 1 1 auto;
  min-width: 0;
}
.po-logo-wrap {
  width: 78px;
  height: 62px;
  display: flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
  border: 1px solid #e2e8f0;
  border-radius: 6px;
  padding: 4px;
  background: #ffffff;
}
.po-logo-img {
  max-width: 100%;
  max-height: 100%;
  object-fit: contain;
}
.po-company-meta {
  min-width: 0;
}
.po-company-name {
  font-size: 16px;
  font-weight: 800;
  color: #E65100;
  letter-spacing: -0.2px;
  line-height: 1.2;
}
.po-company-line {
  font-size: 10.5px;
  color: #334155;
  margin-top: 2px;
}
.po-company-legal-tags {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  font-size: 9.5px;
  font-weight: 600;
  color: #475569;
  margin-top: 3px;
}
.po-company-contact {
  font-size: 9.5px;
  color: #64748b;
  margin-top: 2px;
}

.po-doc-badge-col {
  display: flex;
  align-items: flex-start;
  gap: 10px;
  flex-shrink: 0;
}
.po-ref-box {
  border: 1.5px solid #E65100;
  border-radius: 8px;
  padding: 6px 12px;
  text-align: right;
  background: #fff7ed;
}
.po-ref-caption {
  font-size: 9px;
  text-transform: uppercase;
  font-weight: 700;
  color: #9a3412;
  letter-spacing: 0.5px;
}
.po-ref-number {
  font-size: 15px;
  font-weight: 800;
  color: #E65100;
  margin: 2px 0;
}
.po-status-stamp {
  display: inline-block;
  font-size: 9px;
  font-weight: 800;
  text-transform: uppercase;
  letter-spacing: 0.6px;
  padding: 2px 7px;
  border-radius: 4px;
}
.po-status--draft { background: #e2e8f0; color: #334155; }
.po-status--issued { background: #ffedd5; color: #c2410c; border: 1px solid #fb923c; }
.po-status--sent_to_bank { background: #dbeafe; color: #1d4ed8; border: 1px solid #60a5fa; }
.po-status--executed { background: #dcfce7; color: #166534; border: 1px solid #4ade80; }
.po-status--cancelled { background: #fee2e2; color: #991b1b; border: 1px solid #f87171; }

.po-qr-box {
  width: 62px;
  height: 62px;
  padding: 3px;
  border: 1px solid #cbd5e1;
  border-radius: 6px;
  background: #ffffff;
  display: flex;
  align-items: center;
  justify-content: center;
}
.po-qr-box :deep(svg) {
  width: 100% !important;
  height: 100% !important;
  display: block;
}

/* Title Banner */
.po-title-banner {
  margin: 10px 0 8px 0;
  padding: 8px 14px;
  border-left: 5px solid #E65100;
  background: linear-gradient(90deg, #fff7ed 0%, #f8fafc 100%);
  border-radius: 6px;
  display: flex;
  align-items: baseline;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 8px;
}
.po-title-main {
  font-size: 15px;
  font-weight: 900;
  letter-spacing: 0.6px;
  color: #0f172a;
  text-transform: uppercase;
}
.po-title-sub {
  font-size: 10px;
  font-weight: 700;
  color: #E65100;
  text-transform: uppercase;
  letter-spacing: 0.4px;
}

/* Metadata Strip */
.po-meta-strip {
  display: grid;
  grid-template-columns: repeat(6, minmax(0, 1fr));
  gap: 6px;
  margin-bottom: 10px;
}
.po-meta-cell {
  border: 1px solid #e2e8f0;
  border-radius: 6px;
  padding: 5px 8px;
  background: #f8fafc;
  display: flex;
  flex-direction: column;
}
.po-meta-lbl {
  font-size: 8.5px;
  text-transform: uppercase;
  font-weight: 700;
  color: #64748b;
  letter-spacing: 0.4px;
}
.po-meta-val {
  font-size: 10.5px;
  font-weight: 700;
  color: #0f172a;
  margin-top: 2px;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

/* Parties Cards */
.po-parties-grid {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 10px;
  margin-bottom: 10px;
}
.po-party-card {
  border: 1px solid #cbd5e1;
  border-radius: 8px;
  padding: 8px 10px;
  background: #ffffff;
}
.po-party-debit {
  border-top: 3px solid #334155;
}
.po-party-credit {
  border-top: 3px solid #E65100;
}
.po-party-hdr {
  display: flex;
  align-items: center;
  gap: 6px;
  margin-bottom: 5px;
}
.po-party-pill {
  font-size: 8.5px;
  font-weight: 800;
  text-transform: uppercase;
  padding: 1px 6px;
  border-radius: 4px;
}
.po-pill-debit {
  background: #e2e8f0;
  color: #1e293b;
}
.po-pill-credit {
  background: #ffedd5;
  color: #c2410c;
}
.po-party-role {
  font-size: 9.5px;
  font-weight: 700;
  text-transform: uppercase;
  color: #64748b;
  letter-spacing: 0.4px;
}
.po-party-name {
  font-size: 12.5px;
  font-weight: 800;
  color: #0f172a;
  margin-bottom: 2px;
}
.po-beneficiary-sub {
  font-size: 9.5px;
  color: #475569;
  margin-bottom: 4px;
}
.po-bank-rows {
  display: flex;
  flex-direction: column;
  gap: 3px;
  margin-top: 4px;
}
.po-bank-row {
  display: flex;
  align-items: baseline;
  gap: 5px;
  font-size: 10px;
}
.po-bank-row-pair {
  display: grid;
  grid-template-columns: 1.3fr 1fr;
  gap: 6px;
}
.po-bank-key {
  font-weight: 600;
  color: #64748b;
  white-space: nowrap;
}
.po-bank-val {
  font-weight: 700;
  color: #1e293b;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.po-rib-highlight {
  display: flex;
  align-items: center;
  gap: 6px;
  background: #f1f5f9;
  border: 1px solid #cbd5e1;
  border-radius: 5px;
  padding: 4px 7px;
  margin: 2px 0;
}
.po-rib-credit {
  background: #fff7ed;
  border-color: #fdba74;
}
.po-rib-tag {
  font-size: 8.5px;
  font-weight: 900;
  padding: 1px 5px;
  border-radius: 3px;
  background: #334155;
  color: #ffffff;
}
.po-rib-tag-credit {
  background: #E65100;
}
.po-rib-digits {
  font-size: 11px;
  font-weight: 800;
  color: #0f172a;
  letter-spacing: 0.4px;
}

/* Invoices Settled Table */
.po-invoices-section {
  margin-bottom: 10px;
  flex: 1 1 auto;
}
.po-section-title {
  display: flex;
  align-items: center;
  justify-content: space-between;
  font-size: 10.5px;
  font-weight: 800;
  text-transform: uppercase;
  color: #E65100;
  letter-spacing: 0.4px;
  margin-bottom: 4px;
}
.po-section-count {
  font-size: 9.5px;
  color: #475569;
}
.po-table {
  width: 100%;
  border-collapse: collapse;
  font-size: 10.5px;
  border: 1px solid #cbd5e1;
}
.po-table thead th {
  background: #E65100;
  color: #ffffff;
  font-weight: 700;
  font-size: 9.5px;
  text-transform: uppercase;
  letter-spacing: 0.3px;
  padding: 6px 8px;
  border-right: 1px solid rgba(255, 255, 255, 0.2);
}
.po-table thead th:last-child {
  border-right: none;
}
.po-table tbody td {
  padding: 6px 8px;
  border-bottom: 1px solid #e2e8f0;
  color: #1e293b;
}
.po-table tbody tr:nth-child(even) {
  background: #f8fafc;
}
.po-empty-row {
  padding: 12px !important;
  color: #64748b !important;
  font-style: italic;
}

/* Amount Summary */
.po-amount-summary-grid {
  display: flex;
  gap: 10px;
  align-items: stretch;
  margin-bottom: 10px;
}
.po-words-box {
  flex: 1 1 auto;
  border: 1.5px dashed #E65100;
  background: #fff7ed;
  border-radius: 8px;
  padding: 7px 12px;
  display: flex;
  flex-direction: column;
  justify-content: center;
}
.po-words-label {
  font-size: 9.5px;
  font-weight: 700;
  text-transform: uppercase;
  color: #9a3412;
  margin-bottom: 2px;
}
.po-words-text {
  font-size: 12px;
  font-weight: 800;
  color: #0f172a;
}
.po-total-box {
  min-width: 215px;
  background: #E65100;
  color: #ffffff;
  border-radius: 8px;
  padding: 8px 14px;
  display: flex;
  flex-direction: column;
  justify-content: center;
  align-items: flex-end;
  flex-shrink: 0;
}
.po-total-label {
  font-size: 9px;
  text-transform: uppercase;
  letter-spacing: 0.5px;
  opacity: 0.9;
  font-weight: 700;
}
.po-total-value {
  font-size: 18px;
  font-weight: 900;
  line-height: 1.2;
}
.po-total-currency {
  font-size: 12px;
  font-weight: 700;
  margin-left: 3px;
}

/* Motif & Notes */
.po-motif-box {
  border: 1px solid #cbd5e1;
  border-radius: 7px;
  padding: 7px 10px;
  background: #f8fafc;
  margin-bottom: 12px;
  font-size: 10.5px;
}
.po-motif-key {
  font-weight: 800;
  color: #E65100;
  margin-right: 6px;
}
.po-motif-val {
  font-weight: 600;
  color: #0f172a;
}
.po-notes-row {
  margin-top: 4px;
  padding-top: 4px;
  border-top: 1px dashed #cbd5e1;
}
.po-notes-val {
  color: #475569;
}

/* Dual Signatures */
.po-signatures-grid {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 14px;
  margin-bottom: 10px;
}
.po-sign-box {
  border: 1px solid #cbd5e1;
  border-radius: 8px;
  padding: 8px 12px;
  text-align: center;
  background: #ffffff;
}
.po-sign-title {
  font-size: 10px;
  font-weight: 800;
  text-transform: uppercase;
  color: #0f172a;
}
.po-sign-sub {
  font-size: 9.5px;
  color: #64748b;
  margin-top: 1px;
}
.po-sign-space {
  height: 46px;
}
.po-sign-line {
  width: 72%;
  margin: 0 auto 3px auto;
  border-top: 1px dashed #94a3b8;
}
.po-sign-caption {
  font-size: 8.5px;
  color: #94a3b8;
  text-transform: uppercase;
}

/* Legal Footer */
.po-legal-footer {
  border-top: 1.5px solid #e2e8f0;
  padding-top: 7px;
  text-align: center;
  font-size: 9px;
  color: #64748b;
}
.po-footer-company {
  color: #334155;
  margin-bottom: 2px;
}
.fnm-currency-num {
  font-family: 'JetBrains Mono', 'Roboto Mono', monospace !important;
  font-variant-numeric: tabular-nums !important;
  font-feature-settings: "tnum" 1 !important;
}

@media print {
  @page {
    size: A4 portrait;
    margin: 0;
  }
  .po-a4-sheet {
    box-shadow: none !important;
    margin: 0 !important;
    border-radius: 0 !important;
  }
}
</style>
