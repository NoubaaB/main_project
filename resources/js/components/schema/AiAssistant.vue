<template>
  <div class="ai-assistant-root">
    <!-- Floating Round Draggable FAB (4-Corner Magnetic Spring Snap) -->
    <div
      ref="fabRef"
      class="ai-fab-container"
      :class="{ 'is-dragging': fabDragging, 'is-hidden-dialog': store.isOpen }"
      :style="fabTransformStyle"
      role="button"
      tabindex="0"
      :aria-label="$t('ai_open_assistant')"
      :title="`${$t('ai_assistant')} (${$t('drag_to_reposition')})`"
      @pointerdown="onFabPointerDown"
      @pointermove="onFabPointerMove"
      @pointerup="onFabPointerUp"
      @pointercancel="onFabPointerCancel"
      @keydown.enter.prevent="store.toggleDialog()"
      @keydown.space.prevent="store.toggleDialog()"
    >
      <div class="ai-fab-button">
        <v-icon size="26" color="white" class="ai-fab-icon">mdi-robot-excited-outline</v-icon>
        <span
          class="ai-fab-status-dot"
          :class="store.lmstudioOnline ? 'dot-online' : 'dot-offline'"
        ></span>
      </div>
      <v-tooltip v-if="!fabDragging" activator="parent" location="top" :open-delay="350">
        <div class="text-caption font-weight-bold">{{ $t('ai_assistant') }}</div>
        <div class="text-caption" style="opacity: 0.82;">{{ $t('shortcut_toggle_ai') }} • {{ $t('drag_to_reposition') }}</div>
      </v-tooltip>
    </div>

    <!-- Main AI Assistant Modal Dialog (Draggable + 8-Direction Resizable Floating Window) -->
    <v-dialog
      v-model="store.isOpen"
      :fullscreen="isModalFullscreen"
      :persistent="Boolean(windowDragging || resizingDir || justInteracted)"
      :width="isModalFullscreen ? '100%' : undefined"
      :max-width="isModalFullscreen ? '100%' : 'none'"
      :content-class="dialogContentClass"
      scrollable
      @dragover.prevent="onDragOver"
      @dragleave.prevent="onDragLeave"
      @drop.prevent="onDropFile"
    >
      <div
        ref="windowFrameRef"
        class="ai-window-frame"
        :class="{
          'is-fullscreen': isModalFullscreen,
          'is-window-dragging': windowDragging,
          'is-window-resizing': Boolean(resizingDir),
          'is-window-settling': windowSettling,
          'is-compact-window': isCompactWindow,
        }"
        :style="windowFrameStyle"
      >
        <v-card
          class="ai-dialog-card d-flex flex-column"
          :class="[
            isModalFullscreen ? 'rounded-0' : 'rounded-xl',
            main.is_dark ? 'ai-surface-dark' : 'ai-surface-light',
            { 'has-dev-bar-clearance': store.isDevToggleVisible && isModalFullscreen, 'ai-is-rtl': isRtl }
          ]"
          :dir="isRtl ? 'rtl' : 'ltr'"
          elevation="24"
        >
          <!-- Drag & Drop Overlay -->
          <div v-if="isDragHover" class="ai-drop-overlay">
            <div class="ai-drop-box rounded-xl pa-6 text-center">
              <v-icon size="46" color="#42A5F5" class="mb-2">mdi-file-excel-outline</v-icon>
              <div class="text-subtitle-1 font-weight-bold text-charge">{{ $t('excel_drop_hint') }}</div>
              <div class="text-caption text-medium-emphasis">.xlsx / .xls / .csv</div>
            </div>
          </div>

          <!-- Hero Header (claude.md Charge Gradient + Window Drag Bar) -->
          <div
            class="ai-hero flex-shrink-0"
            :class="{
              'is-draggable': !isModalFullscreen,
              'is-dragging-window': windowDragging,
            }"
            @pointerdown="onWindowHeaderPointerDown"
            @pointermove="onWindowHeaderPointerMove"
            @pointerup="onWindowHeaderPointerUp"
            @pointercancel="onWindowHeaderPointerCancel"
            @dblclick="onWindowHeaderDblClick"
          >
            <div
              v-if="!isModalFullscreen"
              class="ai-window-drag-grip"
              :title="$t('ai_drag_window')"
              aria-hidden="true"
            ></div>
            <div class="ai-hero-inner d-flex align-center justify-space-between ga-2 flex-wrap">
            <!-- Left Identity -->
            <div class="d-flex align-center ga-2 ga-sm-3" style="min-width: 0; flex: 1 1 200px;">
              <v-btn
                icon
                size="small"
                variant="text"
                color="white"
                class="flex-shrink-0"
                :title="$t('conversations_history')"
                @click="store.historyDrawer = !store.historyDrawer"
              >
                <v-icon size="20">mdi-menu</v-icon>
              </v-btn>

              <div class="ai-hero-icon flex-shrink-0">
                <v-icon size="22" color="white">mdi-creation</v-icon>
              </div>

              <div style="min-width: 0; flex: 1 1 auto;">
                <div class="d-flex align-center ga-2 flex-wrap">
                  <span class="ai-hero-title text-truncate">{{ $t('ai_assistant') }}</span>
                  <v-chip
                    size="x-small"
                    variant="flat"
                    :color="store.lmstudioOnline ? '#10B981' : '#F59E0B'"
                    class="text-white font-weight-bold flex-shrink-0"
                  >
                    <v-icon start size="10">{{ store.lmstudioOnline ? 'mdi-lan-connect' : 'mdi-lan-disconnect' }}</v-icon>
                    {{ store.lmstudioOnline ? $t('online') : $t('offline') }}
                  </v-chip>
                  <v-chip
                    size="x-small"
                    variant="outlined"
                    color="white"
                    class="d-none d-md-inline-flex font-weight-bold flex-shrink-0"
                    style="border-color: rgba(255,255,255,0.38);"
                    :title="fiscalContext.explanation"
                  >
                    <v-icon start size="11">{{ fiscalContext.applies_tva ? 'mdi-percent-outline' : 'mdi-shield-check-outline' }}</v-icon>
                    {{ fiscalContext.badge_label }}
                  </v-chip>
                </div>
                <div
                  class="text-caption text-white text-truncate"
                  style="opacity: 0.88;"
                  :title="heroSubtitle"
                >
                  {{ heroSubtitle }}
                </div>
              </div>
            </div>

            <!-- Right Controls -->
            <div class="d-flex align-center ga-1 flex-wrap flex-shrink-0">
              <!-- Model Select + Refresh Live Models (desktop wide window) -->
              <div
                v-if="!isCompactWindow"
                class="d-none d-sm-flex align-center ga-1 flex-shrink-0"
              >
                <div style="width: 215px; max-width: 230px;">
                  <v-select
                    v-model="selectedModelProxy"
                    :items="store.models"
                    :item-title="canSwitchModel ? 'selectorLabel' : 'name'"
                    item-value="id"
                    :disabled="!canSwitchModel || store.isStreaming"
                    density="compact"
                    variant="outlined"
                    rounded
                    color="#42A5F5"
                    bg-color="rgba(255,255,255,0.96)"
                    class="ai-hero-select"
                    hide-details
                    :loading="store.loadingModels"
                    :menu-props="{ contentClass: 'ai-model-select-menu', maxWidth: 360 }"
                    :title="canSwitchModel ? $t('choose_ai_model') : $t('ai_no_model_access')"
                  >
                    <template #prepend-inner>
                      <v-icon size="15" color="#1565C0">{{ canSwitchModel ? 'mdi-brain' : 'mdi-lock-outline' }}</v-icon>
                    </template>
                    <template #selection="{ item }">
                      <div class="ai-model-selection d-flex align-center ga-1 text-truncate">
                        <span
                          v-if="canSwitchModel && item?.raw?.is_loaded"
                          class="ai-model-loaded-dot flex-shrink-0"
                          :title="$t('ai_model_loaded')"
                        ></span>
                        <span class="ai-model-selection-label text-truncate">
                          {{ getModelDisplayLabel(item?.raw ?? item) }}
                        </span>
                      </div>
                    </template>
                    <template #item="{ item, props: itemProps }">
                      <v-list-item
                        v-bind="itemProps"
                        :title="undefined"
                        density="compact"
                        class="ai-model-menu-item"
                      >
                        <template #prepend>
                          <span
                            v-if="canSwitchModel"
                            class="ai-model-state-dot me-2 flex-shrink-0"
                            :class="item?.raw?.is_loaded ? 'is-loaded' : 'is-unloaded'"
                          ></span>
                          <v-icon v-else size="15" color="#1565C0" class="me-2">mdi-lock-outline</v-icon>
                        </template>
                        <template #title>
                          <div class="d-flex align-center ga-1" style="min-width: 0;">
                            <span class="text-caption font-weight-bold text-truncate">
                              {{ getModelDisplayLabel(item?.raw ?? item) }}
                            </span>
                          </div>
                        </template>
                        <template v-if="canSwitchModel" #subtitle>
                          <div class="d-flex align-center ga-1 text-caption text-medium-emphasis" style="font-size: 10.5px;">
                            <span>{{ item?.raw?.is_loaded ? $t('ai_model_loaded') : $t('ai_model_available') }}</span>
                            <template v-if="formatModelContext(item?.raw)">
                              <span>•</span>
                              <span class="tabular-nums">{{ $t('ai_model_ctx', { ctx: formatModelContext(item?.raw) }) }}</span>
                            </template>
                            <template v-if="item?.raw?.quantization">
                              <span>•</span>
                              <span>{{ item.raw.quantization }}</span>
                            </template>
                          </div>
                        </template>
                        <template #append>
                          <div v-if="canSwitchModel" class="d-flex align-center ga-1 ms-2 flex-shrink-0">
                            <v-chip
                              v-if="item?.raw?.is_loaded"
                              size="x-small"
                              color="success"
                              variant="tonal"
                              class="font-weight-bold"
                            >
                              {{ $t('ai_model_loaded') }}
                            </v-chip>
                            <v-chip
                              size="x-small"
                              color="#42A5F5"
                              variant="tonal"
                              class="font-weight-bold text-uppercase"
                            >
                              {{ getModelTypeBadge(item?.raw) }}
                            </v-chip>
                          </div>
                        </template>
                      </v-list-item>
                    </template>
                  </v-select>
                </div>

                <v-btn
                  v-if="canSwitchModel"
                  icon
                  size="small"
                  variant="flat"
                  color="#42A5F5"
                  height="34"
                  width="34"
                  class="flex-shrink-0 ai-hero-pill-btn ai-refresh-models-btn text-white"
                  :disabled="store.loadingModels || store.isStreaming"
                  :title="$t('ai_refresh_models')"
                  :aria-label="$t('ai_refresh_models')"
                  @click="store.refreshModels()"
                >
                  <v-icon
                    size="17"
                    color="white"
                    :class="{ 'ai-spin-icon': store.loadingModels }"
                  >
                    mdi-refresh
                  </v-icon>
                </v-btn>
              </div>

              <!-- Thinking Level Menu -->
              <v-menu location="bottom end">
                <template #activator="{ props: lvlProps }">
                  <v-btn
                    v-bind="lvlProps"
                    height="34"
                    variant="tonal"
                    color="white"
                    rounded="pill"
                    class="text-none flex-shrink-0 d-none d-sm-inline-flex ai-hero-pill-btn"
                    :title="$t('thinking_level')"
                  >
                    <v-icon size="16" start>mdi-head-cog-outline</v-icon>
                    <span class="text-caption font-weight-bold text-capitalize">{{ store.thinkingLevel }}</span>
                  </v-btn>
                </template>
                <v-list density="compact" rounded="lg" elevation="8">
                  <v-list-subheader class="text-caption font-weight-bold">{{ $t('thinking_level') }}</v-list-subheader>
                  <v-list-item
                    v-for="lvl in thinkingLevels"
                    :key="lvl.value"
                    :active="store.thinkingLevel === lvl.value"
                    color="#42A5F5"
                    @click="store.setThinkingLevel(lvl.value)"
                  >
                    <template #prepend>
                      <v-icon size="16" color="#42A5F5">{{ lvl.icon }}</v-icon>
                    </template>
                    <v-list-item-title class="text-caption font-weight-medium">{{ $t(lvl.labelKey) }}</v-list-item-title>
                  </v-list-item>
                </v-list>
              </v-menu>

              <!-- Temporary Chat Toggle -->
              <v-btn
                size="small"
                :variant="store.isTemporary ? 'flat' : 'text'"
                :color="store.isTemporary ? '#FFECB3' : 'white'"
                :icon="!store.isTemporary || isCompactWindow || isXsViewport"
                rounded="pill"
                class="flex-shrink-0 ai-temp-toggle-btn font-weight-bold"
                :style="store.isTemporary ? { color: '#1E293B' } : undefined"
                :disabled="store.isStreaming"
                :title="store.isTemporary ? $t('ai_exit_temporary_chat') : $t('ai_temporary_chat')"
                @click="store.toggleTemporaryMode()"
              >
                <v-icon
                  size="19"
                  :color="store.isTemporary ? '#1E293B' : 'white'"
                  :start="store.isTemporary && !isCompactWindow && !isXsViewport"
                >
                  mdi-incognito
                </v-icon>
                <span
                  v-if="store.isTemporary && !isCompactWindow && !isXsViewport"
                  class="text-caption font-weight-bold"
                  style="color: #1E293B;"
                >
                  {{ $t('ai_temporary_chat') }}
                </span>
              </v-btn>

              <!-- New Conversation -->
              <v-btn
                icon
                size="small"
                variant="text"
                color="white"
                class="flex-shrink-0"
                :title="$t('new_conversation')"
                @click="store.createNewConversation()"
              >
                <v-icon size="19">mdi-square-edit-outline</v-icon>
              </v-btn>

              <!-- Overflow Actions Menu (Export, Import, Select, Temporary, Reset Size, Model on compact/mobile) -->
              <v-menu location="bottom end">
                <template #activator="{ props: moreProps }">
                  <v-btn
                    v-bind="moreProps"
                    icon
                    size="small"
                    variant="text"
                    color="white"
                    class="flex-shrink-0"
                    :title="$t('actions')"
                  >
                    <v-icon size="19">mdi-dots-vertical</v-icon>
                  </v-btn>
                </template>
                <v-list density="compact" rounded="lg" elevation="10" min-width="230">
                  <v-list-item
                    prepend-icon="mdi-incognito"
                    :disabled="store.isStreaming"
                    @click="onStartTemporaryChat"
                  >
                    <v-list-item-title class="text-caption">{{ $t('ai_new_temporary_chat') }}</v-list-item-title>
                  </v-list-item>
                  <v-list-item
                    v-if="displayedMessages.length > 0"
                    prepend-icon="mdi-checkbox-multiple-marked-outline"
                    :active="store.selectionMode"
                    color="#42A5F5"
                    @click="store.toggleSelectionMode()"
                  >
                    <v-list-item-title class="text-caption">
                      {{ store.selectionMode ? $t('ai_exit_selection') : $t('ai_select_messages') }}
                    </v-list-item-title>
                  </v-list-item>
                  <v-divider class="my-1" />
                  <v-list-item
                    prepend-icon="mdi-download"
                    :disabled="!store.displayedActiveConversationId && !(store.isTemporary && displayedMessages.length > 0)"
                    @click="handleExportConversation"
                  >
                    <v-list-item-title class="text-caption">{{ $t('export_conversation') }}</v-list-item-title>
                  </v-list-item>
                  <v-list-item prepend-icon="mdi-upload" @click="triggerImportJson">
                    <v-list-item-title class="text-caption">{{ $t('import_conversation') }}</v-list-item-title>
                  </v-list-item>
                  <v-list-item
                    v-if="!isXsViewport"
                    prepend-icon="mdi-fit-to-screen-outline"
                    :disabled="!isModalFullscreen && !hasCustomWindowRect"
                    @click="resetWindowGeometry(true)"
                  >
                    <v-list-item-title class="text-caption">{{ $t('ai_reset_window_layout') }}</v-list-item-title>
                  </v-list-item>
                  <v-divider v-if="isXsViewport || isCompactWindow" class="my-1" />
                  <div
                    v-if="isXsViewport || isCompactWindow"
                    class="d-flex align-center justify-space-between pe-2"
                  >
                    <v-list-subheader class="text-caption">{{ $t('choose_ai_model') }}</v-list-subheader>
                    <v-btn
                      v-if="canSwitchModel"
                      icon
                      size="x-small"
                      variant="flat"
                      color="#42A5F5"
                      class="text-white"
                      :disabled="store.loadingModels || store.isStreaming"
                      :title="$t('ai_refresh_models')"
                      :aria-label="$t('ai_refresh_models')"
                      @click.stop="store.refreshModels()"
                    >
                      <v-icon size="14" color="white" :class="{ 'ai-spin-icon': store.loadingModels }">mdi-refresh</v-icon>
                    </v-btn>
                  </div>
                  <v-list-item
                    v-for="m in store.models"
                    v-show="isXsViewport || isCompactWindow"
                    :key="'mob-m-' + m.id"
                    :active="store.selectedModel === m.id"
                    :disabled="!canSwitchModel || store.isStreaming"
                    color="#42A5F5"
                    @click="store.setSelectedModel(m.id)"
                  >
                    <template #prepend>
                      <span
                        v-if="canSwitchModel && m.is_loaded"
                        class="ai-model-state-dot is-loaded me-2 flex-shrink-0"
                        :title="$t('ai_model_loaded')"
                      ></span>
                      <v-icon v-else size="16" color="#42A5F5">{{ canSwitchModel ? 'mdi-brain' : 'mdi-lock-outline' }}</v-icon>
                    </template>
                    <v-list-item-title class="text-caption font-weight-medium text-truncate">
                      {{ getModelDisplayLabel(m) }}
                    </v-list-item-title>
                    <template v-if="canSwitchModel" #append>
                      <div class="d-flex align-center ga-1 ms-2 flex-shrink-0">
                        <v-chip
                          v-if="m.is_loaded"
                          size="x-small"
                          color="success"
                          variant="tonal"
                          class="font-weight-bold"
                        >
                          {{ $t('ai_model_loaded') }}
                        </v-chip>
                        <v-chip
                          size="x-small"
                          color="#42A5F5"
                          variant="tonal"
                          class="font-weight-bold text-uppercase"
                        >
                          {{ getModelTypeBadge(m) }}
                        </v-chip>
                      </div>
                    </template>
                  </v-list-item>
                  <v-divider class="my-1" />
                  <v-list-subheader class="text-caption">{{ $t('thinking_level') }}</v-list-subheader>
                  <v-list-item
                    v-for="lvl in thinkingLevels"
                    :key="'m-' + lvl.value"
                    :active="store.thinkingLevel === lvl.value"
                    color="#42A5F5"
                    @click="store.setThinkingLevel(lvl.value)"
                  >
                    <template #prepend>
                      <v-icon size="16" color="#42A5F5">{{ lvl.icon }}</v-icon>
                    </template>
                    <v-list-item-title class="text-caption">{{ $t(lvl.labelKey) }}</v-list-item-title>
                  </v-list-item>
                </v-list>
              </v-menu>

              <!-- Expand / Collapse Modal -->
              <v-btn
                v-if="!isXsViewport"
                icon
                size="small"
                variant="text"
                color="white"
                class="flex-shrink-0"
                :title="store.isExpanded ? $t('exit_fullscreen') : $t('fullscreen_view')"
                @click="toggleWindowExpanded"
              >
                <v-icon size="19">{{ store.isExpanded ? 'mdi-arrow-collapse' : 'mdi-arrow-expand' }}</v-icon>
              </v-btn>

              <!-- Close -->
              <v-btn
                icon
                size="small"
                variant="text"
                color="white"
                class="flex-shrink-0"
                :title="$t('ai_close_assistant')"
                @click="store.closeDialog()"
              >
                <v-icon size="20">mdi-close</v-icon>
              </v-btn>
            </div>
          </div>
        </div>

        <!-- Hidden file inputs -->
        <input
          ref="excelFileInput"
          type="file"
          accept=".xlsx,.xls,.csv"
          class="d-none"
          @change="onExcelFileSelected"
        />
        <input
          ref="importJsonInput"
          type="file"
          accept=".json,application/json"
          class="d-none"
          @change="onImportJsonSelected"
        />

        <!-- Main Body: Collapsible History Drawer + Chat Workspace -->
        <div class="ai-body-shell d-flex flex-grow-1" style="min-height: 0; overflow: hidden; position: relative;">
          <!-- History Sidebar -->
          <aside
            v-if="store.historyDrawer"
            class="ai-history-sidebar d-flex flex-column flex-shrink-0"
            :class="{ 'is-overlay-mobile': isMobileSidebar }"
          >
            <div class="pa-3 border-b">
              <div class="d-flex align-center justify-space-between mb-2">
                <span class="text-caption font-weight-bold text-charge d-flex align-center ga-1">
                  <v-icon size="15" color="#42A5F5">mdi-history</v-icon>
                  {{ $t('conversations') }}
                  <v-chip size="x-small" color="#42A5F5" variant="tonal" class="tabular-nums font-weight-bold">
                    {{ formatInt(filteredConversations.length) }}
                  </v-chip>
                </span>
                <div class="d-flex align-center ga-1">
                  <v-btn
                    v-if="store.displayedConversations.length > 0"
                    icon
                    size="x-small"
                    variant="text"
                    color="error"
                    :title="$t('clear_all_conversations')"
                    @click="clearAllConfirmDialog = true"
                  >
                    <v-icon size="15">mdi-delete-sweep-outline</v-icon>
                  </v-btn>
                  <v-btn
                    v-if="isMobileSidebar"
                    icon
                    size="x-small"
                    variant="text"
                    @click="store.historyDrawer = false"
                  >
                    <v-icon size="15">mdi-close</v-icon>
                  </v-btn>
                </div>
              </div>

              <!-- AddCharge Styled Search Input -->
              <v-text-field
                v-model="convSearch"
                density="compact"
                variant="outlined"
                rounded
                color="#42A5F5"
                class="text-charge"
                hide-details
                clearable
                prepend-inner-icon="mdi-magnify"
                :placeholder="$t('search')"
              />

              <v-btn
                block
                size="small"
                :variant="store.isTemporary ? 'flat' : 'tonal'"
                color="#42A5F5"
                rounded="lg"
                class="mt-2 font-weight-bold text-none"
                :class="{ 'text-white': store.isTemporary }"
                prepend-icon="mdi-incognito"
                :disabled="store.isStreaming"
                @click="onStartTemporaryChat"
              >
                {{ $t('ai_new_temporary_chat') }}
              </v-btn>
            </div>

            <!-- Conversation List Body -->
            <div class="ai-history-scroll flex-grow-1 pa-2">
              <!-- Skeleton Loader for Conversations -->
              <template v-if="store.loadingConversations">
                <div class="text-caption text-medium-emphasis px-2 pb-2">{{ $t('ai_loading_conversations') }}</div>
                <div
                  v-for="s in 6"
                  :key="'conv-skel-' + s"
                  class="ai-conv-item d-flex align-start ga-2 pa-2 mb-1 rounded-lg"
                >
                  <v-skeleton-loader type="avatar" width="30" height="30" class="app-skel-cell flex-shrink-0" />
                  <div class="d-flex flex-column ga-2 flex-grow-1" style="min-width: 0;">
                    <v-skeleton-loader type="text" width="84%" class="app-skel-cell" />
                    <v-skeleton-loader type="text" width="60%" class="app-skel-cell" />
                    <v-skeleton-loader type="text" width="42%" class="app-skel-cell" />
                  </div>
                </div>
              </template>

              <!-- Empty Conversations State -->
              <template v-else-if="filteredConversations.length === 0">
                <div class="text-center pa-6">
                  <v-icon size="36" color="medium-emphasis" class="mb-2">mdi-chat-outline</v-icon>
                  <div class="text-caption font-weight-bold">{{ $t('no_conversations_found') }}</div>
                  <div class="text-caption text-medium-emphasis mt-1">{{ $t('ai_empty_conversations_desc') }}</div>
                </div>
              </template>

              <!-- Conversations Items (Paginated/Windowed for 1,000+ rows) -->
              <template v-else>
                <div
                  v-for="conv in visibleConversations"
                  :key="'conv-' + conv.id"
                  class="ai-conv-item d-flex align-start ga-2 pa-2 mb-1 rounded-lg cursor-pointer"
                  :class="{ 'is-active': String(conv.id) === String(store.displayedActiveConversationId) }"
                  @click="onSelectConversation(conv.id)"
                >
                  <div class="ai-conv-avatar rounded-circle d-flex align-center justify-center flex-shrink-0">
                    <span v-if="conv.owner_name" class="text-caption font-weight-bold">{{ getInitials(conv.owner_name) }}</span>
                    <v-icon v-else size="16" color="#42A5F5">mdi-message-text-outline</v-icon>
                  </div>

                  <div style="min-width: 0; flex: 1 1 auto;">
                    <div
                      class="text-caption font-weight-bold ai-clamp-2"
                      dir="auto"
                      :title="(conv.title && conv.title.trim()) ? conv.title.trim() : $t('new_conversation')"
                    >
                      {{ (conv.title && conv.title.trim()) ? conv.title.trim() : $t('new_conversation') }}
                    </div>
                    <div
                      v-if="conv.owner_email"
                      class="text-caption text-medium-emphasis text-truncate"
                      style="font-size: 11px;"
                      :title="conv.owner_email"
                    >
                      {{ conv.owner_email }}
                    </div>
                    <div class="d-flex align-center ga-2 mt-1 flex-wrap text-medium-emphasis" style="font-size: 11px;">
                      <span v-if="conv.message_count !== undefined" class="tabular-nums">
                        {{ formatMessageCount(conv.message_count) }}
                      </span>
                      <span v-if="conv.last_message_at || conv.updated_at">
                        {{ formatRelativeTime(conv.last_message_at || conv.updated_at) }}
                      </span>
                    </div>
                  </div>

                  <v-btn
                    icon
                    size="x-small"
                    variant="text"
                    color="error"
                    class="flex-shrink-0 ai-conv-del-btn"
                    :title="$t('delete_conversation')"
                    @click.stop="store.deleteConversation(conv.id)"
                  >
                    <v-icon size="14">mdi-trash-can-outline</v-icon>
                  </v-btn>
                </div>

                <div v-if="filteredConversations.length > convDisplayLimit" class="text-center py-2">
                  <div class="text-caption text-medium-emphasis mb-1 tabular-nums">
                    {{ $t('ai_showing_rows', { shown: visibleConversations.length, total: filteredConversations.length }) }}
                  </div>
                  <v-btn
                    size="x-small"
                    variant="tonal"
                    color="#42A5F5"
                    rounded="lg"
                    @click="convDisplayLimit += 60"
                  >
                    {{ $t('ai_load_more') }}
                  </v-btn>
                </div>
              </template>
            </div>
          </aside>

          <!-- Chat Workspace Column -->
          <div class="ai-chat-column d-flex flex-column flex-grow-1" style="min-width: 0; min-height: 0; position: relative;">
            <!-- Real-time Sync & Select Strip -->
            <div
              v-if="store.lastSyncedAt || store.isFixtureActive || displayedMessages.length > 0"
              class="ai-sync-strip px-3 py-1 border-b d-flex align-center justify-space-between ga-2 flex-wrap text-caption"
            >
              <div class="d-flex align-center ga-2" style="min-width: 0;">
                <template v-if="store.lastSyncedAt">
                  <v-icon size="13" color="success" class="flex-shrink-0">mdi-sync</v-icon>
                  <span class="text-medium-emphasis text-truncate">
                    {{ $t('realtime_sync_active') }}
                    <template v-if="store.lastSyncedModel"> • {{ formatSafeModelName(store.lastSyncedModel) }}</template>
                  </span>
                </template>
              </div>
              <div class="d-flex align-center ga-2 flex-shrink-0">
                <v-chip
                  v-if="store.isFixtureActive"
                  size="x-small"
                  color="warning"
                  variant="tonal"
                  class="font-weight-bold flex-shrink-0"
                >
                  DEV: {{ store.devFixtureMode }}
                </v-chip>
                <v-btn
                  v-if="displayedMessages.length > 0"
                  size="x-small"
                  :variant="store.selectionMode ? 'flat' : 'tonal'"
                  color="#42A5F5"
                  rounded="pill"
                  class="font-weight-bold text-none flex-shrink-0"
                  :class="{ 'text-white': store.selectionMode }"
                  :prepend-icon="store.selectionMode ? 'mdi-check' : 'mdi-checkbox-multiple-marked-outline'"
                  :title="$t('ai_select_messages')"
                  @click="store.toggleSelectionMode()"
                >
                  {{ store.selectionMode ? $t('ai_exit_selection') : $t('select') }}
                </v-btn>
              </div>
            </div>

            <!-- Temporary Chat Mode Banner -->
            <div
              v-if="store.isTemporary"
              class="ai-temp-banner px-3 py-2 border-b d-flex align-center justify-space-between ga-2 flex-wrap"
            >
              <div class="d-flex align-center ga-2" style="min-width: 0; flex: 1 1 200px;">
                <v-icon size="17" color="warning" class="flex-shrink-0">mdi-incognito</v-icon>
                <span class="text-caption font-weight-bold ai-wrap-anywhere">
                  {{ $t('ai_temporary_chat_banner') }}
                </span>
              </div>
              <div class="d-flex align-center ga-1 flex-shrink-0 flex-wrap">
                <v-btn
                  v-if="store.temporaryMessages.length > 0"
                  size="x-small"
                  variant="text"
                  color="warning"
                  rounded="lg"
                  class="font-weight-bold text-none"
                  :disabled="store.isStreaming"
                  @click="store.clearTemporaryChat()"
                >
                  {{ $t('clear') }}
                </v-btn>
                <v-btn
                  size="x-small"
                  variant="tonal"
                  color="warning"
                  rounded="lg"
                  class="font-weight-bold text-none"
                  :disabled="store.isStreaming"
                  @click="store.toggleTemporaryMode(false)"
                >
                  {{ $t('exit') }}
                </v-btn>
              </div>
            </div>

            <!-- Messages Scroll Stage (keeps floating scroll pill bounded above footer bars & composer) -->
            <div class="ai-scroll-stage flex-grow-1">
              <!-- Messages Scroll Container -->
              <div
                ref="messagesScrollRef"
                class="ai-messages-scroll flex-grow-1 pa-3 pa-sm-4"
                @scroll.passive="onMessagesScroll"
              >
              <!-- Loading Messages Skeleton -->
              <template v-if="store.loadingMessages">
                <div class="d-flex flex-column ga-4">
                  <div class="text-caption text-medium-emphasis">{{ $t('ai_loading_messages') }}</div>
                  <div class="d-flex justify-end">
                    <v-card class="rounded-xl pa-3 border" width="62%" max-width="420" elevation="0">
                      <div class="d-flex flex-column ga-2">
                        <v-skeleton-loader type="text" width="90%" class="app-skel-cell" />
                        <v-skeleton-loader type="text" width="55%" class="app-skel-cell" />
                      </div>
                    </v-card>
                  </div>
                  <div class="d-flex align-start ga-2">
                    <v-skeleton-loader type="avatar" width="32" height="32" class="app-skel-cell flex-shrink-0" />
                    <div class="d-flex flex-column ga-2 flex-grow-1" style="min-width: 0;">
                      <v-skeleton-loader type="chip" width="160" height="28" class="app-skel-cell" />
                      <v-card class="rounded-xl border pa-3 ai-answer-card" elevation="0">
                        <div class="d-flex flex-column ga-2 py-1">
                          <v-skeleton-loader type="text" width="94%" class="app-skel-cell" />
                          <v-skeleton-loader type="text" width="80%" class="app-skel-cell" />
                          <v-skeleton-loader type="text" width="62%" class="app-skel-cell" />
                        </div>
                      </v-card>
                      <AiChartRenderer :loading="true" />
                    </div>
                  </div>
                </div>
              </template>

              <!-- Empty / Welcome Screen -->
              <template v-else-if="displayedMessages.length === 0">
                <div class="ai-welcome-container mx-auto py-4">
                  <div class="text-center mb-5">
                    <div
                      class="ai-welcome-badge mx-auto mb-3 d-flex align-center justify-center"
                      :class="{ 'is-temp': store.isTemporary }"
                    >
                      <v-icon size="32" color="white">
                        {{ store.isTemporary ? 'mdi-incognito' : 'mdi-robot-happy-outline' }}
                      </v-icon>
                    </div>
                    <h3 class="text-h6 font-weight-bold mb-1 ai-wrap-anywhere">
                      {{ store.isTemporary ? $t('ai_temporary_chat') : $t('ai_welcome_title') }}
                    </h3>
                    <p class="text-body-2 text-medium-emphasis mx-auto ai-wrap-anywhere" style="max-width: 560px;">
                      {{ store.isTemporary ? $t('ai_temporary_chat_welcome') : $t('ai_welcome_subtitle') }}
                    </p>
                    <div class="d-flex align-center justify-center ga-2 flex-wrap mt-2">
                      <v-chip
                        size="small"
                        :color="fiscalContext.applies_tva ? '#1565C0' : '#42A5F5'"
                        variant="tonal"
                        class="font-weight-bold"
                        :title="fiscalContext.explanation"
                      >
                        <v-icon start size="14">{{ fiscalContext.applies_tva ? 'mdi-percent-outline' : 'mdi-shield-check-outline' }}</v-icon>
                        {{ fiscalContext.badge_label }}
                      </v-chip>
                      <v-btn
                        v-if="!store.isTemporary"
                        size="small"
                        variant="tonal"
                        color="#42A5F5"
                        rounded="pill"
                        class="font-weight-bold text-none"
                        prepend-icon="mdi-incognito"
                        :disabled="store.isStreaming"
                        @click="onStartTemporaryChat"
                      >
                        {{ $t('ai_new_temporary_chat') }}
                      </v-btn>
                    </div>
                  </div>

                  <div class="ai-quick-grid">
                    <v-card
                      v-for="(qp, qIdx) in quickPromptCards"
                      :key="'qp-' + qIdx"
                      class="ai-quick-card rounded-xl border pa-3 cursor-pointer"
                      elevation="0"
                      @click="handleQuickPrompt(qp)"
                    >
                      <div class="d-flex align-start ga-2">
                        <div class="ai-quick-icon rounded-lg d-flex align-center justify-center flex-shrink-0">
                          <v-icon size="18" color="#42A5F5">{{ qp.icon }}</v-icon>
                        </div>
                        <div style="min-width: 0; flex: 1 1 auto;">
                          <div class="text-caption font-weight-bold ai-wrap-anywhere" dir="auto">
                            {{ qp.titleText || $t(qp.titleKey) }}
                          </div>
                          <div class="text-caption text-medium-emphasis ai-clamp-2 mt-1" style="font-size: 11px;">
                            {{ qp.descText || $t(qp.descKey) }}
                          </div>
                        </div>
                      </div>
                    </v-card>
                  </div>
                </div>
              </template>

              <!-- Messages Feed -->
              <template v-else>
                <!-- Load Earlier (Server Cursor OR 1,000+ local windowing) -->
                <div
                  v-if="store.hasMoreMessages || displayedMessages.length > visibleMessageCount"
                  class="text-center mb-3"
                >
                  <v-btn
                    size="x-small"
                    variant="tonal"
                    color="#42A5F5"
                    rounded="lg"
                    :loading="store.loadingOlderMessages"
                    @click="loadMoreMessages"
                  >
                    {{ $t('ai_load_more') }}
                    <span v-if="displayedMessages.length > visibleMessageCount" class="ml-1 tabular-nums">
                      ({{ visibleMessages.length }} / {{ displayedMessages.length }})
                    </span>
                  </v-btn>
                </div>

                <div class="d-flex flex-column ga-3">
                  <div
                    v-for="msg in visibleMessages"
                    :key="'msg-' + msg.id"
                    class="ai-msg-row d-flex align-start ga-2"
                    :class="[
                      msg.role === 'user' ? 'is-user' : 'is-assistant',
                      { 'is-selected': store.selectionMode && isMessageSelected(msg.id) }
                    ]"
                  >
                    <v-checkbox-btn
                      v-if="store.selectionMode"
                      :model-value="isMessageSelected(msg.id)"
                      :disabled="isMessageInFlight(msg)"
                      color="#42A5F5"
                      density="compact"
                      class="ai-select-checkbox flex-shrink-0 mt-1"
                      :aria-label="$t('select')"
                      @update:model-value="store.toggleMessageSelection(msg.id)"
                    />

                    <!-- USER MESSAGE -->
                    <template v-if="msg.role === 'user'">
                      <div class="ai-user-wrap d-flex align-start justify-end ga-2 flex-grow-1" style="min-width: 0;">
                        <div class="d-flex flex-column align-end" style="min-width: 0; max-width: min(85%, 620px);">
                          <div class="ai-user-bubble rounded-xl pa-3" style="min-width: 0; max-width: 100%;">
                            <!-- User Header (for break-ui multi-user / author rendering) -->
                            <div v-if="msg.author_name || msg.author_email" class="d-flex align-center justify-space-between ga-2 mb-1 flex-wrap">
                              <span v-if="msg.author_name" class="text-caption font-weight-bold text-white ai-wrap-anywhere" dir="auto">
                                {{ msg.author_name }}
                              </span>
                              <span v-if="msg.author_email" class="text-caption text-white ai-wrap-anywhere" style="opacity: 0.85; font-size: 11px;">
                                {{ msg.author_email }}
                              </span>
                            </div>

                            <!-- Reply Snippet -->
                            <div v-if="msg.reply_to" class="ai-reply-quote rounded-lg pa-2 mb-2 text-caption">
                              <div class="font-weight-bold mb-1">{{ $t('in_reply_to') }}</div>
                              <div class="ai-clamp-2 ai-wrap-anywhere" dir="auto">{{ msg.reply_to.text }}</div>
                            </div>

                            <!-- Attached Excel Chip -->
                            <div v-if="msg.file_name" class="mb-2">
                              <v-chip
                                size="x-small"
                                color="white"
                                variant="tonal"
                                class="font-weight-medium"
                                :title="msg.file_name"
                              >
                                <v-icon start size="13">mdi-file-excel-outline</v-icon>
                                {{ middleTruncate(msg.file_name, 34) }}
                              </v-chip>
                            </div>

                            <div class="ai-user-text text-body-2 ai-wrap-anywhere" dir="auto">
                              {{ msg.text }}
                            </div>

                            <div class="d-flex align-center justify-end ga-2 mt-1">
                              <span v-if="msg.created_at" class="text-caption text-white tabular-nums" style="opacity: 0.78; font-size: 10.5px;">
                                {{ formatMessageTime(msg.created_at) }}
                              </span>
                            </div>
                          </div>

                          <!-- User Message Actions Bar (Reply, Copy, Delete) -->
                          <div class="ai-user-actions d-flex align-center justify-end ga-1 mt-1 px-1">
                            <v-btn
                              icon
                              size="x-small"
                              variant="text"
                              color="medium-emphasis"
                              :title="$t('reply')"
                              @click="store.setReplyingTo(msg)"
                            >
                              <v-icon size="15">mdi-reply</v-icon>
                            </v-btn>
                            <v-btn
                              icon
                              size="x-small"
                              variant="text"
                              color="medium-emphasis"
                              :title="$t('copy')"
                              @click="copyText(msg.text)"
                            >
                              <v-icon size="15">mdi-content-copy</v-icon>
                            </v-btn>
                            <v-btn
                              icon
                              size="x-small"
                              variant="text"
                              color="medium-emphasis"
                              class="ai-msg-del-btn"
                              :disabled="isMessageInFlight(msg)"
                              :title="$t('delete')"
                              @click="store.deleteMessage(msg.id)"
                            >
                              <v-icon size="15">mdi-trash-can-outline</v-icon>
                            </v-btn>
                          </div>
                        </div>

                        <v-avatar
                          size="32"
                          color="#1565C0"
                          class="flex-shrink-0 text-white font-weight-bold text-caption"
                        >
                          {{ getInitials(msg.author_name || auth.user?.name || 'U') }}
                        </v-avatar>
                      </div>
                    </template>

                    <!-- ASSISTANT MESSAGE -->
                    <template v-else>
                      <div class="ai-assistant-wrap d-flex align-start ga-2 flex-grow-1" style="min-width: 0;">
                        <div class="ai-assistant-avatar rounded-circle d-flex align-center justify-center flex-shrink-0">
                          <v-icon size="18" color="white">mdi-robot-outline</v-icon>
                        </div>

                        <div class="ai-assistant-body d-flex flex-column ga-2" style="min-width: 0; flex: 1 1 auto;">
                          <!-- Reply Snippet -->
                          <div v-if="msg.reply_to" class="ai-reply-quote-assistant rounded-lg pa-2 text-caption border">
                            <div class="font-weight-bold text-charge">{{ $t('in_reply_to') }}</div>
                            <div class="ai-clamp-2 ai-wrap-anywhere" dir="auto">{{ msg.reply_to.text }}</div>
                          </div>

                          <!-- 1. COLLAPSIBLE STREAMED 'Thinking...' ACCORDION (EXACT SPEC) -->
                          <div
                            v-if="canViewAiThinking && (msg.isThinking || msg.hasReasoning || msg.reasoning)"
                            class="ai-thinking-accordion rounded-xl border"
                            :class="{ 'is-active-thinking': msg.isThinking }"
                          >
                            <button
                              type="button"
                              class="ai-thinking-header w-100 d-flex align-center justify-space-between ga-2 px-3 py-2 text-start"
                              :aria-expanded="String(Boolean(msg.thinkingExpanded))"
                              @click="store.toggleThinkingAccordion(msg.id)"
                            >
                              <div class="d-flex align-center ga-2" style="min-width: 0;">
                                <v-progress-circular
                                  v-if="msg.isThinking"
                                  indeterminate
                                  size="14"
                                  width="2"
                                  color="#42A5F5"
                                  class="flex-shrink-0"
                                />
                                <v-icon
                                  v-else
                                  size="16"
                                  color="#42A5F5"
                                  class="flex-shrink-0"
                                >
                                  mdi-head-lightbulb-outline
                                </v-icon>

                                <span class="text-caption font-weight-bold text-charge tabular-nums ai-wrap-anywhere">
                                  <template v-if="msg.isThinking">
                                    {{ $t('thinking_for_seconds', { seconds: formatThinkingSeconds(msg) }) }}
                                  </template>
                                  <template v-else>
                                    {{ $t('thought_for_duration', { seconds: formatThinkingSeconds(msg) }) }}
                                  </template>
                                </span>

                                <v-chip
                                  v-if="msg.isThinking && store.streamStage"
                                  size="x-small"
                                  color="#42A5F5"
                                  variant="tonal"
                                  class="font-weight-medium flex-shrink-0 d-none d-sm-inline-flex"
                                >
                                  {{ getStageLabel(store.streamStage) }}
                                </v-chip>
                              </div>

                              <div class="d-flex align-center ga-1 flex-shrink-0 text-medium-emphasis">
                                <span class="text-caption d-none d-sm-inline">
                                  {{ msg.thinkingExpanded ? $t('hide_reasoning') : $t('show_reasoning') }}
                                </span>
                                <v-icon size="16">
                                  {{ msg.thinkingExpanded ? 'mdi-chevron-up' : 'mdi-chevron-down' }}
                                </v-icon>
                              </div>
                            </button>

                            <v-expand-transition>
                              <div v-show="msg.thinkingExpanded" class="ai-thinking-content border-t px-3 py-2">
                                <div v-if="msg.isThinking && !msg.reasoning" class="d-flex flex-column ga-2 py-1">
                                  <v-skeleton-loader type="text" width="90%" class="app-skel-cell" />
                                  <v-skeleton-loader type="text" width="70%" class="app-skel-cell" />
                                </div>
                                <pre
                                  v-else
                                  class="ai-thinking-pre text-caption ai-wrap-anywhere"
                                  dir="auto"
                                >{{ msg.reasoning }}</pre>
                              </div>
                            </v-expand-transition>
                          </div>

                          <!-- 2. Waiting-for-answer Skeleton Card (Zero CLS) -->
                          <v-card
                            v-if="msg.isThinking && !msg.text"
                            class="rounded-xl border pa-3 ai-answer-card"
                            elevation="0"
                          >
                            <div class="d-flex align-center ga-2 mb-2 text-caption text-medium-emphasis">
                              <v-icon size="14" color="#42A5F5">mdi-database-search-outline</v-icon>
                              <span>{{ store.streamHint || getStageHint(store.streamStage) || $t('ai_is_thinking') }}</span>
                            </div>
                            <div class="d-flex flex-column ga-2 py-1">
                              <v-skeleton-loader type="text" width="94%" class="app-skel-cell" />
                              <v-skeleton-loader type="text" width="82%" class="app-skel-cell" />
                              <v-skeleton-loader type="text" width="58%" class="app-skel-cell" />
                            </div>
                          </v-card>

                          <!-- 2b. SSE / Stream Error Banner (never leave an empty blank card) -->
                          <v-alert
                            v-if="msg.metadata?.error && !msg.text"
                            type="error"
                            variant="tonal"
                            density="compact"
                            rounded="xl"
                            class="text-caption ai-wrap-anywhere"
                          >
                            {{ msg.metadata.error || $t('an_error_occurred') }}
                          </v-alert>

                          <!-- 3. Sanitized Markdown / HTML Answer Prose -->
                          <v-card
                            v-if="hasVisibleProse(msg) || (msg.isStreamingAnswer && !msg.isSynthesizingUi)"
                            class="rounded-xl border pa-3 pa-sm-4 ai-answer-card"
                            elevation="0"
                          >
                            <div
                              class="ai-markdown-prose text-body-2 ai-wrap-anywhere"
                              dir="auto"
                              v-html="renderSafeMarkdown(msg.text, msg)"
                            ></div>
                            <span v-if="msg.isStreamingAnswer" class="ai-streaming-cursor"></span>
                          </v-card>

                          <!-- 4. Executed SQL Query Panel -->
                          <div v-if="canViewAiSql && msg.metadata?.sqlQuery" class="ai-sql-box rounded-xl border">
                            <div
                              class="d-flex align-center justify-space-between ga-2 px-3 py-2 cursor-pointer flex-wrap"
                              @click="toggleSqlExpand(msg.id)"
                            >
                              <div class="d-flex align-center ga-2 flex-wrap" style="min-width: 0;">
                                <v-icon size="15" color="#42A5F5" class="flex-shrink-0">mdi-database-eye-outline</v-icon>
                                <span class="text-caption font-weight-bold text-charge">{{ $t('executed_sql_query') }}</span>
                                <v-chip
                                  v-if="msg.metadata.rowCount !== undefined"
                                  size="x-small"
                                  :color="msg.metadata.dataFound === false ? 'warning' : '#42A5F5'"
                                  variant="tonal"
                                  class="tabular-nums font-weight-bold flex-shrink-0"
                                >
                                  {{ formatRowCount(msg.metadata.rowCount) }}
                                </v-chip>
                              </div>

                              <div class="d-flex align-center ga-1 flex-shrink-0">
                                <v-btn
                                  size="x-small"
                                  variant="text"
                                  color="#42A5F5"
                                  class="text-none"
                                  @click.stop="copyText(msg.metadata.sqlQuery)"
                                >
                                  <v-icon size="13" start>mdi-content-copy</v-icon>
                                  {{ $t('copy_sql') }}
                                </v-btn>
                                <v-icon size="16">{{ expandedSqlIds[msg.id] ? 'mdi-chevron-up' : 'mdi-chevron-down' }}</v-icon>
                              </div>
                            </div>

                            <v-expand-transition>
                              <div v-show="expandedSqlIds[msg.id]" class="border-t px-3 py-2">
                                <pre class="ai-sql-pre text-caption ai-wrap-anywhere">{{ msg.metadata.sqlQuery }}</pre>
                                <div v-if="msg.metadata.dataFound === false" class="text-caption text-warning mt-1">
                                  {{ $t('data_not_found_in_database') }}
                                </div>
                              </div>
                            </v-expand-transition>
                          </div>

                          <!-- 4b. Generative Native Vue 3 + Vuetify 3 + ApexCharts UI Blocks -->
                          <div
                            v-if="msg.isSynthesizingUi || getMessageUiBlocks(msg).length"
                            class="ai-vue-blocks-wrap d-flex flex-column ga-3"
                          >
                            <template v-if="getMessageUiBlocks(msg).length">
                              <AiVueRenderer
                                v-for="(uiBlock, uIdx) in getMessageUiBlocks(msg)"
                                :key="'ui-block-' + msg.id + '-' + (uiBlock.id || uIdx)"
                                :block="uiBlock"
                                :loading="false"
                                :fiscal-badge="msg.metadata?.fiscal_badge || fiscalContext.badge_label"
                                @follow-up="handleUiFollowUp"
                                @navigate="handleUiNavigate"
                                @notify="triggerSummarySnackbar"
                              />
                            </template>
                            <template v-else>
                              <AiVueRenderer
                                v-for="skIdx in Math.min(Math.max(1, Number(msg.expectedUiCount || 1)), 2)"
                                :key="'ui-skel-' + msg.id + '-' + skIdx"
                                :loading="true"
                                :fiscal-badge="msg.metadata?.fiscal_badge || fiscalContext.badge_label"
                              />
                            </template>
                          </div>

                          <!-- 5. Multi-Chart ApexCharts + KPI Grid Renderer (or Synthesizing Skeletons) -->
                          <div v-if="shouldShowMessageCharts(msg)" class="ai-charts-block">
                            <div v-if="getMessageCharts(msg).length > 1" class="d-flex align-center ga-2 mb-2">
                              <v-chip size="x-small" color="#42A5F5" variant="tonal" class="font-weight-bold">
                                <v-icon start size="12">mdi-chart-multiple</v-icon>
                                {{ $t('ai_charts_generated', { count: getMessageCharts(msg).length }) }}
                              </v-chip>
                            </div>

                            <div
                              class="ai-charts-grid"
                              :class="{ 'is-multi': !isNarrowChatPane && (getMessageCharts(msg).length > 1 || Number(msg.expectedChartCount || 0) > 1) }"
                            >
                              <template v-if="getMessageCharts(msg).length">
                                <div
                                  v-for="(chartItem, cIdx) in getMessageCharts(msg)"
                                  :key="'chart-' + msg.id + '-' + cIdx"
                                  class="ai-chart-grid-item"
                                  :class="getChartLayoutClass(chartItem, getMessageCharts(msg), cIdx)"
                                >
                                  <AiChartRenderer :loading="false" :chart="chartItem" />
                                </div>
                              </template>
                              <template v-else>
                                <div
                                  v-for="skIdx in Math.min(Math.max(1, Number(msg.expectedChartCount || 1)), 4)"
                                  :key="'chart-skel-' + msg.id + '-' + skIdx"
                                  class="ai-chart-grid-item"
                                  :class="Number(msg.expectedChartCount || 1) > 1 ? 'is-half' : 'is-full'"
                                >
                                  <AiChartRenderer :loading="true" />
                                </div>
                              </template>
                            </div>
                          </div>

                          <!-- 6. Direct DB CRUD Action Card -->
                          <v-card
                            v-if="msg.metadata?.action"
                            class="ai-crud-card rounded-xl border pa-3"
                            elevation="0"
                          >
                            <div class="d-flex align-center justify-space-between ga-2 mb-2 flex-wrap">
                              <div class="d-flex align-center ga-2 flex-wrap" style="min-width: 0;">
                                <v-icon
                                  size="18"
                                  :color="getActionHeaderIconColor(msg.metadata.action)"
                                  class="flex-shrink-0"
                                >
                                  {{ getActionHeaderIcon(msg.metadata.action) }}
                                </v-icon>
                                <span class="text-subtitle-2 font-weight-bold ai-wrap-anywhere">
                                  {{ getActionHeaderTitle(msg.metadata.action) }}
                                </span>
                                <v-chip
                                  size="x-small"
                                  :color="getActionTypeColor(msg.metadata.action.type)"
                                  variant="flat"
                                  class="text-white font-weight-bold text-uppercase flex-shrink-0"
                                >
                                  {{ msg.metadata.action.type || 'update' }}
                                </v-chip>
                                <v-chip
                                  size="x-small"
                                  color="#42A5F5"
                                  variant="tonal"
                                  class="font-weight-bold flex-shrink-0"
                                >
                                  {{ msg.metadata.action.table }}
                                </v-chip>
                              </div>

                              <v-chip
                                size="x-small"
                                :color="getActionStatusColor(msg.metadata.action)"
                                :prepend-icon="isActionUnauthorized(msg.metadata.action) ? 'mdi-shield-lock-outline' : undefined"
                                variant="tonal"
                                class="font-weight-bold flex-shrink-0"
                              >
                                {{ getActionStatusLabel(msg.metadata.action) }}
                              </v-chip>
                            </div>

                            <div v-if="msg.metadata.action.summary" class="text-caption mb-2 ai-wrap-anywhere" dir="auto">
                              {{ msg.metadata.action.summary }}
                            </div>

                            <!-- WHERE Filter Summary -->
                            <div
                              v-if="formatActionWhereFilter(msg.metadata.action.where)"
                              class="d-flex align-center ga-2 flex-wrap mb-2 px-2 py-1 rounded-lg border ai-crud-where-box"
                            >
                              <v-icon size="14" color="#42A5F5" class="flex-shrink-0">mdi-filter-outline</v-icon>
                              <span class="text-caption font-weight-bold text-charge flex-shrink-0">{{ $t('filter') }}:</span>
                              <span class="text-caption ai-wrap-anywhere tabular-nums" dir="auto">
                                {{ formatActionWhereFilter(msg.metadata.action.where) }}
                              </span>
                            </div>

                            <!-- Target Records Count Badge (always shown before execution when > 0) -->
                            <div
                              v-if="getActionTargetCount(msg.metadata.action) > 0 && !isActionExecuted(msg.metadata.action)"
                              class="d-flex align-center ga-1 mb-2"
                            >
                              <v-icon size="14" color="#42A5F5">mdi-counter</v-icon>
                              <span class="text-caption text-medium-emphasis">{{ $t('ai_crud_target_records') }}:</span>
                              <strong class="text-caption tabular-nums text-charge ml-1">
                                {{ formatInt(getActionTargetCount(msg.metadata.action)) }}
                              </strong>
                            </div>

                            <!-- Preview Records Table -->
                            <div
                              v-if="getActionPreviewRows(msg.metadata.action).length > 0 && getActionPreviewCols(msg.metadata.action).length > 0"
                              class="mb-3"
                            >
                              <v-table density="compact" class="rounded-lg border ai-crud-table">
                                <thead>
                                  <tr>
                                    <th
                                      v-for="col in getActionPreviewCols(msg.metadata.action)"
                                      :key="'ac-h-' + col"
                                      class="text-caption font-weight-bold text-no-wrap"
                                    >
                                      {{ col }}
                                    </th>
                                  </tr>
                                </thead>
                                <tbody>
                                  <tr
                                    v-for="(row, rIdx) in getActionPreviewRows(msg.metadata.action).slice(0, 5)"
                                    :key="'ac-r-' + rIdx"
                                  >
                                    <td
                                      v-for="col in getActionPreviewCols(msg.metadata.action)"
                                      :key="'ac-c-' + rIdx + '-' + col"
                                      class="text-caption ai-wrap-anywhere"
                                      dir="auto"
                                    >
                                      {{ formatCellAny(row[col]) }}
                                    </td>
                                  </tr>
                                </tbody>
                              </v-table>
                              <!-- "N more rows not shown" notice for bulk operations -->
                              <div
                                v-if="Array.isArray(msg.metadata.action.records) && msg.metadata.action.records.length > 0 && Math.max(getActionTargetCount(msg.metadata.action), msg.metadata.action.records.length) > 5"
                                class="text-caption text-medium-emphasis mt-1 d-flex align-center ga-1"
                              >
                                <v-icon size="13" color="#42A5F5">mdi-dots-horizontal-circle-outline</v-icon>
                                <span class="tabular-nums">
                                  {{ $t('ai_crud_more_rows', { count: formatInt(Math.max(getActionTargetCount(msg.metadata.action), msg.metadata.action.records.length) - 5) }) }}
                                </span>
                              </div>
                            </div>

                            <!-- Execution Result Summary -->
                            <div
                              v-if="isActionExecuted(msg.metadata.action)"
                              class="d-flex align-center justify-space-between ga-2 flex-wrap pt-2 text-caption text-success"
                            >
                              <div class="d-flex align-center ga-2 flex-wrap">
                                <v-icon size="16" color="success">mdi-check-circle</v-icon>
                                <span class="font-weight-bold ai-wrap-anywhere">
                                  {{ (msg.metadata.action.execution_result || msg.metadata.action.result)?.message || $t('ai_action_success') }}
                                </span>
                                <span
                                  v-if="((msg.metadata.action.execution_result || msg.metadata.action.result)?.affected_count ?? (msg.metadata.action.execution_result || msg.metadata.action.result)?.created_count) !== undefined"
                                  class="tabular-nums"
                                >
                                  ({{ formatAffectedRows(
                                    (msg.metadata.action.execution_result || msg.metadata.action.result)?.affected_count ??
                                    (msg.metadata.action.execution_result || msg.metadata.action.result)?.created_count
                                  ) }})
                                </span>
                                <span v-if="(msg.metadata.action.execution_result || msg.metadata.action.result)?.record_id" class="tabular-nums">
                                  #{{ (msg.metadata.action.execution_result || msg.metadata.action.result).record_id }}
                                </span>
                              </div>
                              <span class="text-medium-emphasis">{{ $t('ai_crud_realtime_synced') }}</span>
                            </div>

                            <!-- RBAC Permission Blocked Alert -->
                            <v-alert
                              v-else-if="isActionUnauthorized(msg.metadata.action)"
                              type="warning"
                              variant="tonal"
                              density="compact"
                              rounded="lg"
                              border="start"
                              icon="mdi-shield-lock-outline"
                              class="mb-2 text-caption"
                            >
                              <div class="font-weight-bold mb-1">
                                {{ $t('permission_denied') }}
                              </div>
                              <div class="ai-wrap-anywhere" dir="auto">
                                {{ getActionErrorText(msg.metadata.action) || msg.metadata.action.validation_error || $t('ai_crud_unauthorized_desc') }}
                              </div>
                              <div
                                v-if="msg.metadata.action.role_name || msg.metadata.action.required_permission"
                                class="d-flex align-center ga-2 flex-wrap mt-2"
                              >
                                <v-chip
                                  v-if="msg.metadata.action.role_name"
                                  size="x-small"
                                  color="warning"
                                  variant="outlined"
                                  class="font-weight-medium ai-crud-meta-chip"
                                >
                                  {{ $t('role_name') }}: {{ msg.metadata.action.role_name }}
                                </v-chip>
                                <v-chip
                                  v-if="msg.metadata.action.required_permission"
                                  size="x-small"
                                  color="warning"
                                  variant="outlined"
                                  class="font-weight-medium ai-crud-meta-chip"
                                >
                                  {{ $t('required_permission') }}: {{ msg.metadata.action.required_permission }}
                                </v-chip>
                              </div>
                            </v-alert>

                            <!-- Schema Validation Error Alert -->
                            <v-alert
                              v-else-if="isActionInvalid(msg.metadata.action)"
                              type="error"
                              variant="tonal"
                              density="compact"
                              rounded="lg"
                              border="start"
                              icon="mdi-alert-octagon-outline"
                              class="mb-2 text-caption"
                            >
                              <div class="font-weight-bold mb-1">
                                {{ $t('validation_error') }}
                              </div>
                              <div class="ai-wrap-anywhere" dir="auto">
                                {{ msg.metadata.action.validation_error || getActionErrorText(msg.metadata.action) || $t('ai_crud_invalid_title') }}
                              </div>
                            </v-alert>

                            <!-- Execution Failed Alert -->
                            <v-alert
                              v-else-if="isActionFailed(msg.metadata.action)"
                              type="error"
                              variant="tonal"
                              density="compact"
                              rounded="lg"
                              border="start"
                              icon="mdi-alert-circle-outline"
                              class="mb-2 text-caption"
                            >
                              <div class="font-weight-bold mb-1">
                                {{ $t('ai_crud_failed_title') }}
                              </div>
                              <div class="ai-wrap-anywhere" dir="auto">
                                {{ getActionErrorText(msg.metadata.action) || $t('an_error_occurred') }}
                              </div>
                            </v-alert>

                            <!-- Confirm & Execute Button -->
                            <div
                              v-if="!(isActionExecuted(msg.metadata.action) || isActionUnauthorized(msg.metadata.action))"
                              class="d-flex align-center justify-end ga-2 flex-wrap"
                            >
                              <v-btn
                                color="#42A5F5"
                                rounded
                                variant="flat"
                                size="small"
                                class="text-white font-weight-bold"
                                prepend-icon="mdi-check-decagram"
                                :disabled="isActionInvalid(msg.metadata.action)"
                                :loading="store.executingActionId === msg.id"
                                @click="onExecuteCrud(msg.id, msg.metadata.action)"
                              >
                                {{ $t('ai_confirm_and_execute') }}
                              </v-btn>
                            </div>
                          </v-card>

                          <!-- 7. Message Actions Bar -->
                          <div class="d-flex align-center justify-space-between ga-2 flex-wrap px-1">
                            <div class="d-flex align-center ga-1 flex-wrap">
                              <v-btn
                                icon
                                size="x-small"
                                variant="text"
                                :color="msg.reaction === 'like' ? '#42A5F5' : 'medium-emphasis'"
                                :title="$t('ai_reaction_like')"
                                @click="store.reactToMessage(msg.id, 'like')"
                              >
                                <v-icon size="15">{{ msg.reaction === 'like' ? 'mdi-thumb-up' : 'mdi-thumb-up-outline' }}</v-icon>
                              </v-btn>
                              <v-btn
                                icon
                                size="x-small"
                                variant="text"
                                :color="msg.reaction === 'dislike' ? 'error' : 'medium-emphasis'"
                                :title="$t('dislike')"
                                @click="store.reactToMessage(msg.id, 'dislike')"
                              >
                                <v-icon size="15">{{ msg.reaction === 'dislike' ? 'mdi-thumb-down' : 'mdi-thumb-down-outline' }}</v-icon>
                              </v-btn>
                              <v-btn
                                icon
                                size="x-small"
                                variant="text"
                                :color="msg.reaction === 'love' ? 'pink' : 'medium-emphasis'"
                                :title="$t('love')"
                                @click="store.reactToMessage(msg.id, 'love')"
                              >
                                <v-icon size="15">{{ msg.reaction === 'love' ? 'mdi-heart' : 'mdi-heart-outline' }}</v-icon>
                              </v-btn>
                              <v-btn
                                icon
                                size="x-small"
                                variant="text"
                                color="medium-emphasis"
                                :title="$t('reply')"
                                @click="store.setReplyingTo(msg)"
                              >
                                <v-icon size="15">mdi-reply</v-icon>
                              </v-btn>
                              <v-btn
                                icon
                                size="x-small"
                                variant="text"
                                color="medium-emphasis"
                                :title="$t('copy')"
                                @click="copyText(msg.text)"
                              >
                                <v-icon size="15">mdi-content-copy</v-icon>
                              </v-btn>
                              <v-btn
                                icon
                                size="x-small"
                                variant="text"
                                color="medium-emphasis"
                                class="ai-msg-del-btn"
                                :disabled="isMessageInFlight(msg)"
                                :title="$t('delete')"
                                @click="store.deleteMessage(msg.id)"
                              >
                                <v-icon size="15">mdi-trash-can-outline</v-icon>
                              </v-btn>
                            </div>

                            <span v-if="msg.created_at" class="text-caption text-medium-emphasis tabular-nums" style="font-size: 11px;">
                              {{ formatMessageTime(msg.created_at) }}
                            </span>
                          </div>
                        </div>
                      </div>
                    </template>
                  </div>
                </div>
              </template>
              </div>

              <!-- Floating Scroll-to-Bottom Pill -->
              <v-btn
                v-if="showScrollToBottom"
                size="small"
                rounded="pill"
                color="#42A5F5"
                elevation="6"
                class="ai-scroll-bottom-btn text-white font-weight-bold text-none"
                prepend-icon="mdi-arrow-down"
                :title="$t('ai_scroll_to_bottom')"
                @click="scrollToBottomSmooth"
              >
                <span class="d-none d-sm-inline">{{ $t('ai_scroll_to_bottom') }}</span>
              </v-btn>
            </div>

            <!-- Excel Parsing Table Row Skeleton -->
            <div v-if="excelWorker.isParsing.value" class="px-3 py-2 border-t">
              <div class="text-caption text-charge font-weight-bold mb-2 d-flex align-center ga-2">
                <v-progress-circular indeterminate size="13" width="2" color="#42A5F5" />
                {{ $t('ai_parsing_excel') }}
              </div>
              <v-table density="compact" class="rounded-xl border ai-excel-skel-table">
                <thead>
                  <tr class="app-skeleton-table-row">
                    <th class="pa-2"><v-skeleton-loader type="text" width="76" class="app-skel-cell" /></th>
                    <th class="pa-2"><v-skeleton-loader type="text" width="104" class="app-skel-cell" /></th>
                    <th class="pa-2"><v-skeleton-loader type="text" width="64" class="app-skel-cell" /></th>
                    <th class="pa-2"><v-skeleton-loader type="text" width="54" class="app-skel-cell" /></th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-for="r in 3" :key="'ex-skel-' + r" class="app-skeleton-table-row">
                    <td class="pa-2"><v-skeleton-loader type="chip" width="90" class="app-skel-cell" /></td>
                    <td class="pa-2"><v-skeleton-loader type="text" width="120" class="app-skel-cell" /></td>
                    <td class="pa-2"><v-skeleton-loader type="text" width="70" class="app-skel-cell" /></td>
                    <td class="pa-2"><v-skeleton-loader type="text" width="60" class="app-skel-cell" /></td>
                  </tr>
                </tbody>
              </v-table>
            </div>

            <!-- Attached Excel Preview Bar -->
            <div v-else-if="activeExcelData" class="ai-excel-banner px-3 py-2 border-t d-flex align-center justify-space-between ga-2 flex-wrap">
              <div class="d-flex align-center ga-2" style="min-width: 0; flex: 1 1 200px;">
                <v-icon size="20" color="success" class="flex-shrink-0">mdi-file-excel</v-icon>
                <div style="min-width: 0;">
                  <div
                    class="text-caption font-weight-bold ai-wrap-anywhere"
                    :title="activeExcelData.filename"
                  >
                    {{ middleTruncate(activeExcelData.filename, 38) }}
                  </div>
                  <div class="text-caption text-medium-emphasis tabular-nums" style="font-size: 11px;">
                    {{ formatRowCount(activeExcelData.rowCount) }} • {{ formatInt(activeExcelData.columnCount) }} {{ $t('total_columns') }}
                    <template v-if="activeExcelData.accountingCues?.hasTvaColumn || activeExcelData.accountingCues">
                      • {{ fiscalContext.badge_label }}
                    </template>
                  </div>
                </div>
              </div>

              <div class="d-flex align-center ga-2 flex-shrink-0 flex-wrap">
                <v-btn
                  size="x-small"
                  variant="tonal"
                  color="#42A5F5"
                  rounded="lg"
                  prepend-icon="mdi-chart-box-outline"
                  @click="excelStatsDialog = true"
                >
                  {{ $t('inspect_excel_stats') }}
                </v-btn>
                <v-btn
                  icon
                  size="x-small"
                  variant="text"
                  color="error"
                  :title="$t('excel_remove_file')"
                  @click="clearAttachedExcel"
                >
                  <v-icon size="16">mdi-close</v-icon>
                </v-btn>
              </div>
            </div>

            <!-- Reply Context Strip -->
            <div v-if="store.replyingTo" class="px-3 py-2 border-t d-flex align-center justify-space-between ga-2 ai-reply-banner">
              <div class="d-flex align-center ga-2" style="min-width: 0;">
                <v-icon size="15" color="#42A5F5" class="flex-shrink-0">mdi-reply</v-icon>
                <span class="text-caption font-weight-bold text-charge flex-shrink-0">{{ $t('replying_to') }}:</span>
                <span class="text-caption text-truncate" dir="auto">{{ store.replyingTo.text }}</span>
              </div>
              <v-btn icon size="x-small" variant="text" @click="store.clearReplyingTo()">
                <v-icon size="15">mdi-close</v-icon>
              </v-btn>
            </div>

            <!-- Bulk Multi-Select Action Bar -->
            <div
              v-if="store.selectionMode"
              class="ai-bulk-bar px-3 py-2 border-t d-flex align-center justify-space-between ga-2 flex-wrap"
            >
              <div class="d-flex align-center ga-2 flex-wrap" style="min-width: 0;">
                <v-chip
                  size="small"
                  color="#42A5F5"
                  variant="tonal"
                  class="font-weight-bold tabular-nums"
                >
                  {{ $t('ai_selected_count', { count: formatInt(store.selectedMessageIds.length) }) }}
                </v-chip>
                <v-btn
                  size="x-small"
                  variant="text"
                  color="#42A5F5"
                  rounded="lg"
                  class="font-weight-bold text-none"
                  @click="areAllSelectableSelected ? store.clearSelection() : store.selectAllMessages()"
                >
                  {{ areAllSelectableSelected ? $t('deselect_all') : $t('select_all') }}
                </v-btn>
              </div>

              <div class="d-flex align-center ga-2 flex-wrap flex-shrink-0">
                <v-btn
                  size="x-small"
                  variant="text"
                  rounded="lg"
                  class="text-none"
                  @click="store.toggleSelectionMode(false)"
                >
                  {{ $t('cancel') }}
                </v-btn>
                <v-btn
                  size="small"
                  color="error"
                  variant="flat"
                  rounded="pill"
                  class="font-weight-bold text-none"
                  prepend-icon="mdi-trash-can-outline"
                  :disabled="store.selectedMessageIds.length === 0 || store.isStreaming"
                  :loading="store.bulkDeleting"
                  @click="bulkDeleteConfirmDialog = true"
                >
                  {{ $t('ai_delete_selected_count', { count: formatInt(store.selectedMessageIds.length) }) }}
                </v-btn>
              </div>
            </div>

            <!-- Composer Footer (Rule 1 AddCharge Input Style) -->
            <div class="ai-composer border-t pa-3 flex-shrink-0">
              <div class="d-flex align-end ga-2">
                <v-btn
                  icon
                  variant="tonal"
                  color="success"
                  rounded="circle"
                  size="40"
                  class="flex-shrink-0 ai-excel-import-btn"
                  :disabled="store.isStreaming"
                  :title="$t('import_excel')"
                  @click="triggerExcelPicker"
                >
                  <v-icon size="20" color="success">mdi-file-excel-outline</v-icon>
                </v-btn>

                <v-textarea
                  v-model="draftMessage"
                  :placeholder="$t('ai_input_placeholder')"
                  density="compact"
                  variant="outlined"
                  rounded
                  color="#42A5F5"
                  class="text-charge flex-grow-1"
                  rows="1"
                  max-rows="5"
                  auto-grow
                  hide-details
                  dir="auto"
                  @keydown.enter.exact.prevent="handleSend"
                />

                <v-btn
                  v-if="store.isStreaming"
                  color="error"
                  rounded="pill"
                  variant="flat"
                  height="40"
                  class="flex-shrink-0 text-white font-weight-bold ai-send-btn"
                  prepend-icon="mdi-stop"
                  @click="store.stopGeneration()"
                >
                  <span class="d-none d-sm-inline">{{ $t('stop_generation') }}</span>
                </v-btn>

                <v-btn
                  v-else
                  color="#42A5F5"
                  rounded="pill"
                  variant="flat"
                  height="40"
                  class="flex-shrink-0 text-white font-weight-bold ai-send-btn"
                  :disabled="!canSend"
                  @click="handleSend"
                >
                  <v-icon size="18">mdi-send</v-icon>
                  <span class="d-none d-sm-inline ms-1">{{ $t('send') }}</span>
                </v-btn>
              </div>

              <div class="d-flex align-center justify-space-between mt-2 px-1 text-caption text-medium-emphasis flex-wrap ga-1">
                <span>{{ $t('input_hint_keyboard') }}</span>
                <span v-if="copyToastText" class="text-charge font-weight-bold">{{ copyToastText }}</span>
              </div>
            </div>
          </div>
        </div>
        </v-card>

        <!-- Live Resize Dimensions HUD -->
        <transition name="ai-hud-pop">
          <div v-if="showResizeHud && !isModalFullscreen" class="ai-resize-hud tabular-nums">
            <v-icon size="13" color="#42A5F5" class="mr-1">mdi-arrow-expand-all</v-icon>
            <span>{{ hudWidth }} × {{ hudHeight }} px</span>
          </div>
        </transition>

        <!-- 8-Direction Resize Handles (Top, Bottom, Left, Right Edges + All 4 Corners) -->
        <template v-if="!isModalFullscreen">
          <div
            v-for="dir in resizeDirections"
            :key="'resize-' + dir"
            class="ai-resize-handle"
            :class="[
              `is-dir-${dir}`,
              dir.length === 2 ? 'is-corner-handle' : 'is-edge-handle',
              { 'is-active': resizingDir === dir }
            ]"
            :data-resize-dir="dir"
            :aria-label="$t('ai_resize_window')"
            :title="$t('ai_resize_window')"
            @pointerdown.stop="onResizeHandlePointerDown($event, dir)"
            @pointermove.stop="onResizeHandlePointerMove"
            @pointerup.stop="onResizeHandlePointerUp"
            @pointercancel.stop="onResizeHandlePointerCancel"
            @dblclick.stop="onResizeHandleDblClick(dir)"
          >
            <span v-if="dir.length === 1" class="ai-resize-edge-pill"></span>
            <span v-else class="ai-resize-corner-bracket"></span>
            <span v-if="dir === 'se'" class="ai-resize-se-grip" aria-hidden="true">
              <svg width="12" height="12" viewBox="0 0 12 12" fill="none">
                <path d="M11 5L5 11M11 8.5L8.5 11" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" />
              </svg>
            </span>
          </div>
        </template>
      </div>
    </v-dialog>

    <!-- Excel Statistical Breakdown Dialog -->
    <v-dialog v-model="excelStatsDialog" max-width="860" scrollable>
      <v-card v-if="activeExcelData" class="rounded-xl">
        <v-card-title class="d-flex align-center justify-space-between ga-2 pa-4 ai-hero text-white">
          <div class="d-flex align-center ga-2" style="min-width: 0;">
            <v-icon color="white" class="flex-shrink-0">mdi-file-chart-outline</v-icon>
            <div style="min-width: 0;">
              <div class="text-subtitle-1 font-weight-bold text-truncate">{{ $t('excel_statistical_breakdown') }}</div>
              <div class="text-caption text-truncate" style="opacity: 0.85;" :title="activeExcelData.filename">
                {{ middleTruncate(activeExcelData.filename, 50) }}
              </div>
            </div>
          </div>
          <v-btn icon size="small" variant="text" color="white" @click="excelStatsDialog = false">
            <v-icon>mdi-close</v-icon>
          </v-btn>
        </v-card-title>

        <v-card-text class="pa-4">
          <!-- Sheet Switcher -->
          <div v-if="activeExcelData.sheets && activeExcelData.sheets.length > 1" class="mb-3 d-flex align-center ga-2 flex-wrap">
            <v-select
              :model-value="activeExcelData.sheetName"
              :items="activeExcelData.sheets"
              density="compact"
              variant="outlined"
              rounded
              color="#42A5F5"
              class="text-charge"
              hide-details
              style="max-width: 260px;"
              @update:modelValue="onSwitchSheet"
            />
          </div>

          <!-- Top KPI Summary -->
          <div class="ai-excel-kpi-grid mb-4">
            <div class="rounded-xl border pa-3 text-center">
              <div class="text-caption text-medium-emphasis">{{ $t('total_rows') }}</div>
              <div class="text-h6 font-weight-bold tabular-nums text-charge">{{ formatInt(excelRowCount) }}</div>
            </div>
            <div class="rounded-xl border pa-3 text-center">
              <div class="text-caption text-medium-emphasis">{{ $t('total_columns') }}</div>
              <div class="text-h6 font-weight-bold tabular-nums">{{ formatInt(excelColCount) }}</div>
            </div>
            <div class="rounded-xl border pa-3 text-center">
              <div class="text-caption text-medium-emphasis">{{ $t('numeric_columns') }}</div>
              <div class="text-h6 font-weight-bold tabular-nums text-success">{{ formatInt(excelNumericCount) }}</div>
            </div>
            <div class="rounded-xl border pa-3 text-center">
              <div class="text-caption text-medium-emphasis">{{ $t('categorical_columns') }}</div>
              <div class="text-h6 font-weight-bold tabular-nums">{{ formatInt(excelCategoricalCount) }}</div>
            </div>
          </div>

          <!-- Per-column Statistical Breakdown Table -->
          <v-table density="compact" class="rounded-xl border mb-4 ai-excel-stats-table">
            <thead>
              <tr>
                <th class="text-caption font-weight-bold text-no-wrap">{{ $t('column_name') }}</th>
                <th class="text-caption font-weight-bold text-no-wrap">{{ $t('column_type') }}</th>
                <th class="text-caption font-weight-bold text-end text-no-wrap">{{ $t('excel_fill_rate') }}</th>
                <th class="text-caption font-weight-bold text-no-wrap">{{ $t('column_distribution') }}</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="col in activeExcelData.columns" :key="'stat-' + col.name">
                <td class="text-caption font-weight-bold text-no-wrap" style="min-width: 155px;" dir="auto">{{ col.name }}</td>
                <td class="text-no-wrap">
                  <v-chip size="x-small" :color="col.type === 'numeric' ? '#42A5F5' : 'grey'" variant="tonal">
                    {{ col.type }}
                  </v-chip>
                </td>
                <td class="text-caption text-end tabular-nums text-no-wrap">
                  {{ formatNum(col.fillRate) }}% ({{ formatInt(col.nonNullCount) }}/{{ formatInt(col.totalCount) }})
                </td>
                <td class="text-caption ai-wrap-anywhere" style="min-width: 240px;">
                  <template v-if="col.type === 'numeric'">
                    <bdi dir="ltr" class="tabular-nums">
                      {{ $t('excel_sum') }}: <strong>{{ formatNum(col.sum) }}</strong> •
                      {{ $t('kpi_average') }}: <strong>{{ formatNum(col.avg) }}</strong> •
                      {{ $t('kpi_min') }}: {{ formatNum(col.min) }} •
                      {{ $t('kpi_max') }}: {{ formatNum(col.max) }} •
                      {{ $t('excel_median') }}: {{ formatNum(col.median) }}
                    </bdi>
                  </template>
                  <template v-else-if="col.topValues && col.topValues.length">
                    <div class="d-flex flex-wrap ga-1 py-1">
                      <v-chip
                        v-for="(tv, tIdx) in col.topValues.slice(0, 4)"
                        :key="'tv-' + tIdx"
                        size="x-small"
                        variant="tonal"
                        color="#42A5F5"
                      >
                        <span class="text-truncate" style="max-width: 160px;" dir="auto">{{ tv.value }}</span>
                        <span class="ms-1 tabular-nums">({{ tv.count }})</span>
                      </v-chip>
                    </div>
                  </template>
                  <span v-else class="text-medium-emphasis">—</span>
                </td>
              </tr>
            </tbody>
          </v-table>

          <!-- Suggested Chart Preview -->
          <AiChartRenderer
            v-if="activeExcelData.suggestedChart"
            :chart="activeExcelData.suggestedChart"
          />

          <!-- Paginated Excel Rows Preview (handles 1,000+ rows cleanly) -->
          <div v-if="excelPreviewRows.length > 0" class="mt-4">
            <div class="d-flex align-center justify-space-between ga-2 mb-2 flex-wrap">
              <span class="text-caption font-weight-bold text-charge tabular-nums">
                {{ $t('ai_showing_rows', { shown: paginatedExcelRows.length, total: excelPreviewRows.length }) }}
              </span>
              <div v-if="excelTotalPages > 1" class="d-flex align-center ga-1">
                <v-btn
                  size="x-small"
                  variant="tonal"
                  color="#42A5F5"
                  rounded="lg"
                  :disabled="excelPreviewPage <= 1"
                  @click="excelPreviewPage--"
                >
                  {{ $t('ai_previous_page') }}
                </v-btn>
                <span class="text-caption font-weight-medium px-2 tabular-nums">
                  {{ $t('ai_page_info', { page: excelPreviewPage, total: excelTotalPages }) }}
                </span>
                <v-btn
                  size="x-small"
                  variant="tonal"
                  color="#42A5F5"
                  rounded="lg"
                  :disabled="excelPreviewPage >= excelTotalPages"
                  @click="excelPreviewPage++"
                >
                  {{ $t('ai_next_page') }}
                </v-btn>
              </div>
            </div>
            <v-table density="compact" fixed-header height="260" class="rounded-xl border ai-excel-preview-table">
              <thead>
                <tr>
                  <th
                    v-for="col in activeExcelData.columns"
                    :key="'ex-p-h-' + col.name"
                    :class="[col.type === 'numeric' ? 'text-end' : 'text-start', 'text-caption font-weight-bold text-no-wrap']"
                    style="min-width: 120px;"
                  >
                    {{ col.name }}
                  </th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="(r, rIdx) in paginatedExcelRows" :key="'ex-p-r-' + rIdx">
                  <td
                    v-for="col in activeExcelData.columns"
                    :key="'ex-p-c-' + rIdx + '-' + col.name"
                    :class="[col.type === 'numeric' ? 'text-end tabular-nums text-no-wrap' : 'text-start ai-wrap-anywhere', 'text-caption']"
                    :style="{ minWidth: col.type === 'numeric' ? '110px' : '180px' }"
                    dir="auto"
                  >
                    <bdi v-if="col.type === 'numeric'" dir="ltr">{{ formatCellAny(r[col.name]) }}</bdi>
                    <template v-else>{{ formatCellAny(r[col.name]) }}</template>
                  </td>
                </tr>
              </tbody>
            </v-table>
          </div>
        </v-card-text>

        <v-card-actions class="pa-4 pt-0 d-flex justify-space-between flex-wrap ga-2">
          <div class="d-flex ga-2 flex-wrap">
            <v-btn
              color="#42A5F5"
              variant="tonal"
              rounded
              size="small"
              prepend-icon="mdi-calculator-variant-outline"
              @click="askExcelQuickQuestion($t('analyze_accounting_totals'))"
            >
              {{ $t('analyze_accounting_totals') }}
            </v-btn>
            <v-btn
              color="#42A5F5"
              variant="flat"
              rounded
              size="small"
              class="text-white"
              prepend-icon="mdi-chart-bar"
              @click="askExcelQuickQuestion($t('generate_chart'))"
            >
              {{ $t('generate_chart') }}
            </v-btn>
          </div>
          <v-btn variant="text" rounded @click="excelStatsDialog = false">{{ $t('close') }}</v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>

    <!-- Clear All Conversations Confirmation Dialog -->
    <v-dialog v-model="clearAllConfirmDialog" max-width="400">
      <v-card class="rounded-xl pa-4">
        <div class="d-flex align-center ga-2 mb-2">
          <v-icon color="error">mdi-alert-circle-outline</v-icon>
          <span class="text-subtitle-1 font-weight-bold">{{ $t('clear_all_conversations') }}</span>
        </div>
        <div class="text-body-2 text-medium-emphasis mb-4">{{ $t('confirm_clear_all') }}</div>
        <div class="d-flex justify-end ga-2">
          <v-btn variant="text" rounded @click="clearAllConfirmDialog = false">{{ $t('cancel') }}</v-btn>
          <v-btn color="error" variant="flat" rounded @click="confirmClearAll">{{ $t('delete') }}</v-btn>
        </div>
      </v-card>
    </v-dialog>

    <!-- Bulk Delete Selected Messages Confirmation Dialog -->
    <v-dialog v-model="bulkDeleteConfirmDialog" max-width="420">
      <v-card class="rounded-xl pa-4">
        <div class="d-flex align-center ga-2 mb-2">
          <v-icon color="error">mdi-trash-can-outline</v-icon>
          <span class="text-subtitle-1 font-weight-bold ai-wrap-anywhere">{{ $t('ai_confirm_bulk_delete_title') }}</span>
        </div>
        <div class="text-body-2 text-medium-emphasis mb-4 ai-wrap-anywhere">
          {{ $t('ai_confirm_bulk_delete_msg', { count: formatInt(store.selectedMessageIds.length) }) }}
        </div>
        <div class="d-flex justify-end ga-2 flex-wrap">
          <v-btn variant="text" rounded :disabled="store.bulkDeleting" @click="bulkDeleteConfirmDialog = false">{{ $t('cancel') }}</v-btn>
          <v-btn color="error" variant="flat" rounded :loading="store.bulkDeleting" @click="confirmBulkDelete">
            {{ $t('ai_delete_selected_count', { count: formatInt(store.selectedMessageIds.length) }) }}
          </v-btn>
        </div>
      </v-card>
    </v-dialog>

    <!-- Summary Snackbar -->
    <v-snackbar
      v-model="store.summarySnackbar.show"
      :timeout="8000"
      location="top right"
      color="surface"
      rounded="lg"
      elevation="12"
      min-width="300"
      max-width="420"
      class="ai-summary-snackbar"
      @update:modelValue="val => { if (!val) store.dismissSummarySnackbar(); }"
    >
      <v-progress-linear
        :model-value="store.summarySnackbar.progress"
        :color="store.summarySnackbar.isUnauthorized ? 'warning' : (store.summarySnackbar.isError ? 'error' : (store.summarySnackbar.accentColor || '#42A5F5'))"
        height="3"
        class="mb-2"
        rounded
      />
      <div class="d-flex align-center mb-2">
        <v-icon
          :color="store.summarySnackbar.isUnauthorized ? 'warning' : (store.summarySnackbar.isError ? 'error' : 'success')"
          class="mr-2 flex-shrink-0"
        >
          {{ store.summarySnackbar.isUnauthorized ? 'mdi-shield-lock-outline' : (store.summarySnackbar.isError ? 'mdi-alert-circle' : 'mdi-check-circle') }}
        </v-icon>
        <span class="text-subtitle-1 font-weight-bold ai-wrap-anywhere">
          {{ getSnackbarDisplayTitle(store.summarySnackbar) }}
        </span>
      </div>
      <v-divider class="mb-2" />
      <div class="d-flex flex-column ga-1 text-body-2">
        <div v-if="store.summarySnackbar.action">
          <v-icon size="14" color="#42A5F5" class="mr-1">mdi-lightning-bolt</v-icon>
          <span class="text-medium-emphasis">{{ $t('operation') }}:</span>
          <strong class="text-uppercase ml-1 text-charge">{{ store.summarySnackbar.action }}</strong>
        </div>
        <div v-if="store.summarySnackbar.table">
          <v-icon size="14" color="#42A5F5" class="mr-1">mdi-table</v-icon>
          <span class="text-medium-emphasis">{{ $t('ai_crud_target_table') }}:</span>
          <strong class="ml-1 ai-wrap-anywhere">{{ store.summarySnackbar.table }}</strong>
        </div>
        <div v-if="store.summarySnackbar.recordId">
          <v-icon size="14" color="#42A5F5" class="mr-1">mdi-pound</v-icon>
          <span class="text-medium-emphasis">{{ $t('ai_crud_record_id') }}:</span>
          <strong class="ml-1 tabular-nums">#{{ store.summarySnackbar.recordId }}</strong>
        </div>
        <div v-if="!store.summarySnackbar.isError && !store.summarySnackbar.hideAffectedCount && store.summarySnackbar.affectedCount !== null && store.summarySnackbar.affectedCount !== undefined">
          <v-icon size="14" color="#42A5F5" class="mr-1">mdi-counter</v-icon>
          <span class="text-medium-emphasis">{{ $t('affected_rows') }}:</span>
          <strong class="ml-1 tabular-nums text-charge">{{ formatInt(store.summarySnackbar.affectedCount) }}</strong>
        </div>
        <div v-if="store.summarySnackbar.roleName">
          <v-icon size="14" color="warning" class="mr-1">mdi-account-badge-outline</v-icon>
          <span class="text-medium-emphasis">{{ $t('role_name') }}:</span>
          <strong class="ml-1 ai-wrap-anywhere">{{ store.summarySnackbar.roleName }}</strong>
        </div>
        <div v-if="store.summarySnackbar.requiredPermission">
          <v-icon size="14" color="warning" class="mr-1">mdi-key-variant</v-icon>
          <span class="text-medium-emphasis">{{ $t('required_permission') }}:</span>
          <strong class="ml-1 ai-wrap-anywhere">{{ store.summarySnackbar.requiredPermission }}</strong>
        </div>
        <div
          v-if="getSnackbarDisplayMessage(store.summarySnackbar)"
          class="text-caption mt-1 ai-wrap-anywhere"
          :class="store.summarySnackbar.isUnauthorized ? 'text-warning' : (store.summarySnackbar.isError ? 'text-error' : 'text-medium-emphasis')"
        >
          {{ getSnackbarDisplayMessage(store.summarySnackbar) }}
        </div>
        <div v-if="store.summarySnackbar.isRemoteSync" class="text-caption text-success d-flex align-center ga-1 mt-1">
          <v-icon size="13" color="success">mdi-sync</v-icon>
          <span>
            {{ store.summarySnackbar.userName ? $t('ai_snackbar_updated_by', { user: store.summarySnackbar.userName }) + ' · ' : '' }}
            {{ $t('ai_crud_realtime_synced') }}
          </span>
        </div>
      </div>
      <template #actions>
        <v-btn variant="text" size="small" icon="mdi-close" @click="store.dismissSummarySnackbar()" />
      </template>
    </v-snackbar>

    <!-- Subtle Model Refresh Feedback Toast -->
    <v-snackbar
      v-model="store.modelRefreshFeedback.show"
      :timeout="2800"
      location="top center"
      :color="store.modelRefreshFeedback.online ? '#1565C0' : 'warning'"
      rounded="pill"
      elevation="8"
      class="ai-model-toast-snackbar"
      @update:modelValue="val => { if (!val) store.dismissModelRefreshFeedback(); }"
    >
      <div class="d-flex align-center ga-2 text-caption font-weight-bold text-white">
        <v-icon size="16" color="white">
          {{ store.modelRefreshFeedback.online ? 'mdi-check-circle-outline' : 'mdi-lan-disconnect' }}
        </v-icon>
        <span>
          {{
            store.modelRefreshFeedback.online
              ? (store.modelRefreshFeedback.count === 1
                ? $t('ai_models_refreshed_one')
                : $t('ai_models_refreshed', { count: formatInt(store.modelRefreshFeedback.count) }))
              : $t('ai_models_offline_fallback')
          }}
        </span>
      </div>
    </v-snackbar>

    <!-- Dev-Only /break-ui Segmented Control (Never ships in normal production views) -->
    <div v-if="store.isDevToggleVisible" class="ai-dev-breakui-bar" role="group" aria-label="Fixture Switcher">
      <button
        v-for="seg in devSegments"
        :key="seg.value"
        type="button"
        class="ai-dev-seg-btn"
        :class="{ 'is-active': store.devFixtureMode === seg.value }"
        @click="onSelectDevSegment(seg.value)"
      >
        {{ seg.labelKey ? $t(seg.labelKey) : seg.label }}
      </button>
    </div>
  </div>
