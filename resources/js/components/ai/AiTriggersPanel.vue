<template>
  <div
    class="ai-triggers-panel ai-panel-container d-flex flex-column h-100 min-h-0"
    :class="isDark ? 'ai-triggers-panel--dark' : 'ai-triggers-panel--light'"
  >
    <!-- Pinned Top Toolbar -->
    <header class="ai-triggers-toolbar flex-shrink-0">
      <div class="ai-triggers-toolbar-lead min-w-0">
        <div class="ai-trigger-hero-badge d-flex align-center justify-center rounded-lg flex-shrink-0">
          <v-icon size="19" color="white">mdi-radar</v-icon>
        </div>

        <div class="min-w-0 flex-grow-1">
          <div class="d-flex align-center ga-2 min-w-0 flex-wrap">
            <h2 class="ai-triggers-heading text-truncate">
              {{ $t('ai_triggers_title') }}
            </h2>
            <span class="ai-triggers-active-pill ai-tabular-nums flex-shrink-0">
              <span
                class="ai-triggers-active-dot"
                :class="activeCount > 0 ? 'ai-triggers-active-dot--live' : 'ai-triggers-active-dot--idle'"
              />
              {{ $t('ai_trigger_active_pill', { count: activeCount }) }}
            </span>
          </div>
          <p class="ai-triggers-subtitle text-truncate ma-0">
            {{ $t('ai_triggers_subtitle') }}
          </p>
        </div>
      </div>

      <div class="ai-triggers-toolbar-actions flex-shrink-0">
        <v-btn
          size="small"
          variant="tonal"
          color="#42A5F5"
          rounded="pill"
          class="ai-trigger-btn ai-triggers-refresh-btn text-none font-weight-semibold"
          :loading="loading"
          :title="$t('refresh')"
          :aria-label="$t('refresh')"
          @click="store.fetchTriggers()"
        >
          <v-icon size="16">mdi-refresh</v-icon>
          <span class="ai-triggers-btn-label ms-1">{{ $t('refresh') }}</span>
        </v-btn>

        <v-btn
          size="small"
          variant="flat"
          color="#42A5F5"
          rounded="pill"
          class="ai-trigger-btn text-white font-weight-bold text-none px-3"
          prepend-icon="mdi-plus"
          @click="openCreateDialog"
        >
          {{ $t('ai_trigger_new') }}
        </v-btn>
      </div>
    </header>

    <!-- Scrollable Workspace Body -->
    <div class="ai-triggers-scroll ai-panel-scroll ai-scroll-pane flex-grow-1 min-h-0">
      <!-- Loading Skeleton -->
      <AiSkeletonLoaders
        v-if="loading && triggers.length === 0"
        variant="triggers"
        :count="3"
        class="flex-shrink-0"
      />

      <template v-else>
        <!-- Interactive KPI Strip -->
        <div class="ai-triggers-kpi-grid">
          <button
            type="button"
            class="ai-trigger-kpi-card ai-trigger-kpi-card--blue ai-trigger-btn"
            :class="{ 'ai-trigger-kpi-card--selected': statusFilter === 'all' }"
            @click="statusFilter = 'all'"
          >
            <span class="ai-trigger-kpi-label text-truncate">{{ $t('ai_triggers_total') }}</span>
            <span class="ai-trigger-kpi-value ai-tabular-nums" style="color: #42A5F5;">
              {{ triggers.length }}
            </span>
          </button>

          <button
            type="button"
            class="ai-trigger-kpi-card ai-trigger-kpi-card--success ai-trigger-btn"
            :class="{ 'ai-trigger-kpi-card--selected': statusFilter === 'active' }"
            @click="statusFilter = statusFilter === 'active' ? 'all' : 'active'"
          >
            <span class="ai-trigger-kpi-label text-truncate">{{ $t('ai_triggers_active') }}</span>
            <span class="ai-trigger-kpi-value ai-tabular-nums text-success">
              {{ activeCount }}
            </span>
          </button>

          <button
            type="button"
            class="ai-trigger-kpi-card ai-trigger-kpi-card--warning ai-trigger-btn"
            :class="{ 'ai-trigger-kpi-card--selected': statusFilter === 'fired' }"
            @click="statusFilter = statusFilter === 'fired' ? 'all' : 'fired'"
          >
            <span class="ai-trigger-kpi-label text-truncate">{{ $t('ai_triggers_fired') }}</span>
            <span class="ai-trigger-kpi-value ai-tabular-nums text-warning">
              {{ totalFiredCount }}
            </span>
          </button>
        </div>

        <!-- Search + Quick Status Filter Bar -->
        <div v-if="triggers.length > 0" class="ai-triggers-filter-row">
          <v-text-field
            v-model="searchQuery"
            :placeholder="$t('ai_triggers_search')"
            density="compact"
            variant="outlined"
            rounded
            color="#42A5F5"
            hide-details
            clearable
            prepend-inner-icon="mdi-magnify"
            class="ai-input-outlined text-ai-input ai-triggers-search-input"
          />

          <div class="ai-triggers-status-pills" role="tablist">
            <button
              v-for="opt in statusFilterOptions"
              :key="opt.value"
              type="button"
              role="tab"
              :aria-selected="statusFilter === opt.value"
              class="ai-triggers-filter-pill ai-trigger-btn"
              :class="{ 'ai-triggers-filter-pill--active': statusFilter === opt.value }"
              @click="statusFilter = opt.value"
            >
              <span>{{ opt.label }}</span>
              <span class="ai-triggers-filter-count ai-tabular-nums">{{ opt.count }}</span>
            </button>
          </div>
        </div>

        <!-- Empty State -->
        <div
          v-if="filteredTriggers.length === 0"
          class="ai-triggers-empty ai-card-surface rounded-xl pa-6 text-center"
        >
          <div class="ai-triggers-empty-orb mx-auto mb-3 d-flex align-center justify-center rounded-circle">
            <v-icon size="30" color="#42A5F5">mdi-bell-ring-outline</v-icon>
          </div>
          <div class="text-subtitle-1 font-weight-bold mb-1">
            {{ triggers.length === 0 ? $t('ai_triggers_empty_title') : $t('no_results_found') }}
          </div>
          <div class="text-caption text-medium-emphasis mb-4 mx-auto" style="max-width: 380px;">
            {{ $t('ai_triggers_empty_desc') }}
          </div>

          <div v-if="triggers.length > 0 && (searchQuery || statusFilter !== 'all')" class="mb-4">
            <v-btn
              size="small"
              variant="tonal"
              color="warning"
              rounded="pill"
              class="ai-trigger-btn text-none font-weight-bold"
              prepend-icon="mdi-filter-remove-outline"
              @click="resetFilters"
            >
              {{ $t('reset_filters') }}
            </v-btn>
          </div>

          <div class="d-flex flex-wrap justify-center ga-2">
            <v-chip
              size="small"
              color="#42A5F5"
              variant="tonal"
              class="ai-trigger-btn cursor-pointer font-weight-medium"
              prepend-icon="mdi-lightning-bolt-outline"
              @click="$emit('ask-ai', $t('ai_trigger_example_1'))"
            >
              {{ $t('ai_trigger_example_1') }}
            </v-chip>
            <v-chip
              size="small"
              color="#42A5F5"
              variant="tonal"
              class="ai-trigger-btn cursor-pointer font-weight-medium"
              prepend-icon="mdi-lightning-bolt-outline"
              @click="$emit('ask-ai', $t('ai_trigger_example_2'))"
            >
              {{ $t('ai_trigger_example_2') }}
            </v-chip>
          </div>
        </div>

        <!-- Responsive Trigger Cards Grid -->
        <div v-else class="ai-triggers-grid">
          <article
            v-for="trigger in filteredTriggers"
            :key="trigger.id"
            class="ai-trigger-card ai-card-surface rounded-xl"
            :class="triggerAccentClass(trigger)"
          >
            <!-- Card Top: Status Dot + Title + Inline Active Switch -->
            <div class="ai-trigger-card-head">
              <div class="d-flex align-start ga-2 min-w-0 flex-grow-1">
                <span
                  class="ai-trigger-status-dot flex-shrink-0 mt-1"
                  :class="statusDotClass(trigger)"
                  :title="getStatusLabel(trigger)"
                />
                <div class="min-w-0 flex-grow-1">
                  <div class="ai-trigger-card-title" :title="trigger.title">
                    {{ trigger.title }}
                  </div>
                  <div v-if="trigger.description" class="ai-trigger-card-desc">
                    {{ trigger.description }}
                  </div>
                </div>
              </div>

              <div class="d-flex align-center ga-2 flex-shrink-0">
                <v-chip
                  size="x-small"
                  :color="getStatusColor(trigger)"
                  variant="tonal"
                  class="font-weight-bold"
                >
                  <v-icon start size="11">{{ getStatusIcon(trigger) }}</v-icon>
                  {{ getStatusLabel(trigger) }}
                </v-chip>

                <v-switch
                  :model-value="Boolean(trigger.is_active)"
                  color="#42A5F5"
                  density="compact"
                  inset
                  hide-details
                  class="ai-trigger-switch"
                  :loading="store.togglingTriggerId === trigger.id"
                  :disabled="store.togglingTriggerId === trigger.id"
                  :aria-label="trigger.is_active ? $t('ai_trigger_pause') : $t('ai_trigger_resume')"
                  @update:model-value="store.toggleTrigger(trigger)"
                />
              </div>
            </div>

            <!-- Condition Summary Formula Pill + Metadata Chips -->
            <div class="ai-trigger-formula-box rounded-lg px-3 py-2">
              <div class="d-flex align-center ga-2 min-w-0">
                <v-icon size="15" color="#42A5F5" class="flex-shrink-0">mdi-function-variant</v-icon>
                <code class="ai-trigger-formula-code ai-tabular-nums">
                  {{ formatFormula(trigger) }}
                </code>
              </div>

              <div class="d-flex align-center flex-wrap ga-1 mt-2">
                <v-chip size="x-small" color="#42A5F5" variant="tonal" class="font-weight-bold">
                  <v-icon start size="11">mdi-calendar-clock</v-icon>
                  {{ formatScope(trigger.scope) }}
                </v-chip>

                <v-chip
                  v-if="trigger.target_table"
                  size="x-small"
                  variant="outlined"
                  color="#42A5F5"
                  class="font-weight-medium ai-trigger-mono"
                >
                  {{ trigger.target_table }}
                </v-chip>

                <v-chip
                  v-if="trigger.cooldown_minutes !== null && trigger.cooldown_minutes !== undefined"
                  size="x-small"
                  variant="tonal"
                  color="grey"
                  class="font-weight-medium ai-tabular-nums"
                >
                  <v-icon start size="11">mdi-timer-outline</v-icon>
                  {{ trigger.cooldown_minutes }} {{ $t('ai_unit_minutes_short') }}
                </v-chip>

                <v-chip
                  v-if="Number(trigger.trigger_count || 0) > 0"
                  size="x-small"
                  color="warning"
                  variant="tonal"
                  class="font-weight-bold ai-tabular-nums"
                >
                  <v-icon start size="11">mdi-fire</v-icon>
                  {{ trigger.trigger_count }}×
                </v-chip>
              </div>
            </div>

            <!-- Live Current Value vs Threshold Progress -->
            <div class="ai-trigger-progress-block">
              <div class="d-flex align-center justify-space-between flex-wrap ga-2 text-caption mb-1">
                <span class="ai-tabular-nums">
                  <span class="text-medium-emphasis">{{ $t('ai_trigger_current_value') }}:</span>
                  <strong class="ms-1">{{ formatMetricValue(trigger.last_value, trigger) }}</strong>
                </span>
                <span class="ai-tabular-nums">
                  <span class="text-medium-emphasis">{{ $t('ai_trigger_threshold') }}:</span>
                  <strong class="ms-1" style="color: #42A5F5;">
                    {{ trigger.operator }} {{ formatMetricValue(trigger.threshold, trigger) }}
                  </strong>
                  <span class="ms-1 font-weight-bold">({{ computeProgress(trigger) }}%)</span>
                </span>
              </div>

              <v-progress-linear
                :model-value="computeProgress(trigger)"
                :color="getProgressColor(trigger)"
                height="6"
                rounded
                bg-opacity="0.16"
              />

              <div v-if="trigger.last_evaluated_at" class="ai-trigger-last-run ai-tabular-nums mt-1">
                <v-icon size="12" class="me-1">mdi-clock-outline</v-icon>
                <span>{{ $t('ai_trigger_last_checked') }}: {{ formatDateTime(trigger.last_evaluated_at) }}</span>
              </div>
            </div>

            <!-- Compact Responsive Action Row -->
            <div class="ai-trigger-actions-bar">
              <v-btn
                variant="text"
                size="x-small"
                color="#42A5F5"
                rounded="pill"
                class="ai-trigger-btn text-none font-weight-bold px-2"
                :aria-expanded="String(Boolean(expandedLogs[trigger.id]))"
                :prepend-icon="expandedLogs[trigger.id] ? 'mdi-chevron-up' : 'mdi-chevron-down'"
                @click="toggleLogs(trigger)"
              >
                {{ $t('ai_trigger_recent_logs') }}
              </v-btn>

              <div class="ai-trigger-action-cluster">
                <v-btn
                  size="x-small"
                  variant="tonal"
                  color="#42A5F5"
                  rounded="pill"
                  class="ai-trigger-btn ai-trigger-ask-btn text-none font-weight-bold"
                  :title="$t('ai_proactive_ask_ai')"
                  @click="askAiAboutTrigger(trigger)"
                >
                  <v-icon size="14">mdi-robot-outline</v-icon>
                  <span class="ai-trigger-action-label ms-1">{{ $t('ai_proactive_ask_ai') }}</span>
                </v-btn>

                <v-btn
                  icon
                  size="x-small"
                  variant="tonal"
                  color="#42A5F5"
                  class="ai-trigger-btn ai-trigger-icon-action"
                  :loading="store.evaluatingTriggerId === trigger.id"
                  :title="$t('ai_trigger_evaluate_now')"
                  :aria-label="$t('ai_trigger_evaluate_now')"
                  @click="store.evaluateTrigger(trigger)"
                >
                  <v-icon size="15">mdi-radar</v-icon>
                </v-btn>

                <v-btn
                  v-if="trigger.route_path"
                  icon
                  size="x-small"
                  variant="tonal"
                  color="#42A5F5"
                  class="ai-trigger-btn ai-trigger-icon-action"
                  :title="$t('open_page')"
                  :aria-label="$t('open_page')"
                  @click="$emit('navigate', trigger.route_path)"
                >
                  <v-icon size="15">mdi-open-in-new</v-icon>
                </v-btn>

                <v-btn
                  icon
                  size="x-small"
                  variant="tonal"
                  color="#42A5F5"
                  class="ai-trigger-btn ai-trigger-icon-action"
                  :title="$t('edit')"
                  :aria-label="$t('edit')"
                  @click="openEditDialog(trigger)"
                >
                  <v-icon size="15">mdi-pencil-outline</v-icon>
                </v-btn>

                <v-btn
                  icon
                  size="x-small"
                  variant="tonal"
                  color="red-lighten-1"
                  class="ai-trigger-btn ai-trigger-icon-action"
                  :loading="store.deletingTriggerId === trigger.id"
                  :title="$t('delete')"
                  :aria-label="$t('delete')"
                  @click="confirmDelete(trigger)"
                >
                  <v-icon size="15">mdi-delete-outline</v-icon>
                </v-btn>
              </div>
            </div>

            <!-- Recent Trigger Logs Accordion -->
            <v-expand-transition>
              <div v-if="expandedLogs[trigger.id]" class="ai-trigger-logs-wrap">
                <div v-if="store.loadingTriggerLogs[trigger.id]" class="py-2">
                  <v-progress-linear indeterminate color="#42A5F5" height="2" rounded />
                </div>
                <div
                  v-else-if="!logsFor(trigger.id).length"
                  class="text-caption text-medium-emphasis py-1"
                >
                  {{ $t('ai_trigger_no_logs') }}
                </div>
                <div v-else class="d-flex flex-column ga-2">
                  <div
                    v-for="log in logsFor(trigger.id)"
                    :key="log.id"
                    class="ai-trigger-log-row d-flex align-center justify-space-between flex-wrap ga-2 pa-2 rounded-lg text-caption"
                  >
                    <div class="d-flex align-center ga-2 min-w-0 flex-grow-1">
                      <v-icon size="14" :color="log.matched ? 'warning' : 'success'" class="flex-shrink-0">
                        {{ log.matched ? 'mdi-bell-ring' : 'mdi-check-circle-outline' }}
                      </v-icon>
                      <span class="text-truncate">{{ log.message }}</span>
                    </div>
                    <div class="d-flex align-center ga-2 flex-shrink-0 text-medium-emphasis ai-tabular-nums">
                      <strong>{{ formatMetricValue(log.measured_value, trigger) }}</strong>
                      <span>{{ formatDateTime(log.triggered_at || log.created_at) }}</span>
                    </div>
                  </div>
                </div>
              </div>
            </v-expand-transition>
          </article>
        </div>
      </template>
    </div>

    <!-- Create / Edit Trigger Dialog (Responsive + AddCharge Input Styling) -->
    <v-dialog
      v-model="formDialog.show"
      :fullscreen="isCompactViewport"
      :max-width="isCompactViewport ? undefined : 600"
      :width="isCompactViewport ? '100%' : '94vw'"
      scrollable
      :z-index="2620"
    >
      <v-card
        class="ai-dialog-surface ai-trigger-dialog d-flex flex-column overflow-hidden"
        :class="[
          isDark ? 'v-theme--dark ai-trigger-dialog--dark' : 'v-theme--light',
          isCompactViewport ? 'rounded-0' : 'rounded-xl',
        ]"
        elevation="10"
      >
        <!-- Sticky Dialog Header -->
        <div class="ai-dialog-header ai-trigger-dialog-hero d-flex align-center justify-space-between ga-3 flex-shrink-0">
          <div class="d-flex align-center ga-3 min-w-0">
            <div class="ai-trigger-dialog-icon flex-shrink-0">
              <v-icon size="20" color="white">
                {{ formDialog.editingId ? 'mdi-pencil-outline' : 'mdi-bell-plus-outline' }}
              </v-icon>
            </div>
            <div class="min-w-0">
              <div class="text-subtitle-1 font-weight-bold text-white text-truncate">
                {{ formDialog.editingId ? $t('ai_trigger_edit_heading') : $t('ai_trigger_create_heading') }}
              </div>
              <div class="text-caption text-white text-truncate" style="opacity: 0.85;">
                {{ liveFormPreviewFormula }}
              </div>
            </div>
          </div>

          <v-btn
            icon="mdi-close"
            size="small"
            variant="text"
            color="white"
            class="ai-trigger-btn"
            :disabled="savingForm"
            :title="$t('close')"
            :aria-label="$t('close')"
            @click="closeFormDialog"
          />
        </div>

        <!-- Scrollable Form Body -->
        <v-card-text class="ai-dialog-body ai-scroll-pane pa-4 pa-sm-5">
          <v-row dense style="row-gap: 10px;">
            <v-col cols="12">
              <v-text-field
                v-model="triggerForm.title"
                :label="$t('ai_trigger_name')"
                density="compact"
                variant="outlined"
                rounded
                color="#42A5F5"
                class="ai-input-outlined text-ai-input"
                hide-details="auto"
                prepend-inner-icon="mdi-tag-outline"
              />
            </v-col>

            <v-col cols="12">
              <v-text-field
                v-model="triggerForm.description"
                :label="$t('description')"
                density="compact"
                variant="outlined"
                rounded
                color="#42A5F5"
                class="ai-input-outlined text-ai-input"
                hide-details="auto"
                prepend-inner-icon="mdi-text-short"
              />
            </v-col>

            <v-col cols="12" sm="6">
              <v-select
                v-model="triggerForm.target_table"
                :items="tableOptions"
                item-title="title"
                item-value="value"
                :label="$t('ai_trigger_table')"
                :disabled="Boolean(formDialog.editingId)"
                density="compact"
                variant="outlined"
                rounded
                color="#42A5F5"
                class="ai-input-outlined text-ai-input"
                hide-details="auto"
                prepend-inner-icon="mdi-table"
              />
            </v-col>

            <v-col cols="12" sm="6">
              <v-select
                v-model="triggerForm.scope"
                :items="scopeOptions"
                item-title="title"
                item-value="value"
                :label="$t('ai_trigger_scope')"
                density="compact"
                variant="outlined"
                rounded
                color="#42A5F5"
                class="ai-input-outlined text-ai-input"
                hide-details="auto"
                prepend-inner-icon="mdi-calendar-clock"
              />
            </v-col>

            <v-col cols="5" sm="4">
              <v-select
                v-model="triggerForm.metric_type"
                :items="metricTypeOptions"
                item-title="title"
                item-value="value"
                :label="$t('ai_trigger_metric')"
                :disabled="Boolean(formDialog.editingId)"
                density="compact"
                variant="outlined"
                rounded
                color="#42A5F5"
                class="ai-input-outlined text-ai-input"
                hide-details="auto"
              />
            </v-col>

            <v-col cols="7" sm="8">
              <v-text-field
                v-model="triggerForm.metric_column"
                :label="$t('ai_trigger_column')"
                placeholder="total_weight"
                :disabled="Boolean(formDialog.editingId)"
                density="compact"
                variant="outlined"
                rounded
                color="#42A5F5"
                class="ai-input-outlined text-ai-input"
                hide-details="auto"
                prepend-inner-icon="mdi-table-column"
              />
            </v-col>

            <v-col cols="4" sm="3">
              <v-select
                v-model="triggerForm.operator"
                :items="['>=', '>', '<=', '<', '==']"
                :label="$t('ai_trigger_operator')"
                density="compact"
                variant="outlined"
                rounded
                color="#42A5F5"
                class="ai-input-outlined text-ai-input"
                hide-details="auto"
              />
            </v-col>

            <v-col cols="8" sm="5">
              <v-text-field
                v-model.number="triggerForm.threshold"
                type="number"
                :label="$t('ai_trigger_threshold')"
                density="compact"
                variant="outlined"
                rounded
                color="#42A5F5"
                class="ai-input-outlined text-ai-input"
                hide-details="auto"
                prepend-inner-icon="mdi-gauge"
              />
            </v-col>

            <v-col cols="12" sm="4">
              <v-text-field
                v-model.number="triggerForm.cooldown_minutes"
                type="number"
                min="0"
                :label="$t('ai_trigger_cooldown')"
                :suffix="$t('ai_unit_minutes_short')"
                density="compact"
                variant="outlined"
                rounded
                color="#42A5F5"
                class="ai-input-outlined text-ai-input"
                hide-details="auto"
                prepend-inner-icon="mdi-timer-outline"
              />
            </v-col>
          </v-row>

          <!-- Live Condition Preview Pill -->
          <div class="ai-trigger-formula-box rounded-xl px-3 py-2 mt-4 d-flex align-center ga-2">
            <v-icon size="16" color="#42A5F5" class="flex-shrink-0">mdi-function-variant</v-icon>
            <code class="ai-trigger-formula-code ai-tabular-nums">
              {{ liveFormPreviewFormula }}
            </code>
          </div>
        </v-card-text>

        <!-- Sticky Dialog Footer -->
        <v-divider />
        <v-card-actions class="ai-dialog-footer px-4 py-3 d-flex align-center justify-end ga-2 flex-shrink-0">
          <v-btn
            variant="tonal"
            color="red-lighten-1"
            rounded="pill"
            size="small"
            class="ai-trigger-btn text-none font-weight-bold px-3"
            :disabled="savingForm"
            @click="closeFormDialog"
          >
            {{ $t('cancel') }}
          </v-btn>
          <v-btn
            variant="flat"
            color="#42A5F5"
            rounded="pill"
            size="small"
            class="ai-trigger-btn text-white text-none font-weight-bold px-4"
            :loading="savingForm"
            :disabled="!canSubmitTriggerForm"
            prepend-icon="mdi-check"
            @click="submitTriggerForm"
          >
            {{ formDialog.editingId ? $t('save') : $t('create') }}
          </v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>

    <!-- Delete Confirmation Dialog -->
    <v-dialog v-model="deleteDialog.show" max-width="420" width="92vw" :z-index="2630">
      <v-card
        class="ai-dialog-surface rounded-xl pa-5"
        :class="isDark ? 'v-theme--dark' : 'v-theme--light'"
        elevation="10"
      >
        <div class="d-flex align-center ga-3 mb-2">
          <v-avatar size="36" rounded="lg" color="error" variant="tonal">
            <v-icon color="red-lighten-1" size="20">mdi-alert-circle-outline</v-icon>
          </v-avatar>
          <span class="text-subtitle-1 font-weight-bold">{{ $t('confirm_delete') }}</span>
        </div>
        <div class="text-body-2 text-medium-emphasis mb-5">
          {{ $t('ai_trigger_delete_confirm', { title: deleteDialog.trigger?.title || '' }) }}
        </div>
        <div class="d-flex justify-end ga-2">
          <v-btn
            variant="tonal"
            rounded="pill"
            size="small"
            class="ai-trigger-btn text-none font-weight-semibold px-3"
            @click="deleteDialog.show = false"
          >
            {{ $t('cancel') }}
          </v-btn>
          <v-btn
            variant="flat"
            color="red-lighten-1"
            rounded="pill"
            size="small"
            class="ai-trigger-btn text-white text-none font-weight-bold px-4"
            @click="executeDelete"
          >
            {{ $t('delete') }}
          </v-btn>
        </div>
      </v-card>
    </v-dialog>
  </div>
