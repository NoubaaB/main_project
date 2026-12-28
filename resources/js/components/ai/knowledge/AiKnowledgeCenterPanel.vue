<template>
  <div
    class="ai-bk-panel ai-panel-container d-flex flex-column h-100 min-h-0"
    :class="isDark ? 'ai-bk-panel--dark' : 'ai-bk-panel--light'"
  >
    <!-- Pinned Top Hero Toolbar -->
    <header class="ai-bk-toolbar flex-shrink-0">
      <div class="ai-bk-toolbar-lead min-w-0">
        <div class="ai-bk-hero-badge d-flex align-center justify-center rounded-lg flex-shrink-0">
          <v-icon size="19" color="white">mdi-book-education-outline</v-icon>
        </div>

        <div class="min-w-0 flex-grow-1">
          <h2 class="ai-bk-heading text-truncate">
            {{ $t('ai_bk_title') }}
          </h2>
          <p class="ai-bk-subtitle text-truncate ma-0">
            {{ $t('ai_bk_subtitle') }}
          </p>
        </div>
      </div>

      <div class="d-flex align-center ga-2 flex-shrink-0">
        <v-btn
          v-if="bkStore.canView"
          size="small"
          variant="tonal"
          color="#42A5F5"
          rounded="pill"
          class="text-none font-weight-semibold"
          :loading="bkStore.loading || bkStore.loadingNotes || bkStore.loadingUsageLogs"
          prepend-icon="mdi-refresh"
          @click="refreshCurrentTab"
        >
          {{ $t('ai_bk_refresh') }}
        </v-btn>

        <v-btn
          v-if="bkStore.canView && activeSubTab === 'rules' && bkStore.canCreate"
          size="small"
          variant="flat"
          color="#42A5F5"
          rounded="pill"
          class="text-white text-none font-weight-bold px-3"
          prepend-icon="mdi-plus"
          @click="openCreateRule"
        >
          {{ $t('ai_bk_new_rule') }}
        </v-btn>

        <v-btn
          v-if="bkStore.canView && activeSubTab === 'notes' && bkStore.canCreate"
          size="small"
          variant="flat"
          color="#42A5F5"
          rounded="pill"
          class="text-white text-none font-weight-bold px-3"
          prepend-icon="mdi-plus"
          @click="openCreateNote"
        >
          {{ $t('ai_bk_new_note') }}
        </v-btn>
      </div>
    </header>

    <!-- Permission-Denied Empty State (Zero Super Admin Bypass) -->
    <div
      v-if="bkStore.capabilitiesLoaded && !bkStore.canView"
      class="flex-grow-1 d-flex align-center justify-center pa-6"
    >
      <div class="ai-bk-empty-card rounded-xl pa-6 text-center" style="max-width: 440px;">
        <div class="ai-bk-empty-orb mx-auto mb-3 d-flex align-center justify-center rounded-circle">
          <v-icon size="30" color="#42A5F5">mdi-shield-lock-outline</v-icon>
        </div>
        <div class="text-subtitle-1 font-weight-bold mb-1">
          {{ $t('ai_bk_no_permission_title') }}
        </div>
        <div class="text-caption text-medium-emphasis">
          {{ $t('ai_bk_no_permission_desc') }}
        </div>
      </div>
    </div>

    <!-- Main Scrollable Workspace Body -->
    <div v-else class="ai-bk-scroll ai-panel-scroll ai-scroll-pane flex-grow-1 min-h-0">
      <!-- KPI Strip -->
      <div class="ai-bk-kpi-grid">
        <div class="ai-bk-kpi-card">
          <span class="ai-bk-kpi-label text-truncate">{{ $t('ai_bk_status_active') }} · {{ $t('ai_bk_subtab_rules') }}</span>
          <span class="ai-bk-kpi-value text-success">{{ bkStore.activeRulesCount }}</span>
        </div>
        <div class="ai-bk-kpi-card">
          <span class="ai-bk-kpi-label text-truncate">{{ $t('ai_bk_status_pending') }} · {{ $t('ai_bk_subtab_rules') }}</span>
          <span class="ai-bk-kpi-value text-warning">{{ bkStore.pendingRulesCount }}</span>
        </div>
        <div class="ai-bk-kpi-card">
          <span class="ai-bk-kpi-label text-truncate">{{ $t('ai_bk_status_active') }} · {{ $t('ai_bk_subtab_notes') }}</span>
          <span class="ai-bk-kpi-value" style="color: #42A5F5;">{{ bkStore.activeNotesCount }}</span>
        </div>
      </div>

      <!-- Sub-Tabs -->
      <div class="ai-bk-subtabs-bar d-flex align-center flex-wrap ga-2">
        <v-btn
          size="small"
          :variant="activeSubTab === 'rules' ? 'flat' : 'tonal'"
          color="#42A5F5"
          rounded="pill"
          class="text-none font-weight-bold"
          :class="{ 'text-white': activeSubTab === 'rules' }"
          prepend-icon="mdi-function-variant"
          @click="switchSubTab('rules')"
        >
          {{ $t('ai_bk_subtab_rules') }}
        </v-btn>

        <v-btn
          size="small"
          :variant="activeSubTab === 'notes' ? 'flat' : 'tonal'"
          color="#42A5F5"
          rounded="pill"
          class="text-none font-weight-bold"
          :class="{ 'text-white': activeSubTab === 'notes' }"
          prepend-icon="mdi-notebook-outline"
          @click="switchSubTab('notes')"
        >
          {{ $t('ai_bk_subtab_notes') }}
        </v-btn>

        <v-btn
          size="small"
          :variant="activeSubTab === 'logs' ? 'flat' : 'tonal'"
          color="#42A5F5"
          rounded="pill"
          class="text-none font-weight-bold"
          :class="{ 'text-white': activeSubTab === 'logs' }"
          prepend-icon="mdi-clipboard-text-clock-outline"
          @click="switchSubTab('logs')"
        >
          {{ $t('ai_bk_subtab_usage_logs') }}
        </v-btn>
      </div>

      <!-- ============================================================
           SUB-TAB 1: EXECUTABLE RULES
           ============================================================ -->
      <template v-if="activeSubTab === 'rules'">
        <!-- Search & Filter Bar -->
        <div class="ai-bk-card pa-3 rounded-xl">
          <v-row dense align="center" style="row-gap: 8px;">
            <v-col cols="12" md="4">
              <v-text-field
                v-model="ruleFilters.q"
                :placeholder="$t('ai_bk_search_placeholder')"
                variant="outlined"
                density="compact"
                rounded
                color="#42A5F5"
                hide-details
                clearable
                prepend-inner-icon="mdi-magnify"
                @update:model-value="debouncedFetchRules"
              />
            </v-col>

            <v-col cols="6" sm="4" md="2">
              <v-select
                v-model="ruleFilters.category"
                :items="categoryFilterOptions"
                item-title="title"
                item-value="value"
                :label="$t('ai_bk_filter_category')"
                variant="outlined"
                density="compact"
                rounded
                color="#42A5F5"
                hide-details
                @update:model-value="applyRuleFilters"
              />
            </v-col>

            <v-col cols="6" sm="4" md="2">
              <v-select
                v-model="ruleFilters.scope"
                :items="scopeFilterOptions"
                item-title="title"
                item-value="value"
                :label="$t('ai_bk_filter_scope')"
                variant="outlined"
                density="compact"
                rounded
                color="#42A5F5"
                hide-details
                @update:model-value="applyRuleFilters"
              />
            </v-col>

            <v-col cols="6" sm="4" md="2">
              <v-select
                v-model="ruleFilters.status"
                :items="ruleStatusFilterOptions"
                item-title="title"
                item-value="value"
                :label="$t('ai_bk_filter_status')"
                variant="outlined"
                density="compact"
                rounded
                color="#42A5F5"
                hide-details
                @update:model-value="applyRuleFilters"
              />
            </v-col>

            <v-col cols="6" md="2" class="d-flex align-center justify-end ga-2 flex-wrap">
              <v-switch
                v-model="ruleFilters.includeArchived"
                :label="$t('ai_bk_filter_include_archived')"
                variant="outlined"
                density="compact"
                rounded
                color="#42A5F5"
                inset
                hide-details
                @update:model-value="applyRuleFilters"
              />
              <v-btn
                size="x-small"
                variant="tonal"
                color="warning"
                rounded="pill"
                class="text-none font-weight-bold"
                prepend-icon="mdi-filter-remove-outline"
                @click="clearRuleFilters"
              >
                {{ $t('ai_bk_clear_filters') }}
              </v-btn>
            </v-col>
          </v-row>
        </div>

        <!-- Rules Master-Detail Layout -->
        <div v-if="bkStore.loading && bkStore.rules.length === 0" class="pa-4 text-center">
          <v-progress-circular indeterminate color="#42A5F5" size="28" />
        </div>

        <div v-else-if="bkStore.rules.length === 0" class="ai-bk-empty-card rounded-xl pa-6 text-center">
          <div class="ai-bk-empty-orb mx-auto mb-3 d-flex align-center justify-center rounded-circle">
            <v-icon size="28" color="#42A5F5">mdi-book-search-outline</v-icon>
          </div>
          <div class="text-subtitle-1 font-weight-bold mb-1">
            {{ $t('ai_bk_empty_rules_title') }}
          </div>
          <div class="text-caption text-medium-emphasis">
            {{ $t('ai_bk_empty_rules_desc') }}
          </div>
        </div>

        <div v-else class="ai-bk-master-detail">
          <!-- Rules List -->
          <div class="ai-bk-list-col d-flex flex-column ga-2">
            <button
              v-for="rule in bkStore.rules"
              :key="rule.id"
              type="button"
              class="ai-bk-rule-item text-start pa-3 rounded-xl"
              :class="{ 'ai-bk-rule-item--selected': Number(bkStore.selectedRule?.id) === Number(rule.id) }"
              @click="selectRule(rule)"
            >
              <div class="d-flex align-center justify-space-between ga-2 mb-1">
                <code class="ai-bk-code-tag">{{ rule.code }}</code>
                <v-chip
                  size="x-small"
                  :color="statusColor(ruleDisplayStatus(rule))"
                  variant="tonal"
                  class="font-weight-bold"
                >
                  {{ $t(`ai_bk_status_${ruleDisplayStatus(rule)}`) }}
                </v-chip>
              </div>
              <div class="text-body-2 font-weight-bold text-truncate">
                {{ localizedVersionName(rule.active_version || rule.latest_version) || rule.code }}
              </div>
              <div class="d-flex align-center flex-wrap ga-1 mt-2">
                <v-chip size="x-small" color="#42A5F5" variant="tonal" class="font-weight-medium">
                  {{ $t(`ai_bk_cat_${rule.category}`) }}
                </v-chip>
                <v-chip size="x-small" color="#42A5F5" variant="outlined" class="font-weight-medium">
                  v{{ rule.latest_version_number || 1 }}
                </v-chip>
              </div>
            </button>
          </div>

          <!-- Selected Rule Detail Panel -->
          <div class="ai-bk-detail-col">
            <div v-if="bkStore.loadingDetail" class="ai-bk-card pa-6 rounded-xl text-center">
              <v-progress-circular indeterminate color="#42A5F5" size="28" />
            </div>

            <div v-else-if="!selectedRule" class="ai-bk-empty-card rounded-xl pa-6 text-center">
              <v-icon size="32" color="#42A5F5" class="mb-2">mdi-book-open-variant-outline</v-icon>
              <div class="text-caption text-medium-emphasis">{{ $t('ai_bk_empty_rules_desc') }}</div>
            </div>

            <div v-else class="ai-bk-card pa-4 rounded-xl d-flex flex-column ga-4">
              <!-- Detail Header & Capability-Gated Actions -->
              <div class="d-flex align-start justify-space-between flex-wrap ga-3">
                <div class="min-w-0">
                  <div class="d-flex align-center flex-wrap ga-2 mb-1">
                    <code class="ai-bk-code-tag">{{ selectedRule.code }}</code>
                    <v-chip
                      size="x-small"
                      :color="statusColor(selectedVersion?.status || 'draft')"
                      variant="flat"
                      class="text-white font-weight-bold"
                    >
                      v{{ selectedVersion?.version_number }} · {{ $t(`ai_bk_status_${selectedVersion?.status || 'draft'}`) }}
                    </v-chip>
                    <v-chip
                      v-if="selectedRule.is_archived"
                      size="x-small"
                      color="light-green-darken-1"
                      variant="tonal"
                      class="font-weight-bold"
                    >
                      {{ $t('ai_bk_status_archived') }}
                    </v-chip>
                  </div>
                  <h3 class="text-subtitle-1 font-weight-bold">
                    {{ localizedVersionName(selectedVersion) || selectedRule.code }}
                  </h3>
                  <p v-if="localizedVersionDesc(selectedVersion)" class="text-caption text-medium-emphasis ma-0 mt-1">
                    {{ localizedVersionDesc(selectedVersion) }}
                  </p>
                </div>

                <!-- Action Buttons (Strictly Gated by bkStore Capabilities) -->
                <div class="d-flex align-center flex-wrap ga-2">
                  <v-btn
                    v-if="canEditSelectedVersion"
                    size="small"
                    variant="tonal"
                    color="#42A5F5"
                    rounded="pill"
                    class="text-none font-weight-bold"
                    prepend-icon="mdi-pencil-outline"
                    @click="openEditRuleVersion"
                  >
                    {{ $t('ai_bk_edit_draft') }}
                  </v-btn>

                  <v-btn
                    v-if="canBranchSelectedRule"
                    size="small"
                    variant="tonal"
                    color="#42A5F5"
                    rounded="pill"
                    class="text-none font-weight-bold"
                    prepend-icon="mdi-source-branch-plus"
                    @click="openBranchRuleVersion"
                  >
                    {{ $t('ai_bk_branch_version') }}
                  </v-btn>

                  <v-btn
                    v-if="bkStore.canTest && selectedVersion"
                    size="small"
                    variant="tonal"
                    color="#42A5F5"
                    rounded="pill"
                    class="text-none font-weight-bold"
                    prepend-icon="mdi-flask-outline"
                    @click="testDialogOpen = true"
                  >
                    {{ $t('ai_bk_test_preview') }}
                  </v-btn>

                  <v-btn
                    v-if="canOpenApprovalDialog"
                    size="small"
                    variant="flat"
                    color="#42A5F5"
                    rounded="pill"
                    class="text-white text-none font-weight-bold"
                    prepend-icon="mdi-check-decagram-outline"
                    @click="approvalDialogOpen = true"
                  >
                    {{ $t('ai_bk_approval_actions') }}
                  </v-btn>

                  <v-btn
                    v-if="bkStore.canArchive && !selectedRule.is_archived"
                    size="small"
                    variant="tonal"
                    color="light-green-darken-1"
                    rounded="pill"
                    class="text-none font-weight-bold"
                    prepend-icon="mdi-archive-outline"
                    @click="approvalDialogOpen = true"
                  >
                    {{ $t('ai_bk_archive_rule') }}
                  </v-btn>
                </div>
              </div>

              <!-- Version Selector / History Pills -->
              <div>
                <div class="text-caption font-weight-bold text-medium-emphasis mb-2">
                  {{ $t('ai_bk_versions_history') }}
                </div>
                <div class="d-flex align-center flex-wrap ga-2">
                  <v-chip
                    v-for="ver in (selectedRule.versions || [])"
                    :key="ver.id"
                    size="small"
                    :color="Number(selectedVersion?.id) === Number(ver.id) ? '#42A5F5' : statusColor(ver.status)"
                    :variant="Number(selectedVersion?.id) === Number(ver.id) ? 'flat' : 'tonal'"
                    :class="Number(selectedVersion?.id) === Number(ver.id) ? 'text-white font-weight-bold' : 'font-weight-medium'"
                    class="cursor-pointer"
                    @click="selectedVersionId = ver.id"
                  >
                    v{{ ver.version_number }} · {{ $t(`ai_bk_status_${ver.status}`) }}
                    <span v-if="ver.id === selectedRule.active_version_id" class="ms-1">★</span>
                  </v-chip>
                </div>
              </div>

              <!-- Version Metadata & Source Permissions -->
              <v-row v-if="selectedVersion" dense style="row-gap: 8px;">
                <v-col cols="12" sm="6">
                  <div class="ai-bk-subbox pa-3 rounded-xl h-100 text-caption d-flex flex-column ga-1">
                    <div>
                      <span class="text-medium-emphasis">{{ $t('ai_bk_effective_window') }}:</span>
                      <strong class="ms-1">
                        {{ formatDate(selectedVersion.effective_from) || '—' }} → {{ formatDate(selectedVersion.effective_to) || '∞' }}
                      </strong>
                    </div>
                    <div v-if="selectedVersion.immutable_hash">
                      <span class="text-medium-emphasis">{{ $t('ai_bk_immutable_hash') }}:</span>
                      <code class="ms-1">{{ String(selectedVersion.immutable_hash).slice(0, 16) }}…</code>
                    </div>
                    <div v-if="selectedVersion.change_reason">
                      <span class="text-medium-emphasis">{{ $t('ai_bk_change_reason') }}:</span>
                      <span class="ms-1">{{ selectedVersion.change_reason }}</span>
                    </div>
                    <div v-if="selectedVersion.rejection_reason" class="text-error">
                      <strong>{{ $t('ai_bk_rejection_reason') }}:</strong> {{ selectedVersion.rejection_reason }}
                    </div>
                  </div>
                </v-col>

                <v-col cols="12" sm="6">
                  <div class="ai-bk-subbox pa-3 rounded-xl h-100 text-caption d-flex flex-column ga-1">
                    <div class="font-weight-bold mb-1">{{ $t('ai_bk_source_permissions') }}</div>
                    <div v-if="selectedSourceAccess">
                      <v-chip
                        size="x-small"
                        :color="selectedSourceAccess.allowed ? 'success' : 'warning'"
                        variant="tonal"
                        class="font-weight-bold"
                      >
                        <v-icon start size="12">
                          {{ selectedSourceAccess.allowed ? 'mdi-shield-check-outline' : 'mdi-shield-alert-outline' }}
                        </v-icon>
                        {{ selectedSourceAccess.allowed ? $t('ai_bk_source_authorized') : $t('ai_bk_source_denied') }}
                      </v-chip>
                      <div v-if="selectedSourceAccess.missing_permissions?.length" class="text-warning mt-1">
                        {{ selectedSourceAccess.missing_permissions.join(', ') }}
                      </div>
                    </div>
                    <div v-if="selectedVersion.creator?.name">
                      <span class="text-medium-emphasis">{{ $t('ai_bk_created_by') }}:</span>
                      <strong class="ms-1">{{ selectedVersion.creator.name }}</strong>
                    </div>
                    <div v-if="selectedVersion.submitter?.name">
                      <span class="text-medium-emphasis">{{ $t('ai_bk_submitted_by') }}:</span>
                      <strong class="ms-1">{{ selectedVersion.submitter.name }}</strong>
                    </div>
                    <div v-if="selectedVersion.approver?.name">
                      <span class="text-medium-emphasis">{{ $t('ai_bk_approved_by') }}:</span>
                      <strong class="ms-1">{{ selectedVersion.approver.name }}</strong>
                    </div>
                    <div v-if="selectedVersion.rejector?.name">
                      <span class="text-medium-emphasis">{{ $t('ai_bk_rejected_by') }}:</span>
                      <strong class="ms-1">{{ selectedVersion.rejector.name }}</strong>
                    </div>
                  </div>
                </v-col>
              </v-row>

              <!-- Formula & Variables -->
              <div v-if="selectedVersion" class="ai-bk-formula-box pa-3 rounded-xl">
                <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-1">
                  <span class="text-caption font-weight-bold" style="color: #42A5F5;">
                    {{ $t('ai_bk_formula_preview') }}
                  </span>
                  <v-chip size="x-small" color="#42A5F5" variant="tonal" class="font-weight-bold">
                    {{ selectedVersion.unit }} · {{ $t('ai_bk_field_precision') }}: {{ selectedVersion.precision }}
                  </v-chip>
                </div>
                <div class="text-body-2 font-weight-semibold mb-1">
                  {{ localizedFormulaHuman(selectedVersion) || renderAstReadable(selectedVersion.formula_ast) }}
                </div>
                <code class="ai-bk-code-inline">{{ renderAstReadable(selectedVersion.formula_ast) }}</code>

                <div class="mt-3">
                  <div class="text-caption font-weight-bold text-medium-emphasis mb-1">
                    {{ $t('ai_bk_variables') }}
                  </div>
                  <div class="d-flex flex-wrap ga-2">
                    <v-chip
                      v-for="v in (selectedVersion.variables || [])"
                      :key="v.name"
                      size="small"
                      color="#42A5F5"
                      variant="outlined"
                      class="font-weight-medium"
                    >
                      {{ v.name }} = {{ v.aggregate }}({{ v.source_key }}.{{ v.field }})
                    </v-chip>
                  </div>
                </div>
              </div>

              <!-- Aliases & Keywords -->
              <div v-if="selectedVersion" class="d-flex flex-column ga-2">
                <div v-if="selectedVersion.aliases?.length">
                  <div class="text-caption font-weight-bold text-medium-emphasis mb-1">
                    {{ $t('ai_bk_aliases') }}
                  </div>
                  <div class="d-flex flex-wrap ga-1">
                    <v-chip
                      v-for="al in selectedVersion.aliases"
                      :key="al.id || `${al.locale}-${al.alias}`"
                      size="x-small"
                      color="#42A5F5"
                      variant="tonal"
                      class="font-weight-medium"
                    >
                      [{{ al.locale }}] {{ al.alias }}
                    </v-chip>
                  </div>
                </div>

                <div v-if="selectedVersion.keywords?.length">
                  <div class="text-caption font-weight-bold text-medium-emphasis mb-1">
                    {{ $t('ai_bk_keywords') }}
                  </div>
                  <div class="d-flex flex-wrap ga-1">
                    <v-chip
                      v-for="(kw, ki) in selectedVersion.keywords"
                      :key="`kw-${ki}`"
                      size="x-small"
                      color="#42A5F5"
                      variant="outlined"
                    >
                      {{ kw }}
                    </v-chip>
                  </div>
                </div>
              </div>

              <!-- Approval Ledger -->
              <div v-if="selectedRule.approvals?.length">
                <div class="text-caption font-weight-bold text-medium-emphasis mb-2">
                  {{ $t('ai_bk_approval_ledger') }}
                </div>
                <div class="d-flex flex-column ga-1">
                  <div
                    v-for="ap in selectedRule.approvals"
                    :key="ap.id"
                    class="ai-bk-subbox px-3 py-2 rounded-lg text-caption d-flex align-center justify-space-between flex-wrap ga-2"
                  >
                    <div>
                      <strong style="color: #42A5F5;">{{ ap.action }}</strong>
                      <span v-if="ap.version?.version_number" class="ms-1">v{{ ap.version.version_number }}</span>
                      <span v-if="ap.actor?.name" class="ms-1">· {{ ap.actor.name }}</span>
                      <span v-if="ap.comment" class="ms-2 text-medium-emphasis">"{{ ap.comment }}"</span>
                    </div>
                    <span class="text-medium-emphasis">{{ formatDateTime(ap.created_at) }}</span>
                  </div>
                </div>
              </div>
            </div>
          </div>
        </div>
      </template>

      <!-- ============================================================
           SUB-TAB 2: KNOWLEDGE NOTES
           ============================================================ -->
      <template v-else-if="activeSubTab === 'notes'">
        <div class="ai-bk-card pa-3 rounded-xl">
          <v-row dense align="center" style="row-gap: 8px;">
            <v-col cols="12" sm="5">
              <v-text-field
                v-model="noteFilters.q"
                :placeholder="$t('ai_bk_search_placeholder')"
                variant="outlined"
                density="compact"
                rounded
                color="#42A5F5"
                hide-details
                clearable
                prepend-inner-icon="mdi-magnify"
                @update:model-value="debouncedFetchNotes"
              />
            </v-col>
            <v-col cols="6" sm="3">
              <v-select
                v-model="noteFilters.category"
                :items="noteCategoryFilterOptions"
                item-title="title"
                item-value="value"
                :label="$t('ai_bk_filter_category')"
                variant="outlined"
                density="compact"
                rounded
                color="#42A5F5"
                hide-details
                @update:model-value="applyNoteFilters"
              />
            </v-col>
            <v-col cols="6" sm="2">
              <v-select
                v-model="noteFilters.status"
                :items="noteStatusFilterOptions"
                item-title="title"
                item-value="value"
                :label="$t('ai_bk_filter_status')"
                variant="outlined"
                density="compact"
                rounded
                color="#42A5F5"
                hide-details
                @update:model-value="applyNoteFilters"
              />
            </v-col>
            <v-col cols="12" sm="2" class="d-flex justify-end">
              <v-btn
                size="x-small"
                variant="tonal"
                color="warning"
                rounded="pill"
                class="text-none font-weight-bold"
                prepend-icon="mdi-filter-remove-outline"
                @click="clearNoteFilters"
              >
                {{ $t('ai_bk_clear_filters') }}
              </v-btn>
            </v-col>
          </v-row>
        </div>

        <div v-if="bkStore.loadingNotes && bkStore.notes.length === 0" class="pa-4 text-center">
          <v-progress-circular indeterminate color="#42A5F5" size="28" />
        </div>

        <div v-else-if="bkStore.notes.length === 0" class="ai-bk-empty-card rounded-xl pa-6 text-center">
          <div class="ai-bk-empty-orb mx-auto mb-3 d-flex align-center justify-center rounded-circle">
            <v-icon size="28" color="#42A5F5">mdi-notebook-outline</v-icon>
          </div>
          <div class="text-subtitle-1 font-weight-bold mb-1">
            {{ $t('ai_bk_empty_notes_title') }}
          </div>
          <div class="text-caption text-medium-emphasis">
            {{ $t('ai_bk_empty_notes_desc') }}
          </div>
        </div>

        <div v-else class="ai-bk-notes-grid">
          <div
            v-for="note in bkStore.notes"
            :key="note.id"
            class="ai-bk-card pa-4 rounded-xl d-flex flex-column justify-space-between ga-3"
          >
            <div>
              <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-2">
                <code class="ai-bk-code-tag">{{ note.code }}</code>
                <v-chip
                  size="x-small"
                  :color="statusColor(note.status)"
                  variant="tonal"
                  class="font-weight-bold"
                >
                  {{ $t(`ai_bk_status_${note.status}`) }}
                </v-chip>
              </div>
              <div class="text-subtitle-2 font-weight-bold mb-1">
                {{ localizedNoteTitle(note) }}
              </div>
              <div class="text-caption text-medium-emphasis ai-bk-note-excerpt">
                {{ localizedNoteContent(note) }}
              </div>
            </div>

            <div class="d-flex align-center justify-space-between flex-wrap ga-2 pt-2 border-t">
              <div class="d-flex align-center flex-wrap ga-1">
                <v-chip size="x-small" color="#42A5F5" variant="tonal" class="font-weight-medium">
                  {{ $t(`ai_bk_note_cat_${note.category}`) }}
                </v-chip>
                <v-chip v-if="note.linked_rule?.code" size="x-small" color="#42A5F5" variant="outlined">
                  {{ note.linked_rule.code }}
                </v-chip>
              </div>

              <v-btn
                v-if="bkStore.canEdit || bkStore.canApprove || bkStore.canArchive || bkStore.canCreate"
                size="x-small"
                variant="tonal"
                color="#42A5F5"
                rounded="pill"
                class="text-none font-weight-bold"
                prepend-icon="mdi-pencil-outline"
                @click="openEditNote(note)"
              >
                {{ $t('edit') }}
              </v-btn>
            </div>
          </div>
        </div>
      </template>

      <!-- ============================================================
           SUB-TAB 3: USAGE & AUDIT LOG
           ============================================================ -->
      <template v-else>
        <div class="ai-bk-card pa-3 rounded-xl">
          <v-row dense align="center" style="row-gap: 8px;">
            <v-col cols="12" sm="4">
              <v-select
                v-model="logFilters.action"
                :items="logActionFilterOptions"
                item-title="title"
                item-value="value"
                :label="$t('ai_bk_log_action')"
                variant="outlined"
                density="compact"
                rounded
                color="#42A5F5"
                hide-details
                @update:model-value="fetchLogsPage(1)"
              />
            </v-col>
            <v-col cols="12" sm="4">
              <v-select
                v-model="logFilters.outcome"
                :items="logOutcomeFilterOptions"
                item-title="title"
                item-value="value"
                :label="$t('ai_bk_log_outcome')"
                variant="outlined"
                density="compact"
                rounded
                color="#42A5F5"
                hide-details
                @update:model-value="fetchLogsPage(1)"
              />
            </v-col>
            <v-col cols="12" sm="4" class="d-flex justify-end">
              <v-btn
                size="x-small"
                variant="tonal"
                color="warning"
                rounded="pill"
                class="text-none font-weight-bold"
                prepend-icon="mdi-filter-remove-outline"
                @click="clearLogFilters"
              >
                {{ $t('ai_bk_clear_filters') }}
              </v-btn>
            </v-col>
          </v-row>
        </div>

        <div v-if="bkStore.loadingUsageLogs" class="pa-4 text-center">
          <v-progress-circular indeterminate color="#42A5F5" size="28" />
        </div>

        <div v-else-if="bkStore.usageLogs.length === 0" class="ai-bk-empty-card rounded-xl pa-6 text-center">
          <div class="ai-bk-empty-orb mx-auto mb-3 d-flex align-center justify-center rounded-circle">
            <v-icon size="28" color="#42A5F5">mdi-clipboard-text-clock-outline</v-icon>
          </div>
          <div class="text-subtitle-1 font-weight-bold mb-1">
            {{ $t('ai_bk_empty_logs_title') }}
          </div>
          <div class="text-caption text-medium-emphasis">
            {{ $t('ai_bk_empty_logs_desc') }}
          </div>
        </div>

        <div v-else class="ai-bk-card rounded-xl overflow-hidden">
          <div class="ai-table-scroll ma-0 border-0">
            <table>
              <thead>
                <tr>
                  <th>{{ $t('ai_bk_log_timestamp') }}</th>
                  <th>{{ $t('ai_bk_log_outcome') }}</th>
                  <th>{{ $t('ai_bk_log_action') }}</th>
                  <th>{{ $t('ai_bk_log_rule_version') }}</th>
                  <th>{{ $t('ai_bk_log_period') }}</th>
                  <th>{{ $t('ai_bk_log_actor') }}</th>
                  <th>{{ $t('ai_bk_log_result') }}</th>
                  <th>{{ $t('ai_bk_log_duration') }}</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="log in bkStore.usageLogs" :key="log.id">
                  <td class="text-no-wrap">{{ formatDateTime(log.created_at) }}</td>
                  <td>
                    <v-chip
                      size="x-small"
                      :color="logOutcomeColor(log.outcome)"
                      variant="tonal"
                      class="font-weight-bold"
                    >
                      {{ $t(`ai_bk_log_outcome_${log.outcome}`) }}
                    </v-chip>
                    <div v-if="log.denied_reason" class="text-caption text-error mt-1">
                      {{ log.denied_reason }}
                    </div>
                  </td>
                  <td>{{ $t(`ai_bk_log_action_${log.action}`) }}</td>
                  <td>
                    <code v-if="log.rule?.code">{{ log.rule.code }}</code>
                    <span v-if="log.version_number" class="ms-1">v{{ log.version_number }}</span>
                  </td>
                  <td class="text-no-wrap">
                    <span v-if="log.period_start || log.period_end">
                      {{ formatDate(log.period_start) || '—' }} → {{ formatDate(log.period_end) || '—' }}
                    </span>
                    <span v-else>—</span>
                  </td>
                  <td>{{ log.user?.name || '—' }}</td>
                  <td>
                    <span v-if="log.result_value !== null && log.result_value !== undefined">
                      {{ log.result_value }} {{ log.result_unit || '' }}
                    </span>
                    <span v-else>—</span>
                  </td>
                  <td class="text-no-wrap">{{ log.duration_ms ?? 0 }} ms</td>
                </tr>
              </tbody>
            </table>
          </div>

          <div
            v-if="bkStore.usageLogsMeta.last_page > 1"
            class="d-flex align-center justify-space-between px-4 py-2 border-t text-caption"
          >
            <span>
              {{ $t('page') }} {{ bkStore.usageLogsMeta.current_page }} {{ $t('of') }} {{ bkStore.usageLogsMeta.last_page }}
            </span>
            <div class="d-flex ga-2">
              <v-btn
                size="x-small"
                variant="tonal"
                color="#42A5F5"
                rounded="pill"
                :disabled="bkStore.usageLogsMeta.current_page <= 1"
                @click="fetchLogsPage(bkStore.usageLogsMeta.current_page - 1)"
              >
                {{ $t('previous') }}
              </v-btn>
              <v-btn
                size="x-small"
                variant="tonal"
                color="#42A5F5"
                rounded="pill"
                :disabled="bkStore.usageLogsMeta.current_page >= bkStore.usageLogsMeta.last_page"
                @click="fetchLogsPage(bkStore.usageLogsMeta.current_page + 1)"
              >
                {{ $t('next') }}
              </v-btn>
            </div>
          </div>
        </div>
      </template>
    </div>

    <!-- Dialogs -->
    <RuleBuilderDialog
      v-model="builderDialog.show"
      :mode="builderDialog.mode"
      :rule="selectedRule"
      :version="builderDialog.version"
      @saved="onRuleSaved"
    />

    <RuleTestPreviewDialog
      v-model="testDialogOpen"
      :rule="selectedRule"
      :version="selectedVersion"
      :source-access="selectedSourceAccess"
      @tested="onRuleUpdated"
    />

    <RuleApprovalDialog
      v-model="approvalDialogOpen"
      :rule="selectedRule"
      :version="selectedVersion"
      @updated="onRuleUpdated"
    />

    <KnowledgeNoteDialog
      v-model="noteDialog.show"
      :note="noteDialog.note"
      @saved="onNoteSaved"
    />
  </div>
