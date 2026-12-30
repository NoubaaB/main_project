<template>
  <teleport to="body">
    <!-- ============================================================
         1. FLOATING CIRCULAR FUTURISTIC AI ROBOT TRIGGER BUTTON
         ============================================================ -->
    <div
      v-if="!store.isOpen"
      class="ai-fab-anchor"
      :class="{
        'v-theme--dark': main.is_dark,
        'v-theme--light': !main.is_dark,
        'ai-fab-anchor--dragging': isDraggingFab,
      }"
      :style="fabStyle"
      @pointerdown="onFabPointerDown"
    >
      <v-tooltip location="left">
        <template #activator="{ props: tipProps }">
          <v-badge
            :model-value="showFabBadge"
            :color="fabBadgeDisplay.color"
            class="ai-fab-badge"
            :class="{ 'ai-fab-badge--working': fabBadgeDisplay.working }"
            :aria-label="isFabWorking ? $t('thinking_in_progress') : undefined"
            transition="ai-fab-badge-pop"
            offset-x="4"
            offset-y="4"
          >
            <template #badge>
              <span
                v-if="fabBadgeDisplay.working"
                class="ai-fab-wave-dots"
                aria-hidden="true"
              >
                <span class="ai-fab-wave-dot" />
                <span class="ai-fab-wave-dot" />
                <span class="ai-fab-wave-dot" />
              </span>
              <span v-else>{{ fabBadgeDisplay.count }}</span>
            </template>

            <v-btn
              v-bind="tipProps"
              icon
              size="56"
              class="ai-fab-trigger elevation-8"
              :aria-label="fabAriaLabel"
              @mouseenter="fabHovered = true"
              @mouseleave="fabHovered = false"
              @click="onFabClick"
            >
              <v-icon size="27" color="white">
                {{ (fabHovered || isFabWorking) ? 'mdi-robot-excited-outline' : 'mdi-robot-outline' }}
              </v-icon>
            </v-btn>
          </v-badge>
        </template>
        <span>
          {{ $t('ai_open_assistant') }} (Alt+A)<template v-if="isFabWorking"> · {{ $t('thinking_in_progress') }}</template>
        </span>
      </v-tooltip>
    </div>

    <!-- ============================================================
         2. FUTURISTIC GLASS/SURFACE AI DIALOG WINDOW
         ============================================================ -->
    <transition name="ai-dialog-pop">
      <div
        v-if="store.isOpen"
        ref="shellRef"
        class="ai-shell-window"
        :class="{
          'v-theme--dark': main.is_dark,
          'v-theme--light': !main.is_dark,
          'ai-shell--dragging': isDragging,
          'ai-shell--resizing': isResizing,
          'ai-shell--expanded': store.isExpanded,
          'ai-shell--animating': !isDragging && !isResizing,
        }"
        :style="windowStyle"
        role="dialog"
        :aria-label="$t('ai_assistant')"
      >
        <!-- 8 Resize Handles (4 Corners + 4 Sides, disabled when Expanded/Mobile) -->
        <template v-if="!store.isExpanded && !isMobile">
          <div class="ai-resize-handle ai-resize-handle--n" @pointerdown.stop="startResize('n', $event)" />
          <div class="ai-resize-handle ai-resize-handle--s" @pointerdown.stop="startResize('s', $event)" />
          <div class="ai-resize-handle ai-resize-handle--e" @pointerdown.stop="startResize('e', $event)" />
          <div class="ai-resize-handle ai-resize-handle--w" @pointerdown.stop="startResize('w', $event)" />
          <div class="ai-resize-handle ai-resize-handle--nw" @pointerdown.stop="startResize('nw', $event)" />
          <div class="ai-resize-handle ai-resize-handle--ne" @pointerdown.stop="startResize('ne', $event)" />
          <div class="ai-resize-handle ai-resize-handle--sw" @pointerdown.stop="startResize('sw', $event)" />
          <div class="ai-resize-handle ai-resize-handle--se" @pointerdown.stop="startResize('se', $event)" />
        </template>

        <!-- Reusable Header Control Templates (Zero Duplication Across 3 Responsive Tiers) -->
        <DefineWorkspaceSwitcher v-slot="{ compact }">
          <div
            v-if="visibleWorkspaceTabs.length > 0"
            class="ai-header-segmented ai-header-no-drag"
            role="tablist"
            :aria-label="$t('ai_workspace_switcher')"
            @pointerdown.stop
          >
            <v-tooltip v-if="auth.canAccessAiChat" location="bottom" :disabled="!compact">
              <template #activator="{ props: chatTabTip }">
                <button
                  v-bind="chatTabTip"
                  type="button"
                  role="tab"
                  :tabindex="store.activeTab === 'chat' ? 0 : -1"
                  :aria-selected="store.activeTab === 'chat'"
                  :aria-label="$t('ai_chat_tab')"
                  class="ai-header-seg-btn"
                  :class="{
                    'ai-header-seg-btn--active': store.activeTab === 'chat',
                    'ai-header-seg-btn--compact': compact,
                  }"
                  @click.stop="switchTab('chat')"
                  @keydown="onWorkspaceTabKeydown($event, 'chat')"
                >
                  <v-icon size="15">mdi-chat-processing-outline</v-icon>
                  <span v-if="!compact" class="ai-header-seg-label">{{ $t('ai_chat_tab') }}</span>
                </button>
              </template>
              <span>{{ $t('ai_chat_tab') }}</span>
            </v-tooltip>

            <v-tooltip v-if="auth.canViewAiTriggers" location="bottom" :disabled="!compact">
              <template #activator="{ props: trigTabTip }">
                <button
                  v-bind="trigTabTip"
                  type="button"
                  role="tab"
                  :tabindex="store.activeTab === 'triggers' ? 0 : -1"
                  :aria-selected="store.activeTab === 'triggers'"
                  :aria-label="$t('ai_triggers_tab')"
                  class="ai-header-seg-btn"
                  :class="{
                    'ai-header-seg-btn--active': store.activeTab === 'triggers',
                    'ai-header-seg-btn--compact': compact,
                  }"
                  @click.stop="switchTab('triggers')"
                  @keydown="onWorkspaceTabKeydown($event, 'triggers')"
                >
                  <v-icon size="15">mdi-radar</v-icon>
                  <span v-if="!compact" class="ai-header-seg-label">{{ $t('ai_triggers_tab') }}</span>
                  <span
                    v-if="store.activeTriggerCount > 0"
                    class="ai-header-badge ai-header-badge--amber"
                  >
                    {{ formatHeaderBadge(store.activeTriggerCount) }}
                  </span>
                </button>
              </template>
              <span>{{ $t('ai_triggers_tab') }}</span>
            </v-tooltip>

            <v-tooltip v-if="auth.canViewAiProactive" location="bottom">
              <template #activator="{ props: alertTabTip }">
                <button
                  v-bind="alertTabTip"
                  type="button"
                  role="tab"
                  :tabindex="showProactiveCenter ? 0 : -1"
                  :aria-selected="showProactiveCenter"
                  :aria-label="$t('ai_proactive_tab')"
                  class="ai-header-seg-btn"
                  :class="{
                    'ai-header-seg-btn--active': showProactiveCenter,
                    'ai-header-seg-btn--compact': compact,
                  }"
                  @click.stop="switchTab('proactive')"
                  @keydown="onWorkspaceTabKeydown($event, 'proactive')"
                >
                  <v-icon size="15">mdi-shield-search</v-icon>
                  <span v-if="!compact" class="ai-header-seg-label">{{ $t('ai_alerts_tab') }}</span>
                  <span
                    v-if="store.proactiveUnreadCount > 0"
                    class="ai-header-badge"
                    :class="store.proactiveCriticalUnreadCount > 0 ? 'ai-header-badge--danger' : 'ai-header-badge--amber'"
                  >
                    {{ formatHeaderBadge(store.proactiveUnreadCount) }}
                  </span>
                </button>
              </template>
              <span>{{ $t('ai_proactive_tab') }}</span>
            </v-tooltip>

            <v-tooltip v-if="auth.canViewBusinessKnowledge" location="bottom" :disabled="!compact">
              <template #activator="{ props: knowledgeTabTip }">
                <button
                  v-bind="knowledgeTabTip"
                  type="button"
                  role="tab"
                  :tabindex="store.activeTab === 'knowledge' ? 0 : -1"
                  :aria-selected="store.activeTab === 'knowledge'"
                  :aria-label="$t('ai_bk_tab_label')"
                  class="ai-header-seg-btn"
                  :class="{
                    'ai-header-seg-btn--active': store.activeTab === 'knowledge',
                    'ai-header-seg-btn--compact': compact,
                  }"
                  @click.stop="switchTab('knowledge')"
                  @keydown="onWorkspaceTabKeydown($event, 'knowledge')"
                >
                  <v-icon size="15">mdi-book-education-outline</v-icon>
                  <span v-if="!compact" class="ai-header-seg-label">{{ $t('ai_bk_tab_label') }}</span>
                </button>
              </template>
              <span>{{ $t('ai_bk_tab_label') }}</span>
            </v-tooltip>
          </div>
        </DefineWorkspaceSwitcher>

        <DefineModelSelector>
          <!-- Model Selector (Permitted vs Locked) -->
          <v-select
            v-if="store.canSelectModel"
            :model-value="store.selectedModel"
            :items="store.models"
            item-value="id"
            item-title="display_label"
            density="compact"
            variant="solo"
            flat
            hide-details
            rounded="pill"
            class="ai-header-model-select ai-header-no-drag"
            :menu-props="modelSelectMenuProps"
            :disabled="store.switchingModel"
            :aria-label="$t('ai_models')"
            @pointerdown.stop
            @update:model-value="store.selectAndLoadModel($event)"
          >
            <template #prepend-item>
              <div class="ai-model-menu-header" @pointerdown.stop>
                <div class="d-flex align-center ga-2 min-w-0">
                  <v-icon size="15" color="#42A5F5" class="flex-shrink-0">mdi-chip</v-icon>
                  <span class="text-caption font-weight-bold text-truncate">
                    {{ $t('ai_models_list_title') }}
                  </span>
                  <v-chip
                    size="x-small"
                    color="#42A5F5"
                    variant="tonal"
                    class="font-weight-bold flex-shrink-0"
                  >
                    {{ store.models.length }}
                  </v-chip>
                </div>
                <v-tooltip location="top">
                  <template #activator="{ props: refreshTip }">
                    <v-btn
                      v-bind="refreshTip"
                      icon
                      size="26"
                      variant="text"
                      color="#42A5F5"
                      :loading="store.loadingModels"
                      :aria-label="$t('ai_refresh_models')"
                      @click.stop.prevent="store.fetchModels(true)"
                    >
                      <v-icon size="16">mdi-refresh</v-icon>
                    </v-btn>
                  </template>
                  <span>{{ $t('ai_refresh_models') }}</span>
                </v-tooltip>
              </div>
            </template>

            <template #selection="{ item }">
              <div class="ai-header-model-selection d-flex align-center ga-2 min-w-0">
                <span
                  class="ai-model-dot flex-shrink-0"
                  :class="item?.raw?.is_loaded ? 'ai-model-dot--loaded' : 'ai-model-dot--idle'"
                />
                <span class="ai-header-model-label">
                  {{ formatDisplayModelName(item?.raw?.display_label || item?.raw?.label || item?.raw?.name || store.selectedModel) }}
                </span>
              </div>
            </template>

            <template #item="{ props: itemProps, item }">
              <v-list-item v-bind="itemProps" title="">
                <template #prepend>
                  <span
                    class="ai-model-dot mr-2"
                    :class="item.raw.is_loaded ? 'ai-model-dot--loaded' : 'ai-model-dot--idle'"
                  />
                </template>
                <v-list-item-title class="text-body-2 font-weight-bold">
                  {{ formatDisplayModelName(item.raw.display_label || item.raw.label || item.raw.name || item.raw.id) }}
                </v-list-item-title>
                <v-list-item-subtitle class="text-caption d-flex align-center ga-1 flex-wrap mt-1">
                  <span v-if="item.raw.params_string">{{ item.raw.params_string }}</span>
                  <span v-if="item.raw.quantization">· {{ item.raw.quantization }}</span>
                  <span v-if="item.raw.max_context_length">
                    · {{ $t('ai_model_ctx', { ctx: formatCtx(item.raw.max_context_length) }) }}
                  </span>
                </v-list-item-subtitle>
                <template #append>
                  <div class="d-flex align-center ga-1">
                    <v-tooltip v-if="item.raw.supports_vision" location="top">
                      <template #activator="{ props: vTip }">
                        <v-chip
                          v-bind="vTip"
                          size="x-small"
                          color="deep-purple-lighten-1"
                          variant="tonal"
                          class="px-1"
                        >
                          <v-icon size="13">mdi-eye-outline</v-icon>
                        </v-chip>
                      </template>
                      <span>{{ $t('ai_model_cap_vision') }}</span>
                    </v-tooltip>
                    <v-tooltip v-if="item.raw.supports_tools" location="top">
                      <template #activator="{ props: tTip }">
                        <v-chip
                          v-bind="tTip"
                          size="x-small"
                          color="teal"
                          variant="tonal"
                          class="px-1"
                        >
                          <v-icon size="13">mdi-toolbox-outline</v-icon>
                        </v-chip>
                      </template>
                      <span>{{ $t('ai_model_cap_tools') }}</span>
                    </v-tooltip>
                    <v-tooltip v-if="modelSupportsReasoning(item.raw)" location="top">
                      <template #activator="{ props: rTip }">
                        <v-chip
                          v-bind="rTip"
                          size="x-small"
                          color="#42A5F5"
                          variant="tonal"
                          class="px-1"
                        >
                          <v-icon size="13">mdi-head-lightbulb-outline</v-icon>
                        </v-chip>
                      </template>
                      <span>{{ formatModelReasoningTooltip(item.raw) }}</span>
                    </v-tooltip>
                    <v-chip
                      size="x-small"
                      :color="item.raw.is_loaded ? 'success' : 'grey'"
                      variant="tonal"
                      class="font-weight-bold"
                    >
                      {{ item.raw.is_loaded ? $t('ai_model_loaded') : $t('ai_model_available') }}
                    </v-chip>
                    <v-chip
                      v-if="sanitizeModelTag(item.raw.tag, item.raw)"
                      size="x-small"
                      color="#42A5F5"
                      variant="tonal"
                      class="font-weight-bold"
                    >
                      {{ sanitizeModelTag(item.raw.tag, item.raw) }}
                    </v-chip>
                    <v-btn
                      v-if="item.raw.is_loaded && store.canSelectModel"
                      icon
                      size="24"
                      variant="text"
                      color="#42A5F5"
                      :loading="store.unloadingModel === item.raw.id"
                      :disabled="Boolean(store.unloadingModel) || store.switchingModel"
                      :title="$t('ai_unload_model')"
                      @click.stop.prevent="store.unloadModel(item.raw.id)"
                    >
                      <v-icon size="15">mdi-eject-outline</v-icon>
                    </v-btn>
                  </div>
                </template>
              </v-list-item>
            </template>
          </v-select>

          <!-- Locked Model Pill (no ai.select_model permission) -->
          <v-tooltip v-else location="bottom">
            <template #activator="{ props: lockTip }">
              <v-chip
                v-bind="lockTip"
                size="small"
                variant="flat"
                class="ai-header-locked-chip ai-header-no-drag px-3"
                @pointerdown.stop
              >
                <v-icon start size="14" class="flex-shrink-0">mdi-lock-outline</v-icon>
                <span class="text-caption font-weight-bold text-truncate">
                  {{ activeModelDisplayName || $t('ai_assistant') }}
                </span>
              </v-chip>
            </template>
            <span>{{ $t('ai_model_locked_hint') }}</span>
          </v-tooltip>
        </DefineModelSelector>

        <DefineThinkingControl>
          <!-- Disabled Thinking Pill when selected model does not support reasoning -->
          <v-tooltip v-if="!supportsThinking" location="bottom">
            <template #activator="{ props: disabledThinkTip }">
              <span
                v-bind="disabledThinkTip"
                class="d-inline-flex ai-header-no-drag flex-shrink-0"
                @pointerdown.stop
              >
                <v-btn
                  height="34"
                  variant="text"
                  rounded="pill"
                  disabled
                  class="ai-shell-header-btn text-none font-weight-bold px-3"
                  :aria-label="$t('ai_thinking_not_supported')"
                >
                  <v-icon start size="16">mdi-lightning-bolt</v-icon>
                  <span class="text-caption font-weight-bold">
                    {{ thinkingShortLabel(currentThinkingOption) }}
                  </span>
                </v-btn>
              </span>
            </template>
            <span>{{ $t('ai_thinking_not_supported') }}</span>
          </v-tooltip>

          <!-- Dynamic Per-Model Thinking Selector -->
          <v-menu v-else :z-index="2550" offset="6" :content-class="thinkingMenuClass">
            <template #activator="{ props: thinkMenu }">
              <v-btn
                v-bind="thinkMenu"
                height="34"
                variant="text"
                rounded="pill"
                class="ai-shell-header-btn ai-header-no-drag text-none font-weight-bold px-3 flex-shrink-0"
                :class="{ 'ai-shell-header-btn--thinking-on': isThinkingEnabled }"
                :title="`${$t('thinking_level')}: ${thinkingModeLabel(currentThinkingOption)}`"
                :aria-label="$t('thinking_level')"
                @pointerdown.stop
                @click.stop
              >
                <v-icon start size="16">
                  {{ thinkingModeIcon(currentThinkingOption) }}
                </v-icon>
                <span class="text-caption font-weight-bold">
                  {{ thinkingShortLabel(currentThinkingOption) }}
                </span>
              </v-btn>
            </template>
            <v-list density="compact" rounded="xl" class="pa-0" min-width="244" max-width="310">
              <div class="ai-thinking-menu-header">
                <div class="min-w-0">
                  <div class="d-flex align-center ga-2">
                    <v-icon size="15" color="#42A5F5" class="flex-shrink-0">
                      {{ thinkingModeIcon(currentThinkingOption) }}
                    </v-icon>
                    <span class="text-caption font-weight-bold text-truncate">
                      {{ $t('thinking_level') }}
                    </span>
                  </div>
                  <div
                    v-if="activeModelDisplayName"
                    class="text-caption text-medium-emphasis text-truncate"
                    style="font-size: 11px !important; line-height: 1.25;"
                  >
                    {{ $t('ai_thinking_for_model', { model: activeModelDisplayName }) }}
                  </div>
                </div>
                <v-chip
                  size="x-small"
                  color="#42A5F5"
                  variant="tonal"
                  class="font-weight-bold flex-shrink-0"
                >
                  {{ thinkingOptions.length }}
                </v-chip>
              </div>
              <div class="pa-2">
                <v-list-item
                  v-for="opt in thinkingOptions"
                  :key="opt.value"
                  rounded="lg"
                  :active="store.thinkingMode === opt.value"
                  color="#42A5F5"
                  @click="store.setThinkingMode(opt.value)"
                >
                  <template #prepend>
                    <v-icon size="16" :color="store.thinkingMode === opt.value ? '#42A5F5' : 'grey'">
                      {{ thinkingModeIcon(opt) }}
                    </v-icon>
                  </template>
                  <v-list-item-title class="text-caption font-weight-bold">
                    {{ thinkingModeLabel(opt) }}
                  </v-list-item-title>
                  <template v-if="store.thinkingMode === opt.value" #append>
                    <v-icon size="15" color="#42A5F5">mdi-check</v-icon>
                  </template>
                </v-list-item>
              </div>
            </v-list>
          </v-menu>
        </DefineThinkingControl>

        <DefineIncognitoBtn>
          <v-tooltip location="bottom">
            <template #activator="{ props: incogTip }">
              <v-btn
                v-bind="incogTip"
                icon
                size="34"
                variant="text"
                class="ai-header-no-drag flex-shrink-0"
                :class="store.incognito ? 'ai-shell-header-btn--incognito' : 'ai-shell-header-btn'"
                :aria-label="store.incognito ? $t('ai_exit_temporary_chat') : $t('ai_temporary_chat')"
                :aria-pressed="store.incognito"
                @pointerdown.stop
                @click.stop="store.toggleIncognito()"
              >
                <v-icon size="18">
                  {{ store.incognito ? 'mdi-incognito' : 'mdi-incognito-off' }}
                </v-icon>
              </v-btn>
            </template>
            <span>{{ store.incognito ? $t('ai_exit_temporary_chat') : $t('ai_temporary_chat') }}</span>
          </v-tooltip>
        </DefineIncognitoBtn>

        <DefineWindowControls v-slot="{ compact }">
          <div class="ai-header-window-controls ai-header-no-drag" @pointerdown.stop>
            <!-- Compact Overflow Menu (< 640px or Mobile) -->
            <v-menu
              v-if="compact && (auth.canAccessAiChat || showResetLayoutBtn)"
              v-model="compactMoreMenuOpen"
              :close-on-content-click="false"
              :z-index="2550"
              offset="6"
              location="bottom end"
              :content-class="moreMenuClass"
            >
              <template #activator="{ props: moreMenu }">
                <v-btn
                  v-bind="moreMenu"
                  icon
                  size="34"
                  variant="text"
                  class="ai-shell-header-btn ai-header-more-btn ai-header-no-drag flex-shrink-0"
                  :title="$t('ai_more_options')"
                  :aria-label="$t('ai_more_options')"
                  @pointerdown.stop
                  @click.stop
                >
                  <v-icon size="18">mdi-dots-vertical</v-icon>
                  <span v-if="hasActiveOverflowState" class="ai-header-more-dot" aria-hidden="true" />
                </v-btn>
              </template>

              <v-list density="compact" rounded="xl" class="pa-2" min-width="252">
                <template v-if="auth.canAccessAiChat">
                  <!-- Inline Per-Model Thinking Mode Selector -->
                  <div class="d-flex align-center justify-space-between ga-2 px-3 pt-1 pb-1">
                    <div class="min-w-0">
                      <div class="d-flex align-center ga-1 text-caption font-weight-bold">
                        <v-icon size="14" color="#42A5F5" class="flex-shrink-0">
                          {{ thinkingModeIcon(currentThinkingOption) }}
                        </v-icon>
                        <span class="text-truncate">{{ $t('thinking_level') }}</span>
                      </div>
                      <div
                        v-if="activeModelDisplayName"
                        class="text-caption text-medium-emphasis text-truncate"
                        style="font-size: 11px !important; line-height: 1.2;"
                      >
                        {{ $t('ai_thinking_for_model', { model: activeModelDisplayName }) }}
                      </div>
                    </div>
                    <v-chip
                      v-if="supportsThinking"
                      size="x-small"
                      color="#42A5F5"
                      variant="tonal"
                      class="font-weight-bold flex-shrink-0"
                    >
                      {{ thinkingOptions.length }}
                    </v-chip>
                  </div>

                  <div v-if="supportsThinking" class="ai-more-thinking-chips px-2 pb-2 pt-1">
                    <v-chip
                      v-for="opt in thinkingOptions"
                      :key="opt.value"
                      size="small"
                      :color="store.thinkingMode === opt.value ? '#1976D2' : undefined"
                      :variant="store.thinkingMode === opt.value ? 'flat' : 'tonal'"
                      class="ai-more-thinking-chip font-weight-bold"
                      :title="thinkingModeLabel(opt)"
                      @click="store.setThinkingMode(opt.value)"
                    >
                      <v-icon start size="13">
                        {{ thinkingModeIcon(opt) }}
                      </v-icon>
                      {{ thinkingShortLabel(opt) }}
                    </v-chip>
                  </div>
                  <div
                    v-else
                    class="px-3 pb-2 pt-1 d-flex align-center ga-2 text-caption text-medium-emphasis"
                  >
                    <v-icon size="15" class="flex-shrink-0">mdi-information-outline</v-icon>
                    <span>{{ $t('ai_thinking_not_supported') }}</span>
                  </div>

                  <v-divider class="my-1" />

                  <!-- Incognito Mode -->
                  <v-list-item
                    rounded="lg"
                    :active="store.incognito"
                    color="amber-darken-2"
                    @click="store.toggleIncognito(); compactMoreMenuOpen = false"
                  >
                    <template #prepend>
                      <v-icon size="18" :color="store.incognito ? 'amber-darken-2' : undefined">
                        {{ store.incognito ? 'mdi-incognito' : 'mdi-incognito-off' }}
                      </v-icon>
                    </template>
                    <v-list-item-title class="text-caption font-weight-bold">
                      {{ store.incognito ? $t('ai_exit_temporary_chat') : $t('ai_temporary_chat') }}
                    </v-list-item-title>
                    <template v-if="store.incognito" #append>
                      <v-chip size="x-small" color="amber-darken-2" variant="tonal" class="font-weight-bold">
                        {{ $t('ai_incognito_active') }}
                      </v-chip>
                    </template>
                  </v-list-item>

                  <!-- Refresh Models -->
                  <v-list-item
                    v-if="store.canSelectModel"
                    rounded="lg"
                    :disabled="store.loadingModels"
                    @click="store.fetchModels(true)"
                  >
                    <template #prepend>
                      <v-progress-circular
                        v-if="store.loadingModels"
                        indeterminate
                        size="16"
                        width="2"
                        color="#42A5F5"
                      />
                      <v-icon v-else size="18">mdi-refresh</v-icon>
                    </template>
                    <v-list-item-title class="text-caption font-weight-bold">
                      {{ $t('ai_refresh_models') }}
                    </v-list-item-title>
                  </v-list-item>

                  <!-- Multi-Select Messages (Contextual) -->
                  <v-list-item
                    v-if="canMultiSelectMessages"
                    rounded="lg"
                    :active="store.multiSelectMode"
                    color="#42A5F5"
                    @click="store.toggleMultiSelect(); compactMoreMenuOpen = false"
                  >
                    <template #prepend>
                      <v-icon size="18" :color="store.multiSelectMode ? '#42A5F5' : undefined">
                        mdi-checkbox-multiple-marked-outline
                      </v-icon>
                    </template>
                    <v-list-item-title class="text-caption font-weight-bold">
                      {{ store.multiSelectMode ? $t('ai_exit_selection') : $t('ai_select_messages') }}
                    </v-list-item-title>
                  </v-list-item>
                </template>

                <!-- Reset Window Layout (Desktop Narrow Floating) -->
                <v-list-item
                  v-if="showResetLayoutBtn"
                  rounded="lg"
                  @click="resetWindowLayout(); compactMoreMenuOpen = false"
                >
                  <template #prepend>
                    <v-icon size="18">mdi-fit-to-screen-outline</v-icon>
                  </template>
                  <v-list-item-title class="text-caption font-weight-bold">
                    {{ $t('ai_reset_window_layout') }}
                  </v-list-item-title>
                </v-list-item>
              </v-list>
            </v-menu>

            <!-- Desktop / Medium Multi-Select Toggle -->
            <v-tooltip v-if="!compact && canMultiSelectMessages" location="bottom">
              <template #activator="{ props: selTip }">
                <v-btn
                  v-bind="selTip"
                  icon
                  size="34"
                  variant="text"
                  class="ai-header-no-drag flex-shrink-0"
                  :class="store.multiSelectMode ? 'ai-shell-header-btn--active' : 'ai-shell-header-btn'"
                  :aria-label="store.multiSelectMode ? $t('ai_exit_selection') : $t('ai_select_messages')"
                  :aria-pressed="store.multiSelectMode"
                  @pointerdown.stop
                  @click.stop="store.toggleMultiSelect()"
                >
                  <v-icon size="18">mdi-checkbox-multiple-marked-outline</v-icon>
                </v-btn>
              </template>
              <span>{{ store.multiSelectMode ? $t('ai_exit_selection') : $t('ai_select_messages') }}</span>
            </v-tooltip>

            <!-- Desktop / Medium Reset Layout -->
            <v-tooltip v-if="!compact && showResetLayoutBtn" location="bottom">
              <template #activator="{ props: resetTip }">
                <v-btn
                  v-bind="resetTip"
                  icon
                  size="34"
                  variant="text"
                  class="ai-shell-header-btn ai-header-no-drag flex-shrink-0"
                  :aria-label="$t('ai_reset_window_layout')"
                  @pointerdown.stop
                  @click.stop="resetWindowLayout"
                >
                  <v-icon size="17">mdi-fit-to-screen-outline</v-icon>
                </v-btn>
              </template>
              <span>{{ $t('ai_reset_window_layout') }}</span>
            </v-tooltip>

            <!-- Expand / Restore (Non-Mobile) -->
            <v-tooltip v-if="!isMobile" location="bottom">
              <template #activator="{ props: expTip }">
                <v-btn
                  v-bind="expTip"
                  icon
                  size="34"
                  variant="text"
                  class="ai-shell-header-btn ai-header-no-drag flex-shrink-0"
                  :aria-label="store.isExpanded ? $t('exit_fullscreen') : $t('fullscreen_view')"
                  @pointerdown.stop
                  @click.stop="toggleExpand"
                >
                  <v-icon size="18">{{ store.isExpanded ? 'mdi-arrow-collapse-all' : 'mdi-arrow-expand-all' }}</v-icon>
                </v-btn>
              </template>
              <span>{{ store.isExpanded ? $t('exit_fullscreen') : $t('fullscreen_view') }}</span>
            </v-tooltip>

            <!-- Close Dialog -->
            <v-tooltip location="bottom">
              <template #activator="{ props: closeTip }">
                <v-btn
                  v-bind="closeTip"
                  icon
                  size="34"
                  variant="text"
                  class="ai-shell-header-btn ai-shell-header-btn--close ai-header-no-drag flex-shrink-0"
                  :aria-label="$t('ai_close_assistant')"
                  @pointerdown.stop
                  @click.stop="store.closeWidget()"
                >
                  <v-icon size="18">mdi-close</v-icon>
                </v-btn>
              </template>
              <span>{{ $t('close') }}</span>
            </v-tooltip>
          </div>
        </DefineWindowControls>

        <!-- ── HEADER & CONTROLS (Container-Width Responsive Drag Handle) ── -->
        <div
          class="ai-shell-header flex-shrink-0 w-100"
          :class="[
            `ai-shell-header--${headerTier}`,
            {
              'cursor-grab': !store.isExpanded && !isMobile,
              'cursor-grabbing': isDragging,
            },
          ]"
          @pointerdown="startWindowDrag"
          @dblclick="onHeaderDblClick"
        >
          <!-- Row 1: Top Chrome (Wide = full 1-row executive bar; Medium/Compact = Brand + Window Chrome) -->
          <div class="ai-header-top-row">
            <!-- Left: Sidebar Toggle + Brand Badge + Title + Live Status -->
            <div class="ai-header-brand-zone">
              <v-tooltip v-if="auth.canAccessAiChat && store.activeTab === 'chat' && !store.incognito" location="bottom">
                <template #activator="{ props: sideTip }">
                  <v-btn
                    v-bind="sideTip"
                    icon
                    size="34"
                    variant="text"
                    class="ai-shell-header-btn ai-header-no-drag flex-shrink-0"
                    :aria-label="store.sidebarOpen ? $t('collapse') : $t('conversations_history')"
                    @pointerdown.stop
                    @click.stop="handleToggleSidebar"
                  >
                    <v-icon size="18">{{ store.sidebarOpen ? 'mdi-dock-left' : 'mdi-menu' }}</v-icon>
                  </v-btn>
                </template>
                <span>{{ store.sidebarOpen ? $t('collapse') : $t('conversations_history') }}</span>
              </v-tooltip>

              <div class="ai-shell-brand-badge">
                <v-icon :size="isCompactHeader ? 18 : 20" color="white">
                  {{ store.streaming ? 'mdi-robot-excited-outline' : 'mdi-robot-outline' }}
                </v-icon>
              </div>

              <div class="ai-header-brand-text">
                <div class="d-flex align-center ga-2 min-w-0">
                  <span class="ai-header-title">
                    {{ $t('ai_assistant') }}
                  </span>
                  <span
                    class="ai-status-dot"
                    :class="store.lmOnline ? 'ai-status-dot--online' : 'ai-status-dot--offline'"
                    :title="store.lmOnline ? $t('online') : $t('offline')"
                  />
                  <span
                    v-if="store.incognito && isCompactHeader"
                    class="ai-header-status-pill ai-header-status-pill--incognito"
                  >
                    <v-icon size="11">mdi-incognito</v-icon>
                    <span>{{ $t('ai_incognito_active') }}</span>
                  </span>
                </div>

                <div
                  v-if="!isCompactHeader && store.incognito"
                  class="d-flex align-center mt-1"
                >
                  <span class="ai-header-status-pill ai-header-status-pill--incognito">
                    <v-icon size="11">mdi-incognito</v-icon>
                    <span>{{ $t('ai_temporary_chat') }}</span>
                  </span>
                </div>
                <div v-else-if="!isCompactHeader" class="ai-header-subtitle">
                  {{ $t('ai_ops_assistant') }}
                </div>
              </div>
            </div>

            <!-- Wide (>= 960px): Center Segmented Workspace Switcher + Right AI & Window Controls -->
            <template v-if="isWideHeader">
              <div class="ai-header-nav-zone">
                <ReuseWorkspaceSwitcher :compact="false" />
              </div>

              <div class="ai-header-controls-zone">
                <template v-if="auth.canAccessAiChat">
                  <ReuseModelSelector />
                  <ReuseThinkingControl />
                  <ReuseIncognitoBtn />
                  <div class="ai-header-sep" aria-hidden="true" />
                </template>
                <ReuseWindowControls :compact="false" />
              </div>
            </template>

            <!-- Medium (640–959px) & Compact (< 640px): Top-Right Pinned Window Chrome -->
            <ReuseWindowControls v-else :compact="isCompactHeader" />
          </div>

          <!-- Row 2 (Medium & Compact): Integrated Frosted Toolbar Strip -->
          <div v-if="!isWideHeader" class="ai-header-sub-row">
            <div class="ai-header-nav-zone">
              <ReuseWorkspaceSwitcher :compact="isCompactHeader" />
            </div>

            <div v-if="auth.canAccessAiChat" class="ai-header-controls-zone">
              <ReuseModelSelector />
              <template v-if="isMediumHeader">
                <ReuseThinkingControl />
                <ReuseIncognitoBtn />
              </template>
            </div>
          </div>
        </div>

        <!-- Model Loading / Unloading Skeleton Strip -->
        <div
          v-if="auth.canAccessAiChat && (store.switchingModel || store.unloadingModel)"
          class="ai-banner ai-banner--info"
        >
          <AiSkeletonLoaders
            variant="model-loading"
            :label="store.switchingModel ? formatDisplayModelName(store.loadingModelTarget) : formatDisplayModelName(store.models.find(m => m.id === store.unloadingModel)?.display_label || store.unloadingModel)"
          />
          <span class="text-caption font-weight-medium">
            {{ store.switchingModel ? $t('ai_loading_model_in_engine') : $t('ai_unloading_model') }}
          </span>
        </div>

        <!-- Offline AI Engine Banner -->
        <div
          v-if="auth.canAccessAiChat && !store.lmOnline"
          class="ai-banner ai-banner--warning"
          role="status"
        >
          <div class="d-flex align-center ga-2 min-w-0 flex-grow-1">
            <v-icon size="16" class="flex-shrink-0">mdi-lan-disconnect</v-icon>
            <span class="font-weight-medium">{{ $t('ai_engine_offline_banner') }}</span>
          </div>
          <v-btn
            type="button"
            size="x-small"
            variant="tonal"
            color="warning"
            rounded="pill"
            class="text-none font-weight-bold flex-shrink-0"
            :loading="store.loadingModels"
            prepend-icon="mdi-refresh"
            @click.stop="store.fetchModels(true)"
          >
            {{ $t('ai_retry_connection') }}
          </v-btn>
        </div>

        <!-- Model Load / Engine Error Banner -->
        <div
          v-if="store.modelFeedback.show && store.modelFeedback.color === 'error'"
          class="ai-banner ai-banner--error"
          role="alert"
        >
          <div class="d-flex align-center ga-2 min-w-0 flex-grow-1">
            <v-icon size="16" class="flex-shrink-0">mdi-alert-circle-outline</v-icon>
            <span class="font-weight-medium">{{ store.modelFeedback.message }}</span>
          </div>
          <v-btn
            type="button"
            icon
            size="24"
            variant="text"
            class="flex-shrink-0"
            :aria-label="$t('close')"
            @click="store.modelFeedback.show = false"
          >
            <v-icon size="15">mdi-close</v-icon>
          </v-btn>
        </div>

        <!-- Incognito Warning Banner -->
        <div
          v-if="auth.canAccessAiChat && store.incognito && store.activeTab === 'chat'"
          class="ai-banner ai-banner--incognito"
        >
          <div class="d-flex align-center ga-2 font-weight-semibold min-w-0 flex-grow-1">
            <v-icon size="16" class="flex-shrink-0">mdi-incognito</v-icon>
            <span>{{ $t('ai_temporary_chat_banner') }}</span>
          </div>
          <v-btn
            type="button"
            size="x-small"
            variant="tonal"
            color="amber-darken-3"
            rounded="pill"
            class="text-none font-weight-bold flex-shrink-0"
            @click="store.toggleIncognito()"
          >
            {{ $t('ai_exit_temporary_chat') }}
          </v-btn>
        </div>

        <!-- ── MAIN BODY SHELL ───────────────────────────────────── -->
        <div class="ai-shell-body d-flex flex-grow-1 min-h-0 overflow-hidden position-relative">
          <!-- Narrow/Mobile Sidebar Scrim -->
          <div
            v-if="store.sidebarOpen && isNarrowShell && auth.canAccessAiChat && store.activeTab === 'chat' && !store.incognito"
            class="ai-sidebar-scrim"
            @click="store.sidebarOpen = false"
          />
          <!-- Collapsible Previous Conversations Sidebar -->
          <transition name="ai-sidebar-slide">
            <aside
              v-if="store.sidebarOpen && auth.canAccessAiChat && store.activeTab === 'chat' && !store.incognito"
              class="ai-history-sidebar d-flex flex-column h-100 min-h-0 border-e flex-shrink-0"
              :class="{ 'ai-history-sidebar--overlay': isNarrowShell }"
            >
              <!-- Compact Overlay Top Bar (Narrow / Mobile Drawer Mode) -->
              <div
                v-if="isNarrowShell"
                class="ai-sidebar-overlay-bar d-flex align-center justify-space-between ga-2 px-3 py-2 border-b flex-shrink-0"
              >
                <div class="d-flex align-center ga-2 min-w-0">
                  <v-icon size="16" color="#42A5F5" class="flex-shrink-0">mdi-history</v-icon>
                  <span class="text-caption font-weight-bold text-truncate">
                    {{ $t('conversations_history') }}
                  </span>
                  <v-chip
                    v-if="store.conversations.length > 0"
                    size="x-small"
                    color="#42A5F5"
                    variant="tonal"
                    class="font-weight-bold flex-shrink-0"
                  >
                    {{ store.conversations.length }}
                  </v-chip>
                </div>
                <v-btn
                  type="button"
                  icon
                  size="28"
                  variant="text"
                  class="flex-shrink-0"
                  :title="$t('ai_close_sidebar')"
                  :aria-label="$t('ai_close_sidebar')"
                  @click="store.sidebarOpen = false"
                >
                  <v-icon size="17">mdi-close</v-icon>
                </v-btn>
              </div>

              <!-- Sidebar Primary Controls: New Chat + Clear All + Search -->
              <div class="pa-3 border-b d-flex flex-column ga-2 flex-shrink-0">
                <div class="d-flex align-center ga-2 min-w-0 w-100">
                  <v-btn
                    type="button"
                    height="36"
                    variant="flat"
                    color="#42A5F5"
                    rounded="lg"
                    class="ai-new-chat-btn text-white text-none font-weight-bold flex-grow-1 min-w-0"
                    prepend-icon="mdi-square-edit-outline"
                    :title="$t('new_conversation')"
                    @click="handleNewChat"
                  >
                    <span class="text-truncate">{{ $t('ai_new_chat_short') }}</span>
                  </v-btn>
                  <v-tooltip v-if="store.conversations.length > 0" location="bottom">
                    <template #activator="{ props: clearTip }">
                      <v-btn
                        v-bind="clearTip"
                        type="button"
                        icon
                        size="36"
                        variant="tonal"
                        color="red-lighten-1"
                        rounded="lg"
                        class="ai-composer-btn flex-shrink-0"
                        :aria-label="$t('clear_all_conversations')"
                        @click="clearAllDialog = true"
                      >
                        <v-icon size="17">mdi-delete-sweep-outline</v-icon>
                      </v-btn>
                    </template>
                    <span>{{ $t('clear_all_conversations') }}</span>
                  </v-tooltip>
                </div>

                <v-text-field
                  v-model="store.conversationSearch"
                  :placeholder="$t('search')"
                  density="compact"
                  variant="outlined"
                  rounded="lg"
                  color="#42A5F5"
                  hide-details
                  clearable
                  prepend-inner-icon="mdi-magnify"
                  class="ai-input-outlined"
                />
              </div>

              <!-- Chronologically Grouped Conversations List -->
              <div class="ai-history-scroll ai-scroll-pane flex-grow-1 min-h-0 overflow-y-auto px-2 py-2">
                <!-- History Skeleton Loader -->
                <AiSkeletonLoaders
                  v-if="store.loadingConversations && store.conversations.length === 0"
                  variant="history"
                  :count="6"
                />

                <!-- Empty History -->
                <div
                  v-else-if="store.filteredConversations.length === 0"
                  class="text-center px-4 py-8 d-flex flex-column align-center ga-2"
                >
                  <v-avatar size="40" color="#42A5F5" variant="tonal" rounded="lg">
                    <v-icon size="20" color="#42A5F5">mdi-chat-outline</v-icon>
                  </v-avatar>
                  <div class="text-caption font-weight-bold">{{ $t('no_conversations_found') }}</div>
                  <div
                    v-if="store.conversations.length === 0"
                    class="text-caption text-medium-emphasis"
                    style="font-size: 11px !important; line-height: 1.4;"
                  >
                    {{ $t('ai_empty_conversations_desc') }}
                  </div>
                </div>

                <!-- Grouped Conversations -->
                <div v-else class="d-flex flex-column ga-1">
                  <template v-for="group in groupedConversations" :key="group.key">
                    <div class="ai-conv-group-label d-flex align-center justify-space-between">
                      <span>{{ group.label }}</span>
                      <span class="ai-conv-group-count">{{ group.items.length }}</span>
                    </div>

                    <div
                      v-for="conv in group.items"
                      :key="conv.id"
                      role="button"
                      tabindex="0"
                      class="ai-conv-item d-flex align-center ga-2 px-3 py-2 cursor-pointer"
                      :class="{ 'ai-conv-item--active': Number(store.activeConversationId) === Number(conv.id) }"
                      @click="handleSelectConversation(conv.id)"
                      @keydown.enter.space.prevent="handleSelectConversation(conv.id)"
                    >
                      <div class="flex-grow-1 min-w-0">
                        <div class="text-caption font-weight-bold text-truncate ai-conv-title">
                          {{ conv.title || $t('new_conversation') }}
                        </div>
                        <div
                          v-if="conv.last_message_preview"
                          class="text-caption text-medium-emphasis text-truncate ai-conv-preview"
                        >
                          {{ conv.last_message_preview }}
                        </div>
                        <div class="d-flex align-center ga-1 text-caption text-medium-emphasis ai-conv-meta">
                          <span class="text-truncate">
                            {{ formatConversationTime(conv.last_message_at || conv.updated_at || conv.created_at, group.key) }}
                          </span>
                          <span v-if="conv.messages_count" class="ai-conv-msg-count flex-shrink-0">
                            · {{ conv.messages_count }}
                          </span>
                        </div>
                      </div>
                      <v-btn
                        type="button"
                        icon
                        size="26"
                        variant="text"
                        color="red-lighten-1"
                        class="ai-conv-del-btn flex-shrink-0"
                        :title="$t('delete_conversation')"
                        :aria-label="$t('delete_conversation')"
                        @click.stop="store.deleteConversation(conv.id)"
                      >
                        <v-icon size="15">mdi-delete-outline</v-icon>
                      </v-btn>
                    </div>
                  </template>
                </div>
              </div>

              <!-- Subtle Sidebar Footer Count -->
              <div
                v-if="store.conversations.length > 0"
                class="ai-sidebar-footer px-3 py-2 border-t text-caption text-medium-emphasis d-flex align-center justify-space-between flex-shrink-0"
              >
                <span class="text-truncate">
                  {{ $t('ai_conversations_count', { count: store.conversations.length }) }}
                </span>
              </div>
            </aside>
          </transition>

          <!-- TRIGGERS & WATCHERS TAB PANEL -->
          <div v-if="store.activeTab === 'triggers' && auth.canViewAiTriggers" class="flex-grow-1 min-w-0 min-h-0 h-100 overflow-hidden">
            <AiTriggersPanel
              @ask-ai="handleTriggerPrompt"
              @navigate="handleTriggerNavigate"
            />
          </div>

          <!-- PROACTIVE AGENT ALERT CENTER PANEL -->
          <div v-else-if="store.activeTab === 'proactive' && auth.canViewAiProactive" class="flex-grow-1 min-w-0 min-h-0 h-100 overflow-hidden">
            <AiProactivePanel
              @close="handleProactiveClose"
              @ask-ai="handleProactiveAskAi"
              @navigate="handleTriggerNavigate"
            />
          </div>

          <!-- BUSINESS KNOWLEDGE & RULES CENTER PANEL -->
          <div v-else-if="store.activeTab === 'knowledge' && auth.canViewBusinessKnowledge" class="flex-grow-1 min-w-0 min-h-0 h-100 overflow-hidden">
            <AiKnowledgeCenterPanel />
          </div>

          <!-- CHAT WORKSPACE PANEL -->
          <div
            v-else-if="store.activeTab === 'chat' && auth.canAccessAiChat"
            class="ai-chat-workspace flex-grow-1 d-flex flex-column min-w-0 min-h-0 h-100 overflow-hidden position-relative"
            @dragover.prevent="onDragOver"
            @dragleave.prevent="onDragLeave"
            @drop.prevent="onFileDrop"
          >
            <!-- Multimodal File Dropzone Overlay -->
            <div v-if="isDragOverFile" class="ai-dropzone-overlay d-flex flex-column align-center justify-center pa-4">
              <div class="ai-card-surface pa-6 text-center d-flex flex-column align-center ga-2" style="max-width: 360px;">
                <v-avatar size="52" color="#42A5F5" variant="tonal" rounded="xl" class="mb-1">
                  <v-icon size="28" color="#42A5F5">mdi-cloud-upload-outline</v-icon>
                </v-avatar>
                <div class="text-subtitle-2 font-weight-bold" style="color: #42A5F5;">
                  {{ $t('ai_dropzone_multimodal_hint') }}
                </div>
                <div class="text-caption text-medium-emphasis">
                  {{ $t('ai_attach_files_hint') }}
                </div>
              </div>
            </div>

            <!-- Multi-Select Action Toolbar -->
            <div
              v-if="store.multiSelectMode"
              class="ai-banner ai-banner--selection"
            >
              <div class="d-flex align-center ga-2 flex-wrap">
                <v-btn
                  type="button"
                  size="x-small"
                  variant="tonal"
                  color="#42A5F5"
                  rounded="pill"
                  class="text-none font-weight-bold"
                  @click="store.selectAllMessages()"
                >
                  {{ store.selectedCount === store.currentMessages.length ? $t('deselect_all') : $t('select_all') }}
                </v-btn>
                <v-chip size="x-small" color="#42A5F5" variant="flat" class="text-white font-weight-bold">
                  {{ $t('ai_selected_count', { count: store.selectedCount }) }}
                </v-chip>
              </div>
              <div class="d-flex align-center ga-2 flex-wrap">
                <v-btn
                  type="button"
                  size="x-small"
                  variant="flat"
                  color="red-lighten-1"
                  rounded="pill"
                  class="text-white text-none font-weight-bold"
                  :disabled="store.selectedCount === 0"
                  :loading="store.bulkDeleting"
                  prepend-icon="mdi-delete-outline"
                  @click="store.bulkDeleteSelectedMessages()"
                >
                  {{ $t('ai_delete_selected_count', { count: store.selectedCount }) }}
                </v-btn>
                <v-btn
                  type="button"
                  size="x-small"
                  variant="text"
                  rounded="pill"
                  class="text-none font-weight-semibold"
                  @click="store.toggleMultiSelect()"
                >
                  {{ $t('exit') }}
                </v-btn>
              </div>
            </div>

            <!-- Messages Stage (Keeps Scroll-to-Bottom Pill Anchored Cleanly Above Composer) -->
            <div class="ai-messages-stage flex-grow-1 min-h-0 position-relative d-flex flex-column overflow-hidden">
              <!-- Messages Scroll Viewport -->
              <div
                ref="messagesScrollRef"
                class="ai-messages-scroll ai-scroll-pane flex-grow-1 min-h-0 overflow-y-auto px-3 px-sm-5 py-4 pb-8 position-relative"
                @scroll="onMessagesScroll"
                @wheel.passive="onMessagesWheel"
                @touchstart.passive="onMessagesTouchStart"
                @touchmove.passive="onMessagesTouchMove"
                @touchend.passive="onMessagesTouchEnd"
                @pointerdown.passive="onMessagesPointerDown"
                @keydown="onMessagesKeyDown"
              >
                <!-- Loading Conversation Messages Skeleton (Zero-CLS Structural Mirror) -->
                <div v-if="store.loadingMessages" class="ai-messages-inner d-flex flex-column ga-4 py-2">
                  <div class="d-flex justify-end">
                    <div class="ai-card-surface--subtle pa-3" style="width: 56%; max-width: 380px;">
                      <div class="skel-bone mb-2" style="width: 88%; height: 12px;"></div>
                      <div class="skel-bone" style="width: 54%; height: 12px;"></div>
                    </div>
                  </div>
                  <div class="ai-card-surface pa-4 min-w-0">
                    <!-- Compact inline topbar matching AiChatMessage.vue .ai-msg-topbar -->
                    <div class="d-flex align-center justify-space-between ga-2 pb-3 mb-3 border-b">
                      <div class="d-flex align-center flex-wrap ga-2 min-w-0">
                        <div class="skel-bone flex-shrink-0" style="width: 26px; height: 26px; border-radius: 9px;"></div>
                        <div class="skel-bone" style="width: 84px; height: 12px;"></div>
                        <div class="skel-bone" style="width: 64px; height: 11px;"></div>
                        <div class="skel-bone skel-pill" style="width: 74px; height: 20px;"></div>
                      </div>
                      <div class="d-flex align-center ga-1 flex-shrink-0">
                        <div class="skel-bone" style="width: 26px; height: 26px; border-radius: 8px;"></div>
                        <div class="skel-bone" style="width: 26px; height: 26px; border-radius: 8px;"></div>
                      </div>
                    </div>
                    <AiSkeletonLoaders variant="cot" class="mb-4" />
                    <AiSkeletonLoaders variant="answer" />
                  </div>
                </div>

                <!-- Empty / Welcome Screen -->
                <div
                  v-else-if="store.currentMessages.length === 0"
                  class="d-flex flex-column align-center justify-center text-center py-6 px-2"
                  style="min-height: 100%;"
                >
                  <div class="ai-welcome-orb mb-4 d-flex align-center justify-center">
                    <v-icon size="34" color="white">
                      {{ store.incognito ? 'mdi-incognito' : 'mdi-robot-excited-outline' }}
                    </v-icon>
                  </div>
                  <div class="text-h6 font-weight-bold mb-2 ai-welcome-heading">
                    {{ store.incognito ? $t('ai_temporary_chat_welcome') : $t('ai_welcome_title') }}
                  </div>
                  <div class="text-body-2 text-medium-emphasis mb-6 ai-welcome-sub">
                    {{ $t('ai_welcome_subtitle') }}
                  </div>

                  <!-- Container-Responsive Quick Prompt Grid (2 cols >= 520px, 1 col < 520px) -->
                  <div class="ai-quick-prompt-grid">
                    <div
                      v-for="qp in quickPrompts"
                      :key="qp.key"
                      role="button"
                      tabindex="0"
                      class="ai-quick-prompt-card pa-4 text-start d-flex flex-column justify-space-between"
                      @click="sendQuickPrompt(qp.prompt)"
                      @keydown.enter.space.prevent="sendQuickPrompt(qp.prompt)"
                    >
                      <div class="d-flex align-center justify-space-between ga-2 mb-2 min-w-0">
                        <div class="d-flex align-center ga-2 min-w-0">
                          <v-avatar size="30" rounded="lg" :color="qp.color" variant="tonal" class="flex-shrink-0">
                            <v-icon size="17" :color="qp.color">{{ qp.icon }}</v-icon>
                          </v-avatar>
                          <span class="text-caption font-weight-bold ai-quick-prompt-title">{{ qp.title }}</span>
                        </div>
                        <v-icon size="15" color="#42A5F5" class="ai-quick-prompt-arrow flex-shrink-0">
                          mdi-arrow-top-right
                        </v-icon>
                      </div>
                      <div class="text-caption text-medium-emphasis ai-quick-prompt-desc">{{ qp.desc }}</div>
                    </div>
                  </div>
                </div>

                <!-- Messages Feed -->
                <div
                  v-else
                  ref="messagesInnerRef"
                  class="ai-messages-inner"
                  :class="{ 'ai-messages-inner--expanded': expandedMessageKey !== null }"
                >
                  <AiChatMessage
                    v-for="msg in store.currentMessages"
                    :key="msg.localId || msg.id"
                    :message="msg"
                    :all-messages="store.currentMessages"
                    :user-name="auth.user?.name || ''"
                    :can-view-thinking="store.canViewThinking"
                    :can-view-sql="store.canViewSql"
                    :show-model-chip="store.canSelectModel"
                    :multi-select-mode="store.multiSelectMode"
                    :is-selected="store.selectedMessageIds.includes(msg.id || msg.localId)"
                    :compact="isCompactShell"
                    :box-expanded="expandedMessageKey !== null && expandedMessageKey === (msg.id || msg.localId)"
                    @feedback="(m, val) => store.submitFeedback(m, val)"
                    @reply="handleReply"
                    @delete="store.deleteMessage($event)"
                    @toggle-select="store.toggleMessageSelection($event)"
                    @toggle-box-expand="toggleMessageBoxExpand(msg)"
                    @cancel-action="store.cancelAction($event)"
                    @review-mutation-proposal="handleReviewMutationProposal"
                    @confirm-charge-reminder="(p) => store.confirmChargeReminderProposal(p?.message, p?.proposal_uuid)"
                    @cancel-charge-reminder="(p) => store.cancelChargeReminderProposal(p?.message, p?.proposal_uuid)"
                    @open-image-extraction="handleOpenImageExtraction"
                    @extract-from-attachments="handleExtractFromAttachments"
                    @open-triggers="auth.canViewAiTriggers && switchTab('triggers')"
                    @navigate="handleDynamicNavigate"
                    @prompt="sendQuickPrompt"
                    @preview-attachment="(att) => openAttachmentPreview(att, false)"
                  />
                  <div
                    ref="messagesBottomAnchorRef"
                    class="ai-messages-bottom-anchor"
                    aria-hidden="true"
                  />
                </div>
              </div>

              <!-- Scroll-to-Bottom Pill (Always Positioned Cleanly Above Composer) -->
              <transition name="ai-pill-pop">
                <v-btn
                  v-if="showScrollToBottom"
                  type="button"
                  size="small"
                  color="#42A5F5"
                  variant="flat"
                  rounded="pill"
                  class="ai-scroll-bottom-btn text-white text-none font-weight-bold px-3"
                  prepend-icon="mdi-arrow-down"
                  @click="scrollToBottom({ smooth: true, force: true })"
                >
                  {{ $t('ai_scroll_to_bottom') }}
                </v-btn>
              </transition>
            </div>

            <!-- ── UNIFIED FLOATING COMPOSER DOCK ────────────────── -->
            <div class="ai-composer-footer flex-shrink-0">
              <div class="ai-composer-inner">
                <!-- Excel Parsing Skeleton -->
                <AiSkeletonLoaders
                  v-if="excelImporter.parsing.value"
                  variant="excel"
                  :progress="excelImporter.parseProgress.value"
                  :label="$t('ai_parsing_excel')"
                />

                <!-- Excel Error -->
                <v-alert
                  v-else-if="excelImporter.error.value"
                  type="error"
                  variant="tonal"
                  density="compact"
                  rounded="lg"
                  closable
                  class="mb-2 text-caption"
                  @click:close="excelImporter.error.value = null"
                >
                  {{ excelImporter.error.value }}
                </v-alert>

                <!-- Attached Excel Workbook Badge Strip -->
                <div
                  v-else-if="excelImporter.hasWorkbook.value"
                  class="ai-excel-chip-bar rounded-xl px-3 py-2 mb-2 d-flex align-center justify-space-between flex-wrap ga-2 border"
                >
                  <div class="d-flex align-center ga-2 min-w-0">
                    <v-avatar size="28" rounded="lg" color="success" variant="tonal" class="flex-shrink-0">
                      <v-icon size="16" color="success">mdi-microsoft-excel</v-icon>
                    </v-avatar>
                    <div class="min-w-0">
                      <div class="text-caption font-weight-bold text-truncate">
                        {{ excelImporter.workbook.value.fileName }}
                      </div>
                      <div class="text-caption text-medium-emphasis" style="font-size: 11px !important;">
                        {{ excelImporter.workbook.value.fileSizeFormatted }}
                        · {{ $t('rows_found', { count: excelImporter.workbook.value.totalRows }) }}
                      </div>
                    </div>
                    <v-chip size="x-small" color="#42A5F5" variant="tonal" class="font-weight-bold flex-shrink-0">
                      {{ excelImporter.workbook.value.activeSheet }}
                      <span v-if="excelImporter.workbook.value.sheetCount > 1" class="ml-1">
                        (+{{ excelImporter.workbook.value.sheetCount - 1 }})
                      </span>
                    </v-chip>
                  </div>

                  <div class="d-flex align-center ga-1 flex-shrink-0">
                    <v-btn
                      type="button"
                      size="x-small"
                      variant="tonal"
                      color="#42A5F5"
                      rounded="pill"
                      class="text-none font-weight-bold"
                      prepend-icon="mdi-eye-outline"
                      @click="excelPreviewOpen = true"
                    >
                      {{ $t('inspect_excel_stats') }}
                    </v-btn>
                    <v-btn
                      type="button"
                      icon
                      size="24"
                      variant="text"
                      color="red-lighten-1"
                      :title="$t('excel_remove_file')"
                      :aria-label="$t('excel_remove_file')"
                      @click="excelImporter.clearWorkbook()"
                    >
                      <v-icon size="15">mdi-close</v-icon>
                    </v-btn>
                  </div>
                </div>

                <!-- Multimodal Attachment Upload Error -->
                <v-alert
                  v-if="store.attachmentError"
                  type="error"
                  variant="tonal"
                  density="compact"
                  rounded="lg"
                  closable
                  class="mb-2 text-caption"
                  @click:close="store.attachmentError = ''"
                >
                  {{ store.attachmentError }}
                </v-alert>

                <!-- Vision Model Requirement Warning -->
                <v-alert
                  v-if="store.hasPendingImageAttachment && !store.currentModelSupportsVision"
                  type="warning"
                  variant="tonal"
                  density="compact"
                  rounded="lg"
                  icon="mdi-eye-off-outline"
                  class="mb-2 text-caption"
                >
                  <div class="d-flex align-center justify-space-between flex-wrap ga-2">
                    <span>{{ $t('ai_vision_model_required_warning') }}</span>
                    <v-btn
                      v-if="store.canSelectModel && store.visionCapableModels.length > 0"
                      type="button"
                      size="x-small"
                      variant="flat"
                      color="#42A5F5"
                      rounded="pill"
                      prepend-icon="mdi-eye-outline"
                      class="text-white text-none font-weight-bold"
                      :loading="store.switchingModel"
                      @click="store.selectAndLoadModel(store.visionCapableModels[0].id)"
                    >
                      {{ $t('ai_switch_to_vision_model', { model: formatDisplayModelName(store.visionCapableModels[0].display_label || store.visionCapableModels[0].label || store.visionCapableModels[0].id) }) }}
                    </v-btn>
                  </div>
                </v-alert>

                <!-- Pending Multimodal Attachments Tray -->
                <div
                  v-if="store.pendingAttachments.length > 0 || store.uploadingAttachments"
                  class="ai-attachment-tray ai-scroll-pane mb-2"
                >
                  <template v-for="att in store.pendingAttachments" :key="att.uuid">
                    <!-- Pending Image Chip Card -->
                    <div
                      v-if="att.kind === 'image'"
                      class="ai-pending-att-card ai-pending-att-card--img rounded-xl border pa-1 pr-2 d-inline-flex align-center ga-2 flex-shrink-0"
                    >
                      <div
                        class="ai-pending-thumb rounded-lg overflow-hidden cursor-pointer d-flex align-center justify-center flex-shrink-0"
                        @click="openAttachmentPreview(att, true)"
                      >
                        <img
                          v-if="store.attachmentBlobCache[att.uuid]"
                          :src="store.attachmentBlobCache[att.uuid]"
                          :alt="att.original_name"
                          class="ai-pending-thumb-img"
                        />
                        <v-progress-circular v-else indeterminate size="16" width="2" color="#42A5F5" />
                      </div>
                      <div class="min-w-0 cursor-pointer" @click="openAttachmentPreview(att, true)">
                        <div class="text-caption font-weight-bold text-truncate" style="max-width: 136px;">
                          {{ att.original_name }}
                        </div>
                        <div class="text-caption text-medium-emphasis" style="font-size: 10.5px !important;">
                          {{ formatAttachmentBadge(att) }}
                        </div>
                      </div>
                      <v-btn
                        type="button"
                        icon
                        size="22"
                        variant="text"
                        color="red-lighten-1"
                        :title="$t('ai_attachment_remove')"
                        :aria-label="$t('ai_attachment_remove')"
                        @click.stop="store.removePendingAttachment(att.uuid, true)"
                      >
                        <v-icon size="14">mdi-close</v-icon>
                      </v-btn>
                    </div>

                    <!-- Pending Spreadsheet / PDF / Document Chip -->
                    <v-chip
                      v-else
                      size="small"
                      color="#42A5F5"
                      variant="tonal"
                      rounded="lg"
                      closable
                      class="font-weight-bold ai-pending-att-chip flex-shrink-0"
                      @click="openAttachmentPreview(att, true)"
                      @click:close.stop="store.removePendingAttachment(att.uuid, true)"
                    >
                      <v-icon start size="16">{{ attachmentKindIcon(att.kind) }}</v-icon>
                      <span class="text-truncate" style="max-width: 160px;">{{ att.original_name }}</span>
                      <span v-if="formatAttachmentBadge(att)" class="ml-1 text-caption opacity-80">
                        ({{ formatAttachmentBadge(att) }})
                      </span>
                    </v-chip>
                  </template>

                  <v-chip
                    v-if="store.uploadingAttachments"
                    size="small"
                    color="#42A5F5"
                    variant="tonal"
                    rounded="lg"
                    class="font-weight-medium flex-shrink-0"
                  >
                    <v-progress-circular indeterminate size="13" width="2" color="#42A5F5" class="mr-2" />
                    {{ $t('ai_attachment_uploading') }}
                  </v-chip>

                  <v-btn
                    v-if="store.hasPendingImageAttachment && !store.uploadingAttachments && !store.streaming"
                    type="button"
                    size="small"
                    variant="flat"
                    color="#42A5F5"
                    rounded="pill"
                    prepend-icon="mdi-file-document-edit-outline"
                    class="text-white text-none font-weight-bold flex-shrink-0 px-3"
                    :loading="store.imageExtractionAnalyzing"
                    @click="handleExtractFromPendingImages"
                  >
                    {{ $t('ai_img_extract_quick_btn') }}
                  </v-btn>
                </div>

                <!-- Reply Quote Target Banner -->
                <div
                  v-if="store.replyToMessage"
                  class="ai-reply-strip mb-2"
                >
                  <div class="d-flex align-center ga-2 min-w-0">
                    <v-icon size="15" color="#42A5F5" class="flex-shrink-0">mdi-reply</v-icon>
                    <span class="text-caption font-weight-bold flex-shrink-0" style="color: #42A5F5;">
                      {{ $t('replying_to') }}:
                    </span>
                    <span class="text-caption text-truncate text-medium-emphasis">
                      {{ store.replyToMessage.content }}
                    </span>
                  </div>
                  <v-btn
                    type="button"
                    icon
                    size="24"
                    variant="text"
                    class="flex-shrink-0"
                    :aria-label="$t('close')"
                    @click="store.clearReplyTarget()"
                  >
                    <v-icon size="15">mdi-close</v-icon>
                  </v-btn>
                </div>

                <!-- Hidden Multimodal File Input -->
                <input
                  ref="fileInputRef"
                  type="file"
                  multiple
                  accept=".png,.jpg,.jpeg,.webp,.gif,.xlsx,.xls,.csv,.ods,.pdf,.txt,.md,.json,.xml"
                  class="d-none"
                  @change="onFileSelected"
                />

                <!-- Unified Floating Composer Dock -->
                <div
                  class="ai-composer-dock"
                  :class="{
                    'ai-composer-dock--voice-active': voice.isActive.value,
                    'ai-composer-dock--voice-recording': voice.status.value === 'recording',
                  }"
                >
                  <!-- Private LAN Voice Recording Deck / Error Banner / Post-Dictation Editable Review Strip -->
                  <AiVoiceRecordingPanel
                    :status="voice.status.value"
                    :language="voice.language.value"
                    :supported-languages="voice.supportedLanguages.value"
                    :elapsed-ms="voice.elapsedMs.value"
                    :max-duration-ms="voice.maxDurationMs.value"
                    :remaining-seconds="voice.remainingSeconds.value"
                    :is-near-cap="voice.isNearCap.value"
                    :audio-level="voice.audioLevel.value"
                    :analyser-node="voice.analyserNode.value"
                    :error-code="voice.errorCode.value"
                    :error-message="voice.errorMessage.value"
                    :last-result="voice.lastResult.value"
                    :show-review-strip="showVoiceReviewStrip"
                    :can-undo="preDictationDraft !== null"
                    :is-dark="main.is_dark"
                    :compact="isCompactShell"
                    :menu-theme-class="menuThemeClass"
                    @pause="voice.pauseRecording()"
                    @resume="voice.resumeRecording()"
                    @finish="voice.stopAndTranscribe()"
                    @cancel="voice.cancelRecording()"
                    @retry="handleRetryVoiceRecording"
                    @dismiss-error="voice.dismissError()"
                    @select-language="voice.setLanguage($event)"
                    @dictate-more="handleDictateMore"
                    @undo-dictation="handleUndoVoiceDictation"
                    @dismiss-review="showVoiceReviewStrip = false"
                  />

                  <v-textarea
                    ref="composerInputRef"
                    v-model="draftInput"
                    dir="auto"
                    :placeholder="$t('ai_input_placeholder')"
                    variant="plain"
                    density="compact"
                    auto-grow
                    rows="1"
                    max-rows="5"
                    hide-details
                    class="ai-composer-textarea"
                    @keydown="onComposerKeydown"
                    @paste="onComposerPaste"
                  />

                  <div class="ai-composer-dock-bar">
                    <div class="d-flex align-center ga-2 min-w-0">
                      <v-tooltip location="top">
                        <template #activator="{ props: clipTip }">
                          <v-badge
                            :model-value="store.pendingAttachments.length > 0"
                            :content="store.pendingAttachments.length"
                            color="#42A5F5"
                            overlap
                          >
                            <v-btn
                              v-bind="clipTip"
                              type="button"
                              icon
                              size="34"
                              variant="tonal"
                              color="#42A5F5"
                              rounded="lg"
                              class="ai-composer-btn flex-shrink-0"
                              :aria-label="$t('ai_attach_files')"
                              :loading="store.uploadingAttachments || excelImporter.parsing.value"
                              @click="triggerFilePicker"
                            >
                              <v-icon size="18">mdi-paperclip</v-icon>
                            </v-btn>
                          </v-badge>
                        </template>
                        <span>{{ $t('ai_attach_files_tooltip') }}</span>
                      </v-tooltip>

                      <span class="ai-composer-hint text-truncate">
                        {{ $t('ai_composer_hint') }}
                      </span>
                    </div>

                    <div class="d-flex align-center ga-2 flex-shrink-0">
                      <AiVoiceInputButton
                        v-if="showVoiceButton"
                        :status="voice.status.value"
                        :disabled="store.streaming || store.uploadingAttachments"
                        :unavailable="isVoiceUnavailable"
                        :tooltip-text="voiceButtonTooltip"
                        :aria-label="voiceButtonAriaLabel"
                        @click="handleToggleVoiceRecording"
                      />

                      <v-btn
                        v-if="store.streaming"
                        type="button"
                        height="34"
                        variant="flat"
                        color="red-lighten-1"
                        rounded="pill"
                        class="ai-composer-btn text-white text-none font-weight-bold px-3 flex-shrink-0"
                        prepend-icon="mdi-stop"
                        :title="$t('stop_generation')"
                        :aria-label="$t('stop_generation')"
                        @click="store.stopStreaming()"
                      >
                        {{ $t('stop_generation') }}
                      </v-btn>

                      <v-btn
                        v-else
                        type="button"
                        icon
                        size="36"
                        variant="flat"
                        color="#42A5F5"
                        rounded="lg"
                        class="ai-composer-btn flex-shrink-0"
                        :disabled="!canSend"
                        :title="$t('send')"
                        :aria-label="$t('send')"
                        @click="handleSend()"
                      >
                        <v-icon size="19" color="white">mdi-send</v-icon>
                      </v-btn>
                    </div>
                  </div>
                </div>
              </div>
            </div>
          </div>
        </div>
      </div>
    </transition>

    <!-- Multi-Sheet Excel Preview Dialog -->
    <AiExcelPreviewDialog
      v-model="excelPreviewOpen"
      :workbook="excelImporter.workbook.value"
      :loading="excelImporter.parsing.value"
      @use-prompt="handleExcelPreviewPrompt"
      @remove-file="excelImporter.clearWorkbook()"
    />

    <!-- Multimodal Attachment Preview Dialog -->
    <AiAttachmentPreviewDialog
      v-model="attachmentPreviewOpen"
      :attachment="previewAttachmentItem"
      :removable="previewAttachmentRemovable"
      @use-prompt="(p) => { attachmentPreviewOpen = false; handleSend(p, false); }"
      @remove="(uuid) => { attachmentPreviewOpen = false; store.removePendingAttachment(uuid, true); }"
      @extract-to-form="handleExtractFromAttachmentPreview"
    />

    <!-- Interactive AI Image Analysis & Form Extraction Dialog -->
    <AiImageExtractionFormDialog
      :model-value="Boolean(store.activeImageExtractionDraft)"
      :draft="store.activeImageExtractionDraft"
      :ai-message-id="store.activeImageExtractionMessageId"
      :modules-meta="store.imageExtractionModules"
      :options="activeImageExtractionOptions"
      :loading-options="store.imageExtractionOptionsLoading"
      :analyzing="store.imageExtractionAnalyzing"
      :saving="store.imageExtractionSaving"
      :error-message="store.imageExtractionError"
      :field-errors="store.imageExtractionFieldErrors"
      @update:model-value="handleImageExtractionDialogToggle"
      @switch-module="handleImageExtractionSwitchModule"
      @reanalyze="handleImageExtractionReanalyze"
      @save="handleImageExtractionSave"
      @navigate="handleImageExtractionNavigate"
    />

    <!-- Stage 4B Mutation Preview, Confirmation & Execution Dialog -->
    <AiMutationPreviewDialog
      :model-value="Boolean(store.activeMutationProposal)"
      :proposal="store.activeMutationProposal"
      :mutation-enabled="Boolean(store.mutationStatus?.enabled)"
      :execution-allowed="canExecuteMutationProposal"
      :loading="store.mutationActionLoading"
      :executing="store.mutationExecuting"
      :execution-result="store.lastMutationExecutionResult"
      :error-message="store.mutationActionError"
      @update:model-value="handleMutationDialogToggle"
      @confirm="handleConfirmMutationProposal"
      @execute="handleExecuteMutationProposal"
      @cancel="handleCancelMutationProposal"
      @refresh="handleRefreshMutationProposal"
      @navigate="handleMutationNavigate"
    />

    <!-- Clear All Conversations Confirmation Dialog -->
    <v-dialog v-model="clearAllDialog" max-width="410" :z-index="2600">
      <v-card :class="['ai-dialog-surface', menuThemeClass]" rounded="xl" elevation="0">
        <div class="ai-dialog-header px-5 py-4 d-flex align-center ga-3">
          <v-avatar size="34" color="red-lighten-1" variant="tonal" rounded="lg" class="flex-shrink-0">
            <v-icon size="19" color="red-lighten-1">mdi-delete-sweep-outline</v-icon>
          </v-avatar>
          <span class="text-subtitle-2 font-weight-bold text-truncate">{{ $t('clear_all_conversations') }}</span>
        </div>
        <div class="ai-dialog-body px-5 py-4 text-body-2 text-medium-emphasis">
          {{ $t('confirm_clear_all') }}
        </div>
        <div class="ai-dialog-footer px-5 py-3 d-flex justify-end ga-2">
          <v-btn
            type="button"
            variant="tonal"
            rounded="lg"
            size="small"
            class="text-none font-weight-semibold"
            @click="clearAllDialog = false"
          >
            {{ $t('cancel') }}
          </v-btn>
          <v-btn
            type="button"
            variant="flat"
            color="red-lighten-1"
            rounded="lg"
            size="small"
            class="text-white text-none font-weight-bold"
            @click="confirmClearAll"
          >
            {{ $t('delete') }}
          </v-btn>
        </div>
      </v-card>
    </v-dialog>

    <!-- Model Refresh / Load Toast -->
    <v-snackbar
      v-model="store.modelFeedback.show"
      :timeout="store.modelFeedback.color === 'error' ? 6500 : 3200"
      location="top center"
      :color="store.modelFeedback.color"
      rounded="pill"
      :z-index="2900"
    >
      <span class="font-weight-medium">{{ store.modelFeedback.message }}</span>
    </v-snackbar>

    <!-- Rule 5 Summary Snackbar with Dynamic Module Hex Countdown Progress Bar (matches AddCharge/index.vue) -->
    <v-snackbar
      v-model="store.summarySnackbar.show"
      :timeout="8000"
      location="top right"
      color="surface"
      rounded="lg"
      elevation="12"
      :min-width="isMobile ? 280 : 360"
      max-width="min(420px, calc(100vw - 24px))"
      :z-index="2700"
      @update:model-value="val => { if (!val) store.closeSummarySnackbar(); }"
    >
      <v-progress-linear
        :model-value="store.summarySnackbar.progress"
        :color="store.summarySnackbar.progressColor || '#42A5F5'"
        height="3"
        class="mb-2"
        rounded
      />
      <div class="d-flex align-center mb-2 ga-2">
        <v-icon :color="store.summarySnackbar.color">{{ store.summarySnackbar.icon }}</v-icon>
        <span class="text-subtitle-1 font-weight-bold">{{ store.summarySnackbar.title }}</span>
        <v-chip
          v-if="store.summarySnackbar.realtime"
          size="x-small"
          :color="store.summarySnackbar.progressColor || '#42A5F5'"
          variant="tonal"
          class="ml-auto font-weight-bold"
        >
          <v-icon start size="11">mdi-broadcast</v-icon>
          WS
        </v-chip>
      </div>
      <v-divider class="mb-2" />
      <div class="d-flex flex-column ga-1 text-body-2">
        <div v-if="store.summarySnackbar.subtitle" class="text-medium-emphasis">
          {{ store.summarySnackbar.subtitle }}
        </div>
        <div v-if="store.summarySnackbar.actor" class="text-caption">
          <v-icon size="14" :color="store.summarySnackbar.progressColor || '#42A5F5'" class="mr-1">mdi-account-outline</v-icon>
          <span class="text-medium-emphasis">{{ $t('ai_snackbar_updated_by', { user: store.summarySnackbar.actor }) }}</span>
        </div>
        <div
          v-for="(det, dIdx) in store.summarySnackbar.details"
          :key="'sb-det-' + dIdx"
          class="text-caption"
        >
          <v-icon v-if="det.icon" size="14" :color="store.summarySnackbar.progressColor || '#42A5F5'" class="mr-1">{{ det.icon }}</v-icon>
          <span class="text-medium-emphasis">{{ det.label }}:</span>
          <strong class="ml-1">{{ det.value }}</strong>
        </div>
      </div>
      <template #actions>
        <v-btn
          v-if="auth.canViewAiProactive && store.summarySnackbar.actionType === 'open_proactive_alert' && (!store.isOpen || store.activeTab !== 'proactive')"
          variant="tonal"
          size="small"
          color="#42A5F5"
          rounded="pill"
          class="text-none font-weight-bold me-1"
          prepend-icon="mdi-shield-search"
          @click="handleViewSnackbarAlert"
        >
          {{ $t('ai.proactive.changeIntelligence.viewDetails') }}
        </v-btn>
        <v-btn variant="text" size="small" icon="mdi-close" @click="store.closeSummarySnackbar()" />
      </template>
    </v-snackbar>
  </teleport>