</template>

<script setup>
import { ref, computed, reactive } from 'vue';
import axios from 'axios';
import { useI18n } from 'vue-i18n';
import { useDisplay, useTheme } from 'vuetify';
import { useAiChat } from '@/stores/aiChat';
import { useMain } from '@/stores/Main';
import AiSkeletonLoaders from './AiSkeletonLoaders.vue';

const emit = defineEmits(['ask-ai', 'navigate']);

const { t, locale } = useI18n();
const theme = useTheme();
const display = useDisplay();
const store = useAiChat();
const main = useMain();

const isDark = computed(() => Boolean(theme.global.current.value.dark));
const isCompactViewport = computed(() => display.width.value < 640);

const DATE_LOCALE_MAP = { en: 'en-US', fr: 'fr-FR', es: 'es-ES' };
const resolvedIntlLocale = computed(() => {
  const code = String(locale.value || 'en').toLowerCase().split(/[-_]/)[0];
  return DATE_LOCALE_MAP[code] || 'en-US';
});

const searchQuery = ref('');
const statusFilter = ref('all');
const savingForm = ref(false);
const expandedLogs = reactive({});
const deleteDialog = reactive({ show: false, trigger: null });
const formDialog = reactive({ show: false, editingId: null });

const triggerForm = reactive({
  title: '',
  description: '',
  target_table: 'charges',
  metric_type: 'sum',
  metric_column: 'total_weight',
  operator: '>=',
  threshold: 100000,
  scope: 'daily',
  cooldown_minutes: 60,
});