</template>

<script setup>
import { ref, reactive, computed, watch, onMounted, onBeforeUnmount } from 'vue';
import { useI18n } from 'vue-i18n';
import { useTheme } from 'vuetify';
import { useAiBusinessKnowledge } from '@/stores/aiBusinessKnowledge';
import RuleBuilderDialog from './RuleBuilderDialog.vue';
import RuleTestPreviewDialog from './RuleTestPreviewDialog.vue';
import RuleApprovalDialog from './RuleApprovalDialog.vue';
import KnowledgeNoteDialog from './KnowledgeNoteDialog.vue';

const { t, locale } = useI18n();
const theme = useTheme();
const bkStore = useAiBusinessKnowledge();

const isDark = computed(() => Boolean(theme.global.current.value.dark));
const activeSubTab = ref('rules');
const selectedVersionId = ref(null);
const testDialogOpen = ref(false);
const approvalDialogOpen = ref(false);

const builderDialog = reactive({
  show: false,
  mode: 'create',
  version: null,
});

const noteDialog = reactive({
  show: false,
  note: null,
});

const ruleFilters = reactive({
  q: '',
  category: '',
  scope: '',
  status: '',
  includeArchived: false,
});

const noteFilters = reactive({
  q: '',
  category: '',
  status: '',
});

