<template>
  <!-- TITLE + RESET BUTTON -->
  <v-card-text class="d-flex align-center justify-space-between">
    <div class="text-caption grey--text">{{$t('sprting_priority')}}</div>
  </v-card-text>

  <!-- injected dynamic CSS for pinned columns -->
  <div v-html="pinnedStyleHtml"></div>

  <!-- table-scope is the horizontal scroll container -->
  <div class="table-scope" ref="tableRoot" style="position:relative">
    <v-data-table-virtual
      v-model="items_selected"
      :headers="orderedVisibleHeaders"
      :items="sortedFilteredItems"
      item-value="id"
      show-select
      :show-expand="show_expand"
      v-model:expanded="items_expanded" 
      density="compact"
      fixed-header
      fixed-footer
      height="650"
      :loading="loading"
      :rowProps="rowProps"
    >
      <template v-slot:loading>
        <tr v-for="n in 8" :key="'skel-dt-' + n" class="app-skeleton-table-row">
          <!-- Select checkbox column (show-select) -->
          <td class="text-center">
            <div class="skel-bone mx-auto" style="width: 18px; height: 18px; border-radius: 4px;"></div>
          </td>
          <!-- Optional expand column when not explicitly declared in orderedVisibleHeaders -->
          <td
            v-if="show_expand && !(orderedVisibleHeaders.length ? orderedVisibleHeaders : visibleHeaders).some(h => h.key === 'data-table-expand')"
            class="text-center"
          >
            <div class="skel-bone skel-circle mx-auto" style="width: 22px; height: 22px;"></div>
          </td>
          <!-- Visible data columns in active order -->
          <td
            v-for="(col, cIdx) in (orderedVisibleHeaders.length ? orderedVisibleHeaders : visibleHeaders).filter(h => h.key !== 'data-table-select')"
            :key="'skel-dt-c-' + (col.key || cIdx) + '-' + n"
            class="text-center"
          >
            <div
              v-if="col.key === 'data-table-expand'"
              class="skel-bone skel-circle mx-auto"
              style="width: 22px; height: 22px;"
            ></div>
            <div
              v-else-if="col.key === 'actions'"
              class="d-flex align-center justify-center ga-1"
            >
              <div class="skel-bone skel-circle" style="width: 26px; height: 26px;"></div>
              <div class="skel-bone skel-circle" style="width: 26px; height: 26px;"></div>
            </div>
            <div
              v-else-if="/status|state|category|tracking|invoice/i.test(col.key || '')"
              class="skel-bone skel-pill mx-auto"
              style="width: 78px; height: 22px;"
            ></div>
            <div
              v-else
              class="skel-bone mx-auto"
              :style="{ width: (52 + ((n * 11 + cIdx * 13) % 36)) + '%', height: '14px' }"
            ></div>
          </td>
        </tr>
      </template>
      <template v-slot:top>
        <v-row class="mx-1" no-gutters>
          <v-col class="text-center"  v-if="hiddenHeaderKeys.length>0" cols="1">
            <v-btn
              small
              rounded
              color="info"
              variant="tonal"
              @click="resetHeaders"
              :disabled="loading"
              :title="$t('reset_hidden_headers')"
            >
              <v-icon class="mr-1">mdi-table-headers-eye</v-icon>
             ({{ hiddenHeaderKeys.length }})
            </v-btn>
          </v-col>

          <v-col class="text-center" cols="2">
            <v-btn
              color="success"
              variant="tonal"
              :disabled="items_selected_length === 0 || loading"
              :class="`${is_neasted ? 'rounded-s-xl' : 'rounded-xl'}`"
              :title="$t('export_total_items_to_excel')"
              prepend-icon="mdi-table"
              @click="exportToExcel"
            >
             ({{ items_selected_length }})
            </v-btn>
            <v-divider v-if="is_neasted" color="black" class="px-1" vertical></v-divider>
            <v-btn
              v-if="is_neasted"
              color="teal"
              variant="tonal"
              :disabled="items_selected_length === 0 || loading"
              class="rounded-e-xl"
              prepend-icon="mdi-table-multiple"
              :title="$t('export_total_items_details_to_excel')"
              @click="exportToExcelDetail"
            >
             ({{ items_selected_details_length }})
            </v-btn>
          </v-col>

          <v-col class="text-center" cols="2">
            <v-btn
              color="red"
              variant="tonal"
              small
              rounded
              class="ml-2"
              :disabled="invoices_delete_selected_length === 0 || loading"
              @click="deleteItems"
              :title="$t('delete')"
            >
              <v-icon class="mr-1">mdi-delete-forever</v-icon>
              {{ $t('delete') }} ({{ invoices_delete_selected_length }})
            </v-btn>
          </v-col>

          <v-col class="text-center" cols="2" v-if="show_invoice">
            <v-btn
              color="amber"
              variant="tonal"
              small
              rounded
              class="ml-2"
              :disabled="invoices_print_selected_length === 0 || loading"
              @click="submitToinvoice"
              :title="$t('view_invoices')"
            >
              <v-icon class="mr-1">mdi-file-document-check</v-icon>
              {{ $t('invoice') }} ({{ invoices_print_selected_length }})
            </v-btn>
          </v-col>

          <v-col class="text-center" cols="*" v-if="invoice">
            <DatePicker
              :is-dark="main.is_dark"
              :min-date="min_date"
              :max-date="new Date()"
              v-model="invoice.date"
              :locale="main.lang.short"
              mode="date"
            >
              <template #default="{ inputEvents }">
                <v-text-field
                  :label="$t('invoice_date')"
                  density="compact"
                  variant="outlined"
                  rounded
                  readonly
                  color="info"
                  class="text-info"
                  type="text"
                  :model-value="main.formateDate(invoice.date)"
                  v-on="inputEvents"
                  append-inner-icon="mdi-calendar"
                />
              </template>
            </DatePicker>
          </v-col>

          <v-col class="text-center" cols="2" v-if="invoice">
            <v-autocomplete
              v-model="invoice.type_invoice"
              :items="type_invoice_items"
              chips
              item-title="name"
              item-value="name"
              density="compact"
              hide-details
              :placeholder="$t('type_invoice')"
              variant="outlined"
              rounded
              class="text-info header-filter"
              prepend-inner-icon="mdi-printer-pos-star"
            >
              <template v-slot:chip="{ props, item }">
                <v-chip
                  v-bind="props"
                  class="text-white"
                  :prepend-icon="item.raw.icon"
                  :base-color="item.raw.color"
                  :bg-color="item.raw.color"
                  :color="item.raw.color"
                  variant="tonal"
                >
                  {{ $t(item.title) }}
                </v-chip>
              </template>
              <template v-slot:item="{ props, item }">
                <v-list-item
                  v-bind="props"
                  class="text-info"
                  :title="$t(item.title)"
                  :append-icon="item.raw.icon"
                  :base-color="item.raw.color"
                  :bg-color="item.raw.color"
                  :color="item.raw.color"
                >
                  <template v-slot:prepend="{ isSelected, select }">
                    <v-list-item-action start>
                      <v-checkbox-btn :model-value="isSelected" @update:model-value="select"></v-checkbox-btn>
                    </v-list-item-action>
                  </template>
                </v-list-item>
              </template>
            </v-autocomplete>
          </v-col>

          <v-col cols="2" v-if="advanced_relations && show_invoice">
            <v-autocomplete
              v-model="invoice_filters"
              :items="invoice_filters_items"
              item-title="name"
              item-value="value"
              multiple
              chips
              closable-chips
              clearable
              density="compact"
              hide-details
              :placeholder="$t('filter_invoices')"
              variant="outlined"
              rounded
              class="text-info header-filter"
              :prepend-inner-icon="invoice_filters.length>0? 'mdi-filter' :'mdi-filter-outline'"
            >
              <template v-slot:chip="{ props, item }">
                <v-chip
                  v-bind="props"
                  class="text-white"
                  :prepend-icon="item.raw.icon"
                  :base-color="item.raw.color"
                  :bg-color="item.raw.color"
                  :color="item.raw.color"
                  closable
                  variant="tonal"
                >
                  {{ item.title }}
                </v-chip>
              </template>
              <template v-slot:item="{ props, item }">
                <v-list-item
                  v-bind="props"
                  @click="props.onClick"
                  class="text-info"
                  :title="item.title"
                  :append-icon="item.raw.icon"
                  :base-color="item.raw.color"
                  :bg-color="item.raw.color"
                  :color="item.raw.color"
                >
                  <template v-slot:prepend="{ isSelected, select }">
                    <v-list-item-action start>
                      <v-checkbox-btn :model-value="isSelected" @update:model-value="select"></v-checkbox-btn>
                    </v-list-item-action>
                  </template>
                </v-list-item>
              </template>
            </v-autocomplete>
          </v-col>
        </v-row>

        <v-row class="mx-1">
          <v-col cols="6" class="border border-dotted border-md rounded-xl mb-3" v-if="advanced_relations">
            <v-row>
              <v-col cols="12" class="text-center ">
                <v-btn @click="advanced_filter_btn = !advanced_filter_btn" :prepend-icon="advanced_filter_btn ? 'mdi-chevron-up' : 'mdi-chevron-down'" block rounded color="info" density="compact">
                  {{ $t('advanced_filters') }}
                </v-btn>
              </v-col>
            </v-row>

            <v-expand-transition>
              <v-row v-show="advanced_filter_btn">
                <!-- Advanced filters columns -->
                <v-col cols="6" v-for="col_key in advanced_filters_keys" :key="col_key">
                  <v-autocomplete
                    v-if="advanced_filters[col_key] !== undefined"
                    v-model="advanced_filters[col_key]"
                    :items="advancedFilterOptions(col_key)"
                    item-title="title"
                    item-value="value"
                    multiple
                    chips
                    closable-chips
                    clearable
                    density="compact"
                    hide-details
                    :placeholder="$t(col_key)"
                    variant="outlined"
                    rounded
                    class="text-info header-filter"
                    :prepend-inner-icon="advanced_filters[col_key].length>0? 'mdi-filter' :'mdi-filter-outline'"
                  >
                    <template v-slot:chip="{ props, item }">
                      <v-chip
                        v-bind="props"
                        class="text-white"
                        color="info accent-4"
                        closable
                        variant="tonal"
                      >
                        {{ item.title }}
                      </v-chip>
                    </template>
                    <template v-slot:item="{ props, item }">
                      <v-list-item
                        v-bind="props"
                        @click="props.onClick"
                        class="text-info"
                        :title="item.title"
                      >
                        <template v-slot:prepend="{ isSelected, select }">
                          <v-list-item-action start>
                            <v-checkbox-btn :model-value="isSelected" @update:model-value="select"></v-checkbox-btn>
                          </v-list-item-action>
                        </template>
                      </v-list-item>
                    </template>
                  </v-autocomplete>
                </v-col>
              </v-row>
            </v-expand-transition>
          </v-col>

          <div cols="1" class="mx-1"></div>

          <v-col cols="5.5" class="border border-dotted border-md rounded-xl mb-3" v-if="invoice" >
            <v-row>
              <v-col cols="12" class="text-center ">
                <v-btn @click="setup_invoice_btn = !setup_invoice_btn" :disabled="invoices_selected_length == 0" :prepend-icon="setup_invoice_btn ? 'mdi-chevron-up' : 'mdi-chevron-down'" block rounded color="info" density="compact">
                  {{ $t('setup_invoice') }}
                </v-btn>
              </v-col>
            </v-row>
            <v-expand-transition>
              <div v-show="setup_invoice_btn && invoices_selected_length > 0 ">
                <v-row>
                  <template v-if="invoice.type_invoice == 'export'">
                    test
                  </template>
                  <template v-else>
                    <v-col cols="6">
                      <v-autocomplete
                        v-model="invoice.invoice_invoicer_ids"
                        :items="get_invoice_invoicers_ids"
                        item-title="name"
                        item-value="id"
                        multiple
                        chips
                        closable-chips
                        clearable
                        density="compact"
                        hide-details
                        :label="$t(select_invoicer)"
                        :placeholder="$t(select_invoicer)"
                        variant="outlined"
                        rounded
                        class="text-info header-filter"
                        prepend-inner-icon="mdi-account-multiple"
                      >
                        <template v-slot:chip="{ props, item }">
                          <v-chip
                            v-bind="props"
                            class="text-white"
                            color="info accent-4"
                            closable
                            variant="tonal"
                          >
                            {{ item.title }}
                          </v-chip>
                        </template>
                        <template v-slot:item="{ props, item }">
                          <v-list-item
                            v-bind="props"
                            @click="props.onClick"
                            class="text-info"
                            :title="item.title"
                          >
                            <template v-slot:prepend="{ isSelected, select }">
                              <v-list-item-action start>
                                <v-checkbox-btn :model-value="isSelected" @update:model-value="select"></v-checkbox-btn>
                              </v-list-item-action>
                            </template>
                          </v-list-item>
                        </template>
                      </v-autocomplete>
                    </v-col>
                    <v-col cols="6">
                      <v-autocomplete
                        v-model="invoice.tracking_numbers"
                        :items="invoice.tracking_numbers"
                        :label="$t('invoice_tracking_number')"
                        placeholder="ex :   --- --- --- --- ---"
                        multiple
                        chips
                        density="compact"
                        variant="outlined"
                        rounded
                        clearable
                        @keydown.enter.prevent="addNewInvoiceTrackingNumber"
                        color="info"
                        class="text-info"
                        >
                          <!-- Custom Chips Slot -->
                          <template #chip="{ item, index }">
                            <v-chip
                              :key="index"
                              class="text-white"
                              color="info accent-4"
                              closable
                              variant="tonal"
                              @click:close="invoice.tracking_numbers = invoice.tracking_numbers.filter(num => num !== item.value)"
                            >
                              {{ item.title }}
                            </v-chip>
                          </template>
                      </v-autocomplete>
                    </v-col>
                  </template>
                </v-row>
                <v-row>
                  <v-col class="text-center">
                    <v-btn prepend-icon="mdi-send-check" block rounded color="warning" variant="tonal" :disabled="v$.$invalid" @click="submitInvoice" >
                      {{ $t("submit_invoice") }}
                    </v-btn>
                  </v-col>
                  <v-col class="text-center">
                    <v-btn prepend-icon="mdi-close" block rounded color="amber" variant="outlined" @click="cancelInvoice">
                      {{ $t("cancel_invoice") }}
                    </v-btn>
                  </v-col>
                </v-row>
              </div>
            </v-expand-transition>
          </v-col>
        </v-row>
      </template>

      <!-- expand button column -->
      <template v-slot:[`item.data-table-expand`]="{ internalItem, isExpanded, toggleExpand }">
        <v-btn
          class="text-center"
          :color="isExpanded(internalItem)?'orange':'info'"
          size="x-small"
          variant="tonal"
          :icon="isExpanded(internalItem) ? 'mdi-chevron-up' : 'mdi-chevron-down'"
          slim
          @click="toggleExpand(internalItem)"
        />
      </template>

      <template #loader>
        <v-progress-linear color="info" indeterminate></v-progress-linear>
      </template>

      <template v-slot:no-data>
        <div class="text-orange">
          <v-icon icon="mdi-database-alert-outline" size="large" class="mx-2" />
          <span>{{ $t("no_data_available") }}</span>
        </div>
      </template>

      <template v-slot:expanded-row="{internalItem, item,isExpanded }" >
        <tr v-if="isExpanded(internalItem)">
          <td :colspan="8" class="py-2 row_color">
            <v-sheet class="table_size" rounded="lg" border>
              <NestedDataTable
                :detail_headers="detail_headers"
                :item="item"
              />
            </v-sheet>
          </td>
        </tr>
      </template>

      <!-- FILTER HEADER with native drag & drop -->
      <template #headers>
        <tr>
          <th class="pa-1 header-th select-th">
            <v-checkbox
              :model-value="items_selected_length === filteredForSelection.length && filteredForSelection.length > 0"
              :indeterminate="items_selected_length > 0 && items_selected_length !== filteredForSelection.length"
              @update:model-value="selectAll"
              color="info"
              class="pt-3 ma-0"
              hide-details
              :disabled="loading"
            />
          </th>

          <th
            v-for="(col, idx) in headerOrder.filter(h => h.key !== 'data-table-select')"
            :key="idx"
            class="pa-1 header-th"
            @dragover.prevent="onDragOver($event, col.key)"
            @drop.prevent="onDrop($event, col.key)"
            :class="{ 'drag-over': dragOverKey === col.key }"
          >
            <div class="header-top d-flex align-center justify-space-between flex-nowrap mb-1">
              <div class="header-title d-flex align-center flex-nowrap">
                <span
                  class="drag-handle me-2"
                  role="button"
                  tabindex="0"
                  :title="$t('drag_to_reorder')"
                  draggable="true"
                  @dragstart="onDragStart($event, col.key)"
                  @dragend="onDragEnd($event)"
                >
                  <v-icon small class="me-1">mdi-drag</v-icon>
                </span>

                <v-btn
                  v-if="col.key != 'data-table-expand'"
                  variant="text"
                  icon
                  size="x-small"
                  :disabled="loading"
                  @click.stop="toggleSort(col.key)"
                  :title="sortTitle(col.key)"
                >
                  <v-badge
                    v-if="sortPriority(col.key) !== null"
                    :content="sortPriority(col.key) + 1"
                    overlap
                    color="info"
                  >
                    <v-icon small>{{ sortIcon(col.key) }}</v-icon>
                  </v-badge>

                  <template v-else>
                    <v-icon small>{{ sortIcon(col.key) }}</v-icon>
                  </template>
                </v-btn>

                <span class="header-title-text ml-1" v-if="col.key == 'data-table-expand'">
                  <v-checkbox-btn
                    v-model="open_all"
                    color="info"
                  />
                </span>
                <span class="header-title-text ml-1" v-else>{{ col.title }}</span>
              </div>

              <div class="header-actions d-flex align-center flex-shrink-0">
                <v-btn
                  variant="text"
                  icon
                  size="x-small"
                  class="ml-1"
                  :disabled="loading"
                  @click.stop="togglePin(col.key)"
                  :title="pinnedHeaderKeys.includes(col.key) ? $t('unpin_column') : $t('pin_column')"
                >
                  <v-icon small>
                    {{ pinnedHeaderKeys.includes(col.key) ? 'mdi-pin' : 'mdi-pin-off' }}
                  </v-icon>
                </v-btn>

                <v-btn v-if="col.key != 'data-table-expand'" variant="text" icon size="x-small" class="ml-1" :disabled="loading" @click.stop="removeHeader(col.key)" :title="$t('remove_column')">
                  <v-icon small color="error">mdi-close</v-icon>
                </v-btn>
              </div>
            </div>

            <div class="header-bottom">
              <div class="filter-wrap text-center" :class="{ 'filter-has': filters[col.key] !== undefined }">
                <v-autocomplete
                  v-if="filters[col.key] !== undefined"
                  v-model="filters[col.key]"
                  :items="cachedFilterOptions[col.key] || []"
                  item-title="title"
                  item-value="value"
                  multiple
                  chips
                  closable-chips
                  clearable
                  density="compact"
                  hide-details
                  :placeholder="`${$t('filter_by')} ${col.title}`"
                  variant="outlined"
                  rounded
                  class="text-info header-filter"
                  :prepend-inner-icon="filters[col.key].length>0? 'mdi-filter' :'mdi-filter-outline'"
                >
                  <template v-slot:chip="{ props, item }">
                    <v-chip
                      v-bind="props"
                      class="text-white"
                      color="info accent-4"
                      closable
                      variant="tonal"
                    >
                      {{ item.title }}
                    </v-chip>
                  </template>
                  <template v-slot:item="{ props, item }">
                    <v-list-item
                      v-bind="props"
                      @click="props.onClick"
                      class="text-info"
                      :title="item.title"
                    >
                      <template v-slot:prepend="{ isSelected, select }">
                        <v-list-item-action start>
                          <v-checkbox-btn :model-value="isSelected" @update:model-value="select"></v-checkbox-btn>
                        </v-list-item-action>
                      </template>
                    </v-list-item>
                  </template>
                </v-autocomplete>
                <v-chip v-else-if="allowed_sigma(col.key)" color="info" class="mt-1 header-total fnm-currency-num">
                  <v-icon>mdi-sigma</v-icon> =
                  {{ cachedSigma[col.key] || 0 }}
                </v-chip>
                <div v-if="invoice_prop == col.key" >
                  <v-chip color="success" class="mt-1 header-total fnm-currency-num">
                    <v-icon>mdi-sigma</v-icon> =
                    {{ cachedInvoiceTotals.invoiced || 0 }}
                    <v-icon class="ml-1">mdi-printer-check</v-icon>
                  </v-chip>
                  <v-divider class="mt-1"></v-divider>
                  <v-chip color="warning" class="mt-1 header-total fnm-currency-num">
                    <v-icon>mdi-sigma</v-icon> =
                    {{ cachedInvoiceTotals.none_invoiced || 0 }}
                    <v-icon class="ml-1">mdi-printer-pos-cog</v-icon>
                  </v-chip>
                </div>
              </div>
            </div>
          </th>
        </tr>
      </template>

      <!-- ROW SELECT CHECKBOX (built-in, works for all consumers) -->
      <template v-slot:[`item.data-table-select`]="{ item }">
        <v-checkbox-btn
          :model-value="items_selected_set.has(item.id)"
          color="info"
          @update:model-value="toggleRowSelect(item.id)"
        />
      </template>

      <!-- PASS CUSTOM SLOTS (except data-table-select which is handled above) -->
      <template v-for="(_, name) in filteredSlots" :key="name" v-slot:[name]="slotProps">
        <slot :name="name" v-bind="slotProps" />
      </template>
    </v-data-table-virtual>
    <v-row class="mr-5 ml-5 mb-5 mt-1 border-dashed border-sm rounded-lg border-opacity-75 border-info auth-animated-icon bg-summary">
      <v-col class="text-center mx-15" v-for="sigma_col in sigma" :key="sigma_col.name">
        <div class="text-info">{{$t(sigma_col.name)}}</div>
        <v-divider class="mt-1" color="light-blue-lighten-1" thickness="1" opacity="0.5" variant="dashed"></v-divider>    
        <v-chip v-if="allowed_sigma(sigma_col.name)" color="info" class="mt-1 header-total fnm-currency-num">
          <v-icon>mdi-sigma</v-icon> =
          {{ cachedSigma[sigma_col.name] || 0 }}
          <v-icon class="ml-1">{{sigma_col.icon}}</v-icon>
        </v-chip>
      </v-col>
      <v-col class="text-center mx-15" v-if="show_invoice">
        <div class="text-success">{{$t('invoice')}}</div>
        <v-divider class="mt-1" color="success" thickness="1" opacity="0.5" variant="dashed"></v-divider>
        <v-chip color="success" class="mt-1 header-total fnm-currency-num">
          <v-icon>mdi-sigma</v-icon> =
          {{ cachedInvoiceTotals.invoiced || 0 }}
          <v-icon class="ml-1">mdi-printer-check</v-icon>
        </v-chip>
      </v-col>
      <v-col class="text-center mx-15" v-if="show_invoice">
        <div class="text-warning">{{$t('uninvoiced')}}</div>
        <v-divider class="mt-1" color="warning" thickness="1" opacity="0.5" variant="dashed"></v-divider>
        <v-chip color="warning" class="mt-1 header-total fnm-currency-num">
          <v-icon>mdi-sigma</v-icon> =
          {{ cachedInvoiceTotals.none_invoiced || 0 }}
          <v-icon class="ml-1">mdi-printer-pos-cog</v-icon>
        </v-chip>
      </v-col>
    </v-row>
  </div>