const tableOptions = computed(() => [
  { title: t('charges'), value: 'charges' },
  { title: t('ai_table_detail_charges'), value: 'detail_charges' },
  { title: t('productions'), value: 'productions' },
  { title: t('ai_table_detail_productions'), value: 'detail_productions' },
  { title: t('shippings'), value: 'shippings' },
  { title: t('ai_table_detail_shippings'), value: 'detail_shippings' },
  { title: t('ai_table_warehouse_balances'), value: 'warehouse_balances' },
  { title: t('supplier_invoices'), value: 'supplier_invoices' },
  { title: t('client_invoices'), value: 'client_invoices' },
]);

const metricTypeOptions = [
  { title: 'SUM', value: 'sum' },
  { title: 'COUNT', value: 'count' },
  { title: 'AVG', value: 'avg' },
  { title: 'MAX', value: 'max' },
  { title: 'MIN', value: 'min' },
];

const scopeOptions = computed(() => [
  { title: t('ai_scope_daily'), value: 'daily' },
  { title: t('ai_scope_monthly'), value: 'monthly' },
  { title: t('ai_scope_yearly'), value: 'yearly' },
  { title: t('ai_scope_all_time'), value: 'all_time' },
]);

const loading = computed(() => store.loadingTriggers);
const triggers = computed(() => store.triggers || []);

