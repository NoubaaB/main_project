<template>
    <display-supplier-invoice 
    v-for="(item, index) in chunkItems"
    :key="index"
    :items="item"
    :pageIndex="index"
    :supplier_invoice_detail="supplier_invoice_detail"
    :total="total"
    :allow_summary="allow_summary(index,item.length)"
    :pagination="itemPagination(index)" 
    :emptyRows="emptyRows(item.length)"
      />
    <display-supplier-invoice 
    v-if="checkChunkLatestItems"
    :items="[]"
    :pageIndex="chunkItems.length"
    :supplier_invoice_detail="supplier_invoice_detail"
    :total="total"
    :allow_summary="allow_summary(0,0)"
    :pagination="itemPagination(chunkItems.length)" 
    :emptyRows="emptyRows(0)"
      />
</template>

<script>
  import { useSupplierInvoice } from '@/stores/SupplierInvoice';
  import { useMain } from '@/stores/Main';
  import DisplaySupplierInvoice from './DisplaySupplierInvoice.vue';
  export default {
    components: { DisplaySupplierInvoice },
    props:{
      supplier_invoice_data:Object
    },
    computed: {
      supplierInvoice: () => useSupplierInvoice(),
      main: () => useMain(),
      items: function () {
        if (this.supplierInvoice.g_items.length > 0 && Array.isArray(this.supplier_invoice_data.items)) {
          return this.supplier_invoice_data.items;
        }
        if (Array.isArray(this.supplier_invoice_data.items)) {
          return this.supplier_invoice_data.items;
        }
        if (this.supplierInvoice.display_mode === 'charge') {
          return this.supplier_invoice_data.charge_items || [];
        }
        return this.supplier_invoice_data.detail_items || [];
      },
      supplier_invoice_detail: function () {
        const sup = this.supplier_invoice_data.supplier || {};
        const rawAddress = sup.address || this.supplier_invoice_data.address;
        const formattedAddress = Array.isArray(rawAddress) ? rawAddress.filter(Boolean).join(', ') : (rawAddress || '');
        const city = sup.city || '';
        const fullAddress = [formattedAddress, city].filter(Boolean).join(' • ');
        const rawTax = this.supplier_invoice_data.tax_percentage ?? this.supplier_invoice_data.tva_rate ?? 0;
        const tvaRate = Number(rawTax) || 0;
        const subtotalHt = Number(this.supplier_invoice_data.subtotal_ht ?? this.supplier_invoice_data.total_price ?? this.total._price ?? 0);
        const rawTvaAmount = this.supplier_invoice_data.tva_amount;
        const tvaAmount = rawTvaAmount !== undefined && rawTvaAmount !== null && rawTvaAmount !== ''
          ? Number(rawTvaAmount)
          : Number(((subtotalHt * tvaRate) / 100).toFixed(2));
        const rawTotalTtc = this.supplier_invoice_data.total_ttc;
        const totalTtc = rawTotalTtc !== undefined && rawTotalTtc !== null && rawTotalTtc !== ''
          ? Number(rawTotalTtc)
          : Number((subtotalHt + tvaAmount).toFixed(2));
        const rawDelay = this.supplier_invoice_data.effective_payment_delay_days
          ?? this.supplier_invoice_data.payment_delay_days
          ?? sup.payment_delay_days;
        const effectiveDelayDays = rawDelay !== null && rawDelay !== undefined && rawDelay !== ''
          ? Number(rawDelay)
          : null;
        const effectiveDueDate = this.supplier_invoice_data.effective_due_date
          || this.supplier_invoice_data.due_date
          || null;

        return {
          id: this.supplier_invoice_data.id,
          supplier_id: this.supplier_invoice_data.supplier_id ?? sup.id ?? null,
          supplier: sup,
          date: this.supplier_invoice_data.date,
          due_date: this.supplier_invoice_data.due_date || null,
          payment_delay_days: this.supplier_invoice_data.payment_delay_days ?? sup.payment_delay_days ?? null,
          effective_due_date: effectiveDueDate,
          effective_payment_delay_days: effectiveDelayDays,
          paid_amount: Number(this.supplier_invoice_data.paid_amount ?? 0),
          remaining_amount: this.supplier_invoice_data.remaining_amount !== undefined && this.supplier_invoice_data.remaining_amount !== null
            ? Number(this.supplier_invoice_data.remaining_amount)
            : null,
          settlement_status: this.supplier_invoice_data.settlement_status || null,
          days_overdue: Number(this.supplier_invoice_data.days_overdue ?? 0),
          days_until_due: this.supplier_invoice_data.days_until_due !== undefined && this.supplier_invoice_data.days_until_due !== null
            ? Number(this.supplier_invoice_data.days_until_due)
            : null,
          payment_orders_count: Number(this.supplier_invoice_data.payment_orders_count ?? 0),
          type_invoice: this.supplier_invoice_data.type_invoice || 'local',
          tracking_numbers: this.supplier_invoice_data.tracking_numbers ? this.supplier_invoice_data.tracking_numbers.toString() : '',
          supplier_name: sup.name || this.supplier_invoice_data.supplier_name || this.supplier_invoice_data.supplier_ids || '',
          supplier_ids: sup.name || this.supplier_invoice_data.supplier_ids || '',
          address: fullAddress,
          city: city,
          country: sup.country || '',
          ice: sup.ice || '',
          phone: sup.phone || '',
          email: sup.email || '',
          bank_name: sup.bank_name || this.supplier_invoice_data.bank_name || '',
          bank_agency: sup.bank_agency || this.supplier_invoice_data.bank_agency || '',
          bank_account_holder: sup.bank_account_holder || this.supplier_invoice_data.bank_account_holder || '',
          rib: sup.rib || this.supplier_invoice_data.rib || '',
          iban: sup.iban || this.supplier_invoice_data.iban || '',
          swift_code: sup.swift_code || this.supplier_invoice_data.swift_code || '',
          total_price: this.supplier_invoice_data.total_price,
          total_weight: this.supplier_invoice_data.total_weight,
          tax_percentage: tvaRate,
          tva_rate: tvaRate,
          subtotal_ht: subtotalHt,
          tva_amount: tvaAmount,
          total_ttc: totalTtc,
        };
      },
      chunkItems: function () {
        const result = [];
        for (let i = 0; i < this.items.length; i += this.supplierInvoice.final_page_rows_nbr) {
          result.push(this.items.slice(i, i + this.supplierInvoice.final_page_rows_nbr));
        }
        return result;
      },
      checkChunkLatestItems: function () {
        if (this.chunkItems.length === 0) return false;
        return this.chunkItems[this.chunkItems.length - 1].length > this.supplierInvoice.active_page_rows_nbr;
      },
      total: function () {
        const subtotalHt = +this.items.reduce((acc, item) => acc + parseFloat(item.total_price || 0), 0).toFixed(2);
        const rawRate = this.supplier_invoice_data.tax_percentage ?? this.supplier_invoice_data.tva_rate ?? 0;
        const tvaRate = Number(rawRate) || 0;
        const storedTva = this.supplier_invoice_data.tva_amount;
        const storedSub = Number(this.supplier_invoice_data.subtotal_ht ?? this.supplier_invoice_data.total_price ?? subtotalHt);
        const tvaAmount = storedTva !== undefined && storedTva !== null && storedTva !== '' && Math.abs(subtotalHt - storedSub) < 0.05
          ? +Number(storedTva).toFixed(2)
          : +((subtotalHt * tvaRate) / 100).toFixed(2);
        const totalTtc = +(subtotalHt + tvaAmount).toFixed(2);
        return {
          _price: subtotalHt,
          _subtotal_ht: subtotalHt,
          _tva_rate: tvaRate,
          _tva_amount: tvaAmount,
          _total_ttc: totalTtc,
          price: this.main.formatDisplayNumber(subtotalHt.toFixed(2)),
          subtotal_ht: this.main.formatDisplayNumber(subtotalHt.toFixed(2)),
          tva_amount: this.main.formatDisplayNumber(tvaAmount.toFixed(2)),
          total_ttc: this.main.formatDisplayNumber(totalTtc.toFixed(2)),
          weight: this.main.formatDisplayNumber(this.items.reduce((acc, item) => acc + parseFloat(item.total_weight || 0), 0).toFixed(2)),
        }
      }
    },
    methods:{
      emptyRows: function (items_length) {
        if (this.supplierInvoice.active_page_rows_nbr >= items_length) {
          return this.supplierInvoice.active_page_rows_nbr - items_length ;
        } else {
          if (this.supplierInvoice.active_page_rows_nbr < items_length) {
          return this.supplierInvoice.final_page_rows_nbr - items_length ;
          }
        }
        return 0;
      },
      itemPagination: function (index=1) {
        let length = this.chunkItems.length + (this.checkChunkLatestItems ? 1 : 0)
        return {
          allow: (length > 1),
          page: index + 1,
          total_pages : length
        }
      },
      allow_summary: function (index, items_length) {
        return  (items_length <= this.supplierInvoice.active_page_rows_nbr)
      }
    }
  }
</script>