</template>

<script setup>
import { ref, computed, watch, nextTick, onMounted, onBeforeUnmount, defineComponent } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useI18n } from 'vue-i18n';
import mitt from '@/plugins/mitt';
import { useAuth } from '@/stores/Auth';
import { useMain } from '@/stores/Main';
import { useAiChat } from '@/stores/aiChat';
import { useAiBusinessKnowledge } from '@/stores/aiBusinessKnowledge';
import { useWebPush } from '@/stores/WebPush';
import { useAiExcelImporter, isSupportedSpreadsheetFile } from '@/composables/useAiExcelImporter';
import {
  useAiVoiceRecording,
  mergeTranscriptAtCursor,
  formatDurationMmSs,
} from '@/composables/useAiVoiceRecording';
import { useAiChatAutoScroll } from '@/composables/useAiChatAutoScroll';
import AiSkeletonLoaders from './AiSkeletonLoaders.vue';
import AiChatMessage from './AiChatMessage.vue';
import AiTriggersPanel from './AiTriggersPanel.vue';
import AiProactivePanel from './AiProactivePanel.vue';
import AiKnowledgeCenterPanel from './knowledge/AiKnowledgeCenterPanel.vue';
import AiExcelPreviewDialog from './AiExcelPreviewDialog.vue';
import AiAttachmentPreviewDialog from './AiAttachmentPreviewDialog.vue';
import AiMutationPreviewDialog from './AiMutationPreviewDialog.vue';
import AiImageExtractionFormDialog from './AiImageExtractionFormDialog.vue';
import AiVoiceInputButton from './AiVoiceInputButton.vue';
import AiVoiceRecordingPanel from './AiVoiceRecordingPanel.vue';