const logFilters = reactive({
  action: '',
  outcome: '',
});

let ruleSearchTimer = null;
let noteSearchTimer = null;

const selectedRule = computed(() => bkStore.selectedRule);
const selectedSourceAccess = computed(() => bkStore.selectedRuleSourceAccess || selectedRule.value?.source_access || null);

const selectedVersion = computed(() => {
  const r = selectedRule.value;
  if (!r) return null;
  const versions = Array.isArray(r.versions) ? r.versions : [];
  if (selectedVersionId.value) {
    const found = versions.find((v) => Number(v.id) === Number(selectedVersionId.value));
    if (found) return found;
  }
  return versions.find((v) => Number(v.id) === Number(r.active_version_id))
    || versions[0]
    || r.active_version
    || r.latest_version
    || null;
});

watch(
  () => selectedRule.value?.id,
  () => {
    const r = selectedRule.value;
    selectedVersionId.value = r?.active_version_id || r?.versions?.[0]?.id || null;
  }
);

const categoryFilterOptions = computed(() => [
  { title: t('ai_bk_filter_all'), value: '' },
  { title: t('ai_bk_cat_production_yield'), value: 'production_yield' },
  { title: t('ai_bk_cat_costing'), value: 'costing' },
  { title: t('ai_bk_cat_stock'), value: 'stock' },
  { title: t('ai_bk_cat_invoicing'), value: 'invoicing' },
  { title: t('ai_bk_cat_quality'), value: 'quality' },
  { title: t('ai_bk_cat_general'), value: 'general' },
]);