const activeCount = computed(() => triggers.value.filter((tr) => tr.is_active).length);
const pausedCount = computed(() => triggers.value.filter((tr) => !tr.is_active).length);
const totalFiredCount = computed(() =>
  triggers.value.reduce((acc, tr) => acc + Number(tr.trigger_count || 0), 0)
);

const statusFilterOptions = computed(() => [
  { value: 'all', label: t('all'), count: triggers.value.length },
  { value: 'active', label: t('active'), count: activeCount.value },
  { value: 'paused', label: t('ai_trigger_status_paused'), count: pausedCount.value },
]);

const filteredTriggers = computed(() => {
  let list = triggers.value;
  if (statusFilter.value === 'active') {
    list = list.filter((tr) => Boolean(tr.is_active));
  } else if (statusFilter.value === 'paused') {
    list = list.filter((tr) => !tr.is_active);
  } else if (statusFilter.value === 'fired') {
    list = list.filter((tr) => Number(tr.trigger_count || 0) > 0);
  }

  const q = String(searchQuery.value || '').trim().toLowerCase();
  if (!q) return list;
  return list.filter((tr) =>
    [tr.title, tr.description, tr.target_table, tr.metric_column, tr.scope]
      .filter(Boolean)
      .some((f) => String(f).toLowerCase().includes(q))
  );
});