const route = useRoute();
const router = useRouter();
const { t, te, locale } = useI18n();
const auth = useAuth();
const main = useMain();
const store = useAiChat();
const bkStore = useAiBusinessKnowledge();
const webPush = useWebPush();
const excelImporter = useAiExcelImporter();

const shellRef = ref(null);
const messagesScrollRef = ref(null);
const messagesInnerRef = ref(null);
const messagesBottomAnchorRef = ref(null);
const fileInputRef = ref(null);
const composerInputRef = ref(null);

const draftInput = ref('');
const showVoiceReviewStrip = ref(false);
const preDictationDraft = ref(null);
const savedComposerSelection = ref({ start: null, end: null });
const isBrowserOnline = ref(typeof navigator !== 'undefined' ? navigator.onLine !== false : true);
const fabHovered = ref(false);
const excelPreviewOpen = ref(false);
const previewAttachmentItem = ref(null);
const attachmentPreviewOpen = ref(false);
const previewAttachmentRemovable = ref(false);
const clearAllDialog = ref(false);
const isDragOverFile = ref(false);
const expandedMessageKey = ref(null);
const compactMoreMenuOpen = ref(false);

const {
  autoFollowEnabled,
  showScrollToBottom,
  pendingSubmitScroll,
  onScroll: onMessagesScroll,
  onWheel: onMessagesWheel,
  onTouchStart: onMessagesTouchStart,
  onTouchMove: onMessagesTouchMove,
  onTouchEnd: onMessagesTouchEnd,
  onPointerDown: onMessagesPointerDown,
  onKeyDown: onMessagesKeyDown,
  scrollToBottom,
  requestSmoothScrollToLatest,
  requestConversationOpenScroll,
  flushPendingSubmitScroll,
  resetScrollState,
  followOnContentChange,
  attachContentObserver,
  detachContentObserver,
  cleanup: cleanupAutoScroll,
} = useAiChatAutoScroll({
  getScrollEl: () => messagesScrollRef.value,
  getContentEl: () => messagesInnerRef.value,
  isContentReady: () => (
    Boolean(store.isOpen)
    && store.activeTab === 'chat'
    && !store.loadingMessages
    && Boolean(messagesInnerRef.value)
    && store.currentMessages.length > 0
  ),
  threshold: 120,
});