const scopeFilterOptions = computed(() => [
  { title: t('ai_bk_filter_all'), value: '' },
  { title: t('ai_bk_scope_company'), value: 'company' },
  { title: t('ai_bk_scope_production'), value: 'production' },
  { title: t('ai_bk_scope_charges'), value: 'charges' },
  { title: t('ai_bk_scope_warehouse'), value: 'warehouse' },
  { title: t('ai_bk_scope_shipping'), value: 'shipping' },
]);

const ruleStatusFilterOptions = computed(() => [
  { title: t('ai_bk_filter_all'), value: '' },
  { title: t('ai_bk_status_draft'), value: 'draft' },
  { title: t('ai_bk_status_pending'), value: 'pending' },
  { title: t('ai_bk_status_active'), value: 'active' },
  { title: t('ai_bk_status_superseded'), value: 'superseded' },
  { title: t('ai_bk_status_rejected'), value: 'rejected' },
  { title: t('ai_bk_status_archived'), value: 'archived' },
]);

const noteCategoryFilterOptions = computed(() => [
  { title: t('ai_bk_filter_all'), value: '' },
  { title: t('ai_bk_note_cat_procedure'), value: 'procedure' },
  { title: t('ai_bk_note_cat_terminology'), value: 'terminology' },
  { title: t('ai_bk_note_cat_policy'), value: 'policy' },
  { title: t('ai_bk_note_cat_faq'), value: 'faq' },
]);

