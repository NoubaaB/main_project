<template>
    <display-client-invoice 
    v-for="(item, index) in chunkItems"
    :key="index"
    :items="item"
    :pageIndex="index"
    :client_invoice_detail="client_invoice_detail"
    :total="total"
    :allow_summary="allow_summary(index,item.length)"
    :pagination="itemPagination(index)" 
    :emptyRows="emptyRows(item.length)"
      />
    <display-client-invoice 
    v-if="checkChunkLatestItems"
    :items="[]"
    :pageIndex="chunkItems.length"
    :client_invoice_detail="client_invoice_detail"
    :total="total"
    :allow_summary="allow_summary(0,0)"
    :pagination="itemPagination(chunkItems.length)" 
    :emptyRows="emptyRows(0)"
      />
</template>

<script>
  import { useClientInvoice } from '@/stores/ClientInvoice';
  import { useMain } from '@/stores/Main';
  import DisplayClientInvoice from './DisplayClientInvoice.vue';
  export default {
    components: { DisplayClientInvoice },
    props:{
      client_invoice_data:Object
    },
    computed: {
      clientInvoice: () => useClientInvoice(),
      main: () => useMain(),
      items: function () {
        if (this.clientInvoice.g_items.length > 0 && Array.isArray(this.client_invoice_data.items)) {
          return this.client_invoice_data.items;
        }
        if (Array.isArray(this.client_invoice_data.items)) {
          return this.client_invoice_data.items;
        }
        if (this.clientInvoice.display_mode === 'shipping') {
          return this.client_invoice_data.shipping_items || [];
        }
        return this.client_invoice_data.detail_items || [];
      },
      client_invoice_detail: function () {
        const client = this.client_invoice_data.client || {};
        const inv = this.client_invoice_data.invoice || {};
        const rawAddress = client.address || this.client_invoice_data.address;
        const formattedAddress = Array.isArray(rawAddress) ? rawAddress.filter(Boolean).join(', ') : (rawAddress || '');
        const city = client.city || '';
        const fullAddress = [formattedAddress, city].filter(Boolean).join(' • ');
        const rawTax = this.client_invoice_data.tax_percentage ?? this.client_invoice_data.tva_rate ?? inv.tax_percentage ?? inv.tva_rate ?? 0;
        const tvaRate = Number(rawTax) || 0;
        const subtotalHt = Number(this.client_invoice_data.subtotal_ht ?? inv.subtotal_ht ?? this.client_invoice_data.total_price ?? this.total._price ?? 0);
        const rawTvaAmount = this.client_invoice_data.tva_amount ?? inv.tva_amount;
        const tvaAmount = rawTvaAmount !== undefined && rawTvaAmount !== null && rawTvaAmount !== ''
          ? Number(rawTvaAmount)
          : Number(((subtotalHt * tvaRate) / 100).toFixed(2));
        const rawTotalTtc = this.client_invoice_data.total_ttc ?? inv.total_ttc;
        const totalTtc = rawTotalTtc !== undefined && rawTotalTtc !== null && rawTotalTtc !== ''
          ? Number(rawTotalTtc)
          : Number((subtotalHt + tvaAmount).toFixed(2));
        const rawDelay = this.client_invoice_data.effective_payment_delay_days
          ?? this.client_invoice_data.payment_delay_days
          ?? inv.effective_payment_delay_days
          ?? inv.payment_delay_days
          ?? client.payment_delay_days;
        const effectiveDelayDays = rawDelay !== null && rawDelay !== undefined && rawDelay !== ''
          ? Number(rawDelay)
          : null;
        const effectiveDueDate = this.client_invoice_data.effective_due_date
          || this.client_invoice_data.due_date
          || inv.effective_due_date
          || inv.due_date
          || null;

        return {
          id: this.client_invoice_data.id,
          client_id: this.client_invoice_data.client_id ?? client.id ?? inv.client_id ?? null,
          client: client,
          invoice: this.client_invoice_data.invoice,
          date: this.client_invoice_data.date,
          due_date: this.client_invoice_data.due_date || inv.due_date || null,
          payment_delay_days: this.client_invoice_data.payment_delay_days ?? inv.payment_delay_days ?? client.payment_delay_days ?? null,
          effective_due_date: effectiveDueDate,
          effective_payment_delay_days: effectiveDelayDays,
          paid_amount: Number(this.client_invoice_data.paid_amount ?? inv.paid_amount ?? 0),
          remaining_amount: (this.client_invoice_data.remaining_amount ?? inv.remaining_amount) !== undefined && (this.client_invoice_data.remaining_amount ?? inv.remaining_amount) !== null
            ? Number(this.client_invoice_data.remaining_amount ?? inv.remaining_amount)
            : null,
          settlement_status: this.client_invoice_data.settlement_status || inv.settlement_status || null,
          days_overdue: Number(this.client_invoice_data.days_overdue ?? inv.days_overdue ?? 0),
          days_until_due: (this.client_invoice_data.days_until_due ?? inv.days_until_due) !== undefined && (this.client_invoice_data.days_until_due ?? inv.days_until_due) !== null
            ? Number(this.client_invoice_data.days_until_due ?? inv.days_until_due)
            : null,
          payment_orders_count: Number(this.client_invoice_data.payment_orders_count ?? 0),
          tracking_numbers: this.client_invoice_data.tracking_numbers ? this.client_invoice_data.tracking_numbers.toString() : '',
          client_name: client.name || this.client_invoice_data.client_name || '',
          address: fullAddress,
          city: city,
          country: client.country || '',
          ice: client.ice || '',
          phone: client.phone || '',
          email: client.email || '',
          bank_name: client.bank_name || this.client_invoice_data.bank_name || '',
          bank_agency: client.bank_agency || this.client_invoice_data.bank_agency || '',
          bank_account_holder: client.bank_account_holder || this.client_invoice_data.bank_account_holder || '',
          rib: client.rib || this.client_invoice_data.rib || '',
          iban: client.iban || this.client_invoice_data.iban || '',
          swift_code: client.swift_code || this.client_invoice_data.swift_code || '',
          total_price: this.client_invoice_data.total_price,
          total_weight: this.client_invoice_data.total_weight,
          // TVA / Fiscal fields
          tax_percentage: tvaRate,
          tva_rate: tvaRate,
          subtotal_ht: subtotalHt,
          tva_amount: tvaAmount,
          total_ttc: totalTtc,
          // Export fields
          type_invoice: this.client_invoice_data.type_invoice || inv.type_invoice || 'local',
          incoterm: this.client_invoice_data.incoterm || inv.incoterm || null,
          currency: this.client_invoice_data.currency || inv.currency || null,
          total_gross_weight: this.client_invoice_data.total_gross_weight || inv.total_gross_weight || null,
          intermediary_company: this.client_invoice_data.intermediary_company || inv.intermediary_company || '',
          intermediary_address: this.client_invoice_data.intermediary_address || inv.intermediary_address || '',
          intermediary_country: this.client_invoice_data.intermediary_country || inv.intermediary_country || '',
          destination_company: this.client_invoice_data.destination_company || inv.destination_company || '',
          destination_address: this.client_invoice_data.destination_address || inv.destination_address || '',
          destination_country: this.client_invoice_data.destination_country || inv.destination_country || '',
          shipment_country: this.client_invoice_data.shipment_country || inv.shipment_country || '',
          export_details: this.client_invoice_data.export_details || inv.export_details || [],
        }
      },
      chunkItems: function () {
        const result = [];
        for (let i = 0; i < this.items.length; i += this.clientInvoice.final_page_rows_nbr) {
          result.push(this.items.slice(i, i + this.clientInvoice.final_page_rows_nbr));
        }
        return result;
      },
      checkChunkLatestItems: function () {
        if (this.chunkItems.length === 0) return false;
        return this.chunkItems[this.chunkItems.length - 1].length > this.clientInvoice.active_page_rows_nbr;
      },
      total: function () {
        const subtotalHt = +this.items.reduce((acc, item) => acc + parseFloat(item.total_price || 0), 0).toFixed(2);
        const inv = this.client_invoice_data.invoice || {};
        const rawRate = this.client_invoice_data.tax_percentage ?? this.client_invoice_data.tva_rate ?? inv.tax_percentage ?? inv.tva_rate ?? 0;
        const tvaRate = Number(rawRate) || 0;
        const storedTva = this.client_invoice_data.tva_amount ?? inv.tva_amount;
        const storedSub = Number(this.client_invoice_data.subtotal_ht ?? inv.subtotal_ht ?? this.client_invoice_data.total_price ?? subtotalHt);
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
        if (this.clientInvoice.active_page_rows_nbr >= items_length) {
          return this.clientInvoice.active_page_rows_nbr - items_length ;
        } else {
          if (this.clientInvoice.active_page_rows_nbr < items_length) {
          return this.clientInvoice.final_page_rows_nbr - items_length ;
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
        return  (items_length <= this.clientInvoice.active_page_rows_nbr)
      }
    }
  }
</script>