function createReusableTemplate() {
  let renderFn = null;
  const Define = defineComponent({
    setup(_, { slots }) {
      return () => {
        renderFn = slots.default || null;
        return null;
      };
    },
  });
  const Reuse = defineComponent({
    inheritAttrs: false,
    setup(_, { attrs, slots }) {
      return () => (renderFn ? renderFn({ ...attrs, $slots: slots }) : null);
    },
  });
  return [Define, Reuse];
}

const [DefineWorkspaceSwitcher, ReuseWorkspaceSwitcher] = createReusableTemplate();
const [DefineModelSelector, ReuseModelSelector] = createReusableTemplate();
const [DefineThinkingControl, ReuseThinkingControl] = createReusableTemplate();
const [DefineIncognitoBtn, ReuseIncognitoBtn] = createReusableTemplate();
const [DefineWindowControls, ReuseWindowControls] = createReusableTemplate();

let boxExpandResizeTimer = null;
let layoutResizeTimer = null;

/* ── Viewport & Drawer Width Calculation ─────────────── */
const viewportWidth = ref(typeof window !== 'undefined' ? window.innerWidth : 1280);
const viewportHeight = ref(typeof window !== 'undefined' ? window.innerHeight : 800);

const isMobile = computed(() => viewportWidth.value < 768);
const drawerWidth = computed(() => {
  if (isMobile.value) return 0;
  return main.sidebar_mini ? 70 : 272;
});