const noteStatusFilterOptions = computed(() => [
  { title: t('ai_bk_filter_all'), value: '' },
  { title: t('ai_bk_status_draft'), value: 'draft' },
  { title: t('ai_bk_status_pending'), value: 'pending' },
  { title: t('ai_bk_status_active'), value: 'active' },
  { title: t('ai_bk_status_rejected'), value: 'rejected' },
  { title: t('ai_bk_status_archived'), value: 'archived' },
]);

const logActionFilterOptions = computed(() => [
  { title: t('ai_bk_filter_all'), value: '' },
  { title: t('ai_bk_log_action_search'), value: 'search' },
  { title: t('ai_bk_log_action_calculate'), value: 'calculate' },
  { title: t('ai_bk_log_action_test'), value: 'test' },
]);

const logOutcomeFilterOptions = computed(() => [
  { title: t('ai_bk_filter_all'), value: '' },
  { title: t('ai_bk_log_outcome_success'), value: 'success' },
  { title: t('ai_bk_log_outcome_denied'), value: 'denied' },
  { title: t('ai_bk_log_outcome_validation_error'), value: 'validation_error' },
  { title: t('ai_bk_log_outcome_conflict'), value: 'conflict' },
  { title: t('ai_bk_log_outcome_not_found'), value: 'not_found' },
  { title: t('ai_bk_log_outcome_zero_denominator'), value: 'zero_denominator' },
  { title: t('ai_bk_log_outcome_error'), value: 'error' },
]);