const canSubmitTriggerForm = computed(() =>
  Boolean(
    triggerForm.title.trim()
    && triggerForm.target_table
    && Number.isFinite(Number(triggerForm.threshold))
  )
);

const liveFormPreviewFormula = computed(() => formatFormula(triggerForm));

function resetFilters() {
  searchQuery.value = '';
  statusFilter.value = 'all';
}

function openCreateDialog() {
  formDialog.editingId = null;
  triggerForm.title = '';
  triggerForm.description = '';
  triggerForm.target_table = 'charges';
  triggerForm.metric_type = 'sum';
  triggerForm.metric_column = 'total_weight';
  triggerForm.operator = '>=';
  triggerForm.threshold = 100000;
  triggerForm.scope = 'daily';
  triggerForm.cooldown_minutes = 60;
  formDialog.show = true;
}

function openEditDialog(trigger) {
  if (!trigger?.id) return;
  formDialog.editingId = trigger.id;
  triggerForm.title = trigger.title || '';
  triggerForm.description = trigger.description || '';
  triggerForm.target_table = trigger.target_table || 'charges';
  triggerForm.metric_type = trigger.metric_type || 'sum';
  triggerForm.metric_column = trigger.metric_column || 'total_weight';
  triggerForm.operator = trigger.operator || '>=';
  triggerForm.threshold = Number(trigger.threshold ?? 0);
  triggerForm.scope = trigger.scope || 'daily';
  triggerForm.cooldown_minutes = Number(trigger.cooldown_minutes ?? 60);
  formDialog.show = true;
}

function closeFormDialog() {
  if (savingForm.value) return;
  formDialog.show = false;
}

async function submitTriggerForm() {
  if (!canSubmitTriggerForm.value) return;
  savingForm.value = true;
  try {
    if (formDialog.editingId) {
      const payload = {
        title: triggerForm.title.trim(),
        description: triggerForm.description ? triggerForm.description.trim() : null,
        operator: triggerForm.operator,
        threshold: Number(triggerForm.threshold),
        scope: triggerForm.scope,
        cooldown_minutes: Math.max(0, Number(triggerForm.cooldown_minutes || 0)),
      };
      const { data } = await axios.patch(`/api/ai/triggers/${formDialog.editingId}`, payload);
      const updated = data?.trigger;
      if (updated?.id) {
        const idx = store.triggers.findIndex((item) => Number(item.id) === Number(updated.id));
        if (idx >= 0) {
          store.triggers.splice(idx, 1, { ...store.triggers[idx], ...updated });
        } else {
          await store.fetchTriggers();
        }
      } else {
        await store.fetchTriggers();
      }
      store.showSummarySnackbar?.({
        title: t('ai_trigger_updated_title'),
        subtitle: payload.title,
        icon: 'mdi-pencil-outline',
        color: '#42A5F5',
        realtime: true,
        details: [
          { label: t('ai_trigger_scope'), value: formatScope(payload.scope), icon: 'mdi-calendar-clock' },
          { label: t('ai_trigger_threshold'), value: `${payload.operator} ${payload.threshold}`, icon: 'mdi-gauge' },
        ],
      });
      formDialog.show = false;
    } else {
      const created = await store.createTrigger({
        title: triggerForm.title.trim(),
        description: triggerForm.description ? triggerForm.description.trim() : null,
        target_table: triggerForm.target_table,
        metric_type: triggerForm.metric_type,
        metric_column: triggerForm.metric_column,
        operator: triggerForm.operator,
        threshold: Number(triggerForm.threshold),
        scope: triggerForm.scope,
        cooldown_minutes: Math.max(0, Number(triggerForm.cooldown_minutes || 0)),
      });
      if (created) {
        formDialog.show = false;
      }
    }
  } catch (err) {
    store.showSummarySnackbar?.({
      title: t('error'),
      subtitle: err?.response?.data?.message || t('an_error_occurred'),
      icon: 'mdi-alert-circle-outline',
      color: 'error',
    });
  } finally {
    savingForm.value = false;
  }
}