</template>

<script>
import { useMain } from '@/stores/Main';
import { useFishType } from '@/stores/FishType';
import { useGuanoType } from '@/stores/GuanoType';
import { usePackageType } from '@/stores/PackageType';
import * as XLSX from 'xlsx';
import { nextTick } from 'vue';
import mitt from '@/plugins/mitt.js';
import { Parser } from 'expr-eval';
import useVuelidate from '@vuelidate/core';
import { required } from '@vuelidate/validators';

const NULL_VALUE = '__NULL__';

import NestedDataTable from "./NestedDataTable.vue";
export default {
  name: 'DataTable',
  props: {
    relations: Object,
    advanced_relations: Object,
    date: Object,
    filters: Object,
    advanced_filters: Object,
    advanced_filters_keys: Array,
    invoicer: Array,
    invoice: Object,
    invoicer_name_prop: String,
    select_invoicer: String,
    items: Array,
    sigma: Array,
    invoice_prop: String,
    fetchData: Function,
    get_invoices_delete_selected_length: Function,
    show_expand: Boolean,
    allow_invoice: Boolean,
    is_neasted: Boolean,
    show_invoice: { type: Boolean, default: true },
    PostInvoice: Function,
    delete_items: Function,
    _invoices_print_selected: Function,
    _exportToExcel: Function,
    headers: { type: Array, required: true },
    detail_headers: { type: Array },
    listen_models: { type: Array, default: () => [] },
  },
  components: {
    NestedDataTable
  },
  emits: ['sync_items'],
  data () {
    return {
      v$: useVuelidate(),

      items_selected: [],
      items_expanded: [],
      loading: false,
      open_all: false,

      hiddenHeaderKeys: [],
      defaultHeaderKeys: [],
      pinnedHeaderKeys: ['data-table-select','data-table-expand','actions'],
      sortOrders: [],
      pinnedCss: '',

      headerOrder: [],

      draggingKey: null,
      dragOverKey: null,

      //invoice
      invoice_expression: "1 == 1",
      invoice_filters: [],
      invoice_tracking_number:"",
      advanced_filter_btn:false,
      setup_invoice_btn:false
    }
  },
  validations: function () {
    return {
      invoice: {
        invoice_invoicer_ids: {
          required,
        },
        tracking_numbers: {
          required,
        },
      }
    }
  },
  mounted() {
      this.defaultHeaderKeys = this.headers.map(h => h.key)
      this.hiddenHeaderKeys = this.headers.filter(h => h.visible === false).map(h => h.key)
      this.syncHeaderOrder()
      this._fetchData(this.date.start , this.date.end)
      const root = this.$refs.tableRoot
      if (root) {
        root.addEventListener('scroll', this.debouncedComputePinnedCss)
        window.addEventListener('resize', this.debouncedComputePinnedCss)
      }

      // Listen for WebSocket model-changed events to auto-refetch
      if (this.listen_models.length > 0) {
        this._onModelChanged = (data) => {
          if (this.listen_models.includes(data.model)) {
            this._fetchData();
          }
        };
        mitt.on('model-changed', this._onModelChanged);
      }
  },
  beforeUnmount() {
      if (this._onModelChanged) {
        mitt.off('model-changed', this._onModelChanged);
      }
  },

  computed: {
    main: () => useMain(),
    parser: () => new Parser(),
    fish_types: () => useFishType().getList,
    guano_types: () => useGuanoType().getList,
    package_types: () => usePackageType().getList,
    invoices_selected_length: function () {
      return this.invoices_selected.length;
    },
    invoices_print_selected_length: function () {
      return this.invoices_print_selected.length;
    },
    invoices_delete_selected_length: function () {
        return this.get_invoices_delete_selected_length(this)
    },
    items_selected_length: function () {
      return this.items_selected.length;
    },
    items_selected_set: function() {
      return new Set(this.items_selected);
    },
    filteredSlots: function() {
      const result = {};
      for (const name in this.$slots) {
        if (name !== 'item.data-table-select') {
          result[name] = this.$slots[name];
        }
      }
      return result;
    },
    items_selected_details_length : function () {
      if (this.is_neasted) {
        return this.items.reduce((a, i) => a + (this.items_selected_set.has(i.id) ? i.warehouse_stockable_tracking_number_operations.length + i.non_warehouse_stockable_operations.length : 0), 0)
      }
      return 0;
    },
    none_invoices_selected: function () {
      return this.items.filter(i => this.items_selected_set.has(i.id)).filter(e => e.allow_invoice && e.invoice_id == null).map(i => i.id);
    },
    invoices_selected: function () {
      return this.items.filter(i => this.items_selected_set.has(i.id)).filter(e => e.allow_invoice && e.invoice_id == null).map(i => i.id);
    },
    invoices_print_selected: function () {
      return this._invoices_print_selected(this)
    },
    min_date: function () {
      let date = _(this.invoices_selected.flatMap(i => this.items.find(item=> item.id == i))).sortBy("date").first()?.date;
      if (date) return new Date(date);
      return new Date();
    },
    get_invoice_invoicers_ids: function () {
      let invoicers_id = this.invoices_selected.flatMap(i => this.items.find(item=> item.id == i)[this.invoicer_name_prop]);

      let ids = _.uniq(invoicers_id).map(i => {
        const invoicer = this.invoicer.find(invoicer_id => invoicer_id.id == i);
        return {
          id: i,
          name: invoicer?.name || this.$t("n/a"),
        }
      });
      this.invoice.invoice_invoicer_ids = ids.map(e=>e.id);
      return ids;
    },
    invoice_filters_items: function () {
      return [
        {
          name: this.$t('non_posting_invoice'),
          value: "(allow_invoice == 0)",
          color:"info",
          icon:"mdi-printer-pos-cancel"
        },
        {
          name: this.$t('final_invoice'),
          value: "(allow_invoice == 1 and invoice_id >= 1)",
          color:"success",
          icon:"mdi-printer-check"
        },
        {
          name: this.$t('uninvoiced'),
          value: "(allow_invoice == 1 and invoice_id == 0)",
          color:"warning",
          icon:"mdi-printer-pos-cog"
        },
      ]
    },
    type_invoice_items: function () {
      return [
        {
          name:"local",
          color:"info",
          icon:"mdi-truck"
        },
        {
          name:"export",
          color:"warning",
          icon:"mdi-truck-delivery"
        },
      ]
    },

    visibleHeaders () {
      return this.headers.filter(h => !this.hiddenHeaderKeys.includes(h.key))
    },

    orderedVisibleHeaders () {
      return this.headerOrder.filter(h => !this.hiddenHeaderKeys.includes(h.key))
    },

    /* BASE FILTERS */
    baseFilteredItems () {
      const base = (this.items || []).filter(row =>
        Object.entries(this.filters || {}).every(([key, selected]) => {
          if (!selected || !selected.length) return true
          const val = row[key]

          if (val == null) return selected.includes(NULL_VALUE)

          if (Array.isArray(val)) {
            return val.some(v => selected.includes(v)) ||
                   (val.length === 0 && selected.includes(NULL_VALUE))
          }

          return selected.includes(val)
        })
      )

      return base.filter(e => {
        const expr = (this.invoice_filters || []).join(' or ')
        if (!expr.length) return true
        return this.parser.evaluate(expr, {
          invoice_id: e.invoice_id == null ? 0 : e.invoice_id,
          allow_invoice: e.allow_invoice
        })
      })
    },

    /* PROCESSED ITEMS: advanced filters applied and nested arrays pruned */
    processedItems () {
      const advanced = this.advanced_filters || {}
      const advKeys = Object.keys(advanced).filter(k => advanced[k] && advanced[k].length)
      if (!advKeys.length) return this.baseFilteredItems.map(r => ({ ...r }))

      const pathsToScan = []
      advKeys.forEach(k => {
        const rel = this.advanced_relations?.[k]
        if (!rel) return
        if (rel.paths && Array.isArray(rel.paths)) rel.paths.forEach(p => { if (!pathsToScan.includes(p)) pathsToScan.push(p) })
        if (rel.path && !pathsToScan.includes(rel.path)) pathsToScan.push(rel.path)
      })

      if (!pathsToScan.length) pathsToScan.push('warehouse_stockable_tracking_number_operations','non_warehouse_stockable_operations')

      const result = []

      for (const row of this.baseFilteredItems) {
        const cloned = { ...row }
        let hadAnyMatch = false
        for (const p of pathsToScan) {
          const arr = Array.isArray(row[p]) ? row[p] : []
          const matched = arr.filter(nested => this._nestedMatchesAdvancedFilters(nested, advanced))
          cloned[p] = matched
          if (matched.length) hadAnyMatch = true
        }
        if (hadAnyMatch) result.push(cloned)
      }

      return result
    },

    filteredForSelection () {
      return this.processedItems
    },

    sortedFilteredItems () {
      const arr = this.processedItems.slice()
      if (!this.sortOrders.length) return arr

      const orders = this.sortOrders.slice()

      const getComparable = (row, key) => {
        const val = row[key]
        if (this.relations && this.relations[key]) {
          const { source, label } = this.relations[key]
          const list = Array.isArray(source) ? source : (this[source] || [])
          if (Array.isArray(val)) {
            return val.map(id => list.find(i => i.id === id)?.[label] ?? '').join('|')
          }
          return list.find(i => i.id === val)?.[label] ?? (val == null ? '' : String(val))
        }

        if (Array.isArray(val)) return val.join('|')
        if (val == null) return ''
        return String(val)
      }

      arr.sort((a, b) => {
        for (const { key, dir } of orders) {
          const va = getComparable(a, key)
          const vb = getComparable(b, key)
          const na = parseFloat(va)
          const nb = parseFloat(vb)
          let cmp = 0
          if (!Number.isNaN(na) && !Number.isNaN(nb)) {
            cmp = na - nb
          } else {
            cmp = String(va).localeCompare(String(vb))
          }
          if (cmp !== 0) return dir === 'asc' ? cmp : -cmp
        }
        return 0
      })

      return arr
    },

    cachedSigma() {
      const result = {}
      const sigma_allowed = this.sigma || []
      const items = this.sortedFilteredItems || []
      
      sigma_allowed.forEach(s => {
        const key = s.name
        const paths = s.paths || []
        
        let total = 0
        for(let i=0; i<items.length; i++) {
          let rowTotal = 0
          for(let p=0; p<paths.length; p++) {
             const nestedArray = _.get(items[i], paths[p], [])
             for(let n=0; n<nestedArray.length; n++) {
                rowTotal += (+nestedArray[n][key] || 0)
             }
          }
          items[i][key] = rowTotal
          total += rowTotal
        }
        result[key] = this.main.formatDisplayNumber(total)
      })
      
      return result
    },

    cachedInvoiceTotals() {
      let invoiced = 0
      let none_invoiced = 0
      
      const items = this.processedItems || []
      for(let i=0; i<items.length; i++) {
         if (items[i].allow_invoice) {
            if (items[i].invoice_id != null) invoiced += (+items[i].total_price || 0)
            else none_invoiced += (+items[i].total_price || 0)
         }
      }
      
      return {
         invoiced: this.main.formatDisplayNumber(invoiced),
         none_invoiced: this.main.formatDisplayNumber(none_invoiced)
      }
    },

    cachedFilterOptions() {
      const result = {}
      this.headers.forEach(h => {
         const key = h.key
         if (this.filters && this.filters[key] !== undefined) {
            result[key] = this.filterOptions(key)
         }
      })
      return result
    },

    pinnedStyleHtml () {
      if (!this.pinnedCss) return ''
      return `<style>${this.pinnedCss}</style>`
    }
  },

  watch: {
    processedItems (value) {
      this.$emit('sync_items', value)
    },
    open_all: function (value) {
      if (value == true) {
        this.items_expanded.push(...this.sortedFilteredItems.map(i => i.id));
      } else {
        this.items_expanded = [];
      }
    },
    hiddenHeaderKeys () {
      this.debouncedComputePinnedCss()
      this.syncHeaderOrder()
    },
    pinnedHeaderKeys () {
      this.debouncedComputePinnedCss()
    },
    visibleHeaders () {
      this.$nextTick(() => {
        this.syncHeaderOrder()
        this.computePinnedCss()
      })
    },
    headers: {
      deep: true,
      handler () {
        this.$nextTick(() => this.syncHeaderOrder())
      }
    },
    date: {
      deep: true,
      handler (d) {
        if (d.start && d.end) this._fetchData()
      }
    },
    invoices_selected_length: function () {
      if(this.allow_invoice == false) return 0;
      if (this.invoices_selected_length) {
        this.invoice.date = moment(_.max(this.invoices_selected.map(e => this.items.find(i=>i.id == e).date))).format("YYYY-MM-DD");
      }
    }
  },

  methods: {
    async _fetchData () {
      this.loading = true
      this.items_selected = []

      await this.fetchData(this.date.start, this.date.end)
      .catch(err => {
        console.error(`Error fetching ${this.api_url}`, err)
      }).finally(() => {
        this.loading = false
        this.$nextTick(() => this.computePinnedCss())
      });
    },

    cancelInvoice: function () {
      this.items_selected = [];
    },
    
    submitInvoice: async function () {
      this.invoice.date = moment(this.invoice.date).format("YYYY-MM-DD");
      this.invoice.charge_ids = this.invoices_selected;
      await this.PostInvoice(this.invoice);
      this.items_selected = [];
    },

    syncHeaderOrder () {
      const currentKeys = this.headerOrder.map(h => h.key)
      const headerMap = {}
      this.headers.forEach(h => { headerMap[h.key] = h })
      const newOrder = []
      currentKeys.forEach(k => {
        if (!this.hiddenHeaderKeys.includes(k) && headerMap[k]) newOrder.push(headerMap[k])
      })
      this.visibleHeaders.forEach(h => {
        if (!newOrder.find(x => x.key === h.key)) newOrder.push(h)
      })
      const selectIdx = newOrder.findIndex(h => h.key === 'data-table-select')
      if (selectIdx > 0) {
        const sel = newOrder.splice(selectIdx, 1)[0]
        newOrder.unshift(sel)
      } else if (selectIdx === -1) {
        const selectProp = this.headers.find(h => h.key === 'data-table-select')
        if (selectProp) newOrder.unshift(selectProp)
      }
      this.headerOrder = newOrder
    },

    removeHeader (key) {
      if (!this.hiddenHeaderKeys.includes(key)) {
        this.hiddenHeaderKeys.push(key)
      }
    },

    resetHeaders () {
      this.hiddenHeaderKeys = []
      this.$nextTick(() => {
        this.syncHeaderOrder()
        this.computePinnedCss()
      })
    },

    selectAll () {
      this.items_selected =
        this.items_selected_length === this.filteredForSelection.length
          ? []
          : this.filteredForSelection.map(i => i.id)
    },

    toggleRowSelect(id) {
      const idx = this.items_selected.indexOf(id);
      if (idx === -1) {
        this.items_selected.push(id);
      } else {
        this.items_selected.splice(idx, 1);
      }
    },

    get_total(key) {
      const sigma_allowed = this.sigma || [];
      let sigma = sigma_allowed.find(s => s.name == key);
      const paths = sigma.paths || [];

      const total = _.sum(
        _.map(this.sortedFilteredItems || [], item => { 
          const total = _.sum(
            paths.map(path =>
              _.sumBy(_.get(item, path, []), o => +o[key] || 0)
            )
          );

          // overwrite parent value
          item[key] = total;
          return total;
        })
      );

      return this.main.formatDisplayNumber(total);

    },

    get_total_invoice () {
      return this.main.formatDisplayNumber(
        this.processedItems.filter(e=>e.allow_invoice && e.invoice_id != null).reduce((a, b) => a + (+b.total_price || 0), 0)
      )
    },

    get_total_none_invoice () {
      return this.main.formatDisplayNumber(
        this.processedItems.filter(e=>e.allow_invoice && e.invoice_id == null).reduce((a, b) => a + (+b.total_price || 0), 0)
      )
    },

    itemsFilteredExcept (exceptKey) {
      return this.items.filter(row => {
        const colOk = Object.entries(this.filters || {}).every(([key, selected]) => {
          if (key === exceptKey || !selected || !selected.length) return true
          const val = row[key]
          if (val == null) return selected.includes(NULL_VALUE)
          if (Array.isArray(val)) {
            return val.some(v => selected.includes(v)) ||
                   (val.length === 0 && selected.includes(NULL_VALUE))
          }
          return selected.includes(val)
        })
        if (!colOk) return false
        return true
      })
    },

    filterOptions (key) {
      const values = new Set()
      let hasNull = false
      this.itemsFilteredExcept(key).forEach(row => {
        const v = row[key]
        if (v == null || (Array.isArray(v) && !v.length)) hasNull = true
        else if (Array.isArray(v)) v.forEach(x => values.add(x))
        else values.add(v)
      })

      const options = []
      if (hasNull) options.push({ title: this.$t("n/a"), value: NULL_VALUE })

      if (this.relations?.[key]) {
        const { source, label } = this.relations[key]
        const list = Array.isArray(source) ? source : (this[source] || [])
        options.push(
          ...list
            .filter(i => values.has(i.id))
            .map(i => ({ title: i[label], value: i.id }))
        )
      } else {
        options.push(...[...values].map(v => ({ title: String(v), value: v })))
      }

      return options.sort((a, b) => String(a.title).localeCompare(String(b.title)))
    },

    normalizeStockableType (type) {
      if (!type && type !== 0) return type
      if (typeof type !== 'string') return type
      const parts = type.split('\\')
      return parts[parts.length - 1]
    },

    getStockableFromNested (nestedItem) {
      if (!nestedItem) return null

      const wstn = nestedItem.warehouse_stockable_tracking_number
      if (wstn && wstn.warehouse_stockable) {
        const ws = wstn.warehouse_stockable
        return {
          stockable_type: this.normalizeStockableType(ws.stockable_type ?? ws.type ?? nestedItem.stockable_type),
          stockable_id: ws.stockable_id ?? ws.id ?? nestedItem.stockable_id
        }
      }

      if (nestedItem.warehouse_stockable) {
        const ws = nestedItem.warehouse_stockable
        return {
          stockable_type: this.normalizeStockableType(ws.stockable_type ?? ws.type ?? nestedItem.stockable_type),
          stockable_id: ws.stockable_id ?? ws.id ?? nestedItem.stockable_id
        }
      }

      if (nestedItem.stockable) {
        const s = nestedItem.stockable
        return {
          stockable_type: this.normalizeStockableType(s.stockable_type ?? s.type ?? nestedItem.stockable_type),
          stockable_id: s.stockable_id ?? s.id ?? nestedItem.stockable_id
        }
      }

      if (nestedItem.stockable_type || nestedItem.stockable_id) {
        return {
          stockable_type: this.normalizeStockableType(nestedItem.stockable_type),
          stockable_id: nestedItem.stockable_id
        }
      }

      return null
    },

    // Resolve fish_family_id from a stockable (only for FishType)
    resolveFishFamilyIdFromStockable (stockable) {
      if (!stockable) return null
      const stype = this.normalizeStockableType(stockable.stockable_type)
      const sid = stockable.stockable_id
      if (!stype || !sid) return null
      if (stype !== 'FishType') return null
      // lookup fish_types store
      const ft = (this.fish_types || []).find(x => String(x.id) === String(sid))
      if (!ft) return null
      return ft.fish_family_id ?? ft.family_id ?? null
    },

    _nestedMatchesAdvancedFilters (nested, advancedFilters) {
      const activeKeys = Object.keys(advancedFilters || {}).filter(k => advancedFilters[k] && advancedFilters[k].length)
      if (!activeKeys.length) return true

      const stockable = this.getStockableFromNested(nested)
      const stype = stockable ? this.normalizeStockableType(stockable.stockable_type) : this.normalizeStockableType(nested.stockable_type)
      const sId = stockable ? stockable.stockable_id : nested.stockable_id
      // Resolve fish family using fish_types lookup if stockable is FishType
      const fishFamilyFromStockable = this.resolveFishFamilyIdFromStockable(stockable) || nested.fish_family_id

      return activeKeys.every(key => {
        const selected = advancedFilters[key]
        if (!selected || !selected.length) return true

        if (key === 'warehouse_id') {
          const wid = nested.warehouse_id ?? nested.warehouse_stockable_tracking_number?.warehouse_id ?? nested.warehouse_id
          return selected.includes(wid)
        }

        if (key === 'stockable_type') {
          if (!stype) return false
          const normalizedSelected = selected.map(s => this.normalizeStockableType(s))
          return normalizedSelected.includes(stype)
        }

        if (key === 'stockable_id') {
          return selected.some(sel => {
            if (typeof sel === 'string' && sel.includes('__')) {
              const [selType, selId] = sel.split('__')
              const normSelType = this.normalizeStockableType(selType)
              return (String(normSelType) === String(stype)) && (String(selId) === String(sId))
            }
            return String(sel) === String(sId)
          })
        }

        if (key === 'fish_family_id') {
          if (!stype) return false
          if (this.normalizeStockableType(stype) !== 'FishType') return false
          if (fishFamilyFromStockable == null) return false
          return selected.some(ff => String(ff) === String(fishFamilyFromStockable))
        }

        return true
      })
    },

    advancedFilterOptions (key) {
      const rel = this.advanced_relations?.[key]
      const valuesMap = new Map()

      const sourceRows = this.itemsFilteredExcept(key)
      const paths = (rel && (rel.paths || (rel.path ? [rel.path] : [])))
        || ['warehouse_stockable_tracking_number_operations','non_warehouse_stockable_operations']

      sourceRows.forEach(row => {
        paths.forEach(p => {
          const arr = Array.isArray(row[p]) ? row[p] : []
          arr.forEach(nested => {
            const stockable = this.getStockableFromNested(nested)

            if (key === 'warehouse_id') {
              const wid = nested.warehouse_id ?? nested.warehouse_stockable_tracking_number?.warehouse_id
              if (wid != null && !valuesMap.has(wid)) {
                const label = (() => {
                  if (rel?.source && Array.isArray(rel.source)) {
                    const found = rel.source.find(x => x.id === wid)
                    if (found) return found[rel.label] ?? found.name ?? String(wid)
                  }
                  return String(wid)
                })()
                valuesMap.set(wid, label)
              }
            }

            if (key === 'stockable_type') {
              const st = this.normalizeStockableType(stockable?.stockable_type ?? nested.stockable_type)
              if (st != null && !valuesMap.has(st)) {
                valuesMap.set(st, String(this.$t(st)))
              }
            }

            if (key === 'stockable_id') {
              const stype = this.normalizeStockableType(stockable?.stockable_type ?? nested.stockable_type)
              const sid = stockable?.stockable_id ?? nested.stockable_id
              if (stype != null && sid != null) {
                const combined = `${stype}__${sid}`;
                if (!valuesMap.has(combined)) {
                  let friendly = `${stype} ${sid}`;
                  let ft = {};
                  switch (stype) {
                    case "FishType":
                      ft = this.fish_types.find(f => String(f.id) === String(sid))
                      if (ft) friendly = ft[`name_${this.main.lang.code}`]                      
                    break;
                    case "GuanoType":
                      ft = this.guano_types.find(f => String(f.id) === String(sid))
                      if (ft) friendly = ft[`name_${this.main.lang.code}`]                      
                    break;
                    case "PackageType":
                      ft = this.package_types.find(f => String(f.id) === String(sid))
                      if (ft) friendly = ft[`name_${this.main.lang.code}`]                      
                    break;
                  }
                  valuesMap.set(combined, `${friendly}`)
                }
              }
            }

            if (key === 'fish_family_id') {
              // get fish family id by resolving fish type record
              const resolvedFishFamily = (() => {
                const stock = stockable || null
                const stype = this.normalizeStockableType(stock ? stock.stockable_type : nested.stockable_type)
                if (stype !== 'FishType') return null
                // sid:
                const sid = stock ? stock.stockable_id : nested.stockable_id
                if (!sid) return null
                const ft = (this.fish_types || []).find(x => String(x.id) === String(sid))
                if (!ft) return null
                return ft.fish_family_id ?? ft.family_id ?? null
              })()

              if (resolvedFishFamily != null && !valuesMap.has(resolvedFishFamily)) {
                if (rel?.source && Array.isArray(rel.source)) {
                  const found = rel.source.find(x => x.id === resolvedFishFamily)
                  const title = found ? (rel.label ? found[rel.label] : found.name) : String(resolvedFishFamily)
                  valuesMap.set(resolvedFishFamily, title)
                } else {
                  valuesMap.set(resolvedFishFamily, String(resolvedFishFamily))
                }
              }
            }
          })
        })
      })

      const options = []
      for (const [value, title] of valuesMap.entries()) {
        options.push({ title, value })
      }
      options.sort((a, b) => String(a.title).localeCompare(String(b.title)))
      return options
    },

    /* Sorting helpers, pinning, drag/drop, excel export, etc. (unchanged) */
    sortDir (key) {
      const o = this.sortOrders.find(s => s.key === key)
      return o ? o.dir : null
    },
    sortIndex (key) { const i = this.sortOrders.findIndex(s => s.key === key); return i === -1 ? null : i },
    sortIcon (key) {
      const dir = this.sortDir(key)
      if (dir === 'asc') return 'mdi-sort-ascending'
      if (dir === 'desc') return 'mdi-sort-descending'
      return 'mdi-swap-vertical'
    },
    sortTitle (key) {
      const dir = this.sortDir(key)
      if (!dir) return this.$t('no_sort_click_to_add_asc')
      return dir === this.$t('asc') ? this.$t('sorted_click_to_change_to_desc') : this.$t('sorted_desc_click_to_remove')
    },
    toggleSort (key) {
      const idx = this.sortOrders.findIndex(s => s.key === key)
      if (idx === -1) this.sortOrders.unshift({ key, dir: 'asc' })
      else if (this.sortOrders[idx].dir === 'asc') this.sortOrders.splice(idx, 1, { key, dir: 'desc' })
      else this.sortOrders.splice(idx, 1)
    },
    sortPriority (key) { return this.sortIndex(key) },

    togglePin (key) {
      const i = this.pinnedHeaderKeys.indexOf(key)
      if (i === -1) this.pinnedHeaderKeys.push(key)
      else this.pinnedHeaderKeys.splice(i, 1)
      this.$nextTick(() => this.computePinnedCss())
    },

    async computePinnedCss () {
      if (!this.pinnedHeaderKeys.length) { this.pinnedCss = ''; return }
      await nextTick()
      const root = this.$refs.tableRoot
      if (!root) { this.pinnedCss = ''; return }
      const ths = Array.from(root.querySelectorAll('thead tr th'))
      if (!ths.length) { this.pinnedCss = ''; return }
      const widths = ths.map(th => {
        const rect = th.getBoundingClientRect()
        return Math.max(1, Math.round(rect.width || th.offsetWidth || 0))
      })
      const headerBg = 'var(--table-pinned-header-bg, #ffffff)'
      const bodyBg = 'var(--table-pinned-body-bg, #f9f9fa)'
      const selectBg = 'var(--table-pinned-select-bg, #f1f1f1)'
      const headerShadow = 'var(--table-pinned-header-shadow, 2px 0 8px rgba(0,0,0,0.06))'
      const bodyShadow = 'var(--table-pinned-body-shadow, 1px 0 6px rgba(0,0,0,0.03))'

      const visibleKeys = this.orderedVisibleHeaders.map(h => h.key)

      const pinnedDomEntries = []
      for (const pinnedKey of this.pinnedHeaderKeys) {
        if (pinnedKey === 'data-table-select') {
          pinnedDomEntries.push({ key: pinnedKey, domIndex: 1, width: widths[0] || 56 })
          continue
        }
        const visibleIndex = visibleKeys.indexOf(pinnedKey)
        if (visibleIndex === -1) continue
        const domIndex = visibleIndex + 2
        pinnedDomEntries.push({ key: pinnedKey, domIndex, width: widths[domIndex - 1] || 56 })
      }

      if (!pinnedDomEntries.length) { this.pinnedCss = ''; return }

      let css = ''
      let cumLeft = 0
      let cumRight = 0
      for ( const pinnedDomEntrie of _.sortBy(pinnedDomEntries,'domIndex')) {
        const entry = pinnedDomEntrie
        const nth = entry.domIndex
        const left = Math.round(cumLeft)
        const right = Math.round(cumRight)
        css += `
          .table-scope thead tr th:nth-child(${nth}) {
            position: sticky;
            left: ${left}px;
            right: ${right}px;
            z-index: 1;
            background: ${headerBg};
            box-shadow: ${headerShadow};
            border-right: 1px solid rgba(0,0,0,0.06);
          }
          `
        css += `
          .table-scope tbody tr td:nth-child(${nth}) {
            position: sticky;
            left: ${left}px;
            right: ${right}px;
            z-index: 1;
            background: ${bodyBg};
            box-shadow: ${bodyShadow};
            border-right: 1px solid rgba(0,0,0,0.03);
          }
        `
        cumLeft += entry.width;
        cumRight -= 0;
      }

      css += `
.table-scope thead tr th.select-th {
  z-index: 6;
  background: ${selectBg};
}
.table-scope thead tr th, .table-scope tbody tr td {
  transition: left 0.12s;
}
`
      this.pinnedCss = css
    },

    debouncedComputePinnedCss: (function () {
      let timeout = null
      return function () {
        if (timeout) clearTimeout(timeout)
        timeout = setTimeout(() => {
          this.computePinnedCss()
          timeout = null
        }, 120)
      }
    })(),

    onDragStart (evt, key) {
      if (key === 'data-table-select') {
        evt.preventDefault(); return
      }
      try {
        evt.dataTransfer.effectAllowed = 'move'
        evt.dataTransfer.setData('text/plain', key)
      } catch (e) {}
      this.draggingKey = key
      const el = evt.currentTarget
      if (el) el.classList.add('dragging')
    },

    onDragOver (evt, targetKey) {
      const srcKey = this.draggingKey || (evt.dataTransfer && evt.dataTransfer.getData && evt.dataTransfer.getData('text/plain'))
      if (!srcKey || srcKey === targetKey) {
        this.dragOverKey = null
        return
      }
      if (targetKey === 'data-table-select') { this.dragOverKey = null; return }
      this.dragOverKey = targetKey
    },

    onDrop (evt, targetKey) {
      evt.preventDefault()
      const srcKey = evt.dataTransfer.getData('text/plain') || this.draggingKey
      if (!srcKey || srcKey === targetKey) {
        this.dragOverKey = null
        this.draggingKey = null
        return
      }
      const srcIdx = this.headerOrder.findIndex(h => h.key === srcKey)
      const tgtIdx = this.headerOrder.findIndex(h => h.key === targetKey)
      if (srcIdx === -1 || tgtIdx === -1) {
        this.dragOverKey = null
        this.draggingKey = null
        return
      }
      const [item] = this.headerOrder.splice(srcIdx, 1)
      const adjustedTgtIdx = srcIdx < tgtIdx ? tgtIdx  : tgtIdx
      this.headerOrder.splice(adjustedTgtIdx, 0, item)

      const si = this.headerOrder.findIndex(h => h.key === 'data-table-select')
      if (si > 0) {
        const s = this.headerOrder.splice(si, 1)[0]
        this.headerOrder.unshift(s)
      }

      this.dragOverKey = null
      this.draggingKey = null
      this.$nextTick(() => this.computePinnedCss())
    },

    onDragEnd (evt) {
      this.draggingKey = null
      this.dragOverKey = null
      const el = evt.currentTarget
      if (el) el.classList.remove('dragging')
    },

    resolveDisplayValue (row, key) {
      const val = row[key]

      if (this.relations && this.relations[key]) {
        const { source, label } = this.relations[key]
        const list = Array.isArray(source) ? source : (this[source] || [])
        if (Array.isArray(val)) {
          return val.map(id => {
            const found = list.find(i => i.id === id)
            return found ? (found[label] ?? '') : ''
          }).filter(Boolean).join(', ')
        }
        const found = list.find(i => i.id === val)
        return found ? (found[label] ?? '') : (val == null ? '' : String(val))
      }

      if (Array.isArray(val)) return val.join(', ')
      if (val == null) return ''
      return val
    },

    exportToExcel () {
      this._exportToExcel(this)
    },
    submitToinvoice: function () {
      let invoices_ids = this.items.filter(i => this.items_selected_set.has(i.id))
        .filter(e => ('invoice_id' in e) ? e.invoice_id != null : true)
        .map(e => ('invoice_id' in e) ? e.invoice_id : e.id); 
      this.$router.push({
        name: 'view_supplier_invoice',
        query: { ids: invoices_ids }
      })
    },
    deleteItems: function () {
      this.delete_items(this.none_invoices_selected);
      this.items_selected = [];
    },
    allowed_sigma(key) {
      const sigma_allowed = this.sigma || [];
      if (sigma_allowed.find(s=>s.name == key)) {
        return key;
      }
      return null;
    },
    rowProps: function (item) {
      if (this.items_selected_set.has(item.item.id)) {
        return {
          style:  {"background-color": "rgba(255, 130, 58, 0.516)"},
        }
      }
      if (item.item.allow_invoice == true && item.item.invoice_id != null) {
        return {
          style:  {"background-color": "rgba(0, 227, 150, 0.2)"},
        }
      }
      if (  item.item.allow_invoice == false) {
        return {
          style:  {"background-color": "rgba(104, 104, 104, 0.2)"},
        }
      }
      if ("invoice_id" in item.item  == false) {
        return {
          style:  {"background-color": "rgba(90, 185, 253, 0.1)"},
        }
      } else {
        return {
          style:  {"background-color": "rgba(254, 176, 25, 0.5)"},
        }
      }
    },
    addNewInvoiceTrackingNumber: function (event) {
      let inputValue = event.target.value.trim()
      if (inputValue && !this.invoice.tracking_numbers.includes(inputValue)) {
        if (inputValue.search(" ") > 0) {
          let inputs = inputValue.split(" ");
          inputs.forEach(input => {
            if (!this.invoice.tracking_numbers.find(n => n == input)) {
              this.invoice.tracking_numbers.push(input)
            }
          })
        } else {
          this.invoice.tracking_numbers.push(inputValue)
        }
      }
      inputValue = "";
      event.target.value = '';
    },

    /* ------------------------- NEW: exportToExcelDetail ------------------------- */
    exportToExcelDetail () {
      if (!this.items_selected || !this.items_selected_length) {
        console.warn('No rows selected for detailed export')
        return
      }

      const selectedParents = this.processedItems.filter(i => this.items_selected_set.has(i.id))
      const DETAIL_PATHS = [
        'warehouse_stockable_tracking_number_operations',
        'non_warehouse_stockable_operations'
      ]

      const rows = []

      selectedParents.forEach(parent => {
        DETAIL_PATHS.forEach(path => {
          const nestedArr = Array.isArray(parent[path]) ? parent[path] : []

          nestedArr.forEach(nested => {
            const stockable = this.getStockableFromNested(nested)
            const stockableType = stockable ? this.normalizeStockableType(stockable.stockable_type) : this.normalizeStockableType(nested.stockable_type)
            const stockableId = stockable?.stockable_id ?? nested.stockable_id ?? null

            // resolve friendly names
            let stockableName = ''
            let fishFamilyName = ''

            if (stockableType === 'FishType') {
              const ft = (this.fish_types || []).find(f => String(f.id) === String(stockableId))
              if (ft) {
                stockableName = ft[`name_${this.main.lang.code}`] ?? ft.name ?? String(stockableId)
                const fishFamilyId = ft.fish_family_id ?? ft.family_id ?? null
                if (fishFamilyId != null) {
                  const familySource = this.advanced_relations?.fish_family_id?.source
                  if (Array.isArray(familySource)) {
                    const found = familySource.find(x => String(x.id) === String(fishFamilyId))
                    fishFamilyName = found ? (this.advanced_relations?.fish_family_id?.label ? found[this.advanced_relations.fish_family_id.label] : found.name) : String(fishFamilyId)
                  } else {
                    fishFamilyName = String(fishFamilyId)
                  }
                }
              }
            } else if (stockableType === 'GuanoType') {
              const gt = (this.guano_types || []).find(g => String(g.id) === String(stockableId))
              if (gt) stockableName = gt[`name_${this.main.lang.code}`] ?? gt.name ?? String(stockableId)
            } else if (stockableType === 'PackageType') {
              const pt = (this.package_types || []).find(p => String(p.id) === String(stockableId))
              if (pt) stockableName = pt[`name_${this.main.lang.code}`] ?? pt.name ?? String(stockableId)
            } else {
              // fallback: use description if available, then provided fields
              stockableName = nested.description ?? nested.stockable_name ?? nested.stockable?.name ?? String(stockableId ?? '')
            }

            const warehouseId = nested.warehouse_id ?? nested.warehouse_stockable_tracking_number?.warehouse_id ?? ''
            const wstnTracking = Array.isArray(nested.warehouse_stockable_tracking_number?.tracking_numbers) ? nested.warehouse_stockable_tracking_number.tracking_numbers.join(',') : ''

            rows.push({
              parent: parent,
              path: path,
              nested: nested,
              resolved: {
                stockable_type: stockableType ?? nested.stockable_type ?? '',
                stockable_id: stockableId ?? '',
                stockable_name: stockableName ?? '',
                fish_family: fishFamilyName ?? '',
                warehouse_id: warehouseId,
                warehouse_tracking_numbers: wstnTracking
              }
            })
          })
        })
      })

      if (!rows.length) {
        console.warn('No nested data found to export')
        return
      }

      // Parent header titles (use visible headers real titles)
      const parentCols = this.orderedVisibleHeaders.filter(h => h.key !== 'data-table-select' && h.key !== 'data-table-expand')
      const parentTitles = parentCols.map(h => h.title ?? h.key)

      // Detail headers: use detail_headers prop to get real titles in correct order
      const detailKeys = (this.detail_headers || []).map(h => h.key)
      const detailTitles = (this.detail_headers || []).map(h => h.title ?? h.key)

      // Final headers
      const headerTitles = [...parentTitles, ...detailTitles]

      // Build AoA rows
      const aoa = [headerTitles]

      rows.forEach(({ parent, path, nested, resolved }) => {
        const parentValues = parentCols.map(h => {
          if (h.key === 'date') {
            return parent[h.key]
          }
          const v = this.resolveDisplayValue(parent, h.key)
          if (v === '') return ''
          const num = parseFloat(v)
          if (!Number.isNaN(num) && String(v).trim() !== '') return num
          return String(v)
        })

        const detailValues = detailKeys.map(k => {
          switch (k) {
            case 'classification':
              return nested.stockable_type ? this.$t(nested.stockable_type) : ''
            case 'product':
              return (nested.description ?? resolved.stockable_name) || this.main.getStockableName(nested.stockable_id, nested.stockable_type) || ''
            case 'product_family':
              return resolved.fish_family || this.main.getStockableFishFamily(nested.stockable_id, nested.stockable_type) || ''
            case 'warehouse':
              return this.main.getWarehouseName(resolved.warehouse_id) || ''
            case 'package_type_id':
              return this.main.getPackageName(nested.package_type_id) || ''
            case 'total_package_count':
              return Number(nested.total_package_count) || 0
            case 'unit_price':
              return Number(nested.unit_price) || 0
            case 'total_weight':
              return Number(nested.total_weight) || 0
            case 'total_price':
              return Number(nested.total_price) || 0
            case 'id':
              return nested.id || ''
            case 'date':
              return nested.date || ''
            default:
              // fallback to resolved or nested properties
              return resolved[k] ?? nested[k] ?? ''
          }
        })

        aoa.push([...parentValues, ...detailValues])
      })

      const ws = XLSX.utils.aoa_to_sheet(aoa)

      const wb = XLSX.utils.book_new()
      XLSX.utils.book_append_sheet(wb, ws, 'Detail Export')

      const dateColIndex = parentCols.findIndex(h => h.key === 'date')
      if (dateColIndex !== -1) {
        for (let r = 1; r <= selectedParents.length; r++) {
          const cellRef = XLSX.utils.encode_cell({ c: dateColIndex, r })
          const cell = ws[cellRef]
          if (!cell) continue
          if (cell.v instanceof Date) {
            cell.t = 'd'
            cell.z = this.main.date_format
          } else {
            const m = moment(cell.v)
            if (cell.v && typeof cell.v === 'string' && m.isValid()) {
              cell.t = 'd'
              cell.z = this.main.date_format
            }
          }
        } 
      }

      const filename = `export_charge_detail_${moment().format('YYYYMMDD_HHmmss')}.xlsx`
      XLSX.writeFile(wb, filename)
    }
    /* ------------------------- END exportToExcelDetail ------------------------- */
  }
}
</script>