const canEditSelectedVersion = computed(() =>
  Boolean(
    bkStore.canEdit
    && selectedRule.value
    && !selectedRule.value.is_archived
    && selectedVersion.value
    && (selectedVersion.value.status === 'draft' || selectedVersion.value.status === 'rejected')
  )
);

const canBranchSelectedRule = computed(() =>
  Boolean(
    bkStore.canEdit
    && selectedRule.value
    && !selectedRule.value.is_archived
    && (
      selectedRule.value.active_version_id
      || (selectedRule.value.versions || []).some((v) => v.status === 'active' || v.status === 'superseded')
    )
  )
);

const canOpenApprovalDialog = computed(() =>
  Boolean(
    selectedRule.value
    && selectedVersion.value
    && (bkStore.canCreate || bkStore.canEdit || bkStore.canApprove)
  )
);

function uiLang() {
  const clean = String(locale.value || 'en').slice(0, 2).toLowerCase();
  return ['en', 'fr', 'es'].includes(clean) ? clean : 'en';
}

function localizedVersionName(v) {
  if (!v) return '';
  const lang = uiLang();
  return v[`name_${lang}`] || v.name_en || v.name_fr || v.name_es || v.name_ar || '';
}

function localizedVersionDesc(v) {
  if (!v) return '';
  const lang = uiLang();
  return v[`description_${lang}`] || v.description_en || v.description_fr || v.description_es || '';
}