function clampRect(rect) {
  const safeRect = rect && typeof rect === 'object' ? rect : {};
  const vw = viewportWidth.value;
  const vh = viewportHeight.value;
  const minW = Math.min(420, vw - 16);
  const minH = Math.min(420, vh - 16);
  const maxW = Math.max(minW, vw - 16);
  const maxH = Math.max(minH, vh - 16);

  const rawW = Number(safeRect.width);
  const rawH = Number(safeRect.height);
  const w = Math.max(minW, Math.min(maxW, Number.isFinite(rawW) && rawW > 0 ? rawW : 980));
  const h = Math.max(minH, Math.min(maxH, Number.isFinite(rawH) && rawH > 0 ? rawH : 680));

  const rawX = safeRect.x === null || safeRect.x === undefined || safeRect.x === '' ? NaN : Number(safeRect.x);
  const rawY = safeRect.y === null || safeRect.y === undefined || safeRect.y === '' ? NaN : Number(safeRect.y);

  let x = Number.isFinite(rawX) ? rawX : Math.max(8, vw - w - 24);
  let y = Number.isFinite(rawY) ? rawY : Math.max(8, vh - h - 24);

  x = Math.max(8, Math.min(vw - w - 8, x));
  y = Math.max(8, Math.min(vh - h - 8, y));

  return { x: Math.round(x), y: Math.round(y), width: Math.round(w), height: Math.round(h) };
}

const currentRect = computed(() => clampRect(store.windowRect));
const effectiveShellWidth = computed(() => {
  if (store.isExpanded) return Math.max(0, viewportWidth.value - drawerWidth.value);
  if (isMobile.value) return Math.max(0, viewportWidth.value - 16);
  return currentRect.value.width;
});

/* ── Container-Width ResizeObserver (Drives 3-Tier Header Layout) ── */
const observedShellWidth = ref(0);
let shellResizeObserver = null;

function detachShellObserver() {
  if (shellResizeObserver) {
    shellResizeObserver.disconnect();
    shellResizeObserver = null;
  }
}

watch(
  [shellRef, () => store.isOpen],
  ([el, open]) => {
    detachShellObserver();
    if (!open || !el) {
      observedShellWidth.value = 0;
      return;
    }
    const initialW = Math.round(el.clientWidth || 0);
    if (initialW > 0) {
      observedShellWidth.value = initialW;
    }
    if (typeof ResizeObserver !== 'undefined') {
      shellResizeObserver = new ResizeObserver((entries) => {
        const entry = entries[0];
        if (!entry) return;
        const nextW = Math.round(entry.target?.clientWidth || entry.contentRect?.width || 0);
        if (nextW > 0 && nextW !== observedShellWidth.value) {
          observedShellWidth.value = nextW;
        }
      });
      shellResizeObserver.observe(el);
    }
  },
  { immediate: true, flush: 'post' }
);

const headerWidth = computed(() => (
  observedShellWidth.value > 0 ? observedShellWidth.value : effectiveShellWidth.value
));

const headerTier = computed(() => {
  if (isMobile.value || headerWidth.value < 640) return 'compact';
  if (headerWidth.value < 960) return 'medium';
  return 'wide';
});

const isWideHeader = computed(() => headerTier.value === 'wide');
const isMediumHeader = computed(() => headerTier.value === 'medium');
const isCompactHeader = computed(() => headerTier.value === 'compact');

watch(isCompactHeader, (compact) => {
  if (!compact && compactMoreMenuOpen.value) {
    compactMoreMenuOpen.value = false;
  }
});

const isNarrowShell = computed(() => headerWidth.value < 760);
const isCompactShell = computed(() => headerWidth.value < 640);

const menuThemeClass = computed(() => (main.is_dark ? 'v-theme--dark' : 'v-theme--light'));
const modelSelectMenuProps = computed(() => ({
  contentClass: `ai-model-select-menu ${menuThemeClass.value}`,
  zIndex: 2550,
  maxHeight: 380,
}));
const thinkingMenuClass = computed(() => `ai-thinking-menu ${menuThemeClass.value}`);
const moreMenuClass = computed(() => `ai-header-more-menu ${menuThemeClass.value}`);

/* ── Draggable Positioning & 8-Direction Resizing ──────── */
const isDragging = ref(false);
const isResizing = ref(false);
const isDraggingFab = ref(false);
let dragStart = null;
let resizeState = null;

function releasePointerCaptureSafe(captureEl, pointerId) {
  if (!captureEl || pointerId === undefined || pointerId === null) return;
  try {
    if (captureEl.hasPointerCapture?.(pointerId)) {
      captureEl.releasePointerCapture(pointerId);
    }
  } catch {
    // ignore pointer capture cleanup failures
  }
}

const windowStyle = computed(() => {
  if (store.isExpanded) {
    const leftPx = drawerWidth.value;
    return {
      left: `${leftPx}px`,
      top: '0px',
      right: '0px',
      bottom: '0px',
      width: 'auto',
      height: 'auto',
    };
  }
  if (isMobile.value) {
    return {
      left: '8px',
      top: '8px',
      right: '8px',
      bottom: '8px',
      width: 'auto',
      height: 'auto',
    };
  }
  const r = currentRect.value;
  return {
    left: `${r.x}px`,
    top: `${r.y}px`,
    right: 'auto',
    bottom: 'auto',
    width: `${r.width}px`,
    height: `${r.height}px`,
  };
});

const HEADER_INTERACTIVE_SELECTOR = [
  'button',
  'a',
  'input',
  'textarea',
  '.v-select',
  '.v-field',
  '.v-chip',
  '.v-menu',
  '[role="button"]',
  '[role="tab"]',
  '[role="tablist"]',
  '[role="combobox"]',
  '[role="listbox"]',
  '.ai-header-no-drag',
].join(', ');

function onHeaderDblClick(e) {
  if (isMobile.value) return;
  if (e.target?.closest?.(HEADER_INTERACTIVE_SELECTOR)) return;
  toggleExpand();
}

function startWindowDrag(e) {
  if (store.isExpanded || isMobile.value) return;
  if (e.pointerType === 'mouse' && e.button !== 0) return;
  if (e.target?.closest?.(HEADER_INTERACTIVE_SELECTOR)) {
    return;
  }
  e.preventDefault();
  const r = currentRect.value;
  isDragging.value = true;
  dragStart = {
    pointerId: e.pointerId,
    captureEl: e.currentTarget,
    pointerX: e.clientX,
    pointerY: e.clientY,
    startX: r.x,
    startY: r.y,
    width: r.width,
    height: r.height,
  };
  try {
    e.currentTarget?.setPointerCapture?.(e.pointerId);
  } catch {
    // fallback safely to window listeners
  }
  window.addEventListener('pointermove', onWindowDragMove);
  window.addEventListener('pointerup', stopWindowDrag);
  window.addEventListener('pointercancel', stopWindowDrag);
  window.addEventListener('blur', stopWindowDrag);
}

function onWindowDragMove(e) {
  if (!isDragging.value || !dragStart) return;
  const dx = e.clientX - dragStart.pointerX;
  const dy = e.clientY - dragStart.pointerY;
  store.windowRect = clampRect({
    x: dragStart.startX + dx,
    y: dragStart.startY + dy,
    width: dragStart.width,
    height: dragStart.height,
  });
}

function stopWindowDrag() {
  if (!isDragging.value) return;
  const active = dragStart;
  isDragging.value = false;
  dragStart = null;
  releasePointerCaptureSafe(active?.captureEl, active?.pointerId);
  store.saveWindowRect(currentRect.value);
  window.removeEventListener('pointermove', onWindowDragMove);
  window.removeEventListener('pointerup', stopWindowDrag);
  window.removeEventListener('pointercancel', stopWindowDrag);
  window.removeEventListener('blur', stopWindowDrag);
}

function startResize(dir, e) {
  if (store.isExpanded || isMobile.value) return;
  if (e.pointerType === 'mouse' && e.button !== 0) return;
  e.preventDefault();
  const r = currentRect.value;
  isResizing.value = true;
  resizeState = {
    dir,
    pointerId: e.pointerId,
    captureEl: e.currentTarget,
    pointerX: e.clientX,
    pointerY: e.clientY,
    startRect: { ...r },
  };
  try {
    e.currentTarget?.setPointerCapture?.(e.pointerId);
  } catch {
    // fallback safely to window listeners
  }
  window.addEventListener('pointermove', onResizeMove);
  window.addEventListener('pointerup', stopResize);
  window.addEventListener('pointercancel', stopResize);
  window.addEventListener('blur', stopResize);
}

function onResizeMove(e) {
  if (!isResizing.value || !resizeState) return;
  const { dir, pointerX, pointerY, startRect } = resizeState;
  const dx = e.clientX - pointerX;
  const dy = e.clientY - pointerY;
  const vw = viewportWidth.value;
  const vh = viewportHeight.value;
  const minW = Math.min(420, vw - 16);
  const minH = Math.min(420, vh - 16);

  let { x, y, width, height } = startRect;

  if (dir.includes('e')) {
    width = Math.max(minW, Math.min(vw - x - 8, startRect.width + dx));
  }
  if (dir.includes('s')) {
    height = Math.max(minH, Math.min(vh - y - 8, startRect.height + dy));
  }
  if (dir.includes('w')) {
    const rightEdge = startRect.x + startRect.width;
    const nextX = Math.max(8, Math.min(rightEdge - minW, startRect.x + dx));
    x = nextX;
    width = rightEdge - nextX;
  }
  if (dir.includes('n')) {
    const bottomEdge = startRect.y + startRect.height;
    const nextY = Math.max(8, Math.min(bottomEdge - minH, startRect.y + dy));
    y = nextY;
    height = bottomEdge - nextY;
  }

  store.windowRect = {
    x: Math.round(x),
    y: Math.round(y),
    width: Math.round(width),
    height: Math.round(height),
  };
}

function stopResize() {
  if (!isResizing.value) return;
  const active = resizeState;
  isResizing.value = false;
  resizeState = null;
  releasePointerCaptureSafe(active?.captureEl, active?.pointerId);
  store.saveWindowRect(currentRect.value);
  window.removeEventListener('pointermove', onResizeMove);
  window.removeEventListener('pointerup', stopResize);
  window.removeEventListener('pointercancel', stopResize);
  window.removeEventListener('blur', stopResize);
  dispatchChartReflow(180);
}

function dispatchChartReflow(delay = 240) {
  if (layoutResizeTimer) clearTimeout(layoutResizeTimer);
  layoutResizeTimer = setTimeout(() => {
    layoutResizeTimer = null;
    window.dispatchEvent(new Event('resize'));
  }, delay);
}

function toggleExpand() {
  store.isExpanded = !store.isExpanded;
  nextTick(() => onMessagesScroll());
  dispatchChartReflow(240);
}

function handleToggleSidebar() {
  store.toggleSidebar();
  dispatchChartReflow(240);
}

