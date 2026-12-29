<template>
  <div class="audit-center pa-2 pa-sm-4 pb-16">
    <!-- 1. Hero Header (#7B1FA2 Purple Gradient) -->
    <div class="audit-hero mb-5 elevation-2">
      <div class="audit-hero-ambient"></div>
      <div class="audit-hero-inner pa-5 pa-sm-6">
        <div class="d-flex align-center justify-space-between flex-wrap ga-4">
          <div class="d-flex align-center ga-3 ga-sm-4 min-w-0">
            <div class="audit-hero-icon flex-shrink-0">
              <v-icon size="28" color="white">mdi-shield-search</v-icon>
            </div>
            <div class="min-w-0">
              <div class="d-flex align-center ga-2 flex-wrap">
                <h1 class="audit-hero-title text-white">{{ $t('audit_log_center') }}</h1>
                <v-chip size="x-small" color="white" variant="outlined" class="font-weight-bold audit-hero-badge">
                  {{ $t('audit_readonly_badge') }}
                </v-chip>
              </div>
              <div class="text-white text-caption mt-1" style="opacity: 0.88; line-height: 1.4;">
                {{ $t('audit_log_center_subtitle') }}
              </div>
            </div>
          </div>

          <div class="d-flex align-center ga-2 flex-wrap">
            <!-- Total Count Pill -->
            <v-chip variant="flat" size="small" class="audit-hero-pill font-weight-medium fnm-currency-num">
              <v-icon start size="14">mdi-format-list-numbered</v-icon>
              {{ formatInteger(auditStore.meta?.total || 0) }} {{ $t('audit_records_count') }}
            </v-chip>

            <!-- Last Updated Timestamp Pill -->
            <v-chip variant="flat" size="small" class="audit-hero-pill font-weight-medium fnm-currency-num">
              <v-icon start size="14">mdi-clock-check-outline</v-icon>
              {{ $t('audit_last_updated_short') }}: {{ formattedLastUpdated }}
            </v-chip>

            <!-- Live Sync Beacon -->
            <v-chip variant="flat" size="small" class="audit-hero-pill font-weight-medium">
              <span class="audit-ws-dot mr-2" :class="wsBeaconClass"></span>
              {{ wsBeaconLabel }}
            </v-chip>

            <!-- Manual Refresh Button -->
            <v-btn
              variant="flat"
              color="white"
              size="small"
              rounded="pill"
              prepend-icon="mdi-refresh"
              :loading="auditStore.refreshing"
              :disabled="!hasAnyAuditAccess"
              class="text-none font-weight-bold px-4"
              style="color: #4A148C;"
              @click="refreshAuditLogs"
            >
              {{ $t('refresh') }}
            </v-btn>
          </div>
        </div>
      </div>
    </div>

    <!-- 2. Restricted Access (403) State -->
    <v-card
      v-if="!hasAnyAuditAccess || auditStore.errorStatus === 403"
      class="rounded-xl border text-center py-14 px-6 mb-6"
      elevation="0"
    >
      <div class="audit-empty-icon mx-auto mb-4">
        <v-icon size="42" color="#7B1FA2">mdi-shield-lock-outline</v-icon>
      </div>
      <h2 class="text-h6 font-weight-bold text-high-emphasis mb-2">
        {{ $t('audit_restricted_title') }}
      </h2>
      <p class="text-body-2 text-medium-emphasis mx-auto mb-4" style="max-width: 500px;">
        {{ $t('audit_restricted_desc') }}
      </p>
      <v-btn
        variant="tonal"
        color="#7B1FA2"
        rounded="pill"
        prepend-icon="mdi-home-variant-outline"
        @click="navigateHome"
      >
        {{ $t('audit_back_home') }}
      </v-btn>
    </v-card>

    <template v-else>
      <!-- 3. Source Tabs + Scope Badges -->
      <v-card
        v-if="auditStore.permittedSources.length > 0"
        class="audit-command-card rounded-xl border mb-4"
        elevation="0"
      >
        <v-card-text class="pa-3 pa-sm-4 d-flex align-center justify-space-between flex-wrap ga-3">
          <div class="d-flex align-center ga-2 flex-wrap min-w-0">
            <SegmentedPillToggle
              :model-value="auditStore.activeSource || ''"
              :items="sourceToggleItems"
              color="#7B1FA2"
              :size="$vuetify.display.xs ? 'x-small' : 'small'"
              @update:model-value="onSourceChange"
            />
          </div>

          <div class="d-flex align-center ga-2 flex-wrap">
            <v-chip
              v-if="auditStore.activeSourceDescriptor?.tamper_evident"
              size="x-small"
              variant="tonal"
              color="success"
              prepend-icon="mdi-link-lock"
              class="font-weight-bold"
            >
              {{ $t('audit_tamper_evident_badge') }}
            </v-chip>
            <v-chip
              v-if="auditStore.activeSourceDescriptor?.immutable"
              size="x-small"
              variant="tonal"
              color="success"
              prepend-icon="mdi-lock-check-outline"
              class="font-weight-bold"
            >
              {{ $t('audit_immutable_badge') }}
            </v-chip>
            <v-chip
              v-if="auditStore.activeSource === 'ai_tool_calls' && !auditStore.activeSourceDescriptor?.can_view_all_actors"
              size="x-small"
              variant="tonal"
              color="#7B1FA2"
              prepend-icon="mdi-account-lock-outline"
              class="font-weight-bold"
            >
              {{ $t('audit_self_scoped_notice') }}
            </v-chip>
            <v-chip
              v-if="auditStore.activeSource === 'ai_tool_calls' && !auditStore.canViewSql"
              size="x-small"
              variant="tonal"
              color="#7B1FA2"
              prepend-icon="mdi-shield-lock-outline"
              class="font-weight-bold"
            >
              {{ $t('audit_sql_redacted_notice') }}
            </v-chip>
          </div>
        </v-card-text>
      </v-card>

      <!-- 4. Filter Command Card (AddCharge Input Styling + #7B1FA2 Accent) -->
      <v-card class="audit-command-card rounded-xl border mb-5" elevation="0">
        <v-card-text class="pa-4 pa-sm-5">
          <!-- Period Bar & Presets -->
          <div class="d-flex align-center justify-space-between flex-wrap ga-3 mb-4">
            <div class="d-flex align-center ga-3 min-w-0">
              <div class="audit-mini-icon flex-shrink-0">
                <v-icon size="20" color="#7B1FA2">mdi-calendar-filter-outline</v-icon>
              </div>
              <div class="min-w-0">
                <div class="d-flex align-center flex-wrap ga-2">
                  <span class="text-subtitle-2 font-weight-bold text-high-emphasis">
                    {{ $t('audit_period_scope') }}
                  </span>
                  <v-chip
                    size="x-small"
                    variant="tonal"
                    :color="auditStore.isDateRangeValid ? '#7B1FA2' : 'error'"
                    class="font-weight-bold fnm-currency-num"
                  >
                    {{ auditStore.dateSpanDays }} {{ $t('audit_days_selected') }}
                  </v-chip>
                </div>
                <div class="text-caption text-medium-emphasis mt-0-5 fnm-currency-num">
                  {{ formattedPeriodRange }}
                </div>
              </div>
            </div>

            <div class="d-flex align-center flex-wrap ga-2">
              <SegmentedPillToggle
                v-model="activePreset"
                :items="presetItems"
                color="#7B1FA2"
                :size="$vuetify.display.xs ? 'x-small' : 'small'"
                @change="applyPreset"
              />
              <v-btn
                size="small"
                rounded="pill"
                :variant="calendarExpanded ? 'flat' : 'outlined'"
                color="#7B1FA2"
                :class="['text-none font-weight-medium', { 'text-white': calendarExpanded }]"
                @click="calendarExpanded = !calendarExpanded"
              >
                <v-icon start size="15">{{ calendarExpanded ? 'mdi-chevron-up' : 'mdi-calendar-edit' }}</v-icon>
                {{ calendarExpanded ? $t('collapse_calendar') : $t('expand_calendar') }}
              </v-btn>
            </div>
          </div>

          <!-- Date Range Limit Warning -->
          <v-alert
            v-if="!auditStore.isDateRangeValid"
            variant="tonal"
            color="warning"
            rounded="lg"
            icon="mdi-calendar-alert"
            class="mb-4"
          >
            {{ $t('audit_date_range_exceeded') }}
          </v-alert>

          <!-- Expandable Inline VCalendar (DatePicker color="purple") -->
          <v-expand-transition>
            <div v-if="calendarExpanded" class="pt-3 pb-4 border-t border-b mb-4">
              <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-3">
                <span class="text-caption text-medium-emphasis d-flex align-center">
                  <v-icon size="15" color="#7B1FA2" class="mr-1">mdi-calendar-check-outline</v-icon>
                  {{ $t('audit_calendar_max_range_hint') }}
                </span>
                <v-btn
                  size="x-small"
                  variant="tonal"
                  color="#7B1FA2"
                  rounded="pill"
                  class="px-3 text-none font-weight-bold"
                  @click="calendarExpanded = false"
                >
                  <v-icon start size="14">mdi-check</v-icon>
                  {{ $t('done') }}
                </v-btn>
              </div>
              <DatePicker
                v-model.range="dateRangeModel"
                :is-dark="main.is_dark"
                mode="date"
                :locale="main.lang?.short || 'en'"
                :max-date="new Date()"
                expanded
                color="purple"
                :columns="$vuetify.display.mdAndUp ? 2 : 1"
              />
            </div>
          </v-expand-transition>

          <!-- AddCharge-Style Filter Inputs -->
          <v-row dense align="center">
            <!-- Header Search (max 80 chars) -->
            <v-col cols="12" sm="6" md="3">
              <v-text-field
                v-model="searchInput"
                :label="$t('search')"
                :placeholder="$t('audit_search_placeholder')"
                maxlength="80"
                density="compact"
                variant="outlined"
                rounded
                color="#7B1FA2"
                hide-details
                clearable
                prepend-inner-icon="mdi-magnify"
              />
            </v-col>

            <!-- Source-Scoped Actor Filter -->
            <v-col cols="12" sm="6" md="3">
              <v-autocomplete
                :model-value="auditStore.filters.actor_id"
                :items="actorOptions"
                :label="$t('audit_filter_actor')"
                density="compact"
                variant="outlined"
                rounded
                color="#7B1FA2"
                hide-details
                clearable
                prepend-inner-icon="mdi-account-search-outline"
                @update:model-value="(v) => onFilterChange({ actor_id: v || null })"
              />
            </v-col>

            <!-- Source-Specific Filters: GENERAL AUDIT -->
            <template v-if="auditStore.activeSource === 'general_audit'">
              <v-col cols="12" sm="6" md="2">
                <v-select
                  :model-value="auditStore.filters.action"
                  :items="actionOptions"
                  :label="$t('action')"
                  density="compact"
                  variant="outlined"
                  rounded
                  color="#7B1FA2"
                  hide-details
                  clearable
                  prepend-inner-icon="mdi-lightning-bolt-outline"
                  @update:model-value="(v) => onFilterChange({ action: v || null })"
                />
              </v-col>
              <v-col cols="12" sm="6" md="2">
                <v-autocomplete
                  :model-value="auditStore.filters.entity_type"
                  :items="entityTypeOptions"
                  :label="$t('audit_filter_entity_type')"
                  density="compact"
                  variant="outlined"
                  rounded
                  color="#7B1FA2"
                  hide-details
                  clearable
                  prepend-inner-icon="mdi-shape-outline"
                  @update:model-value="(v) => onFilterChange({ entity_type: v || null })"
                />
              </v-col>
            </template>

            <!-- Source-Specific Filters: AI MUTATIONS -->
            <template v-else-if="auditStore.activeSource === 'ai_mutations'">
              <v-col cols="12" sm="4" md="2">
                <v-select
                  :model-value="auditStore.filters.event_type"
                  :items="eventTypeOptions"
                  :label="$t('audit_filter_event_type')"
                  density="compact"
                  variant="outlined"
                  rounded
                  color="#7B1FA2"
                  hide-details
                  clearable
                  prepend-inner-icon="mdi-timeline-text-outline"
                  @update:model-value="(v) => onFilterChange({ event_type: v || null })"
                />
              </v-col>
              <v-col cols="6" sm="4" md="2">
                <v-select
                  :model-value="auditStore.filters.module_key"
                  :items="moduleKeyOptions"
                  :label="$t('audit_filter_module')"
                  density="compact"
                  variant="outlined"
                  rounded
                  color="#7B1FA2"
                  hide-details
                  clearable
                  prepend-inner-icon="mdi-view-module-outline"
                  @update:model-value="(v) => onFilterChange({ module_key: v || null })"
                />
              </v-col>
              <v-col cols="6" sm="4" md="2">
                <v-select
                  :model-value="auditStore.filters.result_status"
                  :items="resultStatusOptions"
                  :label="$t('status')"
                  density="compact"
                  variant="outlined"
                  rounded
                  color="#7B1FA2"
                  hide-details
                  clearable
                  prepend-inner-icon="mdi-check-decagram-outline"
                  @update:model-value="(v) => onFilterChange({ result_status: v || null })"
                />
              </v-col>
            </template>

            <!-- Source-Specific Filters: ACCOUNTING JOURNAL -->
            <template v-else-if="auditStore.activeSource === 'accounting_journal'">
              <v-col cols="12" sm="4" md="2">
                <v-select
                  :model-value="auditStore.filters.fiscal_year"
                  :items="fiscalYearOptions"
                  :label="$t('fiscal_year')"
                  density="compact"
                  variant="outlined"
                  rounded
                  color="#7B1FA2"
                  hide-details
                  clearable
                  prepend-inner-icon="mdi-calendar-range"
                  @update:model-value="(v) => onFilterChange({ fiscal_year: v || null })"
                />
              </v-col>
              <v-col cols="6" sm="4" md="2">
                <v-select
                  :model-value="auditStore.filters.journal_code"
                  :items="journalOptions"
                  :label="$t('audit_filter_journal')"
                  density="compact"
                  variant="outlined"
                  rounded
                  color="#7B1FA2"
                  hide-details
                  clearable
                  prepend-inner-icon="mdi-book-outline"
                  @update:model-value="(v) => onFilterChange({ journal_code: v || null })"
                />
              </v-col>
              <v-col cols="6" sm="4" md="2">
                <v-select
                  :model-value="auditStore.filters.status"
                  :items="entryStatusOptions"
                  :label="$t('status')"
                  density="compact"
                  variant="outlined"
                  rounded
                  color="#7B1FA2"
                  hide-details
                  clearable
                  prepend-inner-icon="mdi-check-decagram-outline"
                  @update:model-value="(v) => onFilterChange({ status: v || null })"
                />
              </v-col>
            </template>

            <!-- Source-Specific Filters: AI TOOL CALLS -->
            <template v-else-if="auditStore.activeSource === 'ai_tool_calls'">
              <v-col cols="12" sm="6" md="2">
                <v-select
                  :model-value="auditStore.filters.tool_name"
                  :items="toolNameOptions"
                  :label="$t('audit_filter_tool_name')"
                  density="compact"
                  variant="outlined"
                  rounded
                  color="#7B1FA2"
                  hide-details
                  clearable
                  prepend-inner-icon="mdi-console-line"
                  @update:model-value="(v) => onFilterChange({ tool_name: v || null })"
                />
              </v-col>
              <v-col cols="12" sm="6" md="2">
                <v-select
                  :model-value="auditStore.filters.status"
                  :items="toolStatusOptions"
                  :label="$t('status')"
                  density="compact"
                  variant="outlined"
                  rounded
                  color="#7B1FA2"
                  hide-details
                  clearable
                  prepend-inner-icon="mdi-check-decagram-outline"
                  @update:model-value="(v) => onFilterChange({ status: v || null })"
                />
              </v-col>
            </template>

            <!-- Per-Page & Reset Button -->
            <v-col
              cols="12"
              md="2"
              class="d-flex align-center justify-end ga-2 mt-1 mt-md-0"
            >
              <v-select
                :model-value="auditStore.filters.per_page"
                :items="perPageOptions"
                :label="$t('per_page')"
                density="compact"
                variant="outlined"
                rounded
                color="#7B1FA2"
                hide-details
                style="max-width: 120px;"
                @update:model-value="(v) => onFilterChange({ per_page: v || 25 })"
              />

              <v-btn
                v-if="hasActiveFilters"
                size="small"
                variant="tonal"
                color="warning"
                rounded="pill"
                prepend-icon="mdi-filter-remove-outline"
                class="text-none font-weight-bold"
                @click="resetAllFilters"
              >
                {{ $t('reset_filters') }}
              </v-btn>
            </v-col>
          </v-row>
        </v-card-text>
      </v-card>

      <!-- 5. Stale Data Banner -->
      <v-alert
        v-if="auditStore.stale && !auditStore.loading"
        variant="tonal"
        color="warning"
        rounded="xl"
        icon="mdi-sync-alert"
        class="mb-4"
      >
        <div class="d-flex align-center justify-space-between flex-wrap ga-2">
          <span class="text-body-2 font-weight-medium">{{ $t('audit_stale_banner') }}</span>
          <v-btn
            size="small"
            variant="flat"
            color="warning"
            rounded="pill"
            prepend-icon="mdi-refresh"
            :loading="auditStore.refreshing"
            @click="refreshAuditLogs"
          >
            {{ $t('refresh') }}
          </v-btn>
        </div>
      </v-alert>

      <!-- 6. Error Banner with Retry -->
      <v-alert
        v-if="auditStore.error && auditStore.errorStatus !== 403"
        variant="tonal"
        color="error"
        rounded="xl"
        icon="mdi-alert-circle-outline"
        class="mb-5"
      >
        <div class="d-flex align-center justify-space-between flex-wrap ga-3">
          <div>
            <div class="text-subtitle-2 font-weight-bold">{{ $t('audit_error_title') }}</div>
            <div class="text-caption">{{ translateStoreError(auditStore.error) }}</div>
          </div>
          <v-btn
            size="small"
            variant="flat"
            color="error"
            rounded="pill"
            prepend-icon="mdi-refresh"
            :loading="auditStore.loading || auditStore.refreshing"
            @click="refreshAuditLogs"
          >
            {{ $t('retry') }}
          </v-btn>
        </div>
      </v-alert>

      <!-- 7. Loading Skeleton -->
      <AuditSkeleton v-if="auditStore.loading && auditStore.logs.length === 0" />

      <!-- 8. Empty State (Filtered vs No Records) -->
      <v-card
        v-else-if="auditStore.sourcesLoaded && auditStore.permittedSources.length === 0"
        class="rounded-xl border text-center py-14 px-6 mb-6"
        elevation="0"
      >
        <div class="audit-empty-icon mx-auto mb-4">
          <v-icon size="40" color="#7B1FA2">mdi-shield-lock-outline</v-icon>
        </div>
        <h2 class="text-h6 font-weight-bold text-high-emphasis mb-2">
          {{ $t('audit_restricted_title') }}
        </h2>
        <p class="text-body-2 text-medium-emphasis mx-auto mb-4" style="max-width: 480px;">
          {{ $t('audit_restricted_desc') }}
        </p>
      </v-card>

      <v-card
        v-else-if="!auditStore.loading && !auditStore.error && auditStore.logs.length === 0"
        class="rounded-xl border text-center py-12 px-6 mb-6"
        elevation="0"
      >
        <div class="audit-empty-icon mx-auto mb-4">
          <v-icon size="38" color="#7B1FA2">
            {{ hasActiveFilters ? 'mdi-filter-off-outline' : 'mdi-shield-check-outline' }}
          </v-icon>
        </div>
        <h2 class="text-h6 font-weight-bold text-high-emphasis mb-2">
          {{ hasActiveFilters ? $t('audit_empty_filtered_title') : $t('audit_empty_title') }}
        </h2>
        <p class="text-body-2 text-medium-emphasis mx-auto mb-4" style="max-width: 460px;">
          {{ hasActiveFilters ? $t('audit_empty_filtered_desc') : $t('audit_empty_desc') }}
        </p>
        <v-btn
          v-if="hasActiveFilters"
          variant="tonal"
          color="warning"
          rounded="pill"
          prepend-icon="mdi-filter-remove-outline"
          @click="resetAllFilters"
        >
          {{ $t('clear_filters') }}
        </v-btn>
      </v-card>

      <!-- 9. Results View (Desktop Table + Mobile Cards) -->
      <v-card v-else-if="auditStore.logs.length > 0" class="rounded-xl border" elevation="0">
        <v-progress-linear v-if="auditStore.refreshing" indeterminate color="#7B1FA2" height="2" />

        <!-- Desktop / Tablet Table -->
        <div class="d-none d-md-block">
          <v-table density="comfortable" class="audit-table">
            <thead>
              <tr>
                <th class="text-left">#</th>
                <th class="text-left">{{ $t('audit_col_timestamp') }}</th>
                <th class="text-left">{{ $t('audit_col_actor') }}</th>
                <th class="text-left">{{ $t('audit_col_status_action') }}</th>
                <th class="text-left">{{ $t('audit_col_target') }}</th>
                <th class="text-left">{{ $t('audit_col_summary') }}</th>
                <th class="text-right">{{ $t('actions') }}</th>
              </tr>
            </thead>
            <tbody>
              <tr
                v-for="item in auditStore.logs"
                :key="`${item.source || auditStore.activeSource}-${item.id}`"
                class="audit-table-row cursor-pointer"
                @click="openRowDetail(item)"
              >
                <td class="text-caption font-weight-bold audit-mono">#{{ item.id }}</td>
                <td class="text-caption text-no-wrap">{{ formatDateTime(item.created_at) }}</td>
                <td class="text-body-2 font-weight-medium">
                  <v-chip
                    v-if="item.actor_name === REDACTED_SENTINEL"
                    size="x-small"
                    color="#7B1FA2"
                    variant="tonal"
                    prepend-icon="mdi-shield-lock-outline"
                  >
                    {{ $t('audit_redacted_value') }}
                  </v-chip>
                  <span v-else>{{ item.actor_name || $t('audit_system_actor') }}</span>
                </td>
                <td>
                  <div class="d-flex align-center ga-1 flex-wrap">
                    <v-chip
                      size="x-small"
                      variant="tonal"
                      :color="getStatusChipColor(item)"
                      class="font-weight-bold"
                    >
                      {{ getStatusLabel(item) }}
                    </v-chip>
                    <v-chip
                      v-if="item.is_immutable"
                      size="x-small"
                      variant="tonal"
                      color="success"
                      prepend-icon="mdi-lock-check-outline"
                    >
                      {{ $t('audit_immutable_badge') }}
                    </v-chip>
                  </div>
                </td>
                <td class="text-body-2">
                  <span class="font-weight-medium">{{ getTargetPrimary(item) }}</span>
                  <span v-if="getTargetSecondary(item)" class="text-caption text-medium-emphasis ml-1">
                    {{ getTargetSecondary(item) }}
                  </span>
                </td>
                <td class="text-caption text-medium-emphasis" style="max-width: 320px;">
                  <v-chip
                    v-if="getSummaryText(item) === REDACTED_SENTINEL"
                    size="x-small"
                    color="#7B1FA2"
                    variant="tonal"
                    prepend-icon="mdi-shield-lock-outline"
                  >
                    {{ $t('audit_redacted_value') }}
                  </v-chip>
                  <span v-else class="audit-summary-ellipsis">{{ getSummaryText(item) }}</span>
                </td>
                <td class="text-right">
                  <v-btn
                    size="x-small"
                    variant="tonal"
                    color="#7B1FA2"
                    rounded="pill"
                    prepend-icon="mdi-eye-outline"
                    class="text-none font-weight-bold"
                    @click.stop="openRowDetail(item)"
                  >
                    {{ $t('audit_view_detail') }}
                  </v-btn>
                </td>
              </tr>
            </tbody>
          </v-table>
        </div>

        <!-- Mobile Card List (< md) -->
        <div class="d-md-none pa-3 d-flex flex-column ga-3">
          <v-card
            v-for="item in auditStore.logs"
            :key="`mob-${item.source || auditStore.activeSource}-${item.id}`"
            variant="outlined"
            class="rounded-xl pa-3 audit-mobile-card"
            @click="openRowDetail(item)"
          >
            <div class="d-flex align-center justify-space-between ga-2 mb-2">
              <div class="d-flex align-center ga-2 flex-wrap">
                <span class="text-caption font-weight-bold audit-mono">#{{ item.id }}</span>
                <v-chip
                  size="x-small"
                  variant="tonal"
                  :color="getStatusChipColor(item)"
                  class="font-weight-bold"
                >
                  {{ getStatusLabel(item) }}
                </v-chip>
              </div>
              <span class="text-caption text-medium-emphasis">{{ formatDateTime(item.created_at) }}</span>
            </div>

            <div class="text-body-2 font-weight-bold mb-1">
              {{ getTargetPrimary(item) }}
              <span v-if="getTargetSecondary(item)" class="text-caption text-medium-emphasis ml-1">
                {{ getTargetSecondary(item) }}
              </span>
            </div>

            <div class="text-caption text-medium-emphasis mb-2">
              <v-icon size="13" color="#7B1FA2" class="mr-1">mdi-account-outline</v-icon>
              <span>{{ item.actor_name === REDACTED_SENTINEL ? $t('audit_redacted_value') : (item.actor_name || $t('audit_system_actor')) }}</span>
            </div>

            <div class="d-flex align-center justify-space-between ga-2 pt-2 border-t">
              <v-chip
                v-if="getSummaryText(item) === REDACTED_SENTINEL"
                size="x-small"
                color="#7B1FA2"
                variant="tonal"
                prepend-icon="mdi-shield-lock-outline"
              >
                {{ $t('audit_redacted_value') }}
              </v-chip>
              <span v-else class="text-caption text-medium-emphasis text-truncate">
                {{ getSummaryText(item) }}
              </span>

              <v-btn
                size="x-small"
                variant="tonal"
                color="#7B1FA2"
                rounded="pill"
                prepend-icon="mdi-eye-outline"
                class="text-none font-weight-bold flex-shrink-0"
                @click.stop="openRowDetail(item)"
              >
                {{ $t('audit_view_detail') }}
              </v-btn>
            </div>
          </v-card>
        </div>

        <!-- Server Pagination Footer -->
        <v-divider />
        <div class="pa-4 d-flex align-center justify-space-between flex-wrap ga-3">
          <div class="text-caption text-medium-emphasis fnm-currency-num">
            {{ $t('audit_pagination_summary', {
              total: formatInteger(auditStore.meta?.total ?? 0),
              page: auditStore.meta?.current_page ?? 1,
              pages: auditStore.meta?.last_page ?? 1
            }) }}
          </div>

          <v-pagination
            v-if="(auditStore.meta?.last_page || 1) > 1"
            :model-value="auditStore.meta?.current_page || 1"
            :length="auditStore.meta?.last_page || 1"
            :total-visible="5"
            density="compact"
            rounded="circle"
            color="#7B1FA2"
            :disabled="auditStore.loading || auditStore.refreshing"
            @update:model-value="onPageChange"
          />
        </div>
      </v-card>
    </template>

    <!-- 10. Read-Only Detail Dialog -->
    <AuditDetailDialog
      :open="auditStore.detailOpen"
      :source="auditStore.activeSource || ''"
      :log="auditStore.selectedLog"
      :loading="auditStore.detailLoading"
      :error="auditStore.detailError"
      :locale="activeLocale"
      @close="auditStore.closeDetail()"
      @retry="retryDetail"
    />

    <!-- Summary Snackbar -->
    <v-snackbar
      v-model="summarySnackbar.show"
      :timeout="6000"
      location="top right"
      color="surface"
      rounded="lg"
      elevation="12"
      min-width="340"
      max-width="430"
      @update:model-value="onSnackbarVisibilityChange"
    >
      <v-progress-linear
        :model-value="snackbarProgress"
        color="#7B1FA2"
        height="3"
        class="mb-2"
        rounded
      />
      <div class="d-flex align-center justify-space-between ga-2 mb-1">
        <div class="d-flex align-center min-w-0">
          <v-icon :color="summarySnackbar.iconColor || 'success'" class="mr-2 flex-shrink-0">
            {{ summarySnackbar.icon || 'mdi-check-circle' }}
          </v-icon>
          <span class="text-subtitle-2 font-weight-bold text-truncate">{{ summarySnackbar.title }}</span>
        </div>
        <v-chip
          v-if="summarySnackbar.isRemote"
          size="x-small"
          color="#7B1FA2"
          variant="flat"
          class="font-weight-bold text-white flex-shrink-0"
        >
          <v-icon start size="12">mdi-access-point</v-icon>
          {{ $t('realtime_update') }}
        </v-chip>
      </div>
      <v-divider v-if="summarySnackbar.detail || summarySnackbar.actor" class="my-2" />
      <div v-if="summarySnackbar.detail || summarySnackbar.actor" class="d-flex flex-column ga-1 text-caption">
        <div v-if="summarySnackbar.detail" class="text-medium-emphasis">
          <v-icon size="13" color="#7B1FA2" class="mr-1">mdi-sync</v-icon>
          {{ summarySnackbar.detail }}
        </div>
        <div v-if="summarySnackbar.actor" class="text-medium-emphasis">
          <v-icon size="13" color="#7B1FA2" class="mr-1">mdi-account-outline</v-icon>
          {{ $t('performed_by') }}: <strong>{{ summarySnackbar.actor }}</strong>
        </div>
      </div>
      <template #actions>
        <v-btn variant="text" size="small" icon="mdi-close" @click="closeSummarySnackbar" />
      </template>
    </v-snackbar>
  </div>
</template>

<script>
import { DatePicker } from 'v-calendar';
import 'v-calendar/style.css';
import mitt from '@/plugins/mitt.js';
import { useAuth } from '@/stores/Auth';
import { useMain } from '@/stores/Main';
import { usePwa } from '@/stores/pwa';
import {
  useAuditLogs,
  REDACTED_SENTINEL,
  ALLOWED_PER_PAGE,
  formatLocalYmd,
  hasAnyAuditPermission,
  computeAuthBindingKey,
  isRelevantAuditModelEvent,
} from '@/stores/AuditLogs';
import { extractWsPayload, getWsReconnectSeq, hasMissedWsSince } from '@/utils/wsTablePatch.js';
import SegmentedPillToggle from '@/components/common/SegmentedPillToggle.vue';
import { createSegmentedTabMixin } from '@/composables/useSegmentedTabRoute';
import AuditSkeleton from './AuditSkeleton.vue';
import AuditDetailDialog from './AuditDetailDialog.vue';

const AUDIT_VALID_SOURCES = ['general_audit', 'ai_mutations', 'accounting_journal', 'ai_tool_calls'];

function resolveAuditDefaultSource(vm) {
  const permitted = vm?.auditStore?.permittedSources || [];
  if (permitted.some((s) => s.key === 'general_audit')) return 'general_audit';
  return permitted[0]?.key || 'general_audit';
}

const auditTabMixin = createSegmentedTabMixin({
  routeNames: 'audit_logs',
  prop: null,
  defaultTab: (vm) => resolveAuditDefaultSource(vm),
  toQuery: (val, vm) => {
    const def = resolveAuditDefaultSource(vm);
    if (!val || val === 'general_audit' || val === def) return null;
    return AUDIT_VALID_SOURCES.includes(val) ? val : null;
  },
  fromQuery: (q, vm) => {
    const raw = String(q || '');
    if (AUDIT_VALID_SOURCES.includes(raw)) return raw;
    return resolveAuditDefaultSource(vm);
  },
  isAllowed: (val, vm) => {
    if (!AUDIT_VALID_SOURCES.includes(val)) return false;
    const permitted = vm?.auditStore?.permittedSources || [];
    if (permitted.length > 0) {
      return permitted.some((s) => s.key === val);
    }
    return true;
  },
  getTab: (vm) => vm.auditStore?.activeSource || resolveAuditDefaultSource(vm),
  setTab: (vm, val) => {
    const permitted = vm?.auditStore?.permittedSources || [];
    const target = permitted.some((s) => s.key === val) ? val : resolveAuditDefaultSource(vm);
    if (!target || target === vm.auditStore?.activeSource) return;
    vm.auditStore.setActiveSource(target);
    if (vm.auditStore.sourcesLoaded) {
      vm.auditStore.fetchLogs({ force: true });
    }
  },
});

export default {
  name: 'AuditLogCenter',
  mixins: [auditTabMixin],
  components: {
    DatePicker,
    SegmentedPillToggle,
    AuditSkeleton,
    AuditDetailDialog,
  },
  data() {
    return {
      REDACTED_SENTINEL,
      activePreset: '30d',
      calendarExpanded: false,
      searchInput: '',
      _searchDebounceTimer: null,
      _isActive: true,
      _wsRefreshTimer: null,
      _lastWsSeq: getWsReconnectSeq(),
      wsState: typeof window !== 'undefined' && window.Echo?.connector?.pusher?.connection?.state
        ? window.Echo.connector.pusher.connection.state
        : 'connected',
      summarySnackbar: {
        show: false,
        title: '',
        detail: '',
        actor: '',
        isRemote: false,
        icon: 'mdi-check-circle',
        iconColor: 'success',
      },
      snackbarProgress: 100,
      snackbarTimer: null,
    };
  },
  computed: {
    auth() { return useAuth(); },
    main() { return useMain(); },
    pwa() { return usePwa(); },
    auditStore() { return useAuditLogs(); },

    activeLocale() {
      return this.main.lang?.code || this.$i18n?.locale || 'en';
    },

    intlLocale() {
      const code = String(this.activeLocale).slice(0, 2);
      if (code === 'fr') return 'fr-FR';
      if (code === 'es') return 'es-ES';
      return 'en-US';
    },

    hasAnyAuditAccess() {
      return hasAnyAuditPermission(this.auth);
    },

    authBindingKey() {
      return computeAuthBindingKey(this.auth);
    },

    sourceToggleItems() {
      const icons = {
        general_audit: 'mdi-history',
        ai_mutations: 'mdi-robot-outline',
        accounting_journal: 'mdi-book-open-page-variant-outline',
        ai_tool_calls: 'mdi-console-line',
      };
      return (this.auditStore.permittedSources || []).map((src) => ({
        value: src.key,
        label: this.$t(`audit_source_${src.key}`),
        icon: icons[src.key] || 'mdi-shield-search',
      }));
    },

    presetItems() {
      return [
        { value: 'today', label: this.$t('today') },
        { value: '7d', label: this.$t('last_7_days') },
        { value: '30d', label: this.$t('audit_last_30_days') },
        { value: '90d', label: this.$t('last_90_days') },
      ];
    },

    perPageOptions() {
      return ALLOWED_PER_PAGE.map((n) => ({ title: String(n), value: n }));
    },

    actorOptions() {
      return (this.auditStore.actorsForActiveSource || []).map((actor) => ({
        title: actor.name || `#${actor.id}`,
        value: actor.id,
      }));
    },

    actionOptions() {
      return (this.auditStore.filterOptions?.actions || []).map((a) => ({ title: String(a), value: a }));
    },

    entityTypeOptions() {
      return (this.auditStore.filterOptions?.entity_types || []).map((t) => ({ title: String(t), value: t }));
    },

    eventTypeOptions() {
      return (this.auditStore.filterOptions?.event_types || []).map((e) => ({ title: String(e), value: e }));
    },

    moduleKeyOptions() {
      return (this.auditStore.filterOptions?.module_keys || []).map((m) => ({ title: String(m), value: m }));
    },

    resultStatusOptions() {
      return (this.auditStore.filterOptions?.result_statuses || []).map((s) => ({ title: String(s), value: s }));
    },

    fiscalYearOptions() {
      return (this.auditStore.filterOptions?.fiscal_years || []).map((y) => ({ title: String(y), value: y }));
    },

    journalOptions() {
      return (this.auditStore.filterOptions?.journals || []).map((j) => {
        if (j && typeof j === 'object') {
          return {
            title: j.label ? `${j.code} — ${j.label}` : String(j.code),
            value: j.code,
          };
        }
        return { title: String(j), value: j };
      });
    },

    entryStatusOptions() {
      return (this.auditStore.filterOptions?.entry_statuses || ['draft', 'validated']).map((s) => ({
        title: String(s),
        value: s,
      }));
    },

    toolNameOptions() {
      return (this.auditStore.filterOptions?.tool_names || []).map((t) => ({ title: String(t), value: t }));
    },

    toolStatusOptions() {
      return (this.auditStore.filterOptions?.tool_statuses || []).map((s) => ({ title: String(s), value: s }));
    },

    dateRangeModel: {
      get() {
        const s = this.auditStore.filters.date_from;
        const e = this.auditStore.filters.date_to;
        return {
          start: s ? new Date(`${s}T00:00:00`) : new Date(),
          end: e ? new Date(`${e}T00:00:00`) : new Date(),
        };
      },
      set(val) {
        if (!val?.start || !val?.end) return;
        const startYmd = formatLocalYmd(new Date(val.start));
        const endYmd = formatLocalYmd(new Date(val.end));
        this.activePreset = 'custom';
        this.auditStore.setFilters({ date_from: startYmd, date_to: endYmd, page: 1 });
        if (this.auditStore.isDateRangeValid) {
          this.auditStore.fetchLogs({ force: true });
        }
      },
    },

    hasActiveFilters() {
      const f = this.auditStore.filters;
      return Boolean(
        (this.searchInput && this.searchInput.trim()) ||
        (f.search && f.search.trim()) ||
        f.actor_id ||
        f.action ||
        f.entity_type ||
        f.event_type ||
        f.module_key ||
        f.result_status ||
        f.fiscal_year ||
        f.journal_code ||
        f.status ||
        f.tool_name ||
        this.activePreset !== '30d'
      );
    },

    formattedPeriodRange() {
      const startStr = this.auditStore.filters.date_from;
      const endStr = this.auditStore.filters.date_to;
      if (!startStr || !endStr) return '—';
      const fmt = new Intl.DateTimeFormat(this.intlLocale, {
        year: 'numeric',
        month: 'short',
        day: '2-digit',
      });
      const s = new Date(`${startStr}T00:00:00`);
      const e = new Date(`${endStr}T00:00:00`);
      const sTxt = Number.isNaN(s.getTime()) ? startStr : fmt.format(s);
      const eTxt = Number.isNaN(e.getTime()) ? endStr : fmt.format(e);
      return `${sTxt} → ${eTxt}`;
    },

    formattedLastUpdated() {
      if (!this.auditStore.lastUpdatedAt) return '--:--:--';
      const d = new Date(this.auditStore.lastUpdatedAt);
      if (Number.isNaN(d.getTime())) return String(this.auditStore.lastUpdatedAt);
      return new Intl.DateTimeFormat(this.intlLocale, {
        hour: '2-digit',
        minute: '2-digit',
        second: '2-digit',
      }).format(d);
    },

    wsBeaconClass() {
      if (!this.pwa.is_online || this.wsState === 'disconnected' || this.wsState === 'error') {
        return 'audit-ws-dot--offline';
      }
      if (this.wsState === 'connecting' || this.wsState === 'initialized') {
        return 'audit-ws-dot--connecting';
      }
      return 'audit-ws-dot--online';
    },

    wsBeaconLabel() {
      if (!this.pwa.is_online || this.wsState === 'disconnected' || this.wsState === 'error') {
        return this.$t('offline');
      }
      if (this.wsState === 'connecting' || this.wsState === 'initialized') {
        return this.$t('connecting');
      }
      return this.$t('realtime_sync_active');
    },
  },
  watch: {
    hasAnyAuditAccess: {
      immediate: true,
      handler(allowed) {
        if (!allowed) {
          this.auditStore.resetState();
        }
      },
    },
    authBindingKey(nextKey, prevKey) {
      if (nextKey === prevKey) return;
      const res = this.auditStore.syncWithAuth(this.auth);
      if (res.revoked) {
        if (this.$route?.name === 'audit_logs') {
          this.$router.replace({ name: 'index' }).catch(() => {});
        }
        return;
      }
      if (res.changed && this._isActive) {
        this.loadInitialData(true);
      }
    },
    searchInput(val) {
      if (this._searchDebounceTimer) {
        clearTimeout(this._searchDebounceTimer);
      }
      this._searchDebounceTimer = setTimeout(() => {
        this._searchDebounceTimer = null;
        const nextSearch = String(val || '').trim().slice(0, 80);
        if (nextSearch === (this.auditStore.filters.search || '')) return;
        this.auditStore.setFilters({ search: nextSearch, page: 1 });
        this.auditStore.fetchLogs({ force: true });
      }, 350);
    },
  },
  async mounted() {
    this._isActive = true;
    mitt.on('model-changed', this.onModelChanged);
    if (typeof window !== 'undefined') {
      window.addEventListener('websocket:status', this.onWsStatusEvent);
    }

    const authCheck = this.auditStore.syncWithAuth(this.auth);
    if (authCheck.revoked) {
      return;
    }

    await this.loadInitialData(false);
  },
  activated() {
    this._isActive = true;
    const authCheck = this.auditStore.syncWithAuth(this.auth);
    if (authCheck.revoked) {
      this.$router.replace({ name: 'index' }).catch(() => {});
      return;
    }
    if (authCheck.changed || this.auditStore.stale || hasMissedWsSince(this._lastWsSeq)) {
      this._lastWsSeq = getWsReconnectSeq();
      this.auditStore.fetchLogs({ force: true, silent: true });
    }
  },
  deactivated() {
    this._isActive = false;
    if (this._wsRefreshTimer) {
      clearTimeout(this._wsRefreshTimer);
      this._wsRefreshTimer = null;
      this.auditStore.markStale();
    }
  },
  beforeUnmount() {
    this._isActive = false;
    if (this._searchDebounceTimer) {
      clearTimeout(this._searchDebounceTimer);
      this._searchDebounceTimer = null;
    }
    if (this._wsRefreshTimer) {
      clearTimeout(this._wsRefreshTimer);
      this._wsRefreshTimer = null;
    }
    this.closeSummarySnackbar();
    mitt.off('model-changed', this.onModelChanged);
    if (typeof window !== 'undefined') {
      window.removeEventListener('websocket:status', this.onWsStatusEvent);
    }
  },
  methods: {
    async loadInitialData(force = false) {
      await this.auditStore.fetchSources({ force });
      const qTab = String(this.$route?.query?.tab || '');
      if (
        this.$route?.name === 'audit_logs' &&
        qTab &&
        this.auditStore.permittedSources.some((s) => s.key === qTab) &&
        qTab !== this.auditStore.activeSource
      ) {
        this.auditStore.setActiveSource(qTab);
      }
      if (this.auditStore.activeSource) {
        await this.auditStore.fetchLogs({ force });
      }
    },

    navigateHome() {
      this.$router.replace({ name: 'index' }).catch(() => {});
    },

    onWsStatusEvent(event) {
      const state = event?.detail?.state;
      if (state) this.wsState = state;
    },

    translateStoreError(err) {
      if (this.$te && this.$te(err)) return this.$t(err);
      return String(err || this.$t('audit_error_generic'));
    },

    onSourceChange(sourceKey) {
      if (!sourceKey || sourceKey === this.auditStore.activeSource) return;
      this.pushSegmentedTab(sourceKey);
    },

    applyPreset(preset) {
      this.activePreset = preset;
      const now = new Date();
      let start = new Date(now.getFullYear(), now.getMonth(), now.getDate() - 29);
      if (preset === 'today') {
        start = new Date(now.getFullYear(), now.getMonth(), now.getDate());
      } else if (preset === '7d') {
        start = new Date(now.getFullYear(), now.getMonth(), now.getDate() - 6);
      } else if (preset === '90d') {
        start = new Date(now.getFullYear(), now.getMonth(), now.getDate() - 89);
      }
      this.auditStore.setFilters({
        date_from: formatLocalYmd(start),
        date_to: formatLocalYmd(now),
        page: 1,
      });
      this.auditStore.fetchLogs({ force: true });
    },

    onFilterChange(partial) {
      this.auditStore.setFilters(partial);
      if (this.auditStore.isDateRangeValid) {
        this.auditStore.fetchLogs({ force: true });
      }
    },

    onPageChange(page) {
      this.auditStore.setFilters({ page });
      this.auditStore.fetchLogs({ force: true });
    },

    resetAllFilters() {
      if (this._searchDebounceTimer) {
        clearTimeout(this._searchDebounceTimer);
        this._searchDebounceTimer = null;
      }
      this.searchInput = '';
      this.activePreset = '30d';
      this.auditStore.resetFilters();
      this.auditStore.fetchLogs({ force: true });
    },

    async refreshAuditLogs() {
      if (!this.hasAnyAuditAccess) return;
      if (!this.auditStore.sourcesLoaded) {
        await this.auditStore.fetchSources({ force: true });
      }
      const payload = await this.auditStore.fetchLogs({ force: true });
      if (payload) {
        this.showSummarySnackbar({
          title: this.$t('audit_refreshed_snackbar_title'),
          detail: `${this.$t(`audit_source_${this.auditStore.activeSource}`)} • ${this.formatInteger(this.auditStore.meta?.total ?? 0)} ${this.$t('audit_records_count')}`,
          isRemote: false,
        });
      }
    },

    openRowDetail(item) {
      this.auditStore.openDetail(item);
    },

    retryDetail() {
      if (this.auditStore.selectedLog?.id) {
        this.auditStore.fetchDetail(this.auditStore.activeSource, this.auditStore.selectedLog.id);
      }
    },

    onModelChanged(data) {
      if (!data) return;
      const { model, action, isLocal } = extractWsPayload(data);
      const normalizedModel = String(model || '').split(/[\\/]/).pop().trim();

      // Strict per-source & per-module explicit permission check
      if (!isRelevantAuditModelEvent(normalizedModel, this.auth, this.auditStore.activeSource)) {
        return;
      }

      if (!this._isActive) {
        this.auditStore.markStale();
        return;
      }

      if (this._wsRefreshTimer) {
        clearTimeout(this._wsRefreshTimer);
      }

      const actor = data.user_name || '';
      this._wsRefreshTimer = setTimeout(async () => {
        this._wsRefreshTimer = null;
        if (!this._isActive || !this.hasAnyAuditAccess) return;
        const payload = await this.auditStore.fetchLogs({ force: true, silent: true });
        if (payload && !isLocal) {
          this.showSummarySnackbar({
            title: this.$t('audit_ws_synced_title'),
            detail: this.$t('audit_ws_synced_detail', {
              model: normalizedModel,
              action: action || 'updated',
            }),
            actor,
            isRemote: true,
          });
        }
      }, 450);
    },

    getStatusLabel(item) {
      return item?.action || item?.result_status || item?.event_type || item?.status || '—';
    },

    getStatusChipColor(item) {
      const raw = String(this.getStatusLabel(item) || '').toLowerCase();
      if (['created', 'executed', 'succeeded', 'success', 'validated', 'completed'].includes(raw)) {
        return 'success';
      }
      if (['updated', 'draft', 'pending', 'proposed'].includes(raw)) {
        return 'warning';
      }
      if (['deleted', 'failed', 'error', 'rejected', 'denied', 'reversed'].includes(raw)) {
        return 'error';
      }
      return '#7B1FA2';
    },

    getTargetPrimary(item) {
      if (!item) return '—';
      const src = item.source || this.auditStore.activeSource;
      if (src === 'general_audit') {
        return item.entity_type || '—';
      }
      if (src === 'ai_mutations') {
        return [item.module_key, item.action_name].filter(Boolean).join(' • ') || item.target_type || '—';
      }
      if (src === 'accounting_journal') {
        return [item.journal_code, item.general_account_code].filter(Boolean).join(' • ') || '—';
      }
      if (src === 'ai_tool_calls') {
        return item.tool_name || '—';
      }
      return '—';
    },

    getTargetSecondary(item) {
      if (!item) return '';
      const src = item.source || this.auditStore.activeSource;
      if (src === 'general_audit' && item.entity_id !== null && item.entity_id !== undefined) {
        return `#${item.entity_id}`;
      }
      if (src === 'ai_mutations' && item.target_id !== null && item.target_id !== undefined) {
        return `#${item.target_id}`;
      }
      if (src === 'accounting_journal' && item.entry_number !== null && item.entry_number !== undefined) {
        return `#${item.entry_number}/${item.line_number ?? 1}`;
      }
      if (src === 'ai_tool_calls' && item.duration_ms !== null && item.duration_ms !== undefined) {
        return `${this.formatInteger(item.duration_ms)} ms`;
      }
      return '';
    },

    getSummaryText(item) {
      if (!item) return '—';
      const src = item.source || this.auditStore.activeSource;
      if (src === 'general_audit') {
        if (typeof item.summary === 'string') {
          return item.summary || '—';
        }
        if (item.summary && typeof item.summary === 'object') {
          const count = Number(item.summary.changed_count ?? 0);
          if (!Number.isFinite(count) || count <= 0) {
            return '—';
          }
          const keys = Array.isArray(item.summary.changed_keys)
            ? item.summary.changed_keys
                .filter((k) => k !== null && k !== undefined && String(k).trim() !== '')
                .map(String)
            : [];
          if (keys.length > 0) {
            return this.$t('audit_changed_fields_summary', {
              count,
              keys: keys.join(', '),
            });
          }
          if (this.$te && this.$te('audit_changed_fields_count')) {
            return this.$t('audit_changed_fields_count', { count });
          }
          return this.$t('audit_changed_fields_summary', {
            count,
            keys: '—',
          });
        }
        return '—';
      }
      if (src === 'ai_mutations') {
        return item.audit_ref || item.target_type || '—';
      }
      if (src === 'accounting_journal') {
        if (item.label === REDACTED_SENTINEL) return REDACTED_SENTINEL;
        const amounts = `${this.formatNumber(item.debit)} / ${this.formatNumber(item.credit)}`;
        return item.label ? `${item.label} (${amounts})` : amounts;
      }
      if (src === 'ai_tool_calls') {
        return item.model_id || item.agent_run_id || '—';
      }
      return '—';
    },

    formatDateTime(val) {
      if (!val) return '—';
      const d = new Date(val);
      if (Number.isNaN(d.getTime())) return String(val);
      return new Intl.DateTimeFormat(this.intlLocale, {
        year: 'numeric',
        month: 'short',
        day: '2-digit',
        hour: '2-digit',
        minute: '2-digit',
      }).format(d);
    },

    formatInteger(val) {
      const num = Number(val ?? 0);
      if (!Number.isFinite(num)) return '0';
      return new Intl.NumberFormat(this.intlLocale, { maximumFractionDigits: 0 }).format(num);
    },

    formatNumber(val) {
      if (val === null || val === undefined || val === '') return '0.00';
      const num = Number(val);
      if (!Number.isFinite(num)) return String(val);
      return new Intl.NumberFormat(this.intlLocale, {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
      }).format(num);
    },

    showSummarySnackbar({ title, detail = '', actor = '', isRemote = false, icon = 'mdi-check-circle', iconColor = 'success' }) {
      this.closeSummarySnackbar();
      this.summarySnackbar = {
        show: true,
        title,
        detail,
        actor,
        isRemote,
        icon,
        iconColor,
      };
      this.snackbarProgress = 100;
      this.snackbarTimer = setInterval(() => {
        this.snackbarProgress -= 1.67;
        if (this.snackbarProgress <= 0) {
          this.closeSummarySnackbar();
        }
      }, 100);
    },

    onSnackbarVisibilityChange(val) {
      if (!val) {
        this.closeSummarySnackbar();
      }
    },

    closeSummarySnackbar() {
      if (this.snackbarTimer) {
        clearInterval(this.snackbarTimer);
        this.snackbarTimer = null;
      }
      this.summarySnackbar.show = false;
    },
  },
};
</script>

<style scoped>
.audit-center {
  max-width: 1560px;
  margin: 0 auto;
}

.audit-hero {
  position: relative;
  border-radius: 20px;
  background: linear-gradient(135deg, #4A148C 0%, #7B1FA2 45%, #AB47BC 100%);
  overflow: hidden;
}

.audit-hero-ambient {
  position: absolute;
  inset: 0;
  background: radial-gradient(circle at 85% 20%, rgba(255, 255, 255, 0.16), transparent 55%);
  pointer-events: none;
}

.audit-hero-inner {
  position: relative;
  z-index: 1;
}

.audit-hero-icon {
  width: 52px;
  height: 52px;
  border-radius: 14px;
  background: rgba(255, 255, 255, 0.18);
  backdrop-filter: blur(6px);
  border: 1px solid rgba(255, 255, 255, 0.25);
  display: flex;
  align-items: center;
  justify-content: center;
}

.audit-hero-title {
  font-size: 20px;
  font-weight: 800;
  letter-spacing: 0.2px;
  line-height: 1.25;
}

.audit-hero-badge {
  border-color: rgba(255, 255, 255, 0.4) !important;
}

.audit-hero-pill {
  background: rgba(255, 255, 255, 0.18) !important;
  color: #ffffff !important;
  backdrop-filter: blur(6px);
}

.audit-ws-dot {
  width: 8px;
  height: 8px;
  border-radius: 50%;
  display: inline-block;
}

.audit-ws-dot--online {
  background: #4ade80;
  box-shadow: 0 0 8px rgba(74, 222, 128, 0.85);
}

.audit-ws-dot--connecting {
  background: #facc15;
}

.audit-ws-dot--offline {
  background: #f87171;
}

.audit-command-card {
  border-color: rgba(var(--v-theme-on-surface), 0.09) !important;
}

.audit-mini-icon {
  width: 38px;
  height: 38px;
  border-radius: 10px;
  background: rgba(123, 31, 162, 0.11);
  border: 1px solid rgba(123, 31, 162, 0.22);
  display: flex;
  align-items: center;
  justify-content: center;
}

.audit-empty-icon {
  width: 74px;
  height: 74px;
  border-radius: 50%;
  background: rgba(123, 31, 162, 0.1);
  display: flex;
  align-items: center;
  justify-content: center;
}

.audit-table-row:hover {
  background: rgba(123, 31, 162, 0.04);
}

.audit-mobile-card {
  border-color: rgba(var(--v-theme-on-surface), 0.1) !important;
}

.audit-summary-ellipsis {
  display: block;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.audit-mono {
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
}
</style>