function localizedFormulaHuman(v) {
  if (!v) return '';
  const lang = uiLang();
  return v[`formula_human_${lang}`] || v.formula_human_en || v.formula_human_fr || v.formula_human_es || '';
}

function localizedNoteTitle(n) {
  if (!n) return '';
  const lang = uiLang();
  return n[`title_${lang}`] || n.title_en || n.title_fr || n.title_es || n.title_ar || '';
}

function localizedNoteContent(n) {
  if (!n) return '';
  const lang = uiLang();
  return n[`content_${lang}`] || n.content_en || n.content_fr || n.content_es || n.content_ar || '';
}

function ruleDisplayStatus(rule) {
  if (rule.is_archived) return 'archived';
  if (rule.active_version?.status) return rule.active_version.status;
  return rule.latest_version?.status || 'draft';
}

function statusColor(status) {
  switch (status) {
    case 'active':
      return 'success';
    case 'pending':
      return 'warning';
    case 'rejected':
      return 'error';
    case 'archived':
      return 'light-green-darken-1';
    case 'superseded':
      return 'grey';
    default:
      return '#42A5F5';
  }
}

function logOutcomeColor(outcome) {
  if (outcome === 'success') return 'success';
  if (outcome === 'denied' || outcome === 'error') return 'error';
  if (outcome === 'zero_denominator' || outcome === 'conflict') return 'warning';
  return '#42A5F5';
}

function renderAstReadable(node) {
  if (!node || typeof node !== 'object') return '—';
  switch (node.type) {
    case 'constant':
      return String(node.value ?? 0);
    case 'variable':
      return node.name || '?';
    case 'binary': {
      const sym = { ADD: '+', SUB: '-', MUL: '*', DIV: '/' }[node.op] || node.op;
      return `(${renderAstReadable(node.left)} ${sym} ${renderAstReadable(node.right)})`;
    }
    case 'percentage':
      return `(${renderAstReadable(node.numerator)} / ${renderAstReadable(node.denominator)}) * 100`;
    case 'round':
      return `ROUND(${renderAstReadable(node.value)}, ${node.precision ?? 2})`;
    case 'if': {
      const c = node.condition || {};
      return `IF(${renderAstReadable(c.left)} ${c.op || ''} ${renderAstReadable(c.right)}, ${renderAstReadable(node.then)}, ${renderAstReadable(node.else)})`;
    }
    default:
      return JSON.stringify(node);
  }
}

function formatDate(val) {
  if (!val) return '';
  return String(val).slice(0, 10);
}

function formatDateTime(iso) {
  if (!iso) return '—';
  const d = new Date(iso);
  if (Number.isNaN(d.getTime())) return String(iso);
  return d.toLocaleString(uiLang(), {
    month: 'short',
    day: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
  });
}

async function selectRule(rule) {
  if (!rule?.id) return;
  await bkStore.fetchRuleDetail(rule.id).catch(() => {});
}

function applyRuleFilters() {
  bkStore.setFilters({ ...ruleFilters });
  bkStore.fetchRules({ ...ruleFilters }, { force: true }).catch(() => {});
}

function debouncedFetchRules() {
  if (ruleSearchTimer) clearTimeout(ruleSearchTimer);
  ruleSearchTimer = setTimeout(() => applyRuleFilters(), 280);
}

function clearRuleFilters() {
  ruleFilters.q = '';
  ruleFilters.category = '';
  ruleFilters.scope = '';
  ruleFilters.status = '';
  ruleFilters.includeArchived = false;
  bkStore.resetFilters();
  bkStore.fetchRules({}, { force: true }).catch(() => {});
}

function applyNoteFilters() {
  bkStore.fetchNotes({ ...noteFilters }, { force: true }).catch(() => {});
}

function debouncedFetchNotes() {
  if (noteSearchTimer) clearTimeout(noteSearchTimer);
  noteSearchTimer = setTimeout(() => applyNoteFilters(), 280);
}

function clearNoteFilters() {
  noteFilters.q = '';
  noteFilters.category = '';
  noteFilters.status = '';
  bkStore.fetchNotes({}, { force: true }).catch(() => {});
}

function fetchLogsPage(page = 1) {
  bkStore.fetchUsageLogs({
    ...logFilters,
    page,
    per_page: 25,
  }).catch(() => {});
}

function clearLogFilters() {
  logFilters.action = '';
  logFilters.outcome = '';
  fetchLogsPage(1);
}

function switchSubTab(tab) {
  activeSubTab.value = tab;
  if (tab === 'logs' && bkStore.usageLogs.length === 0) {
    fetchLogsPage(1);
  }
}

function refreshCurrentTab() {
  if (activeSubTab.value === 'rules') {
    bkStore.fetchRules({ ...ruleFilters }, { force: true }).catch(() => {});
    if (selectedRule.value?.id) {
      bkStore.fetchRuleDetail(selectedRule.value.id).catch(() => {});
    }
  } else if (activeSubTab.value === 'notes') {
    bkStore.fetchNotes({ ...noteFilters }, { force: true }).catch(() => {});
  } else {
    fetchLogsPage(bkStore.usageLogsMeta?.current_page || 1);
  }
}

function openCreateRule() {
  builderDialog.mode = 'create';
  builderDialog.version = null;
  builderDialog.show = true;
}

function openEditRuleVersion() {
  builderDialog.mode = 'edit';
  builderDialog.version = selectedVersion.value;
  builderDialog.show = true;
}

function openBranchRuleVersion() {
  builderDialog.mode = 'branch';
  builderDialog.version = selectedVersion.value;
  builderDialog.show = true;
}

function openCreateNote() {
  noteDialog.note = null;
  noteDialog.show = true;
}

function openEditNote(note) {
  noteDialog.note = note;
  noteDialog.show = true;
}