function resetWindowLayout() {
  store.isExpanded = false;
  store.saveWindowRect({
    x: null,
    y: null,
    width: Math.min(980, viewportWidth.value - 48),
    height: Math.min(680, viewportHeight.value - 48),
  });
}

/* ── Draggable Floating Robot FAB ────────────────────── */
let fabDragState = null;
let fabDraggedDistance = 0;

const visibleProactiveCriticalCount = computed(() => (
  auth.canViewAiProactive ? store.proactiveCriticalUnreadCount : 0
));

const visibleProactiveUnreadCount = computed(() => (
  auth.canViewAiProactive ? store.proactiveUnreadCount : 0
));

const visibleActiveTriggerCount = computed(() => (
  auth.canViewAiTriggers ? store.activeTriggerCount : 0
));

const isFabWorking = computed(() => Boolean(
  (auth.canAccessAiChat && (
    store.streaming
    || store.voiceTranscribing
    || store.switchingModel
    || store.imageExtractionAnalyzing
    || store.mutationExecuting
  ))
  || (auth.canViewAiProactive && (
    store.proactiveRunning
    || store.proactiveGeneratingReport
  ))
));

const showFabBadge = computed(() => (
  isFabWorking.value
  || visibleProactiveCriticalCount.value > 0
  || visibleProactiveUnreadCount.value > 0
  || visibleActiveTriggerCount.value > 0
));

const fabBadgeCount = computed(() => formatHeaderBadge(
  visibleProactiveCriticalCount.value
  || visibleProactiveUnreadCount.value
  || visibleActiveTriggerCount.value
));

const fabBadgeColor = computed(() => {
  if (isFabWorking.value) return 'success';
  if (visibleProactiveCriticalCount.value > 0) return 'error';
  if (visibleProactiveUnreadCount.value > 0) return 'amber-darken-2';
  return '#1565C0';
});

// Latch the last visible badge payload so the 140ms leave transition never flashes an empty blue circle.
const fabBadgeDisplay = ref({
  working: false,
  color: 'success',
  count: '',
});

watch(
  [showFabBadge, isFabWorking, fabBadgeColor, fabBadgeCount],
  ([visible, working, color, count]) => {
    if (!visible) return;
    fabBadgeDisplay.value = { working, color, count };
  },
  { immediate: true, flush: 'sync' }
);

const fabAriaLabel = computed(() => (
  isFabWorking.value
    ? `${t('ai_open_assistant')} — ${t('thinking_in_progress')}`
    : t('ai_open_assistant')
));

const fabStyle = computed(() => {
  const pos = store.fabPosition || { right: 26, bottom: 26 };
  const rawX = pos.x === undefined || pos.x === null ? NaN : Number(pos.x);
  const rawY = pos.y === undefined || pos.y === null ? NaN : Number(pos.y);
  if (Number.isFinite(rawX) && Number.isFinite(rawY)) {
    const x = Math.round(Math.max(12, Math.min(viewportWidth.value - 72, rawX)));
    const y = Math.round(Math.max(12, Math.min(viewportHeight.value - 72, rawY)));
    return {
      position: 'fixed',
      left: `${x}px`,
      top: `${y}px`,
      right: 'auto',
      bottom: 'auto',
      zIndex: 1800,
      touchAction: 'none',
    };
  }
  return {
    position: 'fixed',
    right: `${pos.right ?? 26}px`,
    bottom: `${pos.bottom ?? 26}px`,
    zIndex: 1800,
    touchAction: 'none',
  };
});

function onFabPointerDown(e) {
  if (e.pointerType === 'mouse' && e.button !== 0) return;
  const rect = e.currentTarget.getBoundingClientRect();
  fabDraggedDistance = 0;
  isDraggingFab.value = false;
  fabDragState = {
    startClientX: e.clientX,
    startClientY: e.clientY,
    startLeft: rect.left,
    startTop: rect.top,
  };
  window.addEventListener('pointermove', onFabPointerMove);
  window.addEventListener('pointerup', onFabPointerUp);
  window.addEventListener('pointercancel', onFabPointerUp);
  window.addEventListener('blur', onFabPointerUp);
}

function onFabPointerMove(e) {
  if (!fabDragState) return;
  const dx = e.clientX - fabDragState.startClientX;
  const dy = e.clientY - fabDragState.startClientY;
  fabDraggedDistance = Math.hypot(dx, dy);
  if (fabDraggedDistance > 5) {
    isDraggingFab.value = true;
    store.fabPosition = {
      x: Math.round(Math.max(12, Math.min(viewportWidth.value - 72, fabDragState.startLeft + dx))),
      y: Math.round(Math.max(12, Math.min(viewportHeight.value - 72, fabDragState.startTop + dy))),
    };
  }
}

function onFabPointerUp() {
  window.removeEventListener('pointermove', onFabPointerMove);
  window.removeEventListener('pointerup', onFabPointerUp);
  window.removeEventListener('pointercancel', onFabPointerUp);
  window.removeEventListener('blur', onFabPointerUp);
  if (fabDragState && fabDraggedDistance > 5) {
    store.saveFabPosition(store.fabPosition);
  }
  isDraggingFab.value = false;
  fabDragState = null;
}

function onFabClick() {
  if (fabDraggedDistance > 5) {
    fabDraggedDistance = 0;
    return;
  }
  store.openWidget(store.resolveFirstAllowedTab());
}

/* ── Composer, Voice Dictation, Quick Prompts & Multimodal Attachments ── */
const VOICE_LANGUAGE_LABELS = Object.freeze({
  ar: 'العربية (AR)',
  fr: 'Français (FR)',
  en: 'English (EN)',
  es: 'Español (ES)',
});

function getComposerTextareaEl() {
  const comp = composerInputRef.value;
  if (!comp) return null;
  if (comp.$el && typeof comp.$el.querySelector === 'function') {
    return comp.$el.querySelector('textarea');
  }
  return null;
}

function captureComposerSelection(forceEnd = false) {
  const len = draftInput.value.length;
  if (forceEnd) {
    savedComposerSelection.value = { start: len, end: len };
    return;
  }
  const el = getComposerTextareaEl();
  if (el && typeof el.selectionStart === 'number' && typeof el.selectionEnd === 'number') {
    savedComposerSelection.value = { start: el.selectionStart, end: el.selectionEnd };
  } else {
    savedComposerSelection.value = { start: len, end: len };
  }
}

function focusComposerAtPosition(pos) {
  nextTick(() => {
    const el = getComposerTextareaEl();
    if (el) {
      el.focus();
      if (typeof el.setSelectionRange === 'function' && Number.isFinite(pos)) {
        const clamped = Math.max(0, Math.min(draftInput.value.length, pos));
        el.setSelectionRange(clamped, clamped);
      }
    } else {
      composerInputRef.value?.focus?.();
    }
  });
}

function resolveVoiceErrorSnackbar(code) {
  const warnCodes = new Set(['offline', 'voice_busy', 'voice_service_busy', 'empty_audio', 'duration_exceeded', 'rate_limited']);
  const color = warnCodes.has(code) ? 'warning' : 'error';
  switch (code) {
    case 'offline':
      return { title: t('ai_voice_err_offline_title'), subtitle: t('ai_voice_err_offline_desc'), icon: 'mdi-wifi-off', color };
    case 'permission_denied':
      return { title: t('ai_voice_err_permission_title'), subtitle: t('ai_voice_err_permission_desc'), icon: 'mdi-microphone-off', color };
    case 'no_microphone':
      return { title: t('ai_voice_err_no_mic_title'), subtitle: t('ai_voice_err_no_mic_desc'), icon: 'mdi-microphone-off', color };
    case 'mic_in_use':
      return { title: t('ai_voice_err_mic_in_use_title'), subtitle: t('ai_voice_err_mic_in_use_desc'), icon: 'mdi-microphone-off', color };
    case 'insecure_context':
      return { title: t('ai_voice_err_insecure_title'), subtitle: t('ai_voice_err_insecure_desc'), icon: 'mdi-shield-alert-outline', color };
    case 'unsupported_browser':
      return { title: t('ai_voice_err_unsupported_title'), subtitle: t('ai_voice_err_unsupported_desc'), icon: 'mdi-microphone-off', color };
    case 'voice_disabled':
    case 'voice_not_configured':
      return { title: t('ai_voice_err_disabled_title'), subtitle: t('ai_voice_err_disabled_desc'), icon: 'mdi-server-network-off', color };
    case 'voice_busy':
    case 'voice_service_busy':
    case 'rate_limited':
      return { title: t('ai_voice_err_busy_title'), subtitle: t('ai_voice_err_busy_desc'), icon: 'mdi-clock-alert-outline', color };
    case 'voice_service_unavailable':
      return { title: t('ai_voice_err_unavailable_title'), subtitle: t('ai_voice_err_unavailable_desc'), icon: 'mdi-server-network-off', color };
    case 'empty_audio':
      return { title: t('ai_voice_err_empty_title'), subtitle: t('ai_voice_err_empty_desc'), icon: 'mdi-microphone-outline', color };
    case 'undecodable_audio':
    case 'invalid_audio':
      return { title: t('ai_voice_err_generic_title'), subtitle: t('ai_voice_err_undecodable_desc'), icon: 'mdi-alert-circle-outline', color };
    case 'duration_exceeded':
    case 'file_too_large':
      return { title: t('ai_voice_err_too_long_title'), subtitle: t('ai_voice_err_too_long_desc'), icon: 'mdi-timer-alert-outline', color };
    default:
      return { title: t('ai_voice_err_generic_title'), subtitle: t('ai_voice_err_generic_desc'), icon: 'mdi-alert-circle-outline', color };
  }
}

const voiceCapabilitiesRef = computed(() => store.voiceCapabilities);

const voice = useAiVoiceRecording({
  capabilitiesRef: voiceCapabilitiesRef,
  transcribeFn: (blob, opts) => store.transcribeVoiceAudio(blob, opts),
  onTranscribed: (result) => {
    // STRICT NO AUTO-SEND: insert cleanly into editable composer draft and let user review/edit/submit
    preDictationDraft.value = draftInput.value;
    const merged = mergeTranscriptAtCursor(
      draftInput.value,
      result.transcript,
      savedComposerSelection.value.start,
      savedComposerSelection.value.end
    );
    draftInput.value = merged.text;
    savedComposerSelection.value = { start: merged.cursorPos, end: merged.cursorPos };
    showVoiceReviewStrip.value = true;
    focusComposerAtPosition(merged.cursorPos);

    // Rule 5 Summary Snackbar
    const details = [];
    const detLang = String(result.detected_language || '').toLowerCase();
    if (detLang && detLang !== 'auto') {
      details.push({
        label: t('ai_voice_snackbar_language'),
        value: VOICE_LANGUAGE_LABELS[detLang] || detLang.toUpperCase(),
        icon: 'mdi-translate',
      });
    }
    if (result.duration_ms > 0) {
      details.push({
        label: t('ai_voice_snackbar_duration'),
        value: formatDurationMmSs(result.duration_ms),
        icon: 'mdi-timer-outline',
      });
    }
    if (result.word_count > 0) {
      details.push({
        label: t('ai_voice_snackbar_words'),
        value: t(result.word_count === 1 ? 'ai_voice_word_count_one' : 'ai_voice_word_count_many', { count: result.word_count }),
        icon: 'mdi-text-short',
      });
    }

    store.showSummarySnackbar({
      title: t('ai_voice_snackbar_ready_title'),
      subtitle: t('ai_voice_snackbar_ready_subtitle'),
      icon: 'mdi-microphone-check',
      color: '#42A5F5',
      progressColor: '#42A5F5',
      details,
    });
  },
  onError: ({ code }) => {
    const meta = resolveVoiceErrorSnackbar(code);
    store.showSummarySnackbar({
      title: meta.title,
      subtitle: meta.subtitle,
      icon: meta.icon,
      color: meta.color,
      progressColor: '#42A5F5',
    });
  },
});

const showVoiceButton = computed(() => {
  if (store.streaming) return false;
  if (store.voiceCapabilitiesLoaded && store.voiceCapabilities?.enabled === false) return false;
  return true;
});

const isVoiceUnavailable = computed(() => (
  !isBrowserOnline.value
  || (store.voiceCapabilitiesLoaded && store.voiceCapabilities?.available === false)
));

const voiceButtonTooltip = computed(() => {
  if (voice.status.value === 'recording') return `${t('ai_voice_stop_tooltip')} (Alt+M)`;
  if (voice.status.value === 'paused') return `${t('ai_voice_finish_transcribe')} (Alt+M)`;
  if (voice.status.value === 'transcribing') return t('ai_voice_status_transcribing');
  if (!isBrowserOnline.value) return t('ai_voice_err_offline_title');
  if (store.voiceCapabilitiesLoaded && store.voiceCapabilities?.available === false) {
    return t('ai_voice_err_unavailable_title');
  }
  return `${t('ai_voice_dictate_tooltip')} (Alt+M)`;
});

const voiceButtonAriaLabel = computed(() => {
  if (voice.status.value === 'recording' || voice.status.value === 'paused') {
    return t('ai_voice_finish_transcribe');
  }
  return t('ai_voice_dictate_tooltip');
});

async function handleToggleVoiceRecording({ appendAtEnd = false } = {}) {
  if (store.streaming || store.uploadingAttachments) return;
  if (voice.status.value === 'recording' || voice.status.value === 'paused') {
    voice.stopAndTranscribe();
    return;
  }
  if (voice.status.value === 'requesting_permission' || voice.status.value === 'transcribing') {
    return;
  }

  if (!store.voiceCapabilitiesLoaded || !store.voiceCapabilities?.available) {
    await store.fetchVoiceCapabilities(true);
  }
  captureComposerSelection(appendAtEnd);
  showVoiceReviewStrip.value = false;
  await voice.startRecording();
}

async function handleRetryVoiceRecording() {
  voice.dismissError();
  await store.fetchVoiceCapabilities(true);
  captureComposerSelection(false);
  await voice.startRecording();
}

async function handleDictateMore() {
  await handleToggleVoiceRecording({ appendAtEnd: true });
}

function handleUndoVoiceDictation() {
  if (preDictationDraft.value === null) return;
  draftInput.value = preDictationDraft.value;
  preDictationDraft.value = null;
  showVoiceReviewStrip.value = false;
  focusComposerAtPosition(draftInput.value.length);
}

const canSend = computed(() =>
  Boolean(draftInput.value.trim() || excelImporter.hasWorkbook.value || store.pendingAttachments.length > 0)
  && !store.streaming
  && !store.uploadingAttachments
  && !voice.isActive.value
);

const quickPrompts = computed(() => {
  const items = [
    {
      key: 'dakhla',
      icon: 'mdi-percent-circle-outline',
      color: '#1565C0',
      title: t('ai_dakhla_quick_prompt_tva_title'),
      desc: t('ai_dakhla_quick_prompt_tva_desc'),
      prompt: t('ai_dakhla_quick_prompt_tva'),
    },
    {
      key: 'charges',
      icon: 'mdi-chart-box-outline',
      color: '#42A5F5',
      title: t('financial_analytics'),
      desc: t('financial_analytics_desc'),
      prompt: t('quick_prompt_charges'),
    },
    {
      key: 'stock',
      icon: 'mdi-warehouse',
      color: '#00897B',
      title: t('warehouse_stock'),
      desc: t('warehouse_stock_desc'),
      prompt: t('quick_prompt_stock'),
    },
  ];
  if (auth.canCreateAiTriggers) {
    items.push({
      key: 'trigger',
      icon: 'mdi-radar',
      color: '#F59E0B',
      title: t('ai_triggers_tab'),
      desc: t('ai_triggers_subtitle'),
      prompt: t('ai_trigger_example_1'),
    });
  }
  return items;
});

const groupedConversations = computed(() => {
  const list = store.filteredConversations || [];
  if (list.length === 0) return [];
  const now = new Date();
  const startOfToday = new Date(now.getFullYear(), now.getMonth(), now.getDate()).getTime();
  const startOfYesterday = startOfToday - 24 * 60 * 60 * 1000;

  const buckets = {
    today: [],
    yesterday: [],
    earlier: [],
  };

  for (const conv of list) {
    const rawTs = conv.last_message_at || conv.updated_at || conv.created_at;
    const ms = rawTs ? new Date(rawTs).getTime() : NaN;
    if (Number.isFinite(ms) && ms >= startOfToday) {
      buckets.today.push(conv);
    } else if (Number.isFinite(ms) && ms >= startOfYesterday) {
      buckets.yesterday.push(conv);
    } else {
      buckets.earlier.push(conv);
    }
  }

  const groups = [];
  if (buckets.today.length > 0) {
    groups.push({ key: 'today', label: t('ai_group_today'), items: buckets.today });
  }
  if (buckets.yesterday.length > 0) {
    groups.push({ key: 'yesterday', label: t('ai_group_yesterday'), items: buckets.yesterday });
  }
  if (buckets.earlier.length > 0) {
    groups.push({ key: 'earlier', label: t('ai_group_earlier'), items: buckets.earlier });
  }
  return groups;
});

function formatConversationTime(iso, groupKey) {
  if (!iso) return '';
  const d = new Date(iso);
  if (Number.isNaN(d.getTime())) return '';
  const resolvedLocale = DATE_LOCALE_MAP[locale.value] || locale.value || 'en-US';
  if (groupKey === 'today') {
    return d.toLocaleTimeString(resolvedLocale, {
      hour: '2-digit',
      minute: '2-digit',
    });
  }
  return formatShortDate(iso);
}

const THINKING_LABEL_KEY_MAP = Object.freeze({
  off: 'thinking_off',
  none: 'thinking_none',
  on: 'thinking_on',
  minimal: 'thinking_minimal',
  low: 'thinking_low',
  medium: 'thinking_medium',
  high: 'thinking_high',
  xhigh: 'thinking_xhigh',
  max: 'thinking_max',
});

const THINKING_SHORT_KEY_MAP = Object.freeze({
  off: 'ai_thinking_short_off',
  none: 'ai_thinking_short_none',
  on: 'ai_thinking_short_on',
  minimal: 'ai_thinking_short_minimal',
  low: 'ai_thinking_short_low',
  medium: 'ai_thinking_short_medium',
  high: 'ai_thinking_short_high',
  xhigh: 'ai_thinking_short_xhigh',
  max: 'ai_thinking_short_max',
});

function normalizeThinkingKey(modeOrOpt) {
  if (modeOrOpt && typeof modeOrOpt === 'object') {
    return String(modeOrOpt.value || 'off').toLowerCase();
  }
  return String(modeOrOpt || 'off').toLowerCase();
}