<style scoped>
.table_size{
    width: 86vw !important;
}
.row_color{
  background-color: rgba(90, 185, 253, 0.1) !important;
}
.table-scope table {
  min-width: max-content;
}
.header-th { vertical-align: top; }
.select-th {
  min-width: 56px;
  max-width: 56px;
  width: 56px;
  white-space: nowrap;
}
.header-top {
  gap: 8px;
  align-items: center;
}
.header-title-text {
  white-space: nowrap;
  text-overflow: ellipsis;
  display: inline-block;
  max-width: 220px;
}
.header-bottom .header-filter,
.header-bottom .header-total,
.header-total {
  white-space: nowrap;
  text-overflow: ellipsis;
  max-width: 260px;
  font-family: 'JetBrains Mono', 'Roboto Mono', monospace !important;
  font-variant-numeric: tabular-nums !important;
  -webkit-font-feature-settings: "tnum" 1 !important;
  font-feature-settings: "tnum" 1 !important;
}
.header-actions {
  flex: 0 0 auto;
}
.flex-nowrap {
  flex-wrap: nowrap !important;
}
th {
  min-width: 80px;
}
.table-scope thead tr th, .table-scope tbody tr td {
  transition: left 0.12s;
  will-change: left;
}
.table-scope thead tr th[style*="position: sticky"], .table-scope tbody tr td[style*="position: sticky"] {
  -webkit-backface-visibility: hidden;
  backface-visibility: hidden;
}
.drag-handle {
  display: inline-flex;
  align-items: center;
  cursor: grab;
  user-select: none;
}
.drag-handle:active { cursor: grabbing; }
.dragging {
  opacity: 0.7;
}
.drag-over {
  outline: 3px dashed rgba(16, 110, 234, 0.22);
  outline-offset: -6px;
  transition: outline 0.08s;
}
.bg-v-d-t-v{
  background-color: rgba(49, 164, 251, 0.081);
}
.bg-summary{
        background-color: #6fc4f52d;
        background-image: linear-gradient(#0596f021 1px, transparent 1px), linear-gradient(90deg, #0596f021 1px, transparent 1px);
        background-size: 20px 20px;
}
</style>