function askAiAboutTrigger(trigger) {
  const prompt = t('ai_trigger_ask_ai_prompt', {
    title: trigger.title || '',
    formula: formatFormula(trigger),
  });
  emit('ask-ai', prompt);
}

function inferUnit(trigger) {
  if (trigger?.unit) return trigger.unit;
  const col = String(trigger?.metric_column || '').toLowerCase();
  if (/weight|kg|poids/.test(col)) return 'kg';
  if (/price|amount|total|ttc|ht|balance|solde/.test(col) && !/weight|box|count/.test(col)) {
    return main.currency || 'Dh';
  }
  return '';
}

function formatMetricValue(val, trigger) {
  if (val === null || val === undefined || val === '') return '—';
  const num = Number(val);
  if (!Number.isFinite(num)) return String(val);
  const unit = inferUnit(trigger);
  const formatted = new Intl.NumberFormat(resolvedIntlLocale.value, { maximumFractionDigits: 2 }).format(num);
  return unit ? `${formatted} ${unit}` : formatted;
}

function formatFormula(trigger) {
  const fn = String(trigger.metric_type || 'SUM').toUpperCase();
  const col = trigger.metric_column || '*';
  const op = trigger.operator || '>=';
  const threshold = formatMetricValue(trigger.threshold, trigger);
  return `${fn}(${col}) ${op} ${threshold}`;
}

function formatScope(scope) {
  const map = {
    daily: t('ai_scope_daily'),
    monthly: t('ai_scope_monthly'),
    yearly: t('ai_scope_yearly'),
    all_time: t('ai_scope_all_time'),
  };
  return map[scope] || scope || t('ai_scope_daily');
}

function isTriggeredState(trigger) {
  return Boolean(trigger.is_active && trigger.last_triggered_at && computeProgress(trigger) >= 100);
}

function triggerAccentClass(trigger) {
  if (!trigger.is_active) return 'ai-trigger-card--paused';
  if (isTriggeredState(trigger)) return 'ai-trigger-card--fired';
  return 'ai-trigger-card--active';
}

function statusDotClass(trigger) {
  if (!trigger.is_active) return 'ai-trigger-status-dot--paused';
  if (isTriggeredState(trigger)) return 'ai-trigger-status-dot--fired';
  return 'ai-trigger-status-dot--active';
}

function getStatusColor(trigger) {
  if (!trigger.is_active) return 'grey-darken-1';
  if (isTriggeredState(trigger)) return 'warning';
  return 'success';
}

function getStatusIcon(trigger) {
  if (!trigger.is_active) return 'mdi-pause-circle-outline';
  if (isTriggeredState(trigger)) return 'mdi-bell-ring';
  return 'mdi-check-circle-outline';
}

function getStatusLabel(trigger) {
  if (!trigger.is_active) return t('ai_trigger_status_paused');
  if (isTriggeredState(trigger)) return t('ai_trigger_status_triggered');
  return t('active');
}

function computeProgress(trigger) {
  const threshold = Number(trigger.threshold || 0);
  const current = Number(trigger.last_value || 0);
  if (threshold <= 0) return current > 0 ? 100 : 0;
  const pct = Math.round((current / threshold) * 100);
  return Math.max(0, Math.min(100, pct));
}

function getProgressColor(trigger) {
  if (!trigger.is_active) return 'grey';
  const pct = computeProgress(trigger);
  if (pct >= 100) return 'warning';
  if (pct >= 80) return '#42A5F5';
  return 'success';
}

function formatDateTime(iso) {
  if (!iso) return '';
  const d = new Date(iso);
  if (Number.isNaN(d.getTime())) return String(iso);
  return new Intl.DateTimeFormat(resolvedIntlLocale.value, {
    month: 'short',
    day: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
  }).format(d);
}

function toggleLogs(trigger) {
  const id = trigger.id;
  expandedLogs[id] = !expandedLogs[id];
  if (expandedLogs[id] && !store.triggerLogs[id]) {
    store.fetchTriggerLogs(id);
  }
}

function logsFor(triggerId) {
  return store.triggerLogs[triggerId] || [];
}

function confirmDelete(trigger) {
  deleteDialog.trigger = trigger;
  deleteDialog.show = true;
}

async function executeDelete() {
  const trig = deleteDialog.trigger;
  deleteDialog.show = false;
  if (trig) {
    await store.deleteTrigger(trig);
  }
}
</script>