function thinkingModeIcon(modeOrOpt) {
  const mode = normalizeThinkingKey(modeOrOpt);
  switch (mode) {
    case 'off':
    case 'none':
      return 'mdi-lightning-bolt';
    case 'on':
    case 'minimal':
      return 'mdi-head-lightbulb-outline';
    case 'low':
      return 'mdi-brain';
    case 'medium':
      return 'mdi-head-lightbulb';
    case 'high':
      return 'mdi-creation';
    case 'xhigh':
    case 'max':
      return 'mdi-flare';
    default:
      return 'mdi-head-lightbulb-outline';
  }
}

function thinkingModeLabel(modeOrOpt) {
  if (modeOrOpt && typeof modeOrOpt === 'object' && modeOrOpt.label_key && te(modeOrOpt.label_key)) {
    return t(modeOrOpt.label_key);
  }
  const mode = normalizeThinkingKey(modeOrOpt);
  const key = THINKING_LABEL_KEY_MAP[mode];
  return (key && te(key)) ? t(key) : mode;
}

function thinkingShortLabel(modeOrOpt) {
  if (modeOrOpt && typeof modeOrOpt === 'object' && modeOrOpt.short_label_key && te(modeOrOpt.short_label_key)) {
    return t(modeOrOpt.short_label_key);
  }
  const mode = normalizeThinkingKey(modeOrOpt);
  const key = THINKING_SHORT_KEY_MAP[mode];
  return (key && te(key)) ? t(key) : thinkingModeLabel(modeOrOpt);
}

function formatDisplayModelName(rawName) {
  const raw = String(rawName || '').trim();
  if (!raw) return '';
  if (!raw.includes(' ') && raw.includes('/')) {
    return raw.slice(raw.lastIndexOf('/') + 1).trim() || raw;
  }
  return raw;
}

function sanitizeModelTag(rawTag, model = null) {
  const s = String(rawTag || '').trim();
  if (
    !s
    || /\bstudio\b/i.test(s)
    || /^ai(?:\s*[•·-]\s*(?:loaded|default|ready|available))?$/i.test(s)
    || /^fallback$/i.test(s)
  ) {
    return model?.supports_vision ? 'VLM' : 'LLM';
  }
  return s;
}

function getModelThinkingOptions(model) {
  if (!model || typeof model !== 'object') return [{ value: 'off', is_off: true }];
  if (Array.isArray(model.thinking_mode_options) && model.thinking_mode_options.length > 0) {
    return model.thinking_mode_options;
  }
  if (Array.isArray(model.thinking_modes) && model.thinking_modes.length > 0) {
    return model.thinking_modes.map((v) => {
      const val = String(v || 'off').toLowerCase();
      return {
        value: val,
        label_key: THINKING_LABEL_KEY_MAP[val] || 'thinking_off',
        short_label_key: THINKING_SHORT_KEY_MAP[val] || 'ai_thinking_short_off',
        is_off: val === 'off' || val === 'none',
      };
    });
  }
  if (model.supports_reasoning) {
    return [
      { value: 'off', label_key: 'thinking_off', short_label_key: 'ai_thinking_short_off', is_off: true },
      { value: 'on', label_key: 'thinking_on', short_label_key: 'ai_thinking_short_on', is_off: false },
    ];
  }
  return [{ value: 'off', label_key: 'thinking_off', short_label_key: 'ai_thinking_short_off', is_off: true }];
}

function modelSupportsReasoning(model) {
  if (!model || typeof model !== 'object') return false;
  if (model.supports_reasoning === false) return false;
  const opts = getModelThinkingOptions(model);
  return opts.some((opt) => !(opt.is_off || opt.value === 'off' || opt.value === 'none'));
}

function formatModelReasoningTooltip(model) {
  const opts = getModelThinkingOptions(model);
  const labels = opts.map((opt) => thinkingShortLabel(opt)).filter(Boolean);
  if (labels.length === 0) return t('ai_model_cap_reasoning');
  return `${t('ai_model_cap_reasoning')}: ${labels.join(' · ')}`;
}

const activeModelDisplayName = computed(() => {
  const m = store.currentModelObj;
  return formatDisplayModelName(m?.display_label || m?.label || m?.name || store.selectedModel);
});

const thinkingOptions = computed(() => {
  if (Array.isArray(store.availableThinkingModeOptions) && store.availableThinkingModeOptions.length > 0) {
    return store.availableThinkingModeOptions;
  }
  const modes = Array.isArray(store.availableThinkingModes) && store.availableThinkingModes.length > 0
    ? store.availableThinkingModes
    : ['off'];
  return modes.map((v) => {
    const val = String(v || 'off').toLowerCase();
    return {
      value: val,
      label_key: THINKING_LABEL_KEY_MAP[val] || 'thinking_off',
      short_label_key: THINKING_SHORT_KEY_MAP[val] || 'ai_thinking_short_off',
      is_off: val === 'off' || val === 'none',
    };
  });
});

const currentThinkingOption = computed(() => (
  thinkingOptions.value.find((opt) => opt.value === store.thinkingMode)
  || thinkingOptions.value[0]
  || { value: 'off', label_key: 'thinking_off', short_label_key: 'ai_thinking_short_off', is_off: true }
));

const supportsThinking = computed(() => {
  if (typeof store.supportsThinking === 'boolean') return store.supportsThinking;
  return thinkingOptions.value.some((opt) => !(opt.is_off || opt.value === 'off' || opt.value === 'none'));
});

const isThinkingEnabled = computed(() => {
  if (!supportsThinking.value) return false;
  const opt = currentThinkingOption.value;
  if (opt && typeof opt.is_off === 'boolean') return !opt.is_off;
  const m = normalizeThinkingKey(store.thinkingMode);
  return Boolean(m && m !== 'off' && m !== 'none');
});
const canMultiSelectMessages = computed(() => auth.canAccessAiChat && store.activeTab === 'chat' && store.currentMessages.length > 0);
const showResetLayoutBtn = computed(() => !store.isExpanded && !isMobile.value);
const hasActiveOverflowState = computed(() => (
  Boolean(auth.canAccessAiChat && (store.incognito || store.multiSelectMode || isThinkingEnabled.value))
));

function formatHeaderBadge(count) {
  const n = Number(count || 0);
  if (n <= 0) return '';
  return n > 99 ? '99+' : String(n);
}

const visibleWorkspaceTabs = computed(() => {
  const tabs = [];
  if (auth.canAccessAiChat) tabs.push('chat');
  if (auth.canViewAiTriggers) tabs.push('triggers');
  if (auth.canViewAiProactive) tabs.push('proactive');
  if (auth.canViewBusinessKnowledge) tabs.push('knowledge');
  return tabs;
});

function onWorkspaceTabKeydown(e, currentTab) {
  const tabs = visibleWorkspaceTabs.value;
  if (tabs.length === 0) return;
  const idx = tabs.indexOf(currentTab);
  if (idx < 0) return;
  let nextIdx = idx;
  if (e.key === 'ArrowRight') nextIdx = (idx + 1) % tabs.length;
  else if (e.key === 'ArrowLeft') nextIdx = (idx - 1 + tabs.length) % tabs.length;
  else if (e.key === 'Home') nextIdx = 0;
  else if (e.key === 'End') nextIdx = tabs.length - 1;
  else return;
  e.preventDefault();
  const tablist = e.currentTarget?.closest?.('[role="tablist"]');
  switchTab(tabs[nextIdx]);
  nextTick(() => {
    tablist?.querySelectorAll?.('[role="tab"]')?.[nextIdx]?.focus?.();
  });
}

function formatCtx(ctx) {
  const n = Number(ctx || 0);
  if (!n) return '';
  return n >= 1000 ? `${Math.round(n / 1024)}K` : String(n);
}

const DATE_LOCALE_MAP = {
  en: 'en-US',
  fr: 'fr-FR',
  es: 'es-ES',
};

function formatShortDate(iso) {
  if (!iso) return '';
  const d = new Date(iso);
  if (Number.isNaN(d.getTime())) return '';
  const resolvedLocale = DATE_LOCALE_MAP[locale.value] || locale.value || 'en-US';
  return d.toLocaleString(resolvedLocale, {
    month: 'short',
    day: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
  });
}

const showProactiveCenter = computed(() => store.activeTab === 'proactive' && auth.canViewAiProactive);

function switchTab(tab) {
  if (!store.canAccessSegment(tab)) return;
  if (store.activeTab === tab) return;
  store.setActiveTab(tab);
  if (tab === 'triggers' && auth.canViewAiTriggers) {
    store.fetchTriggers();
  } else if (tab === 'proactive' && auth.canViewAiProactive) {
    store.fetchProactiveAlerts();
    store.fetchProactiveReports({ silent: true });
  } else if (tab === 'knowledge' && auth.is_auth && auth.canViewBusinessKnowledge) {
    bkStore.fetchCapabilities(false).catch(() => {});
  }
}

function handleProactiveClose() {
  const fallback = visibleWorkspaceTabs.value.find((tabId) => tabId !== 'proactive');
  if (fallback) {
    switchTab(fallback);
  } else {
    store.closeWidget();
  }
}

watch(
  () => auth.allowedAiSegments,
  (allowed) => {
    const list = Array.isArray(allowed) ? allowed : [];
    if (list.length === 0) {
      if (store.isOpen) {
        store.closeWidget();
      }
      return;
    }
    if (!list.includes(store.activeTab)) {
      store.setActiveTab(list[0], { triggerScroll: false });
    }
  },
  { immediate: true }
);

function handleNewChat() {
  expandedMessageKey.value = null;
  store.startNewChat();
  if (isNarrowShell.value) store.sidebarOpen = false;
}

function handleSelectConversation(id) {
  expandedMessageKey.value = null;
  store.selectConversation(id);
  if (isNarrowShell.value) store.sidebarOpen = false;
}

function toggleMessageBoxExpand(msg) {
  const key = msg?.id || msg?.localId;
  if (!key) return;
  const nextExpanding = expandedMessageKey.value !== key;
  expandedMessageKey.value = nextExpanding ? key : null;

  if (nextExpanding && isNarrowShell.value && store.sidebarOpen) {
    store.sidebarOpen = false;
  }

  if (boxExpandResizeTimer) {
    clearTimeout(boxExpandResizeTimer);
  }
  boxExpandResizeTimer = setTimeout(() => {
    boxExpandResizeTimer = null;
    window.dispatchEvent(new Event('resize'));
  }, 240);
}

function openAttachmentPreview(att, removable = false) {
  if (!att) return;
  previewAttachmentItem.value = att;
  previewAttachmentRemovable.value = Boolean(removable);
  attachmentPreviewOpen.value = true;
}

function attachmentKindIcon(kind) {
  switch (String(kind || '').toLowerCase()) {
    case 'image':
      return 'mdi-image-outline';
    case 'spreadsheet':
      return 'mdi-microsoft-excel';
    case 'pdf':
      return 'mdi-file-pdf-box';
    default:
      return 'mdi-file-document-outline';
  }
}

function formatAttachmentBadge(att) {
  if (!att) return '';
  const summary = att.parsed_summary || {};
  if (att.kind === 'image' && att.width && att.height) {
    return `${att.width}×${att.height}`;
  }
  if (att.kind === 'spreadsheet' && summary.total_rows !== undefined) {
    return t('rows_found', { count: summary.total_rows });
  }
  if (att.kind === 'pdf' && att.page_count) {
    return t('ai_attachment_pages', { count: att.page_count });
  }
  const bytes = Number(att.size_bytes || 0);
  if (bytes > 0) {
    return bytes < 1024 * 1024
      ? `${Math.max(1, Math.round(bytes / 1024))} KB`
      : `${(bytes / (1024 * 1024)).toFixed(1)} MB`;
  }
  return '';
}

function triggerFilePicker() {
  fileInputRef.value?.click();
}

async function onFileSelected(e) {
  const files = Array.from(e.target?.files || []);
  if (files.length > 0) {
    await store.uploadAttachments(files);
  }
  if (fileInputRef.value) fileInputRef.value.value = '';
}

function onDragOver(e) {
  if (e.dataTransfer?.types?.includes('Files')) {
    isDragOverFile.value = true;
  }
}

function onDragLeave(e) {
  if (!e.currentTarget.contains(e.relatedTarget)) {
    isDragOverFile.value = false;
  }
}

async function onFileDrop(e) {
  isDragOverFile.value = false;
  const files = Array.from(e.dataTransfer?.files || []);
  if (files.length > 0) {
    await store.uploadAttachments(files);
  }
}

async function onComposerPaste(e) {
  const items = Array.from(e.clipboardData?.items || []);
  const files = items
    .filter((it) => it.kind === 'file')
    .map((it) => it.getAsFile())
    .filter(Boolean);
  if (files.length > 0) {
    e.preventDefault();
    await store.uploadAttachments(files);
  }
}

async function handleSend(overridePrompt = null, includeAllExcelRows = false) {
  const text = overridePrompt !== null ? String(overridePrompt) : draftInput.value;
  if (!text.trim() && !excelImporter.hasWorkbook.value && store.pendingAttachments.length === 0) return;
  if (store.streaming || store.uploadingAttachments || voice.isActive.value) return;

  const excelData = excelImporter.hasWorkbook.value
    ? excelImporter.buildApiPayload({ includeAllRows: includeAllExcelRows })
    : null;
  const excelMeta = excelImporter.hasWorkbook.value
    ? excelImporter.buildMessageExcelMeta()
    : null;
  const pendingUuids = store.pendingAttachments.map((a) => a.uuid).filter(Boolean);
  const pendingCopy = [...store.pendingAttachments];

  if (overridePrompt === null) {
    draftInput.value = '';
    showVoiceReviewStrip.value = false;
    preDictationDraft.value = null;
    voice.lastResult.value = null;
  }

  await store.sendMessage({
    text,
    excelData,
    excelMeta,
    attachmentUuids: pendingUuids,
    attachments: pendingCopy,
  });
}

function sendQuickPrompt(promptText) {
  if (!auth.canAccessAiChat) return;
  store.setActiveTab('chat');
  handleSend(promptText, false);
}

function handleExcelPreviewPrompt(payload) {
  if (!auth.canAccessAiChat) return;
  const promptText = payload?.prompt || '';
  if (!promptText) return;
  const includeAll = payload?.action === 'import';
  handleSend(promptText, includeAll);
}

function handleTriggerPrompt(promptText) {
  if (!auth.canAccessAiChat) return;
  store.setActiveTab('chat');
  handleSend(promptText, false);
}

function handleProactiveAskAi(payload) {
  if (!auth.canAccessAiChat) return;
  if (typeof payload === 'string') {
    store.setActiveTab('chat');
    handleSend(payload, false);
    return;
  }
  if (payload && typeof payload === 'object') {
    if (payload.prompt) {
      store.setActiveTab('chat');
      handleSend(payload.prompt, false);
    } else {
      store.askAiAboutProactiveAlert(payload);
    }
  }
}

function handleTriggerNavigate(routePath) {
  if (!routePath) return;
  if (store.isExpanded) store.isExpanded = false;
  router.push(routePath).catch(() => {});
}

function handleDynamicNavigate(routeTarget) {
  if (store.isExpanded) store.isExpanded = false;
  if (typeof routeTarget === 'string' && routeTarget.trim()) {
    router.push(routeTarget.trim()).catch(() => {});
  } else if (routeTarget && typeof routeTarget === 'object' && (routeTarget.name || routeTarget.path)) {
    router.push(routeTarget).catch(() => {});
  }
}

const canExecuteMutationProposal = computed(() => {
  const serverAllowed = Boolean(store.mutationStatus?.execution_allowed);
  const statusPerm = store.mutationStatus?.permissions?.execute;
  const permAllowed = statusPerm !== undefined ? Boolean(statusPerm) : Boolean(auth.canExecuteAiMutations);
  return serverAllowed && permAllowed;
});

function handleReviewMutationProposal(proposal) {
  if (!proposal) return;
  store.openMutationPreview(proposal);
}

function handleMutationDialogToggle(val) {
  if (!val) {
    store.closeMutationPreview();
  }
}

function handleConfirmMutationProposal(payload) {
  if (!payload?.uuid) return;
  store.confirmMutationProposal(payload.uuid, payload);
}

function handleExecuteMutationProposal(payload) {
  const uuid = payload?.uuid || store.activeMutationProposal?.uuid;
  if (!uuid) return;
  store.executeMutationProposal(uuid, payload);
}

function handleCancelMutationProposal(payload) {
  if (!payload?.uuid) return;
  store.cancelMutationProposal(payload.uuid, payload.reason);
}

function handleRefreshMutationProposal(uuid) {
  const targetUuid = uuid || store.activeMutationProposal?.uuid;
  if (!targetUuid) return;
  store.fetchMutationProposal(targetUuid);
}

function handleMutationNavigate(routePath) {
  store.closeMutationPreview();
  if (routePath) {
    handleTriggerNavigate(routePath);
  }
}

/* ── AI Image Extraction-to-Form Dialog Handlers ────── */
const activeImageExtractionModule = ref('charges');

const activeImageExtractionOptions = computed(() => {
  const mod = activeImageExtractionModule.value || store.activeImageExtractionDraft?.module || 'charges';
  return store.imageExtractionOptions?.[mod] || {};
});

function handleOpenImageExtraction(payload) {
  const draft = payload?.draft || payload;
  if (!draft) return;
  activeImageExtractionModule.value = draft.module || 'charges';
  store.openImageExtractionDialog(draft, payload?.message?.id ?? null);
}

async function handleExtractFromAttachments(payload) {
  const atts = Array.isArray(payload?.attachments) ? payload.attachments : [];
  const uuids = atts.map((a) => a?.uuid).filter(Boolean);
  if (!uuids.length) return;
  const res = await store.analyzeImageForForm({
    attachmentUuids: uuids,
    prompt: payload?.message?.content || '',
    aiMessageId: null,
    openDialog: true,
  });
  if (res?.ok && res?.draft?.module) {
    activeImageExtractionModule.value = res.draft.module;
  }
}

async function handleExtractFromPendingImages() {
  const imgs = (store.pendingAttachments || []).filter((a) => a?.kind === 'image' && a?.uuid);
  if (!imgs.length) return;
  const res = await store.analyzeImageForForm({
    attachmentUuids: imgs.map((a) => a.uuid),
    prompt: draftInput.value.trim(),
    openDialog: true,
  });
  if (res?.ok && res?.draft?.module) {
    activeImageExtractionModule.value = res.draft.module;
  }
}

async function handleExtractFromAttachmentPreview(att) {
  if (!att?.uuid) return;
  attachmentPreviewOpen.value = false;
  const res = await store.analyzeImageForForm({
    attachmentUuids: [att.uuid],
    openDialog: true,
  });
  if (res?.ok && res?.draft?.module) {
    activeImageExtractionModule.value = res.draft.module;
  }
}

function handleImageExtractionDialogToggle(val) {
  if (!val) {
    store.closeImageExtractionDialog();
  }
}

async function handleImageExtractionSwitchModule(newMod) {
  if (!newMod) return;
  activeImageExtractionModule.value = newMod;
  await store.fetchImageExtractionOptions(newMod, { force: true });
}