async function onRuleSaved(rule) {
  if (rule?.id) {
    await bkStore.fetchRuleDetail(rule.id).catch(() => {});
  }
}

async function onRuleUpdated() {
  if (selectedRule.value?.id) {
    await bkStore.fetchRuleDetail(selectedRule.value.id).catch(() => {});
  }
}

function onNoteSaved() {
  bkStore.fetchNotes({ ...noteFilters }, { force: true }).catch(() => {});
}

onMounted(async () => {
  const caps = await bkStore.fetchCapabilities(false).catch(() => null);
  if (caps?.view || bkStore.canView) {
    await Promise.all([
      bkStore.fetchRules().catch(() => {}),
      bkStore.fetchNotes().catch(() => {}),
    ]);
    if (!bkStore.selectedRule && bkStore.rules.length > 0) {
      await bkStore.fetchRuleDetail(bkStore.rules[0].id).catch(() => {});
    }
  }
});

onBeforeUnmount(() => {
  if (ruleSearchTimer) clearTimeout(ruleSearchTimer);
  if (noteSearchTimer) clearTimeout(noteSearchTimer);
});
</script>

<style scoped>
.ai-bk-panel {
  container-type: inline-size;
  container-name: ai-panel;
  min-height: 0;
  min-width: 0;
  overflow: hidden;
  background: var(--ai-canvas, #F8FAFC);
}

.ai-bk-panel--dark {
  background: var(--ai-canvas, #0B1221);
}

.ai-bk-toolbar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 10px;
  padding: 12px 16px;
  background: var(--ai-surface, #FFFFFF);
  border-bottom: 1px solid var(--ai-border, rgba(21, 101, 192, 0.13));
}

.ai-bk-panel--dark .ai-bk-toolbar {
  background: var(--ai-surface, #131B2E);
  border-bottom-color: var(--ai-border, rgba(66, 165, 245, 0.18));
}

.ai-bk-toolbar-lead {
  display: flex;
  align-items: center;
  gap: 10px;
  flex: 1 1 240px;
}

.ai-bk-hero-badge {
  width: 36px;
  height: 36px;
  background: linear-gradient(135deg, #1565C0 0%, #1E88E5 40%, #42A5F5 100%);
  box-shadow: 0 4px 12px rgba(21, 101, 192, 0.25);
}

.ai-bk-heading {
  font-size: 0.94rem;
  font-weight: 700;
  line-height: 1.25;
  color: var(--ai-text-primary, #0F172A);
  margin: 0;
}

.ai-bk-panel--dark .ai-bk-heading {
  color: var(--ai-text-primary, #F1F5F9);
}

.ai-bk-subtitle {
  font-size: 0.75rem;
  color: var(--ai-text-muted, #64748B);
  margin-top: 2px;
}

.ai-bk-scroll {
  display: flex;
  flex-direction: column;
  gap: 12px;
  padding: 14px 16px 20px;
  overflow-y: auto;
  overflow-x: hidden;
  min-width: 0;
}

.ai-bk-scroll > * {
  flex-shrink: 0;
}

.ai-bk-kpi-grid {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 8px;
}

.ai-bk-kpi-card {
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: 2px;
  padding: 10px 8px;
  border-radius: 14px;
  border: 1px solid var(--ai-border, rgba(21, 101, 192, 0.14));
  background: var(--ai-surface, #FFFFFF);
}

.ai-bk-panel--dark .ai-bk-kpi-card {
  background: var(--ai-surface, #131B2E);
  border-color: var(--ai-border, rgba(66, 165, 245, 0.18));
}

.ai-bk-kpi-label {
  font-size: 0.72rem;
  font-weight: 600;
  color: var(--ai-text-muted, #64748B);
  max-width: 100%;
}

.ai-bk-kpi-value {
  font-size: 1.2rem;
  font-weight: 800;
  line-height: 1.2;
}

.ai-bk-card {
  background: var(--ai-surface, #FFFFFF);
  border: 1px solid var(--ai-border, rgba(21, 101, 192, 0.14));
}

.ai-bk-panel--dark .ai-bk-card {
  background: var(--ai-surface, #131B2E);
  border-color: var(--ai-border, rgba(66, 165, 245, 0.18));
}

.ai-bk-subbox {
  background: var(--ai-surface-subtle, #F1F5F9);
  border: 1px solid var(--ai-border, rgba(21, 101, 192, 0.12));
}

.ai-bk-panel--dark .ai-bk-subbox {
  background: var(--ai-surface-subtle, #1A243B);
  border-color: var(--ai-border, rgba(66, 165, 245, 0.16));
}

.ai-bk-empty-card {
  background: var(--ai-surface, #FFFFFF);
  border: 1px dashed rgba(66, 165, 245, 0.38);
}

.ai-bk-panel--dark .ai-bk-empty-card {
  background: var(--ai-surface, #131B2E);
}

.ai-bk-empty-orb {
  width: 56px;
  height: 56px;
  background: rgba(66, 165, 245, 0.12);
}

.ai-bk-master-detail {
  display: grid;
  grid-template-columns: minmax(260px, 340px) minmax(0, 1fr);
  gap: 12px;
  align-items: start;
}

.ai-bk-rule-item {
  width: 100%;
  background: var(--ai-surface, #FFFFFF);
  border: 1px solid var(--ai-border, rgba(21, 101, 192, 0.14));
  color: inherit;
  cursor: pointer;
  transition: border-color 160ms ease, background-color 160ms ease;
}

.ai-bk-panel--dark .ai-bk-rule-item {
  background: var(--ai-surface, #131B2E);
  border-color: var(--ai-border, rgba(66, 165, 245, 0.18));
}

.ai-bk-rule-item--selected {
  border-color: #42A5F5 !important;
  background: rgba(66, 165, 245, 0.08) !important;
}

.ai-bk-code-tag {
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
  font-size: 0.74rem;
  font-weight: 700;
  color: #1565C0;
}

.ai-bk-panel--dark .ai-bk-code-tag {
  color: #90CAF9;
}

.ai-bk-formula-box {
  background: rgba(66, 165, 245, 0.06);
  border: 1px solid rgba(66, 165, 245, 0.22);
}

.ai-bk-code-inline {
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
  font-size: 0.76rem;
  color: #1565C0;
  word-break: break-word;
}

.ai-bk-panel--dark .ai-bk-code-inline {
  color: #90CAF9;
}

.ai-bk-notes-grid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(260px, 1fr));
  gap: 12px;
}

.ai-bk-note-excerpt {
  display: -webkit-box;
  -webkit-line-clamp: 3;
  -webkit-box-orient: vertical;
  overflow: hidden;
  line-height: 1.45;
}

@container ai-panel (max-width: 780px) {
  .ai-bk-master-detail {
    grid-template-columns: minmax(0, 1fr);
  }
}
</style>