<style scoped>
.ai-triggers-panel {
  container-type: inline-size;
  container-name: ai-panel;
  min-height: 0;
  min-width: 0;
  overflow: hidden;
  background: var(--ai-canvas, #F8FAFC);
}

.ai-triggers-panel--dark {
  background: var(--ai-canvas, #0B1221);
}

/* ── Sticky Top Toolbar ─────────────────────────────────────── */
.ai-triggers-toolbar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  padding: 12px 16px;
  background: var(--ai-surface, #FFFFFF);
  border-bottom: 1px solid var(--ai-border, rgba(21, 101, 192, 0.13));
  min-width: 0;
}

.ai-triggers-panel--dark .ai-triggers-toolbar {
  background: var(--ai-surface, #131B2E);
  border-bottom-color: var(--ai-border, rgba(66, 165, 245, 0.18));
}

.ai-triggers-toolbar-lead {
  display: flex;
  align-items: center;
  gap: 10px;
  flex: 1 1 auto;
}

.ai-trigger-hero-badge {
  width: 36px;
  height: 36px;
  background: linear-gradient(135deg, #1565C0 0%, #1E88E5 45%, #42A5F5 100%);
  box-shadow: 0 4px 12px rgba(21, 101, 192, 0.25);
}

.ai-triggers-heading {
  font-size: 0.94rem;
  font-weight: 700;
  line-height: 1.25;
  color: var(--ai-text-primary, #0F172A);
  margin: 0;
}

.ai-triggers-panel--dark .ai-triggers-heading {
  color: var(--ai-text-primary, #F1F5F9);
}

.ai-triggers-subtitle {
  font-size: 0.75rem;
  color: var(--ai-text-muted, #64748B);
  margin-top: 2px;
}

.ai-triggers-active-pill {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  padding: 2px 8px;
  border-radius: 999px;
  font-size: 0.7rem;
  font-weight: 700;
  background: rgba(16, 185, 129, 0.12);
  color: #059669;
  border: 1px solid rgba(16, 185, 129, 0.24);
}

.ai-triggers-panel--dark .ai-triggers-active-pill {
  background: rgba(16, 185, 129, 0.16);
  color: #34D399;
  border-color: rgba(16, 185, 129, 0.3);
}

.ai-triggers-active-dot {
  width: 6px;
  height: 6px;
  border-radius: 50%;
}

.ai-triggers-active-dot--live {
  background: #10B981;
  box-shadow: 0 0 6px rgba(16, 185, 129, 0.7);
}

.ai-triggers-active-dot--idle {
  background: #94A3B8;
}

.ai-triggers-toolbar-actions {
  display: flex;
  align-items: center;
  gap: 8px;
}

/* ── Scroll Body ────────────────────────────────────────────── */
.ai-triggers-scroll {
  display: flex;
  flex-direction: column;
  gap: 12px;
  padding: 14px 16px 18px;
  overflow-y: auto;
  overflow-x: hidden;
  min-width: 0;
}

.ai-triggers-scroll > * {
  flex-shrink: 0;
}

.ai-triggers-panel :deep(.v-alert) {
  flex: 0 0 auto !important;
}

/* ── KPI Strip ──────────────────────────────────────────────── */
.ai-triggers-kpi-grid {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 8px;
  flex-shrink: 0;
}

.ai-trigger-kpi-card {
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: 2px;
  padding: 10px 8px;
  border-radius: 14px;
  border: 1px solid var(--ai-border, rgba(21, 101, 192, 0.14));
  background: var(--ai-surface, #FFFFFF);
  cursor: pointer;
  min-width: 0;
  transition:
    border-color 180ms cubic-bezier(0.23, 1, 0.32, 1),
    background-color 180ms cubic-bezier(0.23, 1, 0.32, 1),
    box-shadow 180ms cubic-bezier(0.23, 1, 0.32, 1),
    transform 160ms cubic-bezier(0.23, 1, 0.32, 1);
}

.ai-triggers-panel--dark .ai-trigger-kpi-card {
  background: var(--ai-surface, #131B2E);
  border-color: var(--ai-border, rgba(66, 165, 245, 0.18));
}

.ai-trigger-kpi-card--blue.ai-trigger-kpi-card--selected {
  border-color: rgba(66, 165, 245, 0.55);
  background: rgba(66, 165, 245, 0.08);
}

.ai-trigger-kpi-card--success.ai-trigger-kpi-card--selected {
  border-color: rgba(16, 185, 129, 0.55);
  background: rgba(16, 185, 129, 0.09);
}

.ai-trigger-kpi-card--warning.ai-trigger-kpi-card--selected {
  border-color: rgba(245, 158, 11, 0.55);
  background: rgba(245, 158, 11, 0.09);
}

.ai-trigger-kpi-label {
  font-size: 0.72rem;
  font-weight: 600;
  color: var(--ai-text-muted, #64748B);
  max-width: 100%;
}

.ai-trigger-kpi-value {
  font-size: 1.2rem;
  font-weight: 800;
  line-height: 1.2;
}

/* ── Search + Filter Row ────────────────────────────────────── */
.ai-triggers-filter-row {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
  flex-shrink: 0;
}

.ai-triggers-search-input {
  flex: 1 1 220px;
  min-width: 0;
}

.ai-triggers-status-pills {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  padding: 3px;
  border-radius: 999px;
  background: var(--ai-surface-subtle, #F1F5F9);
  border: 1px solid var(--ai-border, rgba(21, 101, 192, 0.12));
  flex-shrink: 0;
}

.ai-triggers-panel--dark .ai-triggers-status-pills {
  background: var(--ai-surface-subtle, #1A243B);
  border-color: var(--ai-border, rgba(66, 165, 245, 0.18));
}

.ai-triggers-filter-pill {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  padding: 4px 10px;
  border-radius: 999px;
  border: none;
  background: transparent;
  color: var(--ai-text-secondary, #475569);
  font-size: 0.74rem;
  font-weight: 600;
  cursor: pointer;
  white-space: nowrap;
  transition:
    background-color 160ms cubic-bezier(0.23, 1, 0.32, 1),
    color 160ms cubic-bezier(0.23, 1, 0.32, 1),
    transform 150ms cubic-bezier(0.23, 1, 0.32, 1);
}

.ai-triggers-panel--dark .ai-triggers-filter-pill {
  color: var(--ai-text-muted, #94A3B8);
}

.ai-triggers-filter-pill--active {
  background: var(--ai-surface, #FFFFFF);
  color: #1565C0;
  box-shadow: 0 1px 4px rgba(15, 23, 42, 0.08);
}

.ai-triggers-panel--dark .ai-triggers-filter-pill--active {
  background: var(--ai-surface-elevated, #1E293B);
  color: #90CAF9;
  box-shadow: 0 1px 6px rgba(0, 0, 0, 0.32);
}

.ai-triggers-filter-count {
  font-size: 0.68rem;
  opacity: 0.78;
}

/* ── Empty State ────────────────────────────────────────────── */
.ai-triggers-empty {
  border: 1px dashed rgba(66, 165, 245, 0.35);
  background: var(--ai-surface, #FFFFFF);
  flex-shrink: 0;
}

.ai-triggers-panel--dark .ai-triggers-empty {
  background: var(--ai-surface, #131B2E);
}

.ai-triggers-empty-orb {
  width: 58px;
  height: 58px;
  background: rgba(66, 165, 245, 0.12);
}

/* ── Trigger Cards Grid ─────────────────────────────────────── */
.ai-triggers-grid {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: 12px;
  flex-shrink: 0;
}

.ai-trigger-card {
  display: flex;
  flex-direction: column;
  gap: 10px;
  padding: 14px;
  background: var(--ai-surface, #FFFFFF);
  border: 1px solid var(--ai-border, rgba(21, 101, 192, 0.14));
  border-inline-start: 3.5px solid #10B981;
  min-width: 0;
  transition:
    border-color 180ms cubic-bezier(0.23, 1, 0.32, 1),
    box-shadow 180ms cubic-bezier(0.23, 1, 0.32, 1);
}

.ai-triggers-panel--dark .ai-trigger-card {
  background: var(--ai-surface, #131B2E);
  border-color: var(--ai-border, rgba(66, 165, 245, 0.18));
}

.ai-trigger-card--active {
  border-inline-start-color: #10B981 !important;
}

.ai-trigger-card--fired {
  border-inline-start-color: #F59E0B !important;
}

.ai-trigger-card--paused {
  border-inline-start-color: #94A3B8 !important;
  opacity: 0.9;
}

.ai-trigger-card-head {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 8px 10px;
  min-width: 0;
}

.ai-trigger-status-dot {
  width: 8px;
  height: 8px;
  border-radius: 50%;
}

.ai-trigger-status-dot--active {
  background: #10B981;
  box-shadow: 0 0 0 3px rgba(16, 185, 129, 0.18);
}

.ai-trigger-status-dot--fired {
  background: #F59E0B;
  box-shadow: 0 0 0 3px rgba(245, 158, 11, 0.22);
}

.ai-trigger-status-dot--paused {
  background: #94A3B8;
}

.ai-trigger-card-title {
  font-size: 0.9rem;
  font-weight: 700;
  line-height: 1.3;
  color: var(--ai-text-primary, #0F172A);
  word-break: break-word;
}

.ai-triggers-panel--dark .ai-trigger-card-title {
  color: var(--ai-text-primary, #F1F5F9);
}

.ai-trigger-card-desc {
  font-size: 0.76rem;
  color: var(--ai-text-muted, #64748B);
  margin-top: 2px;
  line-height: 1.4;
}

.ai-trigger-switch {
  margin: 0;
  flex-shrink: 0;
}

.ai-trigger-formula-box {
  background: rgba(66, 165, 245, 0.06);
  border: 1px solid rgba(66, 165, 245, 0.18);
  min-width: 0;
}

.ai-triggers-panel--dark .ai-trigger-formula-box {
  background: rgba(66, 165, 245, 0.1);
  border-color: rgba(66, 165, 245, 0.24);
}

.ai-trigger-formula-code {
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
  font-size: 0.76rem;
  font-weight: 700;
  color: #1565C0;
  word-break: break-word;
}

.ai-triggers-panel--dark .ai-trigger-formula-code {
  color: #90CAF9;
}

.ai-trigger-mono {
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
}

.ai-trigger-last-run {
  display: flex;
  align-items: center;
  font-size: 0.72rem;
  color: var(--ai-text-muted, #64748B);
}

.ai-trigger-actions-bar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 8px;
  padding-top: 8px;
  border-top: 1px solid var(--ai-border, rgba(21, 101, 192, 0.12));
}

.ai-trigger-action-cluster {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 6px;
}

.ai-trigger-ask-btn {
  padding-inline: 10px !important;
}

.ai-trigger-logs-wrap {
  padding-top: 8px;
  padding-inline-start: 10px;
  border-top: 1px dashed var(--ai-border, rgba(66, 165, 245, 0.2));
  border-inline-start: 2px solid rgba(66, 165, 245, 0.3);
}

.ai-trigger-log-row {
  background: var(--ai-surface-subtle, #F1F5F9);
  border: 1px solid var(--ai-border, rgba(21, 101, 192, 0.1));
}

.ai-triggers-panel--dark .ai-trigger-log-row {
  background: var(--ai-surface-subtle, #1A243B);
  border-color: var(--ai-border, rgba(66, 165, 245, 0.16));
}

/* ── Dialog Hero & Inputs ───────────────────────────────────── */
.ai-trigger-dialog {
  max-height: 90vh;
}

.ai-trigger-dialog-hero {
  background: linear-gradient(135deg, #1565C0 0%, #1E88E5 48%, #42A5F5 100%);
  padding: 14px 18px;
}

.ai-trigger-dialog--dark .ai-trigger-dialog-hero {
  background: linear-gradient(135deg, #0B1F44 0%, #102F66 52%, #15458F 100%);
}

.ai-trigger-dialog-icon {
  width: 38px;
  height: 38px;
  border-radius: 10px;
  background: rgba(255, 255, 255, 0.18);
  border: 1px solid rgba(255, 255, 255, 0.28);
  display: flex;
  align-items: center;
  justify-content: center;
}

.ai-tabular-nums {
  font-variant-numeric: tabular-nums;
}

.ai-trigger-btn {
  transition:
    transform 150ms cubic-bezier(0.23, 1, 0.32, 1),
    box-shadow 180ms cubic-bezier(0.23, 1, 0.32, 1);
}

.ai-trigger-btn:active {
  transform: scale(0.97);
}

.text-ai-input :deep(.v-field--focused .v-field__outline) {
  color: #42A5F5 !important;
}

/* ── Container Query Adaptations (390px / 500px / 800px / 1360px) ── */
@container ai-panel (min-width: 920px) {
  .ai-triggers-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}

@container ai-panel (max-width: 520px) {
  .ai-triggers-toolbar {
    padding: 10px 12px;
  }

  .ai-triggers-scroll {
    padding: 12px;
  }

  .ai-triggers-btn-label,
  .ai-trigger-action-label {
    display: none;
  }

  .ai-triggers-refresh-btn {
    min-width: 32px !important;
    padding-inline: 6px !important;
  }

  .ai-trigger-ask-btn {
    min-width: 28px !important;
    padding-inline: 6px !important;
  }
}

@container ai-panel (max-width: 440px) {
  .ai-triggers-subtitle {
    display: none;
  }

  .ai-trigger-hero-badge {
    width: 32px;
    height: 32px;
  }

  .ai-trigger-kpi-card {
    padding: 8px 6px;
  }

  .ai-trigger-kpi-value {
    font-size: 1.05rem;
  }

  .ai-triggers-status-pills {
    width: 100%;
    justify-content: space-between;
  }

  .ai-triggers-filter-pill {
    flex: 1 1 0;
    justify-content: center;
    padding: 4px 6px;
  }
}

@media (hover: hover) and (pointer: fine) {
  .ai-trigger-card:hover {
    border-color: rgba(66, 165, 245, 0.45);
    box-shadow: var(--ai-card-shadow-hover, 0 8px 24px rgba(21, 101, 192, 0.09));
  }

  .ai-trigger-kpi-card:hover {
    border-color: rgba(66, 165, 245, 0.38);
    transform: translateY(-1px);
  }
}

@media (prefers-reduced-motion: reduce) {
  .ai-trigger-card,
  .ai-trigger-kpi-card,
  .ai-trigger-btn,
  .ai-triggers-filter-pill {
    transition: border-color 150ms ease, background-color 150ms ease;
    transform: none !important;
  }
}
</style>