async function handleImageExtractionReanalyze(payload) {
  if (!payload?.attachmentUuids?.length) return;
  if (payload.targetModule) {
    activeImageExtractionModule.value = payload.targetModule;
  }
  const res = await store.analyzeImageForForm({
    attachmentUuids: payload.attachmentUuids,
    targetModule: payload.targetModule || null,
    prompt: payload.prompt || '',
    aiMessageId: payload.aiMessageId ?? store.activeImageExtractionMessageId ?? null,
    openDialog: true,
  });
  if (res?.ok && res?.draft?.module) {
    activeImageExtractionModule.value = res.draft.module;
  }
}

async function handleImageExtractionSave(payload) {
  await store.saveImageExtractionForm(payload);
}

function handleImageExtractionNavigate(routeTarget) {
  store.closeImageExtractionDialog();
  handleDynamicNavigate(routeTarget);
}

function handleReply(message) {
  store.setReplyTarget(message);
  nextTick(() => {
    composerInputRef.value?.focus?.();
  });
}

function onComposerKeydown(e) {
  if (e.key === 'Enter' && !e.shiftKey) {
    if (voice.isActive.value) {
      e.preventDefault();
      return;
    }
    e.preventDefault();
    handleSend();
  }
}

async function confirmClearAll() {
  clearAllDialog.value = false;
  expandedMessageKey.value = null;
  await store.clearAllConversations();
}

/* ── Auto-Scroll Management ──────────────────────────── */
watch(
  () => store.scrollToBottomNonce,
  (nonce) => {
    if (nonce > 0) {
      requestSmoothScrollToLatest();
    }
  },
  { flush: 'sync' }
);

watch(
  () => store.conversationOpenScrollNonce,
  (nonce) => {
    if (nonce > 0) {
      requestConversationOpenScroll();
    }
  },
  { flush: 'sync' }
);

watch(
  [
    () => store.isOpen,
    () => store.activeTab,
    () => store.loadingMessages,
    () => Boolean(messagesScrollRef.value),
    () => Boolean(messagesInnerRef.value),
  ],
  ([open, tab, loading, hasScrollEl, hasInnerEl]) => {
    if (open && tab === 'chat' && !loading && hasScrollEl && hasInnerEl && pendingSubmitScroll.value) {
      flushPendingSubmitScroll();
    }
  },
  { flush: 'post' }
);

watch(
  [messagesInnerRef, () => store.isOpen, () => store.activeTab],
  ([innerEl, open, tab]) => {
    if (open && tab === 'chat' && innerEl) {
      attachContentObserver(innerEl);
    } else {
      detachContentObserver();
    }
  },
  { flush: 'post' }
);

watch(
  () => store.activeConversationId,
  (newId, oldId) => {
    if (newId !== oldId) {
      voice.cleanup({ resetResult: true });
      showVoiceReviewStrip.value = false;
      preDictationDraft.value = null;
      if (newId === null && store.currentMessages.length === 0) {
        resetScrollState();
      } else if (
        newId !== null
        && !store.loadingMessages
        && !store.streaming
        && store.currentMessages.length > 0
        && !pendingSubmitScroll.value
      ) {
        requestConversationOpenScroll();
      }
    }
    if (oldId !== null && newId !== oldId) {
      expandedMessageKey.value = null;
    }
  }
);

watch(
  () => store.isOpen,
  (open, prevOpen) => {
    if (!open) {
      voice.cleanup({ resetResult: false });
      showVoiceReviewStrip.value = false;
    } else {
      if (!prevOpen && auth.is_auth && auth.canViewBusinessKnowledge) {
        bkStore.fetchCapabilities(false).catch(() => {});
      }
      if (
        !prevOpen
        && store.activeTab === 'chat'
        && !store.loadingMessages
        && store.currentMessages.length > 0
        && !pendingSubmitScroll.value
      ) {
        requestConversationOpenScroll();
      }
    }
  }
);

watch(
  () => store.activeTab,
  (tab, prevTab) => {
    if (tab !== 'chat') {
      voice.cleanup({ resetResult: false });
    } else if (
      prevTab !== 'chat'
      && store.isOpen
      && !store.loadingMessages
      && store.currentMessages.length > 0
      && !pendingSubmitScroll.value
    ) {
      requestConversationOpenScroll();
    }
  }
);

watch(
  () => store.incognito,
  () => {
    expandedMessageKey.value = null;
    voice.cleanup({ resetResult: true });
    showVoiceReviewStrip.value = false;
    preDictationDraft.value = null;
    if (store.currentMessages.length === 0) {
      resetScrollState();
    } else if (
      store.isOpen
      && store.activeTab === 'chat'
      && !store.loadingMessages
      && !pendingSubmitScroll.value
    ) {
      requestConversationOpenScroll();
    }
  }
);

watch(
  () => {
    const list = store.currentMessages;
    const last = list[list.length - 1];
    return [
      list.length,
      last?.content?.length || 0,
      last?.reasoning?.length || 0,
      last?.ui_components?.length || 0,
      last?.stage || null,
      Boolean(last?.isThinking),
      last?.tool_calls?.length || 0,
      Boolean(last?.action_payload),
      Boolean(last?.error_message),
      Boolean(last?.isStreaming),
    ];
  },
  () => {
    nextTick(() => followOnContentChange());
  }
);

watch(
  () => store.loadingMessages,
  (loading, prevLoading) => {
    if (loading && !prevLoading) {
      resetScrollState();
      return;
    }
    if (prevLoading && !loading) {
      if (store.currentMessages.length === 0) {
        resetScrollState();
        return;
      }
      if (pendingSubmitScroll.value) {
        flushPendingSubmitScroll();
      } else {
        requestConversationOpenScroll();
      }
    }
  },
  { flush: 'post' }
);

/* ── Global Resize, Keyboard Shortcut & WebSocket Listeners ── */
function handleWindowResize() {
  viewportWidth.value = window.innerWidth;
  viewportHeight.value = window.innerHeight;
}

function handleGlobalKeydown(e) {
  if (e.altKey && (e.key === 'a' || e.key === 'A')) {
    if (!auth.canAccessAnyAiSegment) return;
    e.preventDefault();
    store.toggleWidget();
    return;
  }
  if (
    e.altKey
    && (e.key === 'm' || e.key === 'M')
    && auth.canAccessAiChat
    && store.isOpen
    && store.activeTab === 'chat'
    && !store.streaming
    && showVoiceButton.value
  ) {
    e.preventDefault();
    handleToggleVoiceRecording();
    return;
  }
  if (e.key === 'Escape' && store.isOpen && voice.isActive.value) {
    e.preventDefault();
    voice.cancelRecording();
  }
}

function handleDocumentVisibilityChange() {
  if (document.hidden && voice.isActive.value) {
    voice.cleanup({ resetResult: false });
  }
}

function handleNetworkOffline() {
  isBrowserOnline.value = false;
  store.voiceCapabilities = {
    ...store.voiceCapabilities,
    available: false,
    busy: false,
    reason: 'offline',
  };
  if (voice.isActive.value) {
    voice.handleOffline();
  }
}

function handleNetworkOnline() {
  isBrowserOnline.value = true;
  if (store.isOpen && auth.canAccessAiChat) {
    store.fetchVoiceCapabilities(true);
  }
}

function onModelChanged(data) {
  store.handleRealtimeEvent(data);
}

function handleViewSnackbarAlert() {
  if (!auth.canViewAiProactive) return;
  const alertUuid = store.summarySnackbar.alertUuid || store.lastSnackbarAlert?.alert_uuid || null;
  store.closeSummarySnackbar();
  store.dismissLastSnackbarAlert();
  if (alertUuid) {
    store.openAlertByUuid(alertUuid);
  } else {
    store.openWidget('proactive');
  }
}

watch(
  () => route.query?.ai_alert,
  (val) => {
    if (val && auth.canViewAiProactive) {
      store.handleAlertDeepLinkFromQuery();
    }
  }
);

onMounted(() => {
  window.addEventListener('resize', handleWindowResize);
  window.addEventListener('keydown', handleGlobalKeydown);
  window.addEventListener('offline', handleNetworkOffline);
  window.addEventListener('online', handleNetworkOnline);
  document.addEventListener('visibilitychange', handleDocumentVisibilityChange);
  mitt.on('model-changed', onModelChanged);
  if (auth.canViewAiTriggers) {
    store.fetchTriggers();
  }
  if (auth.canViewAiProactive) {
    store.fetchProactiveAlerts(null, { silent: true });
    store.fetchPushPreferences({ silent: true });
  }
  if (auth.is_auth && auth.canViewBusinessKnowledge) {
    bkStore.fetchCapabilities(false).catch(() => {});
  }
  webPush.init();
  webPush.registerServiceWorkerMessageBridge((alertUuid) => {
    if (!auth.canViewAiProactive) return;
    if (alertUuid) {
      store.openAlertByUuid(alertUuid);
    } else {
      store.openWidget('proactive');
    }
  });
  if (auth.canViewAiProactive) {
    store.handleAlertDeepLinkFromQuery();
  }
});

onBeforeUnmount(() => {
  voice.cleanup({ resetResult: true });
  cleanupAutoScroll();
  detachShellObserver();
  if (boxExpandResizeTimer) clearTimeout(boxExpandResizeTimer);
  if (layoutResizeTimer) clearTimeout(layoutResizeTimer);
  window.removeEventListener('resize', handleWindowResize);
  window.removeEventListener('keydown', handleGlobalKeydown);
  window.removeEventListener('offline', handleNetworkOffline);
  window.removeEventListener('online', handleNetworkOnline);
  document.removeEventListener('visibilitychange', handleDocumentVisibilityChange);
  window.removeEventListener('pointermove', onWindowDragMove);
  window.removeEventListener('pointerup', stopWindowDrag);
  window.removeEventListener('pointercancel', stopWindowDrag);
  window.removeEventListener('blur', stopWindowDrag);
  window.removeEventListener('pointermove', onResizeMove);
  window.removeEventListener('pointerup', stopResize);
  window.removeEventListener('pointercancel', stopResize);
  window.removeEventListener('blur', stopResize);
  window.removeEventListener('pointermove', onFabPointerMove);
  window.removeEventListener('pointerup', onFabPointerUp);
  window.removeEventListener('pointercancel', onFabPointerUp);
  window.removeEventListener('blur', onFabPointerUp);
  mitt.off('model-changed', onModelChanged);
});
</script>

<style scoped>
.cursor-grab {
  cursor: grab;
}
.cursor-grabbing {
  cursor: grabbing;
}

.ai-status-dot {
  width: 9px;
  height: 9px;
  border-radius: 50%;
  display: inline-block;
  flex-shrink: 0;
}
.ai-status-dot--online {
  background: #4ADE80;
  box-shadow: 0 0 0 2px rgba(255, 255, 255, 0.28), 0 0 8px rgba(74, 222, 128, 0.85);
}
.ai-status-dot--offline {
  background: #F87171;
  box-shadow: 0 0 0 2px rgba(255, 255, 255, 0.24);
}

.ai-model-dot {
  width: 8px;
  height: 8px;
  border-radius: 50%;
  display: inline-block;
}
.ai-model-dot--loaded {
  background: #10B981;
  box-shadow: 0 0 6px rgba(16, 185, 129, 0.75);
}
.ai-model-dot--idle {
  background: #94A3B8;
}

.ai-shell-header--wide .ai-header-nav-zone {
  margin-left: auto;
}

.ai-shell-header--medium .ai-header-controls-zone {
  flex: 1 1 auto;
  justify-content: flex-end;
}

.ai-shell-header--compact .ai-header-controls-zone {
  flex: 1 1 0%;
  justify-content: flex-end;
}

.ai-header-model-selection {
  max-width: 100%;
  overflow: hidden;
}

.ai-header-locked-chip :deep(.v-chip__content) {
  min-width: 0;
  overflow: hidden;
}

.ai-header-seg-label {
  overflow: hidden;
  text-overflow: ellipsis;
}

.ai-more-thinking-chips {
  display: flex;
  flex-wrap: wrap;
  gap: 5px;
}

.ai-more-thinking-chip {
  cursor: pointer;
  transition:
    transform 160ms cubic-bezier(0.23, 1, 0.32, 1),
    background-color 160ms ease,
    border-color 160ms ease;
}
.ai-more-thinking-chip:active {
  transform: scale(0.97);
}

.ai-new-chat-btn {
  flex: 1 1 0;
  min-width: 0;
  overflow: hidden;
  transition:
    transform 160ms cubic-bezier(0.23, 1, 0.32, 1),
    box-shadow 180ms cubic-bezier(0.23, 1, 0.32, 1);
}
.ai-new-chat-btn:active {
  transform: scale(0.97);
}
.ai-new-chat-btn :deep(.v-btn__content) {
  min-width: 0;
  overflow: hidden;
}

.ai-sidebar-overlay-bar {
  background: var(--ai-surface);
  border-bottom-color: var(--ai-border) !important;
}

.ai-sidebar-footer {
  background: var(--ai-surface-subtle);
  border-top-color: var(--ai-border) !important;
  font-size: 11px !important;
  font-variant-numeric: tabular-nums;
}

.ai-conv-group-count {
  font-size: 10px;
  font-weight: 700;
  font-variant-numeric: tabular-nums;
  opacity: 0.72;
}

.ai-conv-title {
  line-height: 1.3;
  color: var(--ai-text-primary);
}

.ai-conv-preview {
  font-size: 11px !important;
  line-height: 1.3;
  margin-top: 2px;
}

.ai-conv-meta {
  font-size: 10px !important;
  line-height: 1.25;
  margin-top: 3px;
  font-variant-numeric: tabular-nums;
}

.ai-conv-msg-count {
  font-weight: 600;
}

.ai-sidebar-scrim {
  position: absolute;
  inset: 0;
  z-index: 25;
  background: rgba(2, 6, 23, 0.44);
  backdrop-filter: blur(2px);
  -webkit-backdrop-filter: blur(2px);
}

.ai-messages-inner {
  width: 100%;
  max-width: 920px;
  margin: 0 auto;
  transition: max-width 200ms cubic-bezier(0.23, 1, 0.32, 1);
}

.ai-messages-inner--expanded {
  max-width: 100%;
}

.ai-composer-inner {
  width: 100%;
  max-width: 920px;
  margin: 0 auto;
}

.ai-welcome-heading {
  color: var(--ai-text-primary);
  letter-spacing: -0.015em;
}

.ai-welcome-sub {
  max-width: 480px;
  line-height: 1.5;
}

.ai-quick-prompt-title {
  color: var(--ai-text-primary);
  overflow-wrap: anywhere;
  word-break: break-word;
}

.ai-quick-prompt-desc {
  overflow-wrap: anywhere;
  word-break: break-word;
  display: -webkit-box;
  -webkit-line-clamp: 2;
  -webkit-box-orient: vertical;
  overflow: hidden;
  line-height: 1.45;
}

.ai-scroll-bottom-btn {
  position: absolute;
  bottom: 14px;
  right: 16px;
  left: auto;
  z-index: 15;
  transition:
    transform 160ms cubic-bezier(0.23, 1, 0.32, 1),
    opacity 160ms cubic-bezier(0.23, 1, 0.32, 1);
}

.ai-scroll-bottom-btn:active {
  transform: scale(0.97);
}

.ai-composer-textarea :deep(.v-field) {
  padding: 0 !important;
  background: transparent !important;
}

.ai-composer-textarea :deep(.v-field__input) {
  padding: 10px 14px 4px !important;
  min-height: 40px !important;
  font-size: 0.9rem;
  line-height: 1.5;
  color: var(--ai-text-primary);
}

.ai-composer-textarea :deep(textarea::placeholder) {
  color: var(--ai-text-muted);
  opacity: 0.85;
}

.ai-composer-btn {
  transition:
    transform 160ms cubic-bezier(0.23, 1, 0.32, 1),
    background-color 180ms cubic-bezier(0.23, 1, 0.32, 1),
    box-shadow 180ms cubic-bezier(0.23, 1, 0.32, 1);
}
.ai-composer-btn:active {
  transform: scale(0.97);
}

@media (hover: hover) and (pointer: fine) {
  .ai-composer-btn:hover:not(:disabled) {
    transform: translateY(-1px);
  }
  .ai-composer-btn:active:not(:disabled) {
    transform: scale(0.97);
  }
}

.ai-excel-chip-bar {
  background: rgba(16, 185, 129, 0.08);
  border-color: rgba(16, 185, 129, 0.28) !important;
}

.ai-dialog-pop-enter-active,
.ai-dialog-pop-leave-active {
  transition:
    opacity 200ms cubic-bezier(0.23, 1, 0.32, 1),
    transform 220ms cubic-bezier(0.23, 1, 0.32, 1);
}
.ai-dialog-pop-enter-from,
.ai-dialog-pop-leave-to {
  opacity: 0;
  transform: scale(0.95) translateY(10px);
}

.ai-sidebar-slide-enter-active,
.ai-sidebar-slide-leave-active {
  transition:
    opacity 180ms cubic-bezier(0.23, 1, 0.32, 1),
    transform 200ms cubic-bezier(0.23, 1, 0.32, 1);
}
.ai-sidebar-slide-enter-from,
.ai-sidebar-slide-leave-to {
  opacity: 0;
  transform: translateX(-14px);
}

.ai-pill-pop-enter-active,
.ai-pill-pop-leave-active {
  transition:
    opacity 160ms cubic-bezier(0.23, 1, 0.32, 1),
    transform 180ms cubic-bezier(0.23, 1, 0.32, 1);
}
.ai-pill-pop-enter-from,
.ai-pill-pop-leave-to {
  opacity: 0;
  transform: translateY(8px) scale(0.95);
}

@media (prefers-reduced-motion: reduce) {
  .ai-messages-inner,
  .ai-more-thinking-chip,
  .ai-conv-item,
  .ai-conv-del-btn,
  .ai-quick-prompt-card,
  .ai-scroll-bottom-btn,
  .ai-composer-btn,
  .ai-new-chat-btn,
  .ai-dialog-pop-enter-active,
  .ai-dialog-pop-leave-active,
  .ai-sidebar-slide-enter-active,
  .ai-sidebar-slide-leave-active,
  .ai-pill-pop-enter-active,
  .ai-pill-pop-leave-active {
    transition: opacity 160ms ease, background-color 160ms ease, border-color 160ms ease !important;
    transform: none !important;
  }
}

.ai-pending-att-card {
  background: var(--ai-surface, rgba(66, 165, 245, 0.08));
  border-color: var(--ai-border-strong, rgba(66, 165, 245, 0.28)) !important;
}

.ai-pending-thumb {
  width: 40px;
  height: 40px;
  background: rgba(66, 165, 245, 0.14);
}

.ai-pending-thumb-img {
  width: 100%;
  height: 100%;
  object-fit: cover;
  display: block;
}
</style>