</template>

<script>
import DOMPurify from 'dompurify';
import { useMain } from '@/stores/Main';
import { useAuth } from '@/stores/Auth';
import { useCompanySettings } from '@/stores/CompanySettings';
import { useAiAssistant } from '@/stores/aiAssistant';
import { useAiExcelWorker } from '@/composables/useAiExcelWorker';
import AiChartRenderer from '@/components/schema/AiChartRenderer.vue';
import AiVueRenderer from '@/components/schema/AiVueRenderer.vue';

const FAB_CORNER_KEY = 'jupiter_ai_fab_corner';
const FAB_SIZE = 56;
const FAB_MARGIN = 18;
const FAB_TOP_MARGIN = 70; // Keeps SystemBar clear

const WINDOW_RECT_KEY = 'jupiter_ai_window_rect';
const WIN_MIN_W = 400;
const WIN_MIN_H = 380;
const WIN_MARGIN = 12;
const WIN_TOP_MARGIN = 12;

export default {
  name: 'AiAssistant',
  components: {
    AiChartRenderer,
    AiVueRenderer,
  },
  setup() {
    const excelWorker = useAiExcelWorker();
    return {
      excelWorker,
    };
  },
  data() {
    return {
      draftMessage: '',
      convSearch: '',
      convDisplayLimit: 60,
      visibleMessageCount: 60,
      expandedSqlIds: {},
      excelStatsDialog: false,
      excelPreviewPage: 1,
      clearAllConfirmDialog: false,
      bulkDeleteConfirmDialog: false,
      isDragHover: false,
      showScrollToBottom: false,
      copyToastText: '',
      _copyTimer: null,

      // Viewport responsive tracking + live dir="rtl" observation
      viewportWidth: typeof window !== 'undefined' ? window.innerWidth : 1280,
      viewportHeight: typeof window !== 'undefined' ? window.innerHeight : 800,
      isRtl: typeof document !== 'undefined' ? document.documentElement.dir === 'rtl' : false,
      _dirObserver: null,

      // Draggable + 8-Way Resizable Dialog Window State (GPU Transform + Spring Physics)
      resizeDirections: ['n', 's', 'e', 'w', 'nw', 'ne', 'sw', 'se'],
      winX: 0,
      winY: 0,
      winW: 980,
      winH: 760,
      hasCustomWindowRect: false,
      windowDragging: false,
      resizingDir: null,
      windowSettling: false,
      justInteracted: false,
      showResizeHud: false,
      hudWidth: 980,
      hudHeight: 760,
      _winX: 0,
      _winY: 0,
      _winW: 980,
      _winH: 760,
      _winTargetX: 0,
      _winTargetY: 0,
      _winTargetW: 980,
      _winTargetH: 760,
      _winVx: 0,
      _winVy: 0,
      _winVw: 0,
      _winVh: 0,
      _winPointerId: null,
      _winDragMoved: false,
      _winStartPointerX: 0,
      _winStartPointerY: 0,
      _winGrabOffsetX: 0,
      _winGrabOffsetY: 0,
      _winVelocityHistory: [],
      _winSpringRaf: null,
      _winFrameRaf: null,
      _hudHideTimer: null,
      _justInteractedTimer: null,
      _resizePointerId: null,
      _resizeStartRect: null,
      _resizeStartPointerX: 0,
      _resizeStartPointerY: 0,

      // Floating Round Draggable FAB state (Pointer Events + Spring Physics)
      fabCorner: localStorage.getItem(FAB_CORNER_KEY) || 'bottom-right',
      fabX: 0,
      fabY: 0,
      fabDragging: false,
      _pointerId: null,
      _dragMoved: false,
      _startPointerX: 0,
      _startPointerY: 0,
      _grabOffsetX: 0,
      _grabOffsetY: 0,
      _velocityHistory: [],
      _springRaf: null,
      _vx: 0,
      _vy: 0,

      thinkingLevels: [
        { value: 'high', labelKey: 'thinking_high', icon: 'mdi-brain' },
        { value: 'medium', labelKey: 'thinking_medium', icon: 'mdi-head-sync-outline' },
        { value: 'low', labelKey: 'thinking_low', icon: 'mdi-lightning-bolt-outline' },
      ],
      devSegments: [
        { value: 'live', label: 'Live' },
        { value: 'demo', labelKey: 'ai_dev_preset_demo' },
        { value: 'worst', labelKey: 'ai_dev_preset_worst' },
        { value: 'empty', labelKey: 'ai_dev_preset_empty' },
        { value: 'one', labelKey: 'ai_dev_preset_single' },
        { value: '1000', labelKey: 'ai_dev_preset_thousand' },
      ],
    };
  },
  computed: {
    main() {
      return useMain();
    },
    auth() {
      return useAuth();
    },
    companySettings() {
      return useCompanySettings();
    },
    fiscalContext() {
      return this.companySettings.fiscalContext;
    },
    store() {
      return useAiAssistant();
    },
    localeCode() {
      const c = this.main.lang?.code || 'en';
      return ['en', 'fr', 'es'].includes(c) ? c : 'en';
    },
    numberLocale() {
      if (this.localeCode === 'fr') return 'fr-FR';
      if (this.localeCode === 'es') return 'es-ES';
      return 'en-US';
    },
    isXsViewport() {
      return this.viewportWidth < 600;
    },
    isModalFullscreen() {
      return Boolean(this.store.isExpanded || this.isXsViewport);
    },
    isCompactWindow() {
      return !this.isModalFullscreen && this.winW < 680;
    },
    isMobileSidebar() {
      return this.viewportWidth < 768 || (!this.isModalFullscreen && this.winW < 700);
    },
    isNarrowChatPane() {
      const containerW = this.isModalFullscreen ? this.viewportWidth : this.winW;
      const sidebarW = this.store.historyDrawer && !this.isMobileSidebar ? 270 : 0;
      return containerW - sidebarW < 680;
    },
    isWindowInteracting() {
      return Boolean(this.windowDragging || this.resizingDir || this.windowSettling);
    },
    dialogContentClass() {
      return this.isModalFullscreen
        ? 'ai-chat-panel ai-dialog-overlay'
        : 'ai-chat-panel ai-dialog-overlay ai-floating-overlay';
    },
    windowFrameStyle() {
      if (this.isModalFullscreen) {
        return {};
      }
      const useLive = this.windowDragging || Boolean(this.resizingDir) || this.windowSettling;
      const x = Math.round(useLive ? this._winX : this.winX);
      const y = Math.round(useLive ? this._winY : this.winY);
      const w = Math.round(useLive ? this._winW : this.winW);
      const h = Math.round(useLive ? this._winH : this.winH);
      return {
        width: `${w}px`,
        height: `${h}px`,
        transform: `translate3d(${x}px, ${y}px, 0)`,
      };
    },
    canSwitchModel() {
      return Boolean(this.auth.canSelectAIModel && this.store.canSelectModel);
    },
    canViewAiThinking() {
      return Boolean(this.auth.canViewAIThinking);
    },
    canViewAiSql() {
      return Boolean(this.auth.canViewAISql);
    },
    selectedModelProxy: {
      get() {
        return this.store.selectedModel;
      },
      set(val) {
        this.store.setSelectedModel(val);
      },
    },
    fabTransformStyle() {
      return {
        transform: `translate3d(${this.fabX}px, ${this.fabY}px, 0)`,
      };
    },
    activeExcelData() {
      if (this.store.isFixtureActive && this.store.devFixturePreset?.attachedExcel && !this.excelWorker.excelData.value) {
        return this.store.devFixturePreset.attachedExcel;
      }
      return this.excelWorker.excelData.value;
    },
    excelRowCount() {
      const ex = this.activeExcelData;
      if (!ex) return 0;
      return ex.rowCount ?? ex.statistics?.totalRows ?? 0;
    },
    excelColCount() {
      const ex = this.activeExcelData;
      if (!ex) return 0;
      return ex.columnCount ?? ex.statistics?.totalColumns ?? (ex.columns?.length || 0);
    },
    excelNumericCount() {
      const ex = this.activeExcelData;
      if (!ex) return 0;
      return ex.numericCount ?? ex.statistics?.numericColumns ?? (ex.columns || []).filter((c) => c.type === 'numeric').length;
    },
    excelCategoricalCount() {
      const ex = this.activeExcelData;
      if (!ex) return 0;
      return ex.categoricalCount ?? ex.statistics?.categoricalColumns ?? (ex.columns || []).filter((c) => c.type !== 'numeric').length;
    },
    excelPreviewRows() {
      const ex = this.activeExcelData;
      if (!ex) return [];
      return Array.isArray(ex.previewRows) ? ex.previewRows : (Array.isArray(ex.sampleRows) ? ex.sampleRows : []);
    },
    excelTotalPages() {
      return Math.max(1, Math.ceil(this.excelPreviewRows.length / 25));
    },
    paginatedExcelRows() {
      const start = (this.excelPreviewPage - 1) * 25;
      return this.excelPreviewRows.slice(start, start + 25);
    },
    canSend() {
      return Boolean((this.draftMessage && this.draftMessage.trim().length > 0) || this.activeExcelData);
    },
    displayedMessages() {
      return this.store.displayedMessages || [];
    },
    visibleMessages() {
      const all = this.displayedMessages;
      if (all.length <= this.visibleMessageCount) return all;
      return all.slice(all.length - this.visibleMessageCount);
    },
    heroSubtitle() {
      if (this.store.isTemporary) {
        return this.$t('ai_temporary_chat_subtitle');
      }
      return this.store.activeConversation?.title || this.$t('ai_ops_assistant');
    },
    selectableMessages() {
      return (this.displayedMessages || []).filter(
        (m) => m && !m.isThinking && !m.isStreamingAnswer && !m.isSynthesizingUi
      );
    },
    areAllSelectableSelected() {
      const selectable = this.selectableMessages;
      if (!selectable.length) return false;
      const selected = new Set((this.store.selectedMessageIds || []).map((id) => String(id)));
      return selectable.every((m) => selected.has(String(m.id)));
    },
    filteredConversations() {
      const list = this.store.displayedConversations || [];
      const q = (this.convSearch || '').trim().toLowerCase();
      if (!q) return list;
      return list.filter((c) => {
        const title = String(c.title || '').toLowerCase();
        const email = String(c.owner_email || '').toLowerCase();
        const owner = String(c.owner_name || '').toLowerCase();
        return title.includes(q) || email.includes(q) || owner.includes(q);
      });
    },
    visibleConversations() {
      return this.filteredConversations.slice(0, this.convDisplayLimit);
    },
    quickPromptCards() {
      const fc = this.fiscalContext;
      const isDakhlaDefault = !fc.applies_tva && String(fc.company_city || '').toLowerCase() === 'dakhla';
      return [
        {
          icon: 'mdi-view-dashboard-outline',
          titleKey: 'ai_quick_prompt_vue_kpis_title',
          descKey: 'ai_quick_prompt_vue_kpis_desc',
          promptKey: 'ai_quick_prompt_vue_kpis',
        },
        {
          icon: 'mdi-chart-box-outline',
          titleKey: 'financial_analytics',
          descKey: 'financial_analytics_desc',
          promptKey: 'quick_prompt_charges',
        },
        isDakhlaDefault
          ? {
              icon: 'mdi-shield-check-outline',
              titleKey: 'ai_dakhla_quick_prompt_tva_title',
              descKey: 'ai_dakhla_quick_prompt_tva_desc',
              promptKey: 'ai_dakhla_quick_prompt_tva',
            }
          : {
              icon: fc.applies_tva ? 'mdi-percent-outline' : 'mdi-shield-check-outline',
              titleText: fc.badge_label,
              descText: fc.explanation,
              promptKey: 'ai_fiscal_quick_prompt',
            },
        {
          icon: 'mdi-scale-balance',
          titleKey: 'ai_dakhla_quick_prompt_balance_title',
          descKey: 'ai_dakhla_quick_prompt_balance_desc',
          promptKey: 'ai_dakhla_quick_prompt_balance',
        },
        {
          icon: 'mdi-fish',
          titleKey: 'fish_receptions',
          descKey: 'fish_receptions_desc',
          promptKey: 'quick_prompt_fish',
        },
        {
          icon: 'mdi-warehouse',
          titleKey: 'warehouse_stock',
          descKey: 'warehouse_stock_desc',
          promptKey: 'quick_prompt_stock',
        },
        {
          icon: 'mdi-package-variant-closed',
          titleKey: 'shipping_sales',
          descKey: 'shipping_sales_desc',
          promptKey: 'quick_prompt_shippings',
        },
        {
          icon: 'mdi-file-excel-outline',
          titleKey: 'excel_import_analysis',
          descKey: 'excel_import_analysis_desc',
          isExcel: true,
        },
      ];
    },
  },
  watch: {
    'displayedMessages.length'(newLen, oldLen) {
      if (newLen === 0) {
        this.syncScrollForView(false);
      } else if (newLen > (oldLen || 0)) {
        this.syncScrollForView(true);
      } else {
        this.syncScrollForView(false);
      }
    },
    'store.isTemporary'() {
      this.syncScrollForView(true);
    },
    'store.loadingMessages'(loading) {
      if (!loading) {
        this.syncScrollForView(true);
      }
    },
    'store.isOpen'(open) {
      if (open) {
        this.ensureWindowRectReady();
        this.$nextTick(() => {
          this.ensureWindowRectReady();
          if (this.displayedMessages.length === 0) {
            this.resetMessagesScrollTop();
          } else {
            this.scrollToBottom();
          }
        });
      } else {
        this.stopWindowAnimations();
      }
    },
    'store.isDevToggleVisible'() {
      this.$nextTick(() => {
        if (!this.isModalFullscreen) {
          this.clampAndSyncCurrentWindowRect(false);
        }
      });
    },
  },
  mounted() {
    this.updateViewport();
    this.syncRtlDirection();
    this.initWindowGeometry();
    this.snapFabToCorner(this.fabCorner, false);
    this.store.initRealtimeSync();
    window.addEventListener('resize', this.onWindowResize);
    window.addEventListener('keydown', this.onGlobalKeydown);

    if (typeof MutationObserver !== 'undefined' && typeof document !== 'undefined') {
      this._dirObserver = new MutationObserver(() => this.syncRtlDirection());
      this._dirObserver.observe(document.documentElement, { attributes: true, attributeFilter: ['dir'] });
      if (document.body) {
        this._dirObserver.observe(document.body, { attributes: true, attributeFilter: ['dir'] });
      }
    }

    // If launched with ?data=... (e.g. ?data=worst), load fixture & open dialog cleanly for /break-ui
    if (this.store.devFixtureMode !== 'live') {
      this.store.openDialog();
    }
  },
  beforeUnmount() {
    window.removeEventListener('resize', this.onWindowResize);
    window.removeEventListener('keydown', this.onGlobalKeydown);
    if (this._dirObserver) {
      this._dirObserver.disconnect();
      this._dirObserver = null;
    }
    this.stopWindowAnimations();
    if (this._springRaf) cancelAnimationFrame(this._springRaf);
    if (this._copyTimer) clearTimeout(this._copyTimer);
    if (this._hudHideTimer) clearTimeout(this._hudHideTimer);
    if (this._justInteractedTimer) clearTimeout(this._justInteractedTimer);
    this.store.disposeRealtimeSync();
  },
  methods: {
    syncRtlDirection() {
      if (typeof document === 'undefined') return;
      const htmlDir = document.documentElement.getAttribute('dir');
      const bodyDir = document.body?.getAttribute('dir');
      const compDir = getComputedStyle(document.documentElement).direction;
      this.isRtl = htmlDir === 'rtl' || bodyDir === 'rtl' || compDir === 'rtl';
    },
    updateViewport() {
      if (typeof window === 'undefined') return;
      this.viewportWidth = window.innerWidth;
      this.viewportHeight = window.innerHeight;
    },
    onWindowResize() {
      this.updateViewport();
      if (!this.fabDragging) {
        this.snapFabToCorner(this.fabCorner, false);
      }
      if (!this.windowDragging && !this.resizingDir && !this.isModalFullscreen) {
        this.clampAndSyncCurrentWindowRect(false);
      }
    },
    onGlobalKeydown(e) {
      if ((e.ctrlKey || e.metaKey) && e.key === '/') {
        e.preventDefault();
        this.store.toggleDialog();
      }
    },

    // =========================================================
    // 4-CORNER POINTER EVENTS DRAGGING + MAGNETIC SPRING SNAP
    // =========================================================
    getCornerCoords(corner) {
      const maxX = Math.max(FAB_MARGIN, this.viewportWidth - FAB_SIZE - FAB_MARGIN);
      const maxY = Math.max(FAB_TOP_MARGIN, this.viewportHeight - FAB_SIZE - FAB_MARGIN);
      switch (corner) {
        case 'top-left':
          return { x: FAB_MARGIN, y: FAB_TOP_MARGIN };
        case 'top-right':
          return { x: maxX, y: FAB_TOP_MARGIN };
        case 'bottom-left':
          return { x: FAB_MARGIN, y: maxY };
        case 'bottom-right':
        default:
          return { x: maxX, y: maxY };
      }
    },
    onFabPointerDown(e) {
      if (e.button !== undefined && e.button !== 0) return;
      if (this._springRaf) {
        cancelAnimationFrame(this._springRaf);
        this._springRaf = null;
      }
      this._pointerId = e.pointerId;
      this._dragMoved = false;
      this._startPointerX = e.clientX;
      this._startPointerY = e.clientY;
      this._grabOffsetX = e.clientX - this.fabX;
      this._grabOffsetY = e.clientY - this.fabY;
      this._velocityHistory = [{ x: this.fabX, y: this.fabY, t: performance.now() }];
      try {
        e.currentTarget.setPointerCapture(e.pointerId);
      } catch (_) {}
    },
    onFabPointerMove(e) {
      if (this._pointerId !== e.pointerId) return;
      const dx = e.clientX - this._startPointerX;
      const dy = e.clientY - this._startPointerY;
      const dist = Math.hypot(dx, dy);

      if (!this._dragMoved && dist > 6) {
        this._dragMoved = true;
        this.fabDragging = true;
      }

      if (this._dragMoved) {
        const rawX = e.clientX - this._grabOffsetX;
        const rawY = e.clientY - this._grabOffsetY;
        const maxX = Math.max(FAB_MARGIN, this.viewportWidth - FAB_SIZE - FAB_MARGIN);
        const maxY = Math.max(FAB_TOP_MARGIN, this.viewportHeight - FAB_SIZE - FAB_MARGIN);

        // Soft rubber-banding past viewport edges
        this.fabX = this.applyRubberBand(rawX, FAB_MARGIN, maxX, 120);
        this.fabY = this.applyRubberBand(rawY, FAB_TOP_MARGIN, maxY, 120);

        const now = performance.now();
        this._velocityHistory.push({ x: this.fabX, y: this.fabY, t: now });
        if (this._velocityHistory.length > 5) this._velocityHistory.shift();
      }
    },
    onFabPointerUp(e) {
      if (this._pointerId !== e.pointerId) return;
      try {
        e.currentTarget.releasePointerCapture(e.pointerId);
      } catch (_) {}
      this._pointerId = null;

      if (!this._dragMoved) {
        this.fabDragging = false;
        this.store.toggleDialog();
        return;
      }

      this.fabDragging = false;
      const { vx, vy } = this.computeReleaseVelocity();
      // Apple momentum projection: current + (v / 1000) * d / (1 - d)
      const decel = 0.996;
      const projX = this.fabX + (vx / 1000) * (decel / (1 - decel)) * 0.25;
      const projY = this.fabY + (vy / 1000) * (decel / (1 - decel)) * 0.25;

      const corners = ['top-left', 'top-right', 'bottom-left', 'bottom-right'];
      let bestCorner = corners[0];
      let bestDist = Infinity;
      for (const c of corners) {
        const pt = this.getCornerCoords(c);
        const d = Math.hypot(pt.x - projX, pt.y - projY);
        if (d < bestDist) {
          bestDist = d;
          bestCorner = c;
        }
      }

      this.fabCorner = bestCorner;
      try { localStorage.setItem(FAB_CORNER_KEY, bestCorner); } catch (_) {}
      this._vx = vx;
      this._vy = vy;
      this.snapFabToCorner(bestCorner, true);
    },
    onFabPointerCancel() {
      this._pointerId = null;
      this.fabDragging = false;
      this.snapFabToCorner(this.fabCorner, true);
    },
    applyRubberBand(val, min, max, dim) {
      if (val < min) {
        const over = val - min;
        return min + (over * dim * 0.45) / (dim + 0.45 * Math.abs(over));
      }
      if (val > max) {
        const over = val - max;
        return max + (over * dim * 0.45) / (dim + 0.45 * Math.abs(over));
      }
      return val;
    },
    computeReleaseVelocity() {
      const h = this._velocityHistory;
      if (!h || h.length < 2) return { vx: 0, vy: 0 };
      const first = h[0];
      const last = h[h.length - 1];
      const dt = Math.max(16, last.t - first.t) / 1000;
      return {
        vx: (last.x - first.x) / dt,
        vy: (last.y - first.y) / dt,
      };
    },
    snapFabToCorner(corner, animate = true) {
      const target = this.getCornerCoords(corner);
      const reducedMotion = typeof window !== 'undefined' && window.matchMedia?.('(prefers-reduced-motion: reduce)')?.matches;
      if (!animate || reducedMotion) {
        this.fabX = target.x;
        this.fabY = target.y;
        this._vx = 0;
        this._vy = 0;
        return;
      }

      // Decomposed X/Y spring animation with velocity handoff
      const stiffness = 240;
      const damping = 24; // slight bounce ~0.8 damping ratio
      let lastTime = performance.now();

      const step = (now) => {
        const dt = Math.min(0.032, Math.max(0.004, (now - lastTime) / 1000));
        lastTime = now;

        const ax = -stiffness * (this.fabX - target.x) - damping * this._vx;
        const ay = -stiffness * (this.fabY - target.y) - damping * this._vy;
        this._vx += ax * dt;
        this._vy += ay * dt;
        this.fabX += this._vx * dt;
        this.fabY += this._vy * dt;

        const doneX = Math.abs(this.fabX - target.x) < 0.4 && Math.abs(this._vx) < 4;
        const doneY = Math.abs(this.fabY - target.y) < 0.4 && Math.abs(this._vy) < 4;

        if (doneX && doneY) {
          this.fabX = target.x;
          this.fabY = target.y;
          this._vx = 0;
          this._vy = 0;
          this._springRaf = null;
          return;
        }
        this._springRaf = requestAnimationFrame(step);
      };

      if (this._springRaf) cancelAnimationFrame(this._springRaf);
      this._springRaf = requestAnimationFrame(step);
    },

    // =========================================================
    // FLOATING DIALOG WINDOW DRAG, 8-WAY RESIZE & SPRING PHYSICS
    // =========================================================
    isReducedMotion() {
      return typeof window !== 'undefined' && Boolean(window.matchMedia?.('(prefers-reduced-motion: reduce)')?.matches);
    },
    getWindowBounds() {
      const vw = Math.max(320, this.viewportWidth || 1280);
      const vh = Math.max(320, this.viewportHeight || 800);
      const bottomClearance = this.store.isDevToggleVisible ? 58 : WIN_MARGIN;
      const availW = Math.max(WIN_MIN_W, vw - WIN_MARGIN * 2);
      const availH = Math.max(WIN_MIN_H, vh - WIN_TOP_MARGIN - bottomClearance);
      const minW = Math.min(WIN_MIN_W, availW);
      const minH = Math.min(WIN_MIN_H, availH);
      return {
        vw,
        vh,
        minMargin: WIN_MARGIN,
        topMargin: WIN_TOP_MARGIN,
        bottomClearance,
        minW,
        minH,
        maxW: availW,
        maxH: availH,
      };
    },
    getDefaultWindowRect() {
      const b = this.getWindowBounds();
      const w = Math.round(Math.min(980, b.maxW, b.vw * 0.92));
      const h = Math.round(Math.min(840, b.maxH, b.vh * 0.88));
      const finalW = Math.max(b.minW, Math.min(b.maxW, w));
      const finalH = Math.max(b.minH, Math.min(b.maxH, h));
      const x = Math.round(b.minMargin + (b.maxW - finalW) / 2);
      const y = Math.round(b.topMargin + (b.maxH - finalH) / 2);
      return { x, y, w: finalW, h: finalH };
    },
    clampWindowRect(rect) {
      const b = this.getWindowBounds();
      const w = Math.max(b.minW, Math.min(b.maxW, Number(rect.w) || b.minW));
      const h = Math.max(b.minH, Math.min(b.maxH, Number(rect.h) || b.minH));
      const maxX = Math.max(b.minMargin, b.vw - w - b.minMargin);
      const maxY = Math.max(b.topMargin, b.vh - h - b.bottomClearance);
      const x = Math.max(b.minMargin, Math.min(maxX, Number(rect.x) || 0));
      const y = Math.max(b.topMargin, Math.min(maxY, Number(rect.y) || 0));
      return {
        x: Math.round(x),
        y: Math.round(y),
        w: Math.round(w),
        h: Math.round(h),
      };
    },
    initWindowGeometry() {
      const def = this.getDefaultWindowRect();
      let saved = null;
      try {
        const raw = localStorage.getItem(WINDOW_RECT_KEY);
        if (raw) {
          const parsed = JSON.parse(raw);
          if (parsed && typeof parsed === 'object' && Number.isFinite(parsed.w) && Number.isFinite(parsed.h)) {
            saved = parsed;
          }
        }
      } catch (_) {}

      const clamped = saved ? this.clampWindowRect(saved) : def;
      this.hasCustomWindowRect = Boolean(saved);
      this.applyCommittedWindowRect(clamped, false);
    },
    ensureWindowRectReady() {
      if (this.isModalFullscreen) return;
      if (!this.hasCustomWindowRect) {
        this.applyCommittedWindowRect(this.getDefaultWindowRect(), false);
      } else {
        this.clampAndSyncCurrentWindowRect(false);
      }
    },
    clampAndSyncCurrentWindowRect(persist = false) {
      const clamped = this.clampWindowRect({
        x: this._winX,
        y: this._winY,
        w: this._winW,
        h: this._winH,
      });
      this.applyCommittedWindowRect(clamped, persist);
    },
    applyWindowDomStyle(x, y, w, h) {
      const el = this.$refs.windowFrameRef;
      if (!el || this.isModalFullscreen) return;
      el.style.width = `${Math.round(w)}px`;
      el.style.height = `${Math.round(h)}px`;
      el.style.transform = `translate3d(${Math.round(x)}px, ${Math.round(y)}px, 0)`;
    },
    scheduleWindowFrameStyle() {
      if (this._winFrameRaf) return;
      this._winFrameRaf = requestAnimationFrame(() => {
        this._winFrameRaf = null;
        this.applyWindowDomStyle(this._winX, this._winY, this._winW, this._winH);
      });
    },
    applyCommittedWindowRect(rect, persist = true) {
      this._winX = rect.x;
      this._winY = rect.y;
      this._winW = rect.w;
      this._winH = rect.h;
      this.winX = rect.x;
      this.winY = rect.y;
      this.winW = rect.w;
      this.winH = rect.h;
      this.hudWidth = rect.w;
      this.hudHeight = rect.h;
      this.$nextTick(() => this.applyWindowDomStyle(rect.x, rect.y, rect.w, rect.h));
      if (persist) {
        this.persistWindowRect(rect);
      }
    },
    persistWindowRect(rect) {
      const def = this.getDefaultWindowRect();
      const differs = Math.abs(rect.x - def.x) > 2 || Math.abs(rect.y - def.y) > 2 || Math.abs(rect.w - def.w) > 2 || Math.abs(rect.h - def.h) > 2;
      this.hasCustomWindowRect = differs;
      try {
        if (!differs) {
          localStorage.removeItem(WINDOW_RECT_KEY);
        } else {
          localStorage.setItem(WINDOW_RECT_KEY, JSON.stringify({ x: rect.x, y: rect.y, w: rect.w, h: rect.h }));
        }
      } catch (_) {}
    },
    stopWindowAnimations() {
      this.unbindWindowDragListeners();
      this.unbindResizeListeners();
      if (this._winSpringRaf) {
        cancelAnimationFrame(this._winSpringRaf);
        this._winSpringRaf = null;
      }
      if (this._winFrameRaf) {
        cancelAnimationFrame(this._winFrameRaf);
        this._winFrameRaf = null;
      }
      this.windowSettling = false;
      this.windowDragging = false;
      this.resizingDir = null;
      this._winPointerId = null;
      this._resizePointerId = null;
    },
    bindWindowDragListeners() {
      window.addEventListener('pointermove', this.onWindowHeaderPointerMove, { passive: true });
      window.addEventListener('pointerup', this.onWindowHeaderPointerUp);
      window.addEventListener('pointercancel', this.onWindowHeaderPointerCancel);
    },
    unbindWindowDragListeners() {
      window.removeEventListener('pointermove', this.onWindowHeaderPointerMove);
      window.removeEventListener('pointerup', this.onWindowHeaderPointerUp);
      window.removeEventListener('pointercancel', this.onWindowHeaderPointerCancel);
    },
    bindResizeListeners() {
      window.addEventListener('pointermove', this.onResizeHandlePointerMove, { passive: true });
      window.addEventListener('pointerup', this.onResizeHandlePointerUp);
      window.addEventListener('pointercancel', this.onResizeHandlePointerCancel);
    },
    unbindResizeListeners() {
      window.removeEventListener('pointermove', this.onResizeHandlePointerMove);
      window.removeEventListener('pointerup', this.onResizeHandlePointerUp);
      window.removeEventListener('pointercancel', this.onResizeHandlePointerCancel);
    },
    markWindowJustInteracted() {
      this.justInteracted = true;
      if (this._justInteractedTimer) clearTimeout(this._justInteractedTimer);
      this._justInteractedTimer = setTimeout(() => {
        this.justInteracted = false;
        this._justInteractedTimer = null;
      }, 220);
    },
    showResizeHudNow(w, h) {
      this.hudWidth = Math.round(w);
      this.hudHeight = Math.round(h);
      if (this._hudHideTimer) {
        clearTimeout(this._hudHideTimer);
        this._hudHideTimer = null;
      }
      this.showResizeHud = true;
    },
    scheduleHideResizeHud(delayMs = 520) {
      if (this._hudHideTimer) clearTimeout(this._hudHideTimer);
      this._hudHideTimer = setTimeout(() => {
        this.showResizeHud = false;
        this._hudHideTimer = null;
      }, delayMs);
    },
    resetWindowGeometry(animate = true) {
      if (this.store.isExpanded) {
        this.store.isExpanded = false;
      }
      this.hasCustomWindowRect = false;
      try { localStorage.removeItem(WINDOW_RECT_KEY); } catch (_) {}
      this.$nextTick(() => {
        const def = this.getDefaultWindowRect();
        if (!animate || this.isReducedMotion()) {
          this.applyCommittedWindowRect(def, false);
          window.dispatchEvent(new Event('resize'));
          return;
        }
        this.runWindowRectSpring(def, { stiffness: 280, damping: 27, persist: true, emitChartResize: true });
      });
    },
    toggleWindowExpanded() {
      const nextExpanded = !this.store.isExpanded;
      this.store.isExpanded = nextExpanded;
      this.$nextTick(() => {
        if (!nextExpanded) {
          this.ensureWindowRectReady();
        }
        const el = this.$refs.windowFrameRef;
        if (el && !this.isReducedMotion() && typeof el.animate === 'function') {
          if (nextExpanded) {
            el.animate(
              [{ opacity: 0.9, transform: 'scale(0.97)' }, { opacity: 1, transform: 'scale(1)' }],
              { duration: 220, easing: 'cubic-bezier(0.23, 1, 0.32, 1)' }
            );
          } else {
            const x = Math.round(this._winX);
            const y = Math.round(this._winY);
            el.animate(
              [
                { opacity: 0.9, transform: `translate3d(${x}px, ${y}px, 0) scale(1.03)` },
                { opacity: 1, transform: `translate3d(${x}px, ${y}px, 0) scale(1)` },
              ],
              { duration: 220, easing: 'cubic-bezier(0.23, 1, 0.32, 1)' }
            );
          }
        }
        setTimeout(() => window.dispatchEvent(new Event('resize')), 240);
      });
    },
    runWindowRectSpring(targetRect, { stiffness = 280, damping = 26, persist = true, emitChartResize = false } = {}) {
      if (this._winSpringRaf) {
        cancelAnimationFrame(this._winSpringRaf);
        this._winSpringRaf = null;
      }
      if (this.isReducedMotion()) {
        this.windowSettling = false;
        this.applyCommittedWindowRect(targetRect, persist);
        if (emitChartResize) window.dispatchEvent(new Event('resize'));
        return;
      }

      this._winTargetX = targetRect.x;
      this._winTargetY = targetRect.y;
      this._winTargetW = targetRect.w;
      this._winTargetH = targetRect.h;
      this.windowSettling = true;

      let lastTime = performance.now();
      const step = (now) => {
        if (this.windowDragging || this.resizingDir) {
          this.windowSettling = false;
          this._winSpringRaf = null;
          return;
        }
        const dt = Math.min(0.032, Math.max(0.004, (now - lastTime) / 1000));
        lastTime = now;

        const ax = -stiffness * (this._winX - this._winTargetX) - damping * this._winVx;
        const ay = -stiffness * (this._winY - this._winTargetY) - damping * this._winVy;
        const aw = -stiffness * (this._winW - this._winTargetW) - damping * this._winVw;
        const ah = -stiffness * (this._winH - this._winTargetH) - damping * this._winVh;

        this._winVx += ax * dt;
        this._winVy += ay * dt;
        this._winVw += aw * dt;
        this._winVh += ah * dt;

        this._winX += this._winVx * dt;
        this._winY += this._winVy * dt;
        this._winW += this._winVw * dt;
        this._winH += this._winVh * dt;

        this.applyWindowDomStyle(this._winX, this._winY, this._winW, this._winH);

        const done =
          Math.abs(this._winX - this._winTargetX) < 0.5 && Math.abs(this._winVx) < 5 &&
          Math.abs(this._winY - this._winTargetY) < 0.5 && Math.abs(this._winVy) < 5 &&
          Math.abs(this._winW - this._winTargetW) < 0.5 && Math.abs(this._winVw) < 5 &&
          Math.abs(this._winH - this._winTargetH) < 0.5 && Math.abs(this._winVh) < 5;

        if (done) {
          this._winVx = 0;
          this._winVy = 0;
          this._winVw = 0;
          this._winVh = 0;
          this._winSpringRaf = null;
          this.windowSettling = false;
          this.applyCommittedWindowRect(targetRect, persist);
          if (emitChartResize) {
            window.dispatchEvent(new Event('resize'));
          }
          return;
        }
        this._winSpringRaf = requestAnimationFrame(step);
      };

      this._winSpringRaf = requestAnimationFrame(step);
    },
    isInteractiveWindowTarget(target) {
      if (!target || typeof target.closest !== 'function') return false;
      return Boolean(
        target.closest(
          'button, a, input, select, textarea, [role="button"], .v-btn, .v-select, .v-field, .v-menu, .ai-hero-select, [data-no-window-drag]'
        )
      );
    },
    onWindowHeaderDblClick(e) {
      if (this.isXsViewport) return;
      if (this.isInteractiveWindowTarget(e.target)) return;
      this.toggleWindowExpanded();
    },
    onWindowHeaderPointerDown(e) {
      if (this.isModalFullscreen) return;
      if (e.button !== undefined && e.button !== 0) return;
      if (this.isInteractiveWindowTarget(e.target)) return;

      if (this._winSpringRaf) {
        cancelAnimationFrame(this._winSpringRaf);
        this._winSpringRaf = null;
        this.windowSettling = false;
      }

      this._winPointerId = e.pointerId;
      this._winDragMoved = false;
      this._winDragTarget = e.currentTarget;
      this._winStartPointerX = e.clientX;
      this._winStartPointerY = e.clientY;
      this._winGrabOffsetX = e.clientX - this._winX;
      this._winGrabOffsetY = e.clientY - this._winY;
      this._winVx = 0;
      this._winVy = 0;
      this._winVw = 0;
      this._winVh = 0;
      this._winVelocityHistory = [{ x: this._winX, y: this._winY, t: performance.now() }];
      this.bindWindowDragListeners();
    },
    onWindowHeaderPointerMove(e) {
      if (this._winPointerId !== e.pointerId || this.isModalFullscreen) return;
      const dist = Math.hypot(e.clientX - this._winStartPointerX, e.clientY - this._winStartPointerY);

      if (!this._winDragMoved && dist > 5) {
        this._winDragMoved = true;
        this.windowDragging = true;
        try {
          this._winDragTarget?.setPointerCapture?.(e.pointerId);
        } catch (_) {}
      }

      if (!this._winDragMoved) return;

      const b = this.getWindowBounds();
      const maxX = Math.max(b.minMargin, b.vw - this._winW - b.minMargin);
      const maxY = Math.max(b.topMargin, b.vh - this._winH - b.bottomClearance);
      const rawX = e.clientX - this._winGrabOffsetX;
      const rawY = e.clientY - this._winGrabOffsetY;

      this._winX = this.isReducedMotion()
        ? Math.max(b.minMargin, Math.min(maxX, rawX))
        : this.applyRubberBand(rawX, b.minMargin, maxX, 96);
      this._winY = this.isReducedMotion()
        ? Math.max(b.topMargin, Math.min(maxY, rawY))
        : this.applyRubberBand(rawY, b.topMargin, maxY, 96);

      const now = performance.now();
      this._winVelocityHistory.push({ x: this._winX, y: this._winY, t: now });
      if (this._winVelocityHistory.length > 5) this._winVelocityHistory.shift();

      this.scheduleWindowFrameStyle();
    },
    onWindowHeaderPointerUp(e) {
      if (this._winPointerId !== e.pointerId) return;
      this.unbindWindowDragListeners();
      try {
        this._winDragTarget?.releasePointerCapture?.(e.pointerId);
      } catch (_) {}
      this._winPointerId = null;
      this._winDragTarget = null;

      if (!this._winDragMoved) {
        this.windowDragging = false;
        return;
      }

      this.windowDragging = false;
      this.markWindowJustInteracted();

      let vx = 0;
      let vy = 0;
      const h = this._winVelocityHistory;
      if (h && h.length >= 2) {
        const first = h[0];
        const last = h[h.length - 1];
        const dt = Math.max(16, last.t - first.t) / 1000;
        vx = Math.max(-2400, Math.min(2400, (last.x - first.x) / dt));
        vy = Math.max(-2400, Math.min(2400, (last.y - first.y) / dt));
      }

      // Apple momentum projection clamped smoothly into viewport bounds
      const decel = 0.996;
      const projX = this._winX + (vx / 1000) * (decel / (1 - decel)) * 0.14;
      const projY = this._winY + (vy / 1000) * (decel / (1 - decel)) * 0.14;
      const targetRect = this.clampWindowRect({
        x: projX,
        y: projY,
        w: this._winW,
        h: this._winH,
      });

      this._winVx = vx;
      this._winVy = vy;
      const hasFlick = Math.hypot(vx, vy) > 160;
      this.runWindowRectSpring(targetRect, {
        stiffness: 270,
        damping: hasFlick ? 24 : 33,
        persist: true,
      });
    },
    onWindowHeaderPointerCancel() {
      if (this._winPointerId === null) return;
      this.unbindWindowDragListeners();
      this._winPointerId = null;
      this._winDragTarget = null;
      this.windowDragging = false;
      const targetRect = this.clampWindowRect({ x: this._winX, y: this._winY, w: this._winW, h: this._winH });
      this.runWindowRectSpring(targetRect, { stiffness: 280, damping: 30, persist: true });
    },
    onResizeHandlePointerDown(e, dir) {
      if (this.isModalFullscreen) return;
      if (e.button !== undefined && e.button !== 0) return;

      if (this._winSpringRaf) {
        cancelAnimationFrame(this._winSpringRaf);
        this._winSpringRaf = null;
        this.windowSettling = false;
      }

      this.resizingDir = dir;
      this._resizePointerId = e.pointerId;
      this._resizeTarget = e.currentTarget;
      this._resizeStartPointerX = e.clientX;
      this._resizeStartPointerY = e.clientY;
      this._resizeStartRect = {
        x: this._winX,
        y: this._winY,
        w: this._winW,
        h: this._winH,
      };
      this._winVx = 0;
      this._winVy = 0;
      this._winVw = 0;
      this._winVh = 0;
      this.showResizeHudNow(this._winW, this._winH);
      this.bindResizeListeners();
      try {
        e.currentTarget.setPointerCapture(e.pointerId);
      } catch (_) {}
    },
    onResizeHandlePointerMove(e) {
      if (!this.resizingDir || this._resizePointerId !== e.pointerId || !this._resizeStartRect) return;
      const dir = this.resizingDir;
      const start = this._resizeStartRect;
      const dx = e.clientX - this._resizeStartPointerX;
      const dy = e.clientY - this._resizeStartPointerY;
      const b = this.getWindowBounds();
      const reduce = this.isReducedMotion();

      let nextX = start.x;
      let nextY = start.y;
      let nextW = start.w;
      let nextH = start.h;

      if (dir.includes('e')) {
        const maxEastW = Math.max(b.minW, b.vw - start.x - b.minMargin);
        const rawW = start.w + dx;
        nextW = reduce ? Math.max(b.minW, Math.min(maxEastW, rawW)) : this.applyRubberBand(rawW, b.minW, maxEastW, 64);
      } else if (dir.includes('w')) {
        const rightEdge = start.x + start.w;
        const maxWestW = Math.max(b.minW, rightEdge - b.minMargin);
        const rawW = start.w - dx;
        nextW = reduce ? Math.max(b.minW, Math.min(maxWestW, rawW)) : this.applyRubberBand(rawW, b.minW, maxWestW, 64);
        nextX = rightEdge - nextW;
      }

      if (dir.includes('s')) {
        const maxSouthH = Math.max(b.minH, b.vh - start.y - b.bottomClearance);
        const rawH = start.h + dy;
        nextH = reduce ? Math.max(b.minH, Math.min(maxSouthH, rawH)) : this.applyRubberBand(rawH, b.minH, maxSouthH, 64);
      } else if (dir.includes('n')) {
        const bottomEdge = start.y + start.h;
        const maxNorthH = Math.max(b.minH, bottomEdge - b.topMargin);
        const rawH = start.h - dy;
        nextH = reduce ? Math.max(b.minH, Math.min(maxNorthH, rawH)) : this.applyRubberBand(rawH, b.minH, maxNorthH, 64);
        nextY = bottomEdge - nextH;
      }

      this._winX = nextX;
      this._winY = nextY;
      this._winW = nextW;
      this._winH = nextH;

      this.hudWidth = Math.round(nextW);
      this.hudHeight = Math.round(nextH);
      this.scheduleWindowFrameStyle();
    },
    onResizeHandlePointerUp(e) {
      if (!this.resizingDir || this._resizePointerId !== e.pointerId) return;
      this.unbindResizeListeners();
      try {
        this._resizeTarget?.releasePointerCapture?.(e.pointerId);
      } catch (_) {}

      const dir = this.resizingDir;
      const start = this._resizeStartRect;
      this.resizingDir = null;
      this._resizePointerId = null;
      this._resizeTarget = null;
      this._resizeStartRect = null;
      this.markWindowJustInteracted();

      // Clamp precisely keeping the anchored opposite edge fixed cleanly
      const b = this.getWindowBounds();
      let finalW = Math.max(b.minW, Math.min(b.maxW, this._winW));
      let finalH = Math.max(b.minH, Math.min(b.maxH, this._winH));
      let finalX = this._winX;
      let finalY = this._winY;

      if (dir.includes('w') && start) {
        const rightEdge = start.x + start.w;
        finalW = Math.max(b.minW, Math.min(rightEdge - b.minMargin, this._winW));
        finalX = rightEdge - finalW;
      }
      if (dir.includes('n') && start) {
        const bottomEdge = start.y + start.h;
        finalH = Math.max(b.minH, Math.min(bottomEdge - b.topMargin, this._winH));
        finalY = bottomEdge - finalH;
      }

      const targetRect = this.clampWindowRect({ x: finalX, y: finalY, w: finalW, h: finalH });
      this.showResizeHudNow(targetRect.w, targetRect.h);
      this.scheduleHideResizeHud(520);

      const needsSettle =
        Math.abs(this._winX - targetRect.x) > 1 ||
        Math.abs(this._winY - targetRect.y) > 1 ||
        Math.abs(this._winW - targetRect.w) > 1 ||
        Math.abs(this._winH - targetRect.h) > 1;

      if (needsSettle && !this.isReducedMotion()) {
        this.runWindowRectSpring(targetRect, { stiffness: 320, damping: 27, persist: true, emitChartResize: true });
      } else {
        this.applyCommittedWindowRect(targetRect, true);
        window.dispatchEvent(new Event('resize'));
      }
    },
    onResizeHandlePointerCancel() {
      if (!this.resizingDir) return;
      this.unbindResizeListeners();
      this.resizingDir = null;
      this._resizePointerId = null;
      this._resizeTarget = null;
      this._resizeStartRect = null;
      this.scheduleHideResizeHud(200);
      const targetRect = this.clampWindowRect({ x: this._winX, y: this._winY, w: this._winW, h: this._winH });
      this.runWindowRectSpring(targetRect, { stiffness: 320, damping: 28, persist: true, emitChartResize: true });
    },
    onResizeHandleDblClick(dir) {
      if (this.isModalFullscreen) return;
      if (dir.length === 2) {
        this.resetWindowGeometry(true);
        return;
      }
      const def = this.getDefaultWindowRect();
      const target = {
        x: dir === 'w' || dir === 'e' ? def.x : this._winX,
        y: dir === 'n' || dir === 's' ? def.y : this._winY,
        w: dir === 'w' || dir === 'e' ? def.w : this._winW,
        h: dir === 'n' || dir === 's' ? def.h : this._winH,
      };
      this.runWindowRectSpring(this.clampWindowRect(target), {
        stiffness: 290,
        damping: 27,
        persist: true,
        emitChartResize: true,
      });
    },

    // =========================================================
    // CHAT ACTIONS, THINKING TIMER, MARKDOWN + DOMPURIFY
    // =========================================================
    async handleSend() {
      if (!this.canSend || this.store.isStreaming) return;
      const text = this.draftMessage;
      const excel = this.activeExcelData ? { ...this.activeExcelData } : null;
      this.draftMessage = '';
      this.excelWorker.clearExcel();
      await this.store.sendMessage({ text, excelData: excel });
    },
    handleQuickPrompt(qp) {
      if (qp.isExcel) {
        this.triggerExcelPicker();
        return;
      }
      this.draftMessage = this.$t(qp.promptKey);
      this.handleSend();
    },
    onSelectConversation(id) {
      this.visibleMessageCount = 60;
      this.store.selectConversation(id);
      if (this.isMobileSidebar) {
        this.store.historyDrawer = false;
      }
    },
    loadMoreMessages() {
      if (this.displayedMessages.length > this.visibleMessageCount) {
        this.visibleMessageCount += 60;
      } else if (this.store.hasMoreMessages) {
        this.store.loadOlderMessages();
      }
    },
    resetMessagesScrollTop() {
      const el = this.$refs.messagesScrollRef;
      if (el) {
        el.scrollTop = 0;
        this.showScrollToBottom = false;
        if (typeof requestAnimationFrame === 'function') {
          requestAnimationFrame(() => {
            if (this.displayedMessages.length === 0 && this.$refs.messagesScrollRef) {
              this.$refs.messagesScrollRef.scrollTop = 0;
            }
          });
        }
      }
    },
    syncScrollForView(scrollDownIfPopulated = true) {
      this.$nextTick(() => {
        if (this.displayedMessages.length === 0) {
          this.resetMessagesScrollTop();
        } else if (scrollDownIfPopulated) {
          this.scrollToBottom();
        } else {
          this.onMessagesScroll();
        }
      });
    },
    scrollToBottom() {
      const el = this.$refs.messagesScrollRef;
      if (el) {
        el.scrollTop = el.scrollHeight;
        this.showScrollToBottom = false;
      }
    },
    scrollToBottomSmooth() {
      const el = this.$refs.messagesScrollRef;
      if (!el) return;
      const reducedMotion = typeof window !== 'undefined' && window.matchMedia?.('(prefers-reduced-motion: reduce)')?.matches;
      el.scrollTo({ top: el.scrollHeight, behavior: reducedMotion ? 'auto' : 'smooth' });
      this.showScrollToBottom = false;
    },
    onMessagesScroll() {
      const el = this.$refs.messagesScrollRef;
      if (!el) return;
      const distFromBottom = el.scrollHeight - el.scrollTop - el.clientHeight;
      this.showScrollToBottom = distFromBottom > 140;
    },
    formatThinkingSeconds(msg) {
      if (msg.isThinking) {
        const val = Number(msg.thinkingLiveSeconds || 0);
        return val < 10 ? val.toFixed(1) : Math.round(val);
      }
      const fin = Number(msg.thinking_time ?? msg.thinkingLiveSeconds ?? 0);
      if (!Number.isFinite(fin)) return '0';
      return fin < 10 && fin % 1 !== 0 ? fin.toFixed(1) : Math.round(fin * 10) / 10;
    },
    formatSafeModelName(rawName) {
      const clean = String(rawName || '').trim();
      if (!clean || /(?:qwen|lm\s*studio|lmstudio|ollama|openai|anthropic|llama|mistral|gemma|deepseek|gpt|claude|gemini|huggingface|gguf|mlx|vllm|\bvue\b|\blaravel\b|\bmysql\b|\bphp\b|\/)/i.test(clean)) {
        return 'Jupiter AI Assistant';
      }
      return clean;
    },
    getModelDisplayLabel(model) {
      if (!this.canSwitchModel) {
        return 'Jupiter AI Assistant';
      }
      if (!model) return 'Jupiter AI Assistant';
      if (typeof model === 'string') {
        const found = (this.store.models || []).find((m) => m.id === model || m.slug === model);
        if (found) {
          return String(found.selectorLabel || found.display_label || found.slug || found.model_key || found.id);
        }
        return model.includes('/') ? model.slice(model.lastIndexOf('/') + 1) : model;
      }
      const raw = model.raw && typeof model.raw === 'object' ? model.raw : model;
      const candidate = raw.selectorLabel || raw.display_label || raw.slug || raw.model_key || raw.id || raw.name;
      if (candidate && typeof candidate === 'string') {
        return candidate;
      }
      return 'Jupiter AI Assistant';
    },
    getModelTypeBadge(model) {
      const raw = model?.raw && typeof model.raw === 'object' ? model.raw : model;
      const t = String(raw?.model_type || raw?.type || 'llm').toUpperCase();
      return t === 'VLM' ? 'VLM' : 'LLM';
    },
    formatModelContext(model) {
      const raw = model?.raw && typeof model.raw === 'object' ? model.raw : model;
      const ctx = Number(raw?.loaded_context_length || raw?.context_length || raw?.max_context_length || 0);
      if (!Number.isFinite(ctx) || ctx <= 0) return '';
      if (ctx >= 1024) {
        const k = ctx % 1024 === 0 ? ctx / 1024 : Math.round(ctx / 1000);
        return `${k}K`;
      }
      return String(ctx);
    },
    getStageLabel(stage) {
      if (stage === 'querying') return this.$t('ai_stage_querying');
      if (stage === 'synthesizing_ui') return this.$t('ai_stage_synthesizing_ui');
      if (stage === 'synthesizing') return this.$t('ai_stage_synthesizing');
      if (stage === 'analyzing_excel') return this.$t('ai_stage_analyzing_excel');
      return this.$t('ai_stage_reasoning');
    },
    getStageHint(stage) {
      if (stage === 'querying') return this.$t('ai_hint_querying');
      if (stage === 'synthesizing_ui') return this.$t('ai_hint_synthesizing_ui');
      if (stage === 'synthesizing') return this.$t('ai_hint_synthesizing');
      if (stage === 'analyzing_excel') return this.$t('ai_hint_analyzing_excel');
      return this.$t('ai_hint_reasoning');
    },
    toggleSqlExpand(id) {
      this.expandedSqlIds[id] = !this.expandedSqlIds[id];
    },
    getMessageCharts(msg) {
      if (!msg?.metadata) return [];
      if (Array.isArray(msg.metadata.charts) && msg.metadata.charts.length > 0) {
        return msg.metadata.charts.filter((c) => c && typeof c === 'object');
      }
      if (msg.metadata.chart && typeof msg.metadata.chart === 'object') {
        return [msg.metadata.chart];
      }
      return [];
    },
    getMessageUiBlocks(msg) {
      if (!msg?.metadata) return [];
      if (Array.isArray(msg.metadata.ui_blocks) && msg.metadata.ui_blocks.length > 0) {
        return msg.metadata.ui_blocks.filter((b) => b && (typeof b === 'object' || typeof b === 'string'));
      }
      if (Array.isArray(msg.metadata.vue_ui) && msg.metadata.vue_ui.length > 0) {
        return msg.metadata.vue_ui.filter((b) => b && (typeof b === 'object' || typeof b === 'string'));
      }
      if (msg.metadata.vue_ui && (typeof msg.metadata.vue_ui === 'object' || typeof msg.metadata.vue_ui === 'string')) {
        return [msg.metadata.vue_ui];
      }
      return [];
    },
    shouldShowMessageCharts(msg) {
      if (!msg) return false;
      const uiBlocks = this.getMessageUiBlocks(msg);
      if (uiBlocks.length > 0 && msg.metadata?.suppress_duplicate_charts) {
        return false;
      }
      const charts = this.getMessageCharts(msg);
      if (
        msg.isSynthesizingUi &&
        charts.length === 0 &&
        ['vue_dashboard', 'vue_widget'].includes(String(msg.metadata?.ui_intent || '').toLowerCase())
      ) {
        return false;
      }
      return Boolean(msg.isSynthesizingChart || charts.length);
    },
    hasVisibleProse(msg) {
      if (!msg?.text) return false;
      const html = this.renderSafeMarkdown(msg.text, msg);
      return html.replace(/<[^>]+>/g, '').trim().length > 0;
    },
    async handleUiFollowUp(prompt) {
      const clean = typeof prompt === 'string'
        ? prompt.trim()
        : String(prompt?.prompt || prompt?.text || '').trim();
      if (!clean || this.store.isStreaming) return;
      await this.store.sendMessage(clean);
    },
    async handleUiNavigate(target) {
      if (!target || !this.$router) return;
      const raw = typeof target === 'object' ? (target.path || target.route || target.name || '') : String(target);
      const clean = String(raw || '').trim();
      if (!clean) return;

      let resolvedLocation = null;
      if (typeof target === 'object' && (target.name || target.path)) {
        resolvedLocation = target;
      } else if (clean.startsWith('/')) {
        resolvedLocation = clean;
      } else if (typeof this.$router.hasRoute === 'function' && this.$router.hasRoute(clean)) {
        resolvedLocation = { name: clean };
      } else {
        resolvedLocation = `/${clean.replace(/^\/+/, '')}`;
      }

      let finalPath = typeof resolvedLocation === 'string' ? resolvedLocation : clean;
      try {
        const resolved = this.$router.resolve(resolvedLocation);
        if (resolved?.name === 'NotFound') {
          this.triggerSummarySnackbar({
            eventKind: 'ui_action',
            action: 'navigate',
            title: this.$t('ai_snackbar_error_title'),
            detail: this.$t('ai_ui_invalid_route', { route: clean }),
            isError: true,
            hideAffectedCount: true,
          });
          return;
        }
        if (resolved?.fullPath) finalPath = resolved.fullPath;
        await this.$router.push(resolvedLocation);
        this.store.closeDialog();
        this.triggerSummarySnackbar({
          eventKind: 'ui_action',
          action: 'navigate',
          title: this.$t('ai_ui_navigated_title'),
          detail: this.$t('ai_ui_navigated_desc', { route: finalPath }),
          color: '#42A5F5',
          accentColor: '#42A5F5',
          hideAffectedCount: true,
        });
      } catch (err) {
        this.triggerSummarySnackbar({
          eventKind: 'ui_action',
          action: 'navigate',
          title: this.$t('ai_snackbar_error_title'),
          detail: err?.message || this.$t('an_error_occurred'),
          isError: true,
          hideAffectedCount: true,
        });
      }
    },
    triggerSummarySnackbar(payload = {}) {
      const normalized = payload && typeof payload === 'object'
        ? payload
        : { title: String(payload || ''), color: '#42A5F5' };
      this.store.triggerSummarySnackbar({
        eventKind: normalized.eventKind || 'ui_action',
        action: normalized.action !== undefined ? normalized.action : '',
        table: normalized.table || '',
        affectedCount: normalized.affectedCount !== undefined ? normalized.affectedCount : null,
        hideAffectedCount: normalized.hideAffectedCount ?? (normalized.affectedCount === undefined || normalized.affectedCount === null),
        recordId: normalized.recordId ?? null,
        title: normalized.title || '',
        message: normalized.message || normalized.detail || '',
        detail: normalized.detail || '',
        color: normalized.color || '#42A5F5',
        accentColor: normalized.accentColor || '#42A5F5',
        isError: Boolean(normalized.isError) || normalized.color === 'error',
        isUnauthorized: Boolean(normalized.isUnauthorized) || normalized.color === 'warning',
      });
    },
    getChartLayoutClass(chartObj, list, idx) {
      if (!Array.isArray(list) || list.length <= 1) return 'is-full';
      const wideCartesian = ['bar', 'horizontalbar', 'stackedbar', 'line', 'area', 'mixed'];
      const isFullItem = (c) => {
        if (c?.layout === 'full') return true;
        if (c?.layout === 'half') return false;
        const t = String(c?.type || '').toLowerCase();
        const cats = Array.isArray(c?.categories) ? c.categories.length : 0;
        return wideCartesian.includes(t) && cats > 10;
      };
      if (isFullItem(chartObj)) {
        return 'is-full';
      }
      let halfBefore = 0;
      for (let i = 0; i < idx; i++) {
        if (isFullItem(list[i])) halfBefore = 0;
        else halfBefore++;
      }
      const nextIsFullOrEnd = idx === list.length - 1 || isFullItem(list[idx + 1]);
      if (halfBefore % 2 === 0 && nextIsFullOrEnd) {
        return 'is-full';
      }
      return 'is-half';
    },
    escapeHtmlRaw(str) {
      return String(str ?? '')
        .replaceAll('&', '&amp;')
        .replaceAll('<', '&lt;')
        .replaceAll('>', '&gt;')
        .replaceAll('"', '&quot;')
        .replaceAll("'", '&#39;');
    },
    renderSafeMarkdown(rawText, msgOrOpts = null) {
      const source = String(rawText ?? '');
      if (!source) return '';

      const uiBlocksCount = msgOrOpts && typeof msgOrOpts === 'object'
        ? (Array.isArray(msgOrOpts.uiBlocks) ? msgOrOpts.uiBlocks.length : this.getMessageUiBlocks(msgOrOpts).length)
        : 0;
      const isUiContext = Boolean(
        msgOrOpts &&
        typeof msgOrOpts === 'object' &&
        (
          uiBlocksCount > 0 ||
          msgOrOpts.isSynthesizingUi ||
          msgOrOpts.hasUiBlocks ||
          ['vue_dashboard', 'vue_widget'].includes(String(msgOrOpts.metadata?.ui_intent || '').toLowerCase())
        )
      );
      const containsVueTemplateMarkup = (codeStr) => /<template\b|<v-[a-z]/i.test(String(codeStr || ''));
      const looksLikeRunnableJupiterUi = (codeStr) =>
        /<script\s+type\s*=\s*["']application\/json["']|\bchartOptions\s*\(|\bnavigateTo\s*\(|\baskFollowUp\s*\(/i.test(String(codeStr || ''));

      // 1. Extract closed fenced code blocks safely, stripping structured chart/action/runnable UI fences
      const codeBlocks = [];
      let text = source.replace(/```([a-zA-Z0-9_-]*)[ \t]*\r?\n([\s\S]*?)```/g, (_, lang, code) => {
        const lowerLang = String(lang || '').toLowerCase();
        const trimmedCode = String(code || '').trim();
        if (lowerLang === 'chart-spec' || lowerLang === 'action-proposal' || lowerLang === 'vue-ui') {
          return '';
        }
        if ((lowerLang === 'ui-layout' || lowerLang === 'vuetify') && containsVueTemplateMarkup(trimmedCode)) {
          return '';
        }
        if (lowerLang === 'vue' && containsVueTemplateMarkup(trimmedCode) && (isUiContext || looksLikeRunnableJupiterUi(trimmedCode))) {
          return '';
        }
        if ((lowerLang === 'json' || lowerLang === '') && ((trimmedCode.startsWith('{') && trimmedCode.endsWith('}')) || (trimmedCode.startsWith('[') && trimmedCode.endsWith(']')))) {
          try {
            const parsed = JSON.parse(trimmedCode);
            if (Array.isArray(parsed) && parsed.some((item) => item && typeof item === 'object' && (item.series || item.data) && (item.type || item.categories))) {
              return '';
            }
            if (parsed && typeof parsed === 'object') {
              const isMultiChart = Array.isArray(parsed.charts) && parsed.charts.length > 0;
              const isChartSpec = Boolean((parsed.series || parsed.data) && (parsed.type || parsed.categories));
              const isActionSpec = Boolean(parsed.table && (parsed.type || parsed.action || parsed.intent));
              const isUiSpec = Boolean(parsed.template && (parsed.state || parsed.charts));
              if (isMultiChart || isChartSpec || isActionSpec || (isUiContext && isUiSpec)) {
                return '';
              }
            }
          } catch (_) {}
        }
        const idx = codeBlocks.length;
        codeBlocks.push(`<pre class="ai-md-pre"><code class="language-${this.escapeHtmlRaw(lang)}">${this.escapeHtmlRaw(code.trimEnd())}</code></pre>`);
        return `\u0000CODEBLOCK_${idx}\u0000`;
      });

      // 1b. Strip any unclosed trailing structured/UI block while streaming
      text = text
        .replace(/```(?:chart-spec|action-proposal|vue-ui)\b[\s\S]*$/i, '')
        .replace(/```(?:ui-layout|vuetify)\b[\s\S]*$/i, (m) => (containsVueTemplateMarkup(m) ? '' : m))
        .replace(/```vue\b[\s\S]*$/i, (m) =>
          (containsVueTemplateMarkup(m) && (isUiContext || looksLikeRunnableJupiterUi(m)) ? '' : m)
        );

      // 2. Escape ALL raw HTML so script tags and &amp; render literally as text
      text = this.escapeHtmlRaw(text);

      // 3. Extract inline code safely before bold/italic formatting
      const inlineCodes = [];
      text = text.replace(/`([^`\n]+)`/g, (_, code) => {
        const idx = inlineCodes.length;
        inlineCodes.push(`<code class="ai-md-inline-code">${code}</code>`);
        return `\u0000INLINECODE_${idx}\u0000`;
      });

      // 4. Headings, blockquotes, tables, lists, paragraphs line-by-line
      const lines = text.split('\n');
      const out = [];
      let inUl = false;
      let inOl = false;
      let inTable = false;
      let tableHeaderDone = false;

      const closeLists = () => {
        if (inUl) { out.push('</ul>'); inUl = false; }
        if (inOl) { out.push('</ol>'); inOl = false; }
      };
      const closeTable = () => {
        if (inTable) { out.push('</tbody></table></div>'); inTable = false; tableHeaderDone = false; }
      };

      const formatInline = (line) => {
        return line
          .replace(/\*\*([^*\n]+)\*\*/g, '<strong>$1</strong>')
          .replace(/(^|[^*])\*([^*\n]+)\*(?!\*)/g, '$1<em>$2</em>')
          .replace(/\[([^\]]+)\]\((https?:\/\/[^\s)]+)\)/g, '<a href="$2" target="_blank" rel="noopener noreferrer">$1</a>')
          .replace(/(^|[\s(>])(-?\d(?:[\d,.]|[\s\u00A0]\d)*\s*(?:DH|MAD|Kg|%))/gi, '$1<bdi dir="ltr">$2</bdi>')
          .replace(/\u0000INLINECODE_(\d+)\u0000/g, (_, idx) => inlineCodes[Number(idx)] || '');
      };

      for (let i = 0; i < lines.length; i++) {
        const line = lines[i];
        const trimmed = line.trim();

        const codeMatch = trimmed.match(/^\u0000CODEBLOCK_(\d+)\u0000$/);
        if (codeMatch) {
          closeLists();
          closeTable();
          out.push(codeBlocks[Number(codeMatch[1])] || '');
          continue;
        }

        // Markdown Table detection
        if (/^\|(.+)\|$/.test(trimmed)) {
          closeLists();
          const cells = trimmed.slice(1, -1).split('|').map((c) => c.trim());
          const isSeparator = cells.every((c) => /^:?-{2,}:?$/.test(c));
          if (!inTable) {
            inTable = true;
            tableHeaderDone = false;
            out.push('<div class="ai-md-table-wrap"><table class="ai-md-table"><thead><tr>');
            for (const c of cells) out.push(`<th>${formatInline(c)}</th>`);
            out.push('</tr></thead><tbody>');
            continue;
          }
          if (isSeparator && !tableHeaderDone) {
            tableHeaderDone = true;
            continue;
          }
          out.push('<tr>');
          for (const c of cells) {
            const stripped = c.replace(/^[*_`~\s]+|[*_`~\s]+$/g, '');
            const isNumCell = /^-?\d[\d\s\u00A0,.]*(?:\s*(?:DH|MAD|KG|%|T|M|K))?$/i.test(stripped);
            out.push(`<td${isNumCell ? ' class="ai-md-num"' : ''}>${formatInline(c)}</td>`);
          }
          out.push('</tr>');
          continue;
        } else {
          closeTable();
        }

        // Headings
        const hMatch = trimmed.match(/^(#{1,4})\s+(.+)$/);
        if (hMatch) {
          closeLists();
          const lvl = Math.min(6, hMatch[1].length + 2);
          out.push(`<h${lvl} class="ai-md-h">${formatInline(hMatch[2])}</h${lvl}>`);
          continue;
        }

        // Blockquote
        if (trimmed.startsWith('&gt; ')) {
          closeLists();
          out.push(`<blockquote class="ai-md-quote">${formatInline(trimmed.slice(5))}</blockquote>`);
          continue;
        }

        // Unordered list
        const ulMatch = trimmed.match(/^[-*•]\s+(.+)$/);
        if (ulMatch) {
          if (inOl) { out.push('</ol>'); inOl = false; }
          if (!inUl) { out.push('<ul class="ai-md-list">'); inUl = true; }
          out.push(`<li>${formatInline(ulMatch[1])}</li>`);
          continue;
        }

        // Ordered list
        const olMatch = trimmed.match(/^\d+\.\s+(.+)$/);
        if (olMatch) {
          if (inUl) { out.push('</ul>'); inUl = false; }
          if (!inOl) { out.push('<ol class="ai-md-list">'); inOl = true; }
          out.push(`<li>${formatInline(olMatch[1])}</li>`);
          continue;
        }

        closeLists();
        if (trimmed === '') {
          out.push('<div class="ai-md-spacer"></div>');
        } else {
          out.push(`<p class="ai-md-p">${formatInline(line)}</p>`);
        }
      }

      closeLists();
      closeTable();

      const rawHtml = out.join('');
      return DOMPurify.sanitize(rawHtml, {
        ALLOWED_TAGS: [
          'p', 'div', 'span', 'bdi', 'br', 'strong', 'em', 'code', 'pre',
          'h3', 'h4', 'h5', 'h6', 'ul', 'ol', 'li', 'blockquote',
          'table', 'thead', 'tbody', 'tr', 'th', 'td', 'a',
        ],
        ALLOWED_ATTR: ['class', 'href', 'target', 'rel', 'dir'],
      });
    },

    // =========================================================
    // EXCEL UPLOAD / DRAG & DROP / STATS
    // =========================================================
    triggerExcelPicker() {
      this.$refs.excelFileInput?.click();
    },
    async onExcelFileSelected(e) {
      const file = e.target?.files?.[0];
      if (e.target) e.target.value = '';
      if (!file) return;
      const res = await this.excelWorker.parseExcelFile(file, this.fiscalContext);
      if (!res.ok && res.errorKey) {
        this.main.add_snackbar({
          show: true,
          message: this.$t(res.errorKey),
          color: 'error',
        });
      }
    },
    onDragOver() {
      this.isDragHover = true;
    },
    onDragLeave(e) {
      if (e.currentTarget && !e.currentTarget.contains(e.relatedTarget)) {
        this.isDragHover = false;
      }
    },
    async onDropFile(e) {
      this.isDragHover = false;
      const file = e.dataTransfer?.files?.[0];
      if (!file) return;
      const res = await this.excelWorker.parseExcelFile(file, this.fiscalContext);
      if (!res.ok && res.errorKey) {
        this.main.add_snackbar({
          show: true,
          message: this.$t(res.errorKey),
          color: 'error',
        });
      }
    },
    async onSwitchSheet(sheetName) {
      await this.excelWorker.switchExcelSheet(sheetName, this.fiscalContext);
    },
    clearAttachedExcel() {
      this.excelWorker.clearExcel();
      if (this.store.isFixtureActive && this.store.devFixturePreset) {
        this.store.devFixturePreset = { ...this.store.devFixturePreset, attachedExcel: null };
      }
    },
    askExcelQuickQuestion(questionText) {
      this.excelStatsDialog = false;
      this.draftMessage = questionText;
      this.handleSend();
    },

    // =========================================================
    // CRUD ACTION CARD HELPERS
    // =========================================================
    getActionTypeColor(type) {
      const t = String(type || '').toLowerCase();
      if (t === 'insert' || t === 'create') return 'success';
      if (t === 'delete') return 'error';
      return '#42A5F5';
    },
    getActionErrorText(action) {
      if (!action || typeof action !== 'object') return '';
      return (
        action.error ||
        action.execution_result?.error ||
        action.execution_result?.message ||
        action.result?.error ||
        action.result?.message ||
        ''
      );
    },
    isActionUnauthorized(action) {
      return Boolean(
        action &&
        (action.status === 'unauthorized' ||
          action.permission_denied ||
          action.reason_code === 'permission_denied' ||
          action.execution_result?.permission_denied)
      );
    },
    isActionInvalid(action) {
      return Boolean(
        action &&
        !this.isActionUnauthorized(action) &&
        (action.status === 'invalid' || action.valid === false)
      );
    },
    isActionExecuted(action) {
      return Boolean(
        action &&
        !this.isActionUnauthorized(action) &&
        !this.isActionInvalid(action) &&
        action.status !== 'failed' &&
        (action.executed || action.status === 'executed')
      );
    },
    isActionFailed(action) {
      return Boolean(
        action &&
        !this.isActionExecuted(action) &&
        !this.isActionUnauthorized(action) &&
        !this.isActionInvalid(action) &&
        (action.status === 'failed' || Boolean(this.getActionErrorText(action)))
      );
    },
    getActionHeaderIcon(action) {
      if (this.isActionExecuted(action)) return 'mdi-database-check-outline';
      if (this.isActionUnauthorized(action)) return 'mdi-shield-lock-outline';
      if (this.isActionInvalid(action) || this.isActionFailed(action)) return 'mdi-database-alert-outline';
      return 'mdi-database-edit-outline';
    },
    getActionHeaderIconColor(action) {
      if (this.isActionExecuted(action)) return 'success';
      if (this.isActionUnauthorized(action)) return 'warning';
      if (this.isActionInvalid(action) || this.isActionFailed(action)) return 'error';
      return '#42A5F5';
    },
    getActionHeaderTitle(action) {
      if (this.isActionExecuted(action)) return this.$t('ai_crud_executed_title');
      if (this.isActionUnauthorized(action)) return this.$t('ai_crud_unauthorized_title');
      if (this.isActionInvalid(action)) return this.$t('ai_crud_invalid_title');
      if (this.isActionFailed(action)) return this.$t('ai_crud_failed_title');
      return this.$t('ai_crud_review_title');
    },
    getActionStatusColor(action) {
      if (this.isActionExecuted(action)) return 'success';
      if (this.isActionUnauthorized(action) || this.isActionInvalid(action) || this.isActionFailed(action)) return 'error';
      return 'warning';
    },
    getActionStatusLabel(action) {
      if (this.isActionExecuted(action)) return this.$t('executed');
      if (this.isActionUnauthorized(action)) return this.$t('unauthorized');
      if (this.isActionInvalid(action)) return this.$t('invalid');
      if (this.isActionFailed(action)) return this.$t('failed');
      return this.$t('pending');
    },
    getActionTargetCount(action) {
      if (!action || typeof action !== 'object') return 0;
      const count = action.affected_count ?? action.records_count ?? action.created_count;
      if (count !== undefined && count !== null && Number.isFinite(Number(count))) {
        return Number(count);
      }
      if (Array.isArray(action.records)) return action.records.length;
      if (action.data && typeof action.data === 'object') return 1;
      return 0;
    },
    _formatWhereCondValue(cond) {
      if (cond !== null && typeof cond === 'object' && !Array.isArray(cond)) {
        if (Array.isArray(cond.__ops)) {
          return cond.__ops.map((entry) => {
            if (!entry || typeof entry !== 'object') return String(entry);
            const cleanOp = String(entry.op || '').replace(/^\$/, '');
            const val = entry.value;
            if ((cleanOp === 'between' || cleanOp === 'not_between') && Array.isArray(val) && val.length >= 2) {
              return `${cleanOp} ${val[0]} .. ${val[1]}`;
            }
            const formattedVal = Array.isArray(val) ? `[${val.join(', ')}]` : (val ?? '');
            return cleanOp ? `${cleanOp} ${formattedVal}`.trim() : String(formattedVal);
          }).join(', ');
        }
        return Object.entries(cond).map(([op, val]) => {
          const cleanOp = String(op).replace(/^\$/, '');
          if ((cleanOp === 'between' || cleanOp === 'not_between') && Array.isArray(val) && val.length >= 2) {
            return `${cleanOp} ${val[0]} .. ${val[1]}`;
          }
          const formattedVal = Array.isArray(val) ? `[${val.join(', ')}]` : String(val);
          return `${cleanOp} ${formattedVal}`;
        }).join(', ');
      }
      return Array.isArray(cond) ? `[${cond.join(', ')}]` : String(cond);
    },
    formatActionWhereFilter(where) {
      if (!where || typeof where !== 'object' || Array.isArray(where)) return '';
      const entries = Object.entries(where);
      if (!entries.length) return '';
      return entries.map(([col, cond]) => {
        const displayCol = col === '__all' ? 'all' : col;
        return `${displayCol}: ${this._formatWhereCondValue(cond)}`;
      }).join(' · ');
    },
    getActionPreviewRows(action) {
      if (!action) return [];
      if (Array.isArray(action.records) && action.records.length > 0) return action.records;
      if (action.data && typeof action.data === 'object' && Object.keys(action.data).length > 0) return [action.data];
      if (!this.formatActionWhereFilter(action.where) && action.where && typeof action.where === 'object' && Object.keys(action.where).length > 0) {
        const cleanRow = {};
        for (const [col, cond] of Object.entries(action.where)) {
          const displayCol = col === '__all' ? 'all' : col;
          cleanRow[displayCol] = this._formatWhereCondValue(cond);
        }
        return [cleanRow];
      }
      return [];
    },
    getActionPreviewCols(action) {
      const rows = this.getActionPreviewRows(action);
      if (!rows.length) return [];
      return Object.keys(rows[0]).slice(0, 6);
    },
    async onExecuteCrud(msgId, action) {
      await this.store.executeCrudAction(msgId, action);
    },

    // =========================================================
    // EXPORT / IMPORT / CLIPBOARD / CLEAR ALL
    // =========================================================
    async handleExportConversation() {
      try {
        const data = await this.store.exportConversation();
        if (!data) return;
        const blob = new Blob([JSON.stringify(data, null, 2)], { type: 'application/json' });
        const url = URL.createObjectURL(blob);
        const a = document.createElement('a');
        a.href = url;
        a.download = `jupiter_ai_chat_${this.store.displayedActiveConversationId || (this.store.isTemporary ? 'temporary' : 'export')}.json`;
        document.body.appendChild(a);
        a.click();
        document.body.removeChild(a);
        URL.revokeObjectURL(url);
      } catch (_) {}
    },
    triggerImportJson() {
      this.$refs.importJsonInput?.click();
    },
    async onImportJsonSelected(e) {
      const file = e.target?.files?.[0];
      if (e.target) e.target.value = '';
      if (!file) return;
      try {
        const text = await file.text();
        const json = JSON.parse(text);
        await this.store.importConversation(json);
        this.showCopyNotice(this.$t('ai_import_success'));
      } catch (_) {
        this.main.add_snackbar({
          show: true,
          message: this.$t('ai_import_invalid_json'),
          color: 'error',
        });
      }
    },
    async confirmClearAll() {
      this.clearAllConfirmDialog = false;
      await this.store.clearAllConversations();
    },
    onStartTemporaryChat() {
      this.visibleMessageCount = 60;
      this.store.startTemporaryChat();
      if (this.isMobileSidebar) {
        this.store.historyDrawer = false;
      }
    },
    isMessageSelected(msgId) {
      if (msgId === undefined || msgId === null) return false;
      const key = String(msgId);
      return (this.store.selectedMessageIds || []).some((id) => String(id) === key);
    },
    isMessageInFlight(msg) {
      if (!this.store.isStreaming || !msg) return false;
      if (msg.isThinking || msg.isStreamingAnswer || msg.isSynthesizingChart || msg.isSynthesizingUi) return true;
      const msgs = this.displayedMessages;
      const last = msgs[msgs.length - 1];
      const prev = msgs[msgs.length - 2];
      if (last && (last.isThinking || last.isStreamingAnswer || last.isSynthesizingChart || last.isSynthesizingUi)) {
        return String(msg.id) === String(last.id) || (prev && String(msg.id) === String(prev.id));
      }
      return false;
    },
    async confirmBulkDelete() {
      await this.store.bulkDeleteSelectedMessages();
      this.bulkDeleteConfirmDialog = false;
    },
    async copyText(text) {
      if (!text) return;
      try {
        await navigator.clipboard.writeText(String(text));
        this.showCopyNotice(this.$t('copied_to_clipboard'));
      } catch (_) {}
    },
    showCopyNotice(msg) {
      this.copyToastText = msg;
      if (this._copyTimer) clearTimeout(this._copyTimer);
      this._copyTimer = setTimeout(() => {
        this.copyToastText = '';
      }, 2200);
    },

    // =========================================================
    // /break-ui SAFE FORMATTING HELPERS (Grapheme, Plural, Intl)
    // =========================================================
    getInitials(name) {
      const cleaned = String(name || '').trim().replace(/\s+/g, ' ');
      if (!cleaned) return 'U';

      // Strip leading emoji / symbols using Unicode property or Intl.Segmenter
      let segments = [];
      if (typeof Intl !== 'undefined' && Intl.Segmenter) {
        const seg = new Intl.Segmenter(this.localeCode, { granularity: 'grapheme' });
        segments = Array.from(seg.segment(cleaned), (s) => s.segment);
      } else {
        segments = Array.from(cleaned);
      }

      // Remove leading non-letter graphemes (like 🦊 or 👩🏽‍💻)
      const isLetter = (g) => /\p{L}/u.test(g);
      const words = cleaned
        .split(' ')
        .map((w) => {
          const chars = typeof Intl !== 'undefined' && Intl.Segmenter
            ? Array.from(new Intl.Segmenter(this.localeCode, { granularity: 'grapheme' }).segment(w), (s) => s.segment)
            : Array.from(w);
          const firstLetterIdx = chars.findIndex(isLetter);
          return firstLetterIdx >= 0 ? chars.slice(firstLetterIdx).join('') : '';
        })
        .filter((w) => w && !/^(I|II|III|IV|V|JR|SR)\.?$/i.test(w));

      if (words.length === 0) {
        const firstG = segments.find((g) => g.trim() !== '') || 'U';
        return firstG.toUpperCase();
      }
      if (words.length === 1) {
        const wChars = typeof Intl !== 'undefined' && Intl.Segmenter
          ? Array.from(new Intl.Segmenter(this.localeCode, { granularity: 'grapheme' }).segment(words[0]), (s) => s.segment)
          : Array.from(words[0]);
        return (wChars[0] || 'U').toUpperCase();
      }
      const firstChars = Array.from(words[0]);
      const lastChars = Array.from(words[words.length - 1]);
      return `${(firstChars[0] || '').toUpperCase()}${(lastChars[0] || '').toUpperCase()}`;
    },
    middleTruncate(str, maxLen = 36) {
      const s = String(str ?? '');
      if (s.length <= maxLen) return s;
      const keep = Math.max(6, Math.floor((maxLen - 1) / 2));
      return `${s.slice(0, keep)}…${s.slice(s.length - keep)}`;
    },
    formatInt(num) {
      const n = Number(num);
      if (!Number.isFinite(n)) return '0';
      return new Intl.NumberFormat(this.numberLocale, { maximumFractionDigits: 0 }).format(n);
    },
    formatNum(num) {
      const n = Number(num);
      if (!Number.isFinite(n)) return '0';
      const cleaned = Math.round((n + Number.EPSILON) * 100) / 100;
      return new Intl.NumberFormat(this.numberLocale, {
        minimumFractionDigits: cleaned % 1 === 0 ? 0 : 2,
        maximumFractionDigits: 2,
      }).format(cleaned);
    },
    formatCellAny(val) {
      if (val === null || val === undefined || val === '') return '—';
      if (typeof val === 'number') return this.formatNum(val);
      if (typeof val === 'object') return JSON.stringify(val);
      return String(val);
    },
    formatMessageCount(count) {
      const n = Number(count) || 0;
      if (n === 0) return this.$t('ai_message_count_zero');
      return n === 1 ? this.$t('ai_message_count_one') : this.$t('ai_message_count_many', { count: this.formatInt(n) });
    },
    formatRowCount(count) {
      const n = Number(count) || 0;
      if (n === 0) return this.$t('ai_row_count_zero');
      return n === 1 ? this.$t('ai_row_count_one') : this.$t('ai_row_count_many', { count: this.formatInt(n) });
    },
    formatAffectedRows(count) {
      const n = Number(count) || 0;
      return n === 1 ? this.$t('ai_snackbar_affected_one') : this.$t('ai_snackbar_affected_many', { count: this.formatInt(n) });
    },
    getSnackbarDisplayTitle(sb) {
      if (!sb) return '';
      if (sb.eventKind === 'bulk_delete') return this.$t('ai_snackbar_bulk_deleted_title');
      if (sb.eventKind === 'msg_delete') return this.$t('ai_snackbar_msg_deleted_title');
      return sb.title || this.getSnackbarFallbackTitle(sb);
    },
    getSnackbarDisplayMessage(sb) {
      if (!sb) return '';
      if (sb.eventKind === 'bulk_delete') {
        return this.$t('ai_snackbar_bulk_deleted_desc', { count: this.formatInt(sb.affectedCount ?? 0) });
      }
      if (sb.eventKind === 'msg_delete') {
        return this.$t('ai_snackbar_msg_deleted_desc', { count: this.formatInt(sb.affectedCount ?? 1) });
      }
      return sb.message || '';
    },
    getSnackbarFallbackTitle(snackbarOrAction) {
      if (snackbarOrAction && typeof snackbarOrAction === 'object') {
        if (snackbarOrAction.isUnauthorized) return this.$t('ai_crud_unauthorized_title');
        if (snackbarOrAction.isError) return this.$t('ai_snackbar_error_title');
        if (snackbarOrAction.eventKind === 'bulk_delete') return this.$t('ai_snackbar_bulk_deleted_title');
        if (snackbarOrAction.eventKind === 'msg_delete') return this.$t('ai_snackbar_msg_deleted_title');
      }
      const action = typeof snackbarOrAction === 'object' ? snackbarOrAction?.action : snackbarOrAction;
      const v = String(action || '').toLowerCase();
      if (v === 'insert' || v === 'create' || v === 'created') return this.$t('ai_snackbar_title_insert');
      if (v === 'delete' || v === 'deleted') return this.$t('ai_snackbar_title_delete');
      if (v === 'update' || v === 'updated') return this.$t('ai_snackbar_title_update');
      if (v === 'navigate') return this.$t('ai_ui_navigated_title');
      return this.$t('ai_crud_executed_title');
    },
    formatMessageTime(iso) {
      if (!iso) return '';
      const d = new Date(iso);
      if (isNaN(d.getTime())) return String(iso);
      return new Intl.DateTimeFormat(this.numberLocale, {
        hour: '2-digit',
        minute: '2-digit',
        day: '2-digit',
        month: 'short',
      }).format(d);
    },
    formatRelativeTime(iso) {
      if (!iso) return '';
      const d = new Date(iso);
      if (isNaN(d.getTime())) return '';
      const diffSec = Math.round((d.getTime() - Date.now()) / 1000);
      const absSec = Math.abs(diffSec);
      if (absSec < 60 && typeof Intl !== 'undefined' && Intl.RelativeTimeFormat) {
        return new Intl.RelativeTimeFormat(this.numberLocale, { numeric: 'auto' }).format(0, 'second');
      }
      if (absSec < 3600 && typeof Intl !== 'undefined' && Intl.RelativeTimeFormat) {
        return new Intl.RelativeTimeFormat(this.numberLocale, { numeric: 'auto' }).format(Math.round(diffSec / 60), 'minute');
      }
      if (absSec < 86400 && typeof Intl !== 'undefined' && Intl.RelativeTimeFormat) {
        return new Intl.RelativeTimeFormat(this.numberLocale, { numeric: 'auto' }).format(Math.round(diffSec / 3600), 'hour');
      }
      if (absSec < 7 * 86400 && typeof Intl !== 'undefined' && Intl.RelativeTimeFormat) {
        return new Intl.RelativeTimeFormat(this.numberLocale, { numeric: 'auto' }).format(Math.round(diffSec / 86400), 'day');
      }
      return new Intl.DateTimeFormat(this.numberLocale, { day: '2-digit', month: 'short', year: 'numeric' }).format(d);
    },
    async onSelectDevSegment(mode) {
      this.convDisplayLimit = 60;
      this.visibleMessageCount = 60;
      await this.store.setDevFixtureMode(mode, true);
      if (!this.store.isOpen) {
        this.store.openDialog();
      }
    },
  },
};
</script>

<style scoped>
/* =========================================================
 * FLOATING ROUND DRAGGABLE FAB
 * ========================================================= */
.ai-fab-container {
  position: fixed;
  top: 0;
  left: 0;
  width: 56px;
  height: 56px;
  z-index: 100000;
  touch-action: none;
  user-select: none;
  cursor: grab;
  will-change: transform;
}

.ai-fab-container.is-dragging {
  cursor: grabbing;
}

.ai-fab-container.is-hidden-dialog {
  opacity: 0;
  pointer-events: none !important;
  transition: opacity 150ms ease-out;
}

.ai-fab-button {
  width: 56px;
  height: 56px;
  border-radius: 50%;
  background: linear-gradient(135deg, #0D47A1 0%, #1565C0 40%, #42A5F5 100%);
  display: flex;
  align-items: center;
  justify-content: center;
  position: relative;
  border: 1.5px solid rgba(255, 255, 255, 0.35);
  box-shadow:
    0 10px 26px -4px rgba(13, 71, 161, 0.55),
    0 4px 12px rgba(0, 0, 0, 0.22);
  transition: transform 140ms cubic-bezier(0.23, 1, 0.32, 1), box-shadow 180ms ease;
}

@media (hover: hover) and (pointer: fine) {
  .ai-fab-container:not(.is-dragging):hover .ai-fab-button {
    transform: scale(1.06);
    box-shadow:
      0 14px 32px -4px rgba(21, 101, 192, 0.65),
      0 6px 16px rgba(0, 0, 0, 0.25);
  }
}

.ai-fab-container:active .ai-fab-button {
  transform: scale(0.95);
}

.ai-fab-status-dot {
  position: absolute;
  bottom: 3px;
  inset-inline-end: 3px;
  width: 12px;
  height: 12px;
  border-radius: 50%;
  border: 2px solid #ffffff;
}
.dot-online {
  background: #10B981;
}
.dot-offline {
  background: #F59E0B;
}

/* =========================================================
 * FLOATING WINDOW FRAME, DRAG & 8-WAY RESIZE SYSTEM
 * ========================================================= */
.ai-window-frame {
  position: fixed;
  top: 0;
  left: 0;
  pointer-events: auto;
  will-change: transform;
  transform-origin: center center;
}

.ai-window-frame.is-fullscreen {
  position: static;
  width: 100% !important;
  height: 100% !important;
  transform: none !important;
  will-change: auto;
}

.ai-window-frame.is-window-dragging .ai-dialog-card {
  box-shadow:
    0 28px 64px -12px rgba(13, 71, 161, 0.36),
    0 12px 28px rgba(0, 0, 0, 0.28),
    0 0 0 1.5px rgba(66, 165, 245, 0.72) !important;
}

.ai-window-frame.is-window-resizing .ai-dialog-card {
  box-shadow:
    0 24px 54px -10px rgba(13, 71, 161, 0.32),
    0 0 0 1.5px rgba(66, 165, 245, 0.85) !important;
}

/* =========================================================
 * HERO & DIALOG SURFACE
 * ========================================================= */
.ai-dialog-card {
  width: 100%;
  height: 100%;
  max-height: 100%;
  overflow: hidden;
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  position: relative;
  transition: box-shadow 180ms cubic-bezier(0.23, 1, 0.32, 1), border-color 180ms ease;
}

.v-dialog--fullscreen .ai-dialog-card {
  height: 100vh !important;
  max-height: 100vh !important;
}

.v-dialog--fullscreen .ai-dialog-card.has-dev-bar-clearance {
  margin-bottom: 0 !important;
  padding-bottom: 48px !important;
  box-sizing: border-box !important;
}

.ai-dialog-card.ai-is-rtl,
:dir(rtl) .ai-dialog-card {
  direction: rtl;
  text-align: start;
}

.ai-dialog-card.ai-is-rtl .ai-markdown-prose :deep(.ai-md-pre),
.ai-dialog-card.ai-is-rtl .ai-sql-pre {
  direction: ltr;
  text-align: left;
}

.ai-hero {
  background: linear-gradient(135deg, #0D47A1 0%, #1565C0 40%, #42A5F5 100%);
  color: #ffffff;
  position: relative;
}

.ai-hero.is-draggable {
  cursor: grab;
  touch-action: none;
  user-select: none;
  -webkit-user-select: none;
}

.ai-hero.is-dragging-window {
  cursor: grabbing;
}

.ai-window-drag-grip {
  position: absolute;
  top: 4px;
  left: 50%;
  width: 38px;
  height: 4px;
  margin-left: -19px;
  border-radius: 9999px;
  background: rgba(255, 255, 255, 0.42);
  opacity: 0.72;
  pointer-events: none;
  transition: transform 160ms cubic-bezier(0.23, 1, 0.32, 1), opacity 160ms ease, background-color 160ms ease;
}

@media (hover: hover) and (pointer: fine) {
  .ai-hero.is-draggable:hover .ai-window-drag-grip {
    opacity: 0.96;
    transform: scaleX(1.32);
    background: rgba(255, 255, 255, 0.85);
  }
}

.ai-hero.is-dragging-window .ai-window-drag-grip {
  opacity: 1;
  transform: scaleX(1.45);
  background: #ffffff;
}

.ai-hero-inner {
  padding: 12px 14px 10px;
}

/* =========================================================
 * 8-DIRECTION RESIZE HANDLES (EDGES + ALL 4 CORNERS)
 * ========================================================= */
.ai-resize-handle {
  position: absolute;
  z-index: 60;
  touch-action: none;
  user-select: none;
  -webkit-user-select: none;
  display: flex;
  align-items: center;
  justify-content: center;
}

.ai-resize-handle.is-dir-n {
  top: -5px;
  left: 16px;
  right: 16px;
  height: 10px;
  cursor: ns-resize;
}

.ai-resize-handle.is-dir-s {
  bottom: -5px;
  left: 16px;
  right: 16px;
  height: 10px;
  cursor: ns-resize;
}

.ai-resize-handle.is-dir-w {
  left: -5px;
  top: 16px;
  bottom: 16px;
  width: 10px;
  cursor: ew-resize;
}

.ai-resize-handle.is-dir-e {
  right: -5px;
  top: 16px;
  bottom: 16px;
  width: 10px;
  cursor: ew-resize;
}

.ai-resize-handle.is-corner-handle {
  width: 20px;
  height: 20px;
  z-index: 65;
}

.ai-resize-handle.is-dir-nw {
  top: -6px;
  left: -6px;
  cursor: nwse-resize;
}

.ai-resize-handle.is-dir-ne {
  top: -6px;
  right: -6px;
  cursor: nesw-resize;
}

.ai-resize-handle.is-dir-sw {
  bottom: -6px;
  left: -6px;
  cursor: nesw-resize;
}

.ai-resize-handle.is-dir-se {
  bottom: -6px;
  right: -6px;
  width: 22px;
  height: 22px;
  cursor: nwse-resize;
}

.ai-resize-edge-pill {
  border-radius: 9999px;
  background: #42A5F5;
  opacity: 0;
  transition: opacity 150ms ease, transform 160ms cubic-bezier(0.23, 1, 0.32, 1);
  pointer-events: none;
}

.is-dir-n .ai-resize-edge-pill,
.is-dir-s .ai-resize-edge-pill {
  width: 48px;
  height: 3.5px;
  transform: scaleX(0.75);
}

.is-dir-e .ai-resize-edge-pill,
.is-dir-w .ai-resize-edge-pill {
  width: 3.5px;
  height: 48px;
  transform: scaleY(0.75);
}

.ai-resize-corner-bracket {
  width: 13px;
  height: 13px;
  opacity: 0;
  pointer-events: none;
  transition: opacity 150ms ease, transform 160ms cubic-bezier(0.23, 1, 0.32, 1);
  border-color: #42A5F5;
  border-style: solid;
  border-width: 0;
  transform: scale(0.8);
}

.is-dir-nw .ai-resize-corner-bracket {
  border-top-width: 3px;
  border-left-width: 3px;
  border-top-left-radius: 7px;
}

.is-dir-ne .ai-resize-corner-bracket {
  border-top-width: 3px;
  border-right-width: 3px;
  border-top-right-radius: 7px;
}

.is-dir-sw .ai-resize-corner-bracket {
  border-bottom-width: 3px;
  border-left-width: 3px;
  border-bottom-left-radius: 7px;
}

.is-dir-se .ai-resize-corner-bracket {
  border-bottom-width: 3px;
  border-right-width: 3px;
  border-bottom-right-radius: 7px;
}

.ai-resize-se-grip {
  position: absolute;
  right: 7px;
  bottom: 7px;
  color: rgba(66, 165, 245, 0.62);
  display: inline-flex;
  pointer-events: none;
  transition: color 150ms ease, transform 160ms cubic-bezier(0.23, 1, 0.32, 1), opacity 150ms ease;
}

@media (hover: hover) and (pointer: fine) {
  .ai-resize-handle:hover .ai-resize-edge-pill {
    opacity: 0.95;
    transform: scale(1);
  }
  .ai-resize-handle:hover .ai-resize-corner-bracket {
    opacity: 1;
    transform: scale(1);
  }
  .ai-resize-handle.is-dir-se:hover .ai-resize-se-grip {
    color: #42A5F5;
    transform: scale(1.12);
  }
}

.ai-resize-handle.is-active .ai-resize-edge-pill,
.ai-resize-handle:active .ai-resize-edge-pill {
  opacity: 1;
  transform: scale(1.06);
}

.ai-resize-handle.is-active .ai-resize-corner-bracket,
.ai-resize-handle:active .ai-resize-corner-bracket {
  opacity: 1;
  transform: scale(1.08);
}

.ai-resize-hud {
  position: absolute;
  left: 50%;
  bottom: 12px;
  transform: translateX(-50%);
  z-index: 80;
  display: inline-flex;
  align-items: center;
  padding: 4px 12px;
  border-radius: 9999px;
  background: rgba(15, 23, 42, 0.88);
  color: #f8fafc;
  font-size: 11px;
  font-weight: 700;
  border: 1px solid rgba(66, 165, 245, 0.55);
  box-shadow: 0 6px 20px rgba(0, 0, 0, 0.25);
  backdrop-filter: blur(8px);
  pointer-events: none;
}

.ai-hud-pop-enter-active {
  transition: opacity 150ms cubic-bezier(0.23, 1, 0.32, 1), transform 150ms cubic-bezier(0.23, 1, 0.32, 1);
}

.ai-hud-pop-leave-active {
  transition: opacity 130ms ease-out, transform 130ms ease-out;
}

.ai-hud-pop-enter-from,
.ai-hud-pop-leave-to {
  opacity: 0;
  transform: translateX(-50%) scale(0.94);
}

@media (prefers-reduced-motion: reduce) {
  .ai-window-drag-grip,
  .ai-resize-edge-pill,
  .ai-resize-corner-bracket,
  .ai-resize-se-grip,
  .ai-hud-pop-enter-active,
  .ai-hud-pop-leave-active {
    transition: opacity 150ms ease !important;
    transform: none !important;
  }
}

.ai-hero-icon {
  width: 38px;
  height: 38px;
  border-radius: 11px;
  background: rgba(255, 255, 255, 0.18);
  backdrop-filter: blur(8px);
  border: 1px solid rgba(255, 255, 255, 0.24);
  display: flex;
  align-items: center;
  justify-content: center;
}

.ai-hero-title {
  font-size: 16px;
  font-weight: 800;
  letter-spacing: 0.15px;
  line-height: 1.25;
}

.ai-hero-select :deep(.v-field) {
  min-height: 34px !important;
  height: 34px !important;
  font-size: 12px;
  background-color: rgba(255, 255, 255, 0.96) !important;
  color: #0D47A1 !important;
}

.ai-hero-select :deep(.v-field--disabled) {
  opacity: 0.9 !important;
}

.ai-hero-select :deep(.v-field__input) {
  min-height: 34px !important;
  height: 34px !important;
  padding-top: 0 !important;
  padding-bottom: 0 !important;
  padding-inline-end: 2px !important;
  align-items: center !important;
  flex-wrap: nowrap !important;
  overflow: hidden !important;
  color: #0D47A1 !important;
  font-weight: 700 !important;
  opacity: 1 !important;
}

.ai-hero-select :deep(.v-select__selection) {
  min-width: 0 !important;
  max-width: 100% !important;
  overflow: hidden !important;
  margin-inline-end: 0 !important;
  color: #0D47A1 !important;
  opacity: 1 !important;
}

.ai-hero-select :deep(.v-select__selection-text),
.ai-hero-select :deep(.ai-model-selection-label) {
  color: #0D47A1 !important;
  font-weight: 700 !important;
  font-size: 12px !important;
  line-height: 1.25 !important;
  opacity: 1 !important;
}

.ai-hero-select :deep(input) {
  width: 0 !important;
  min-width: 0 !important;
  flex: 0 0 0px !important;
  padding: 0 !important;
  opacity: 0 !important;
}

.ai-hero-select :deep(.v-field__append-inner .v-icon) {
  color: #1565C0 !important;
  opacity: 0.85 !important;
}

.ai-model-selection {
  min-width: 0;
  max-width: 100%;
}

.ai-model-loaded-dot,
.ai-model-state-dot {
  display: inline-block;
  width: 8px;
  height: 8px;
  border-radius: 50%;
  background: #10B981;
  box-shadow: 0 0 0 2px rgba(16, 185, 129, 0.22);
}

.ai-model-state-dot.is-unloaded {
  background: rgba(148, 163, 184, 0.72);
  box-shadow: none;
}

.ai-refresh-models-btn {
  background-color: #42A5F5 !important;
  color: #ffffff !important;
  border: 1px solid rgba(255, 255, 255, 0.45) !important;
  box-shadow: 0 2px 6px rgba(13, 71, 161, 0.25);
}

.ai-spin-icon {
  animation: ai-spin-rot 0.85s linear infinite;
}

@keyframes ai-spin-rot {
  from { transform: rotate(0deg); }
  to { transform: rotate(360deg); }
}

@media (prefers-reduced-motion: reduce) {
  .ai-spin-icon {
    animation: none !important;
  }
}

.ai-hero-pill-btn {
  transition: transform 150ms cubic-bezier(0.23, 1, 0.32, 1), background-color 150ms ease;
}

.ai-hero-pill-btn:active {
  transform: scale(0.97);
}

.text-charge {
  color: #42A5F5 !important;
}

/* =========================================================
 * HISTORY DRAWER & CHAT BODY
 * ========================================================= */
.ai-history-sidebar {
  width: 270px;
  max-width: 85vw;
  background: rgba(var(--v-theme-on-surface), 0.02);
  border-inline-end: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  min-height: 0;
}

.ai-history-sidebar.is-overlay-mobile {
  position: absolute;
  inset-block: 0;
  inset-inline-start: 0;
  z-index: 20;
  background: rgb(var(--v-theme-surface));
  box-shadow: 6px 0 24px rgba(0, 0, 0, 0.24);
}

.ai-history-scroll {
  overflow-y: auto;
  min-height: 0;
  scrollbar-width: thin;
}

.ai-conv-item {
  border: 1px solid transparent;
  transition: background-color 150ms cubic-bezier(0.23, 1, 0.32, 1), border-color 150ms ease, transform 150ms cubic-bezier(0.23, 1, 0.32, 1);
}

@media (hover: hover) and (pointer: fine) {
  .ai-conv-item:hover {
    background: rgba(66, 165, 245, 0.08);
  }
}

.ai-conv-item:active {
  transform: scale(0.97);
}

.ai-conv-item.is-active {
  background: rgba(66, 165, 245, 0.14);
  border-color: rgba(66, 165, 245, 0.35);
}

.ai-conv-avatar {
  width: 30px;
  height: 30px;
  background: rgba(66, 165, 245, 0.14);
  color: #42A5F5;
}

.ai-scroll-stage {
  min-height: 0;
  position: relative;
  display: flex;
  flex-direction: column;
  overflow: hidden;
}

.ai-messages-scroll {
  overflow-y: auto;
  overflow-x: hidden;
  min-height: 0;
  scrollbar-width: thin;
}

.ai-scroll-bottom-btn {
  position: absolute;
  bottom: 14px;
  inset-inline-end: 18px;
  z-index: 15;
  transition: transform 160ms cubic-bezier(0.23, 1, 0.32, 1), opacity 160ms ease;
}

.ai-scroll-bottom-btn:active {
  transform: scale(0.97);
}

.ai-sync-strip {
  background: rgba(66, 165, 245, 0.05);
}

/* =========================================================
 * WELCOME GRID
 * ========================================================= */
.ai-welcome-badge {
  width: 58px;
  height: 58px;
  border-radius: 18px;
  background: linear-gradient(135deg, #0D47A1 0%, #1565C0 40%, #42A5F5 100%);
  box-shadow: 0 10px 24px rgba(21, 101, 192, 0.32);
}

.ai-quick-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
  gap: 10px;
}

@media (min-width: 520px) {
  .ai-quick-grid > .ai-quick-card:last-child:nth-child(odd) {
    grid-column: 1 / -1;
  }
}

.ai-quick-card {
  border-color: rgba(var(--v-border-color), var(--v-border-opacity)) !important;
  transition: border-color 160ms cubic-bezier(0.23, 1, 0.32, 1), transform 160ms cubic-bezier(0.23, 1, 0.32, 1);
}

@media (hover: hover) and (pointer: fine) {
  .ai-quick-card:hover {
    border-color: rgba(66, 165, 245, 0.55) !important;
    transform: translateY(-1px);
  }
}

.ai-quick-card:active {
  transform: scale(0.97);
}

.ai-quick-icon {
  width: 34px;
  height: 34px;
  background: rgba(66, 165, 245, 0.12);
}

/* =========================================================
 * MESSAGE BUBBLES & THINKING ACCORDION
 * ========================================================= */
.ai-user-bubble {
  background: linear-gradient(135deg, #0D47A1 0%, #1565C0 55%, #1E88E5 100%);
  color: #ffffff;
  box-shadow: 0 4px 14px rgba(13, 71, 161, 0.22);
}

.ai-user-text {
  line-height: 1.55;
  white-space: pre-wrap;
}

.ai-reply-quote {
  background: rgba(255, 255, 255, 0.16);
  border-inline-start: 3px solid rgba(255, 255, 255, 0.7);
}

.ai-reply-quote-assistant {
  background: rgba(66, 165, 245, 0.06);
  border-inline-start: 3px solid #42A5F5 !important;
}

.ai-assistant-avatar {
  width: 32px;
  height: 32px;
  background: linear-gradient(135deg, #0D47A1 0%, #1565C0 40%, #42A5F5 100%);
}

.ai-thinking-accordion {
  background: rgba(66, 165, 245, 0.05);
  border-color: rgba(66, 165, 245, 0.25) !important;
  overflow: hidden;
}

.ai-thinking-accordion.is-active-thinking {
  border-color: rgba(66, 165, 245, 0.6) !important;
  background: rgba(66, 165, 245, 0.08);
}

.ai-thinking-header {
  background: transparent;
  border: none;
  cursor: pointer;
  transition: background-color 140ms ease;
}

.ai-thinking-header:hover {
  background: rgba(66, 165, 245, 0.08);
}

.ai-thinking-content {
  max-height: 240px;
  overflow-y: auto;
  border-color: rgba(66, 165, 245, 0.2) !important;
}

.ai-thinking-pre {
  margin: 0;
  font-family: 'JetBrains Mono', 'Roboto Mono', monospace;
  white-space: pre-wrap;
  line-height: 1.5;
  opacity: 0.88;
}

.ai-answer-card {
  background: rgb(var(--v-theme-surface));
  border-color: rgba(var(--v-border-color), var(--v-border-opacity)) !important;
}

.ai-streaming-cursor {
  display: inline-block;
  width: 7px;
  height: 14px;
  background: #42A5F5;
  vertical-align: text-bottom;
  margin-inline-start: 3px;
  border-radius: 2px;
  animation: ai-blink 0.9s steps(2, start) infinite;
}

@keyframes ai-blink {
  to { opacity: 0; }
}

/* =========================================================
 * SANITIZED MARKDOWN PROSE
 * ========================================================= */
.ai-markdown-prose {
  line-height: 1.6;
}

.ai-markdown-prose :deep(.ai-md-p) {
  margin: 0 0 6px 0;
}
.ai-markdown-prose :deep(.ai-md-p:last-child) {
  margin-bottom: 0;
}
.ai-markdown-prose :deep(.ai-md-h) {
  margin: 8px 0 4px 0;
  font-weight: 700;
  line-height: 1.35;
}
.ai-markdown-prose :deep(.ai-md-list) {
  margin: 4px 0 8px 0;
  padding-inline-start: 20px;
}
.ai-markdown-prose :deep(.ai-md-quote) {
  border-inline-start: 3px solid #42A5F5;
  padding-inline-start: 10px;
  margin: 6px 0;
  opacity: 0.85;
}
.ai-markdown-prose :deep(.ai-md-inline-code) {
  font-family: 'JetBrains Mono', 'Roboto Mono', monospace;
  font-size: 0.85em;
  background: rgba(66, 165, 245, 0.12);
  padding: 1px 5px;
  border-radius: 5px;
}
.ai-markdown-prose :deep(.ai-md-pre) {
  font-family: 'JetBrains Mono', 'Roboto Mono', monospace;
  font-size: 12px;
  background: rgba(15, 23, 42, 0.06);
  padding: 10px;
  border-radius: 10px;
  overflow-x: auto;
  margin: 6px 0;
}
.v-theme--dark .ai-markdown-prose :deep(.ai-md-pre) {
  background: rgba(255, 255, 255, 0.06);
}
.ai-markdown-prose :deep(.ai-md-table-wrap) {
  overflow-x: auto;
  margin: 8px 0;
}
.ai-markdown-prose :deep(.ai-md-table) {
  width: 100%;
  border-collapse: collapse;
  font-size: 12.5px;
}
.ai-markdown-prose :deep(.ai-md-table th),
.ai-markdown-prose :deep(.ai-md-table td) {
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  padding: 5px 8px;
  text-align: start;
}
.ai-markdown-prose :deep(.ai-md-table th) {
  background: rgba(66, 165, 245, 0.08);
  font-weight: 700;
  white-space: nowrap;
  overflow-wrap: normal;
  word-break: normal;
}
.ai-markdown-prose :deep(.ai-md-table td) {
  overflow-wrap: break-word;
  word-break: normal;
}
.ai-markdown-prose :deep(.ai-md-table td.ai-md-num) {
  white-space: nowrap;
  font-variant-numeric: tabular-nums;
}
.ai-markdown-prose :deep(.ai-md-spacer) {
  height: 6px;
}

.ai-composer :deep(.v-field) {
  min-height: 40px;
}

.ai-composer :deep(textarea),
.ai-composer :deep(input) {
  color: rgb(var(--v-theme-on-surface)) !important;
}

.ai-composer :deep(textarea::placeholder) {
  color: rgba(var(--v-theme-on-surface), 0.55) !important;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.ai-excel-import-btn,
.ai-send-btn,
.ai-thinking-header {
  transition: transform 150ms cubic-bezier(0.23, 1, 0.32, 1), background-color 150ms ease;
}

.ai-excel-import-btn:active,
.ai-send-btn:active,
.ai-thinking-header:active {
  transform: scale(0.97);
}

.ai-excel-skel-table :deep(th),
.ai-excel-skel-table :deep(td) {
  padding: 8px 10px !important;
}

@media (prefers-reduced-motion: reduce) {
  .ai-fab-button,
  .ai-quick-card,
  .ai-conv-item,
  .ai-hero-pill-btn,
  .ai-scroll-bottom-btn,
  .ai-excel-import-btn,
  .ai-send-btn,
  .ai-thinking-header,
  .ai-fab-container.is-hidden-dialog {
    transition: none !important;
  }
  .ai-streaming-cursor {
    animation: none !important;
  }
}

/* =========================================================
 * SQL, CRUD, EXCEL, OVERLAYS
 * ========================================================= */
.ai-sql-box {
  background: rgba(var(--v-theme-on-surface), 0.02);
  border-color: rgba(var(--v-border-color), var(--v-border-opacity)) !important;
}

.ai-sql-pre {
  margin: 0;
  font-family: 'JetBrains Mono', 'Roboto Mono', monospace;
  white-space: pre-wrap;
  line-height: 1.45;
}

.ai-crud-card {
  border-color: rgba(66, 165, 245, 0.35) !important;
  background: rgba(66, 165, 245, 0.04);
}

.ai-crud-where-box {
  border-color: rgba(66, 165, 245, 0.24) !important;
  background: rgba(66, 165, 245, 0.06);
}

.ai-crud-meta-chip {
  height: auto !important;
  min-height: 20px;
  max-width: 100%;
  padding-block: 2px;
}

.ai-crud-meta-chip :deep(.v-chip__content) {
  white-space: normal;
  overflow-wrap: anywhere;
  line-height: 1.3;
}

.ai-temp-toggle-btn {
  transition: background-color 140ms ease, color 140ms ease, transform 140ms cubic-bezier(0.23, 1, 0.32, 1);
}

.ai-temp-banner {
  background: rgba(245, 158, 11, 0.11);
}

.ai-welcome-badge.is-temp {
  background: linear-gradient(135deg, #263238 0%, #37474F 50%, #1565C0 100%);
  box-shadow: 0 10px 24px rgba(38, 50, 56, 0.34);
}

.ai-msg-row {
  transition: background-color 140ms ease, outline-color 140ms ease;
}

.ai-msg-row.is-selected {
  background: rgba(66, 165, 245, 0.08);
  border-radius: 14px;
  outline: 1px solid rgba(66, 165, 245, 0.38);
  padding: 4px 6px;
  margin-inline: -6px;
}

.ai-select-checkbox {
  margin-inline-start: -4px;
}

.ai-user-actions {
  opacity: 0.85;
  transition: opacity 140ms ease;
}

.ai-msg-row:hover .ai-user-actions,
.ai-msg-row:focus-within .ai-user-actions {
  opacity: 1;
}

.ai-msg-del-btn:hover,
.ai-msg-del-btn:focus-visible {
  color: rgb(var(--v-theme-error)) !important;
}

.ai-bulk-bar {
  background: rgba(66, 165, 245, 0.08);
}

.ai-excel-banner {
  background: rgba(16, 185, 129, 0.07);
}

.ai-charts-block,
.ai-vue-blocks-wrap {
  width: 100%;
  min-width: 0;
}

.ai-charts-grid {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: 12px;
  width: 100%;
  min-width: 0;
}

.ai-chart-grid-item {
  min-width: 0;
}

@media (min-width: 780px) {
  .ai-charts-grid.is-multi {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
  .ai-chart-grid-item.is-full {
    grid-column: 1 / -1;
  }
}

.ai-window-frame.is-compact-window .ai-charts-grid {
  grid-template-columns: minmax(0, 1fr) !important;
}

.ai-reply-banner {
  background: rgba(66, 165, 245, 0.06);
}

.ai-excel-kpi-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(120px, 1fr));
  gap: 8px;
}

.ai-drop-overlay {
  position: absolute;
  inset: 0;
  z-index: 40;
  background: rgba(13, 71, 161, 0.18);
  backdrop-filter: blur(4px);
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 20px;
}

.ai-drop-box {
  background: rgb(var(--v-theme-surface));
  border: 2px dashed #42A5F5;
  max-width: 360px;
  width: 100%;
}

/* =========================================================
 * UTILITIES & /break-ui WRAPPING GUARDS
 * ========================================================= */
.ai-wrap-anywhere {
  overflow-wrap: anywhere;
  word-break: normal;
}

.ai-clamp-2 {
  display: -webkit-box;
  -webkit-line-clamp: 2;
  -webkit-box-orient: vertical;
  overflow: hidden;
  overflow-wrap: anywhere;
}

/* =========================================================
 * DEV-ONLY /break-ui SEGMENTED CONTROL
 * ========================================================= */
.ai-dev-breakui-bar {
  position: fixed;
  bottom: 10px;
  left: 50%;
  transform: translateX(-50%);
  z-index: 100010;
  display: flex;
  align-items: center;
  gap: 2px;
  padding: 3px;
  border-radius: 9999px;
  background: rgba(100, 116, 139, 0.9);
  backdrop-filter: blur(8px);
  box-shadow: 0 4px 16px rgba(0, 0, 0, 0.25);
  font-family: system-ui, -apple-system, sans-serif;
  max-width: calc(100vw - 16px);
  overflow-x: auto;
}

.ai-dev-seg-btn {
  border: none;
  background: transparent;
  color: #f8fafc;
  font-size: 11px;
  font-weight: 600;
  padding: 4px 9px;
  border-radius: 9999px;
  cursor: pointer;
  white-space: nowrap;
}

.ai-dev-seg-btn.is-active {
  background: #ffffff;
  color: #0f172a;
}

</style>

<style>
.ai-dialog-overlay,
.ai-summary-snackbar {
  z-index: 100005 !important;
}

.ai-model-toast-snackbar {
  z-index: 100008 !important;
}

.ai-model-select-menu {
  z-index: 100020 !important;
}

.ai-model-select-menu .v-list {
  min-width: 265px;
  background: rgb(var(--v-theme-surface)) !important;
  color: rgb(var(--v-theme-on-surface)) !important;
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  border-radius: 12px !important;
}

.ai-model-select-menu .ai-model-menu-item {
  min-height: 44px !important;
}

.v-overlay__content.ai-floating-overlay {
  position: fixed !important;
  inset: 0 !important;
  top: 0 !important;
  left: 0 !important;
  width: 100vw !important;
  height: 100dvh !important;
  max-width: none !important;
  max-height: none !important;
  margin: 0 !important;
  padding: 0 !important;
  pointer-events: none !important;
  background: transparent !important;
  box-shadow: none !important;
  overflow: visible !important;
}

/* Skeleton loader bone normalization inside teleported Vuetify v-dialog overlays */
.ai-dialog-card .app-skel-cell.v-skeleton-loader,
.ai-dialog-card .app-skel-transparent.v-skeleton-loader {
  background: transparent !important;
}

.ai-dialog-card .app-skel-cell .v-skeleton-loader__bone,
.ai-dialog-card .app-skel-cell .v-skeleton-loader__text,
.ai-dialog-card .app-skel-cell .v-skeleton-loader__heading,
.ai-dialog-card .app-skel-cell .v-skeleton-loader__chip,
.ai-dialog-card .app-skel-cell .v-skeleton-loader__button,
.ai-dialog-card .app-skel-cell .v-skeleton-loader__avatar,
.ai-dialog-card .app-skel-transparent .v-skeleton-loader__image {
  margin: 0 !important;
}

.ai-dialog-card .app-skel-cell .v-skeleton-loader__avatar {
  width: 100% !important;
  height: 100% !important;
  min-width: 100% !important;
  min-height: 100% !important;
}

.ai-dialog-card .app-skel-cell .v-skeleton-loader__text {
  height: 12px !important;
  border-radius: 6px !important;
}

.ai-dialog-card .app-skel-cell .v-skeleton-loader__heading {
  height: 18px !important;
  border-radius: 8px !important;
}
</style>
