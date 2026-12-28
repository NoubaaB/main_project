<template>
  <div
    class="ai-msg-row d-flex ga-2 ga-sm-3 mb-4 mb-sm-5"
    :class="[
      isUser ? 'justify-end ai-msg-row--user' : 'justify-start ai-msg-row--assistant',
      {
        'ai-msg-row--selected': isSelected,
        'ai-msg-row--box-expanded': !isUser && isBoxExpanded,
        'ai-msg-row--dark': isDark,
        'ai-msg-row--streaming': Boolean(message.isStreaming),
      }
    ]"
    @click="handleRowClick"
  >
    <!-- Multi-Select Checkbox -->
    <div v-if="multiSelectMode" class="d-flex align-start pt-2 flex-shrink-0" @click.stop>
      <v-checkbox
        :model-value="isSelected"
        color="#42A5F5"
        density="compact"
        hide-details
        @update:model-value="$emit('toggle-select', message)"
      />
    </div>

    <!-- Message Column -->
    <div
      class="ai-msg-col d-flex flex-column"
      :class="isUser ? 'align-end ai-msg-col--user' : 'align-start ai-msg-col--assistant'"
    >
      <!-- User Meta Header (Speaker + Timestamp) -->
      <div
        v-if="isUser"
        class="ai-user-meta d-flex align-center justify-end flex-wrap ga-2 mb-1 px-1 text-caption"
      >
        <span class="ai-user-meta-name font-weight-semibold">
          {{ userName || $t('you') }}
        </span>
        <span
          v-if="formattedDateTime"
          class="ai-msg-timestamp d-inline-flex align-center ga-1"
          :title="fullDateTimeTitle"
        >
          <span class="ai-meta-dot" aria-hidden="true"></span>
          <span>{{ formattedDateTime }}</span>
        </span>
      </div>

      <!-- Bubble / Assistant Surface Card -->
      <v-card
        class="ai-msg ai-msg-card w-100"
        :class="[
          isUser
            ? 'ai-msg-card--user'
            : [
                'ai-msg-card--assistant border',
                { 'ai-msg-card--box-expanded': isBoxExpanded },
              ],
          { 'ai-msg-card--selected': isSelected }
        ]"
        elevation="0"
      >
        <!-- ═══════════ USER MESSAGE CONTENT ═══════════ -->
        <template v-if="isUser">
          <!-- Reply Quote Reference -->
          <div
            v-if="resolvedReply"
            class="ai-reply-quote ai-reply-quote--user rounded-lg pa-2 pa-sm-3 mb-3 cursor-pointer d-flex align-start ga-2"
            @click.stop="$emit('scroll-to', resolvedReply.id)"
          >
            <v-icon size="14" color="white" class="mt-1 flex-shrink-0">mdi-reply</v-icon>
            <div class="min-w-0 flex-grow-1">
              <div class="text-caption font-weight-bold">
                {{ $t('in_reply_to') }} · {{ resolvedReply.role === 'user' ? (userName || $t('you')) : $t('ai_assistant') }}
              </div>
              <div class="text-caption text-truncate opacity-90">
                {{ resolvedReply.content }}
              </div>
            </div>
          </div>

          <!-- Excel Attachment Pill on User Message -->
          <div
            v-if="message.excel_meta"
            class="ai-user-excel-pill d-inline-flex align-center flex-wrap ga-2 px-3 py-2 rounded-lg mb-3"
          >
            <v-icon size="16" color="white">mdi-microsoft-excel</v-icon>
            <span class="text-caption font-weight-bold text-white text-truncate" style="max-width: 220px;">
              {{ message.excel_meta.file_name }}
            </span>
            <v-chip size="x-small" color="white" variant="tonal" class="text-white font-weight-bold ai-tabular">
              {{ $t('rows_found', { count: message.excel_meta.total_rows || 0 }) }}
            </v-chip>
          </div>

          <!-- Multimodal Attachments Gallery on User Message -->
          <div
            v-if="userAttachments.length > 0"
            class="d-flex flex-wrap ga-2"
            :class="{ 'mb-2': userImageAttachments.length > 0, 'mb-3': userImageAttachments.length === 0 && Boolean(message.content) }"
          >
            <template v-for="att in userAttachments" :key="att.uuid || att.id">
              <!-- Image Thumbnail Card -->
              <div
                v-if="att.kind === 'image'"
                class="ai-user-att-thumb rounded-lg overflow-hidden cursor-pointer position-relative"
                :title="att.original_name"
                @click.stop="$emit('preview-attachment', att)"
              >
                <img
                  v-if="getAttachmentPreview(att)"
                  :src="getAttachmentPreview(att)"
                  :alt="att.original_name"
                  class="ai-user-att-thumb-img"
                />
                <div v-else class="ai-user-att-thumb-placeholder d-flex align-center justify-center">
                  <v-progress-circular indeterminate size="18" width="2" color="white" />
                </div>
                <div class="ai-user-att-thumb-badge text-truncate">
                  {{ att.original_name }}
                </div>
              </div>

              <!-- Spreadsheet / PDF / Document Pill Card -->
              <div
                v-else
                class="ai-user-att-pill d-inline-flex align-center ga-2 px-3 py-2 rounded-lg cursor-pointer"
                :title="att.original_name"
                @click.stop="$emit('preview-attachment', att)"
              >
                <v-icon size="16" color="white" class="flex-shrink-0">{{ attachmentIcon(att.kind) }}</v-icon>
                <span class="text-caption font-weight-bold text-white text-truncate" style="max-width: 185px;">
                  {{ att.original_name }}
                </span>
                <v-chip
                  v-if="attachmentBadge(att)"
                  size="x-small"
                  color="white"
                  variant="tonal"
                  class="text-white font-weight-bold ai-tabular flex-shrink-0"
                >
                  {{ attachmentBadge(att) }}
                </v-chip>
              </div>
            </template>
          </div>

          <!-- Quick Extract-to-ERP-Form action on User Messages containing Images -->
          <div
            v-if="userImageAttachments.length > 0"
            class="d-flex justify-end"
            :class="{ 'mb-2': Boolean(message.content) }"
          >
            <v-btn
              type="button"
              size="x-small"
              color="white"
              variant="tonal"
              rounded="pill"
              prepend-icon="mdi-file-document-edit-outline"
              class="text-white text-none font-weight-bold"
              :loading="store.imageExtractionAnalyzing"
              @click.stop="$emit('extract-from-attachments', { attachments: userImageAttachments, message })"
            >
              {{ $t('ai_img_extract_quick_btn') }}
            </v-btn>
          </div>

          <div
            v-if="message.content"
            class="text-body-2 ai-user-text"
            :class="{ 'ai-msg-rtl': isArabicRtl }"
            :dir="isArabicRtl ? 'rtl' : 'auto'"
          >
            {{ message.content }}
          </div>
        </template>

        <!-- ═══════════ ASSISTANT MESSAGE CARD ═══════════ -->
        <template v-else>
          <!-- Clean Integrated Header Metadata Bar -->
          <div class="ai-msg-topbar d-flex align-center justify-space-between ga-2 pb-3 mb-3 border-b">
            <!-- Left: Compact AI Avatar, Identity, Timestamp & Concise Pills -->
            <div class="ai-topbar-left d-flex align-center flex-wrap ga-2 min-w-0 flex-grow-1">
              <div class="d-inline-flex align-center ga-2 min-w-0 flex-shrink-0">
                <div
                  class="ai-msg-avatar-inline d-flex align-center justify-center flex-shrink-0"
                  :class="{ 'ai-msg-avatar-inline--streaming': message.isStreaming }"
                >
                  <v-icon size="15" color="white">
                    {{ message.isStreaming ? 'mdi-robot-excited-outline' : 'mdi-robot-outline' }}
                  </v-icon>
                </div>
                <span class="ai-assistant-name text-caption font-weight-bold text-no-wrap">
                  {{ $t('ai_assistant') }}
                </span>
                <span
                  v-if="formattedDateTime"
                  class="ai-msg-timestamp d-inline-flex align-center ga-1 text-no-wrap"
                  :title="fullDateTimeTitle"
                >
                  <span class="ai-meta-dot" aria-hidden="true"></span>
                  <span>{{ formattedDateTime }}</span>
                </span>
              </div>

              <!-- Secondary Metadata Pills (Model, Thinking Level, Status, Trace Shortcuts) -->
              <div class="ai-topbar-pills d-flex align-center flex-wrap ga-1 min-w-0">
                <span
                  v-if="message.model_id && showModelChip"
                  class="ai-meta-pill ai-meta-pill--model text-truncate"
                  :title="message.model_id"
                >
                  {{ formatModelShort(message.model_id) }}
                </span>

                <span
                  v-if="thinkingModeBadge"
                  class="ai-meta-pill ai-meta-pill--accent d-inline-flex align-center ga-1"
                >
                  <v-icon size="12" color="#42A5F5">{{ thinkingModeBadge.icon }}</v-icon>
                  <span>{{ thinkingModeBadge.label }}</span>
                </span>

                <v-chip
                  v-if="message.stage === 'aborted' && !message.isStreaming"
                  size="x-small"
                  color="warning"
                  variant="tonal"
                  class="font-weight-bold"
                  prepend-icon="mdi-stop-circle-outline"
                >
                  {{ $t('ai_generation_stopped') }}
                </v-chip>

                <v-chip
                  v-else-if="message.stage === 'error' && !message.isStreaming"
                  size="x-small"
                  color="error"
                  variant="tonal"
                  class="font-weight-bold"
                  prepend-icon="mdi-alert-circle-outline"
                >
                  {{ $t('ai_generation_failed') }}
                </v-chip>

                <button
                  v-if="toolCallsList.length > 0"
                  type="button"
                  class="ai-meta-pill ai-meta-pill--interactive d-inline-flex align-center ga-1"
                  @click.stop="revealToolTraceAccordion"
                >
                  <v-icon size="12" color="#42A5F5">mdi-toolbox-outline</v-icon>
                  <span>{{ $t('ai_tools_badge', { count: toolCallsList.length }) }}</span>
                </button>

                <button
                  v-if="canViewSql && sqlQueriesList.length > 0"
                  type="button"
                  class="ai-meta-pill ai-meta-pill--interactive d-inline-flex align-center ga-1"
                  @click.stop="revealSqlAccordion"
                >
                  <v-icon size="12" color="#42A5F5">mdi-database-search-outline</v-icon>
                  <span>{{ $t('ai_sql_badge', { count: sqlQueriesList.length }) }}</span>
                </button>

                <span
                  v-if="hasUiComponents"
                  class="ai-meta-pill ai-meta-pill--accent d-inline-flex align-center ga-1"
                >
                  <v-icon size="12" color="#42A5F5">mdi-widgets-outline</v-icon>
                  <span>{{ $t('ai_ui_badge', { count: message.ui_components.length }) }}</span>
                </span>

                <span
                  v-if="isBoxExpanded"
                  class="ai-meta-pill ai-meta-pill--solid d-inline-flex align-center"
                >
                  {{ $t('ai_message_box_expanded') }}
                </span>
              </div>
            </div>

            <!-- Right: Expand Box + Smooth Fold/Unfold Controls -->
            <div class="ai-topbar-controls d-flex align-center ga-1 flex-shrink-0">
              <v-btn
                type="button"
                size="x-small"
                :variant="isBoxExpanded ? 'flat' : 'tonal'"
                color="#42A5F5"
                rounded="pill"
                class="ai-msg-expand-btn ai-pressable text-none font-weight-bold"
                :class="{ 'text-white': isBoxExpanded }"
                :title="isBoxExpanded ? $t('ai_collapse_message_box') : $t('ai_expand_message_box')"
                :aria-label="isBoxExpanded ? $t('ai_collapse_message_box') : $t('ai_expand_message_box')"
                :aria-pressed="String(isBoxExpanded)"
                @click.stop="handleToggleBoxExpand"
              >
                <v-icon size="14">{{ isBoxExpanded ? 'mdi-arrow-collapse' : 'mdi-arrow-expand' }}</v-icon>
                <span class="ai-expand-btn-label ms-1">
                  {{ isBoxExpanded ? $t('ai_collapse_message_box') : $t('ai_expand_message_box') }}
                </span>
              </v-btn>

              <v-btn
                type="button"
                icon
                size="x-small"
                variant="tonal"
                color="#42A5F5"
                rounded="lg"
                class="ai-msg-fold-btn ai-pressable"
                :title="isBodyCollapsed ? $t('ai_unfold_message') : $t('ai_fold_message')"
                :aria-label="isBodyCollapsed ? $t('ai_unfold_message') : $t('ai_fold_message')"
                :aria-expanded="String(!isBodyCollapsed)"
                @click.stop="toggleBodyCollapsed"
              >
                <v-icon
                  size="16"
                  class="ai-chevron-rotatable"
                  :class="{ 'ai-chevron-rotatable--open': !isBodyCollapsed }"
                >
                  mdi-chevron-down
                </v-icon>
              </v-btn>
            </div>
          </div>

          <!-- Compact Folded Preview Strip when Body is Collapsed -->
          <div
            v-if="isBodyCollapsed"
            class="ai-msg-folded-bar d-flex align-center justify-space-between ga-2 rounded-xl px-3 py-2 cursor-pointer"
            role="button"
            tabindex="0"
            :aria-expanded="String(!isBodyCollapsed)"
            @click.stop="toggleBodyCollapsed"
            @keydown.enter.space.prevent.stop="toggleBodyCollapsed"
          >
            <div class="d-flex align-center ga-2 min-w-0">
              <v-icon size="15" color="#42A5F5" class="flex-shrink-0">mdi-unfold-more-horizontal</v-icon>
              <span class="text-caption ai-muted-text text-truncate">
                {{ foldedPreviewText || $t('ai_message_folded_hint') }}
              </span>
            </div>
            <span class="text-caption font-weight-bold flex-shrink-0" style="color: #42A5F5;">
              {{ $t('ai_unfold_message') }}
            </span>
          </div>

          <!-- Collapsible Assistant Message Body (NO .d-flex on v-show element!) -->
          <v-expand-transition>
            <div v-show="!isBodyCollapsed" class="ai-msg-body-collapse">
              <div class="ai-msg-body-inner">
                <!-- Reply Quote Chip on Assistant Message -->
                <div
                  v-if="resolvedReply"
                  class="ai-reply-quote rounded-lg pa-2 pa-sm-3 mb-3 cursor-pointer d-flex align-start ga-2"
                  @click.stop="$emit('scroll-to', resolvedReply.id)"
                >
                  <v-icon size="14" color="#42A5F5" class="mt-1 flex-shrink-0">mdi-reply</v-icon>
                  <div class="min-w-0 flex-grow-1">
                    <div class="text-caption font-weight-bold" style="color: #42A5F5;">
                      {{ $t('in_reply_to') }} · {{ resolvedReply.role === 'user' ? (userName || $t('you')) : $t('ai_assistant') }}
                    </div>
                    <div class="text-caption ai-muted-text text-truncate">
                      {{ resolvedReply.content }}
                    </div>
                  </div>
                </div>

                <!-- Live Stage Indicator Pill while Working -->
                <div
                  v-if="message.isStreaming && stageText"
                  class="d-flex align-center ga-2 mb-3"
                >
                  <span class="ai-live-stage-pill d-inline-flex align-center ga-2 text-caption font-weight-semibold">
                    <span class="ai-live-pulse-dot" aria-hidden="true"></span>
                    <span>{{ stageText }}</span>
                  </span>
                </div>

                <!-- 1) Chain of Thought (CoT) Collapsible Card (Gated on ai.view_thinking) -->
                <template v-if="canViewThinking">
                  <!-- Waiting for first CoT token -->
                  <AiSkeletonLoaders
                    v-if="message.isStreaming && message.isThinking && !message.reasoning"
                    variant="cot"
                  />

                  <!-- Live or Completed CoT Accordion -->
                  <div
                    v-else-if="message.reasoning"
                    class="ai-cot-panel ai-collapsible-card rounded-xl mb-3"
                    :class="{ 'ai-cot-panel--streaming': message.isThinking }"
                  >
                    <div
                      class="ai-cot-header d-flex align-center justify-space-between cursor-pointer ga-2 px-3 py-2"
                      role="button"
                      tabindex="0"
                      :aria-expanded="String(!isThinkingCollapsed)"
                      @click.stop="toggleThinkingCollapse"
                      @keydown.enter.space.prevent.stop="toggleThinkingCollapse"
                    >
                      <div class="d-flex align-center flex-wrap ga-2 min-w-0">
                        <span
                          v-if="message.isThinking"
                          class="ai-live-pulse-dot flex-shrink-0"
                          aria-hidden="true"
                        ></span>
                        <v-icon
                          v-else
                          size="15"
                          color="#42A5F5"
                          class="flex-shrink-0"
                        >
                          mdi-head-lightbulb-outline
                        </v-icon>
                        <span class="ai-collapsible-title text-caption font-weight-bold">
                          {{
                            message.isThinking
                              ? $t('thinking_process_live')
                              : (formattedThinkingDuration
                                  ? $t('thought_for_duration', { seconds: formattedThinkingDuration })
                                  : $t('reasoning_process'))
                          }}
                        </span>
                        <span
                          v-if="thinkingModeBadge"
                          class="ai-meta-pill ai-meta-pill--accent d-inline-flex align-center ga-1 flex-shrink-0"
                        >
                          <v-icon size="11" color="#42A5F5">{{ thinkingModeBadge.icon }}</v-icon>
                          <span>{{ thinkingModeBadge.label }}</span>
                        </span>
                      </div>
                      <div class="d-inline-flex align-center ga-1 flex-shrink-0 ai-collapsible-toggle-cue">
                        <span class="ai-collapsible-toggle-text text-caption font-weight-medium">
                          {{ isThinkingCollapsed ? $t('show_thoughts') : $t('hide_thoughts') }}
                        </span>
                        <v-icon
                          size="16"
                          color="#42A5F5"
                          class="ai-chevron-rotatable"
                          :class="{ 'ai-chevron-rotatable--open': !isThinkingCollapsed }"
                        >
                          mdi-chevron-down
                        </v-icon>
                      </div>
                    </div>

                    <v-expand-transition>
                      <div v-show="!isThinkingCollapsed" class="ai-cot-body-wrap">
                        <div class="px-3 pb-3 pt-2 border-t ai-collapsible-divider">
                          <pre class="ai-cot-pre">{{ message.reasoning }}<span v-if="message.isThinking" class="ai-stream-caret"></span></pre>
                        </div>
                      </div>
                    </v-expand-transition>
                  </div>
                </template>

                <!-- Restricted role (ai.view_thinking = false) live thinking pill -->
                <div
                  v-else-if="message.isStreaming && message.isThinking"
                  class="ai-collapsible-card d-flex align-center ga-2 px-3 py-2 rounded-xl border mb-3"
                >
                  <span class="ai-live-pulse-dot flex-shrink-0" aria-hidden="true"></span>
                  <span class="text-caption font-weight-medium" style="color: #42A5F5;">
                    {{ $t('thinking_in_progress') }}
                  </span>
                </div>

                <!-- 1.5) Native Tool Execution Trace Collapsible Card -->
                <div
                  v-if="toolCallsList.length > 0"
                  class="ai-tool-trace-panel ai-collapsible-card rounded-xl border mb-3"
                  :class="{ 'ai-tool-trace-panel--running': runningToolsCount > 0 }"
                >
                  <div
                    class="ai-tool-trace-header d-flex align-center justify-space-between ga-2 cursor-pointer px-3 py-2"
                    role="button"
                    tabindex="0"
                    :aria-expanded="String(!toolTraceCollapsed)"
                    @click.stop="toggleToolTraceCollapsed"
                    @keydown.enter.space.prevent.stop="toggleToolTraceCollapsed"
                  >
                    <div class="d-flex align-center flex-wrap ga-2 min-w-0">
                      <span
                        v-if="runningToolsCount > 0"
                        class="ai-live-pulse-dot flex-shrink-0"
                        aria-hidden="true"
                      ></span>
                      <div
                        v-else
                        class="ai-tool-header-icon d-flex align-center justify-center flex-shrink-0"
                      >
                        <v-icon size="13" color="#42A5F5">mdi-toolbox-outline</v-icon>
                      </div>
                      <span class="ai-collapsible-title text-caption font-weight-bold text-truncate">
                        {{ $t('ai_tools_trace_title') }}
                        <span class="ai-tabular opacity-80">({{ toolCallsList.length }})</span>
                      </span>
                      <v-chip
                        v-if="runningToolsCount > 0"
                        size="x-small"
                        color="#42A5F5"
                        variant="tonal"
                        class="font-weight-bold ai-tabular"
                      >
                        {{ $t('ai_tools_running', { count: runningToolsCount }) }}
                      </v-chip>
                      <template v-else-if="toolTraceCollapsed">
                        <span
                          v-if="succeededToolsCount > 0"
                          class="ai-tool-summary-dot ai-tool-summary-dot--success d-inline-flex align-center ga-1 text-caption ai-tabular"
                        >
                          <v-icon size="12" color="success">mdi-check-circle-outline</v-icon>
                          <span>{{ succeededToolsCount }}</span>
                        </span>
                        <span
                          v-if="failedToolsCount > 0"
                          class="ai-tool-summary-dot ai-tool-summary-dot--error d-inline-flex align-center ga-1 text-caption ai-tabular"
                        >
                          <v-icon size="12" color="error">mdi-alert-circle-outline</v-icon>
                          <span>{{ failedToolsCount }}</span>
                        </span>
                      </template>
                    </div>
                    <v-icon
                      size="17"
                      color="#42A5F5"
                      class="ai-chevron-rotatable flex-shrink-0"
                      :class="{ 'ai-chevron-rotatable--open': !toolTraceCollapsed }"
                    >
                      mdi-chevron-down
                    </v-icon>
                  </div>

                  <!-- CRITICAL: No .d-flex or display:!important on v-show element -->
                  <v-expand-transition>
                    <div v-show="!toolTraceCollapsed" class="ai-tool-trace-collapse-body">
                      <div class="px-3 pb-3 pt-2 border-t ai-collapsible-divider ai-tool-trace-list d-flex flex-column ga-2">
                        <div
                          v-for="(tc, idx) in toolCallsList"
                          :key="tc.tool_call_id || tc.id || ('tc-' + idx)"
                          class="ai-tool-trace-item rounded-xl border pa-2 pa-sm-3"
                        >
                          <div class="d-flex align-center justify-space-between flex-wrap ga-2">
                            <div class="d-flex align-center flex-wrap ga-2 min-w-0 flex-grow-1">
                              <span
                                v-if="tc.status === 'running'"
                                class="ai-live-pulse-dot flex-shrink-0"
                                aria-hidden="true"
                              ></span>
                              <v-icon
                                v-else
                                size="15"
                                :color="toolStatusColor(tc.status)"
                                class="flex-shrink-0"
                              >
                                {{ toolStatusIcon(tc.status) }}
                              </v-icon>
                              <span class="text-caption font-weight-bold ai-tool-name">
                                {{ formatToolName(tc.tool_name) }}
                              </span>
                              <v-chip
                                size="x-small"
                                color="#42A5F5"
                                variant="outlined"
                                class="font-weight-medium flex-shrink-0 ai-tabular"
                              >
                                {{ $t('ai_tool_round', { round: tc.round_number || 1 }) }}
                              </v-chip>
                            </div>

                            <div class="d-flex align-center flex-wrap ga-2 flex-shrink-0">
                              <span
                                v-if="tc.row_count !== null && tc.row_count !== undefined"
                                class="text-caption ai-muted-text ai-tabular"
                              >
                                {{ $t('ai_tool_rows_count', { count: tc.row_count }) }}
                              </span>
                              <span
                                v-if="tc.duration_ms !== null && tc.duration_ms !== undefined"
                                class="text-caption ai-muted-text ai-tabular"
                              >
                                {{ $t('ai_tool_duration_ms', { ms: tc.duration_ms }) }}
                              </span>
                              <v-chip
                                size="x-small"
                                :color="toolStatusColor(tc.status)"
                                variant="tonal"
                                class="font-weight-bold"
                              >
                                {{ formatToolStatus(tc.status) }}
                              </v-chip>
                            </div>
                          </div>

                          <div
                            v-if="extractSafeToolMeta(tc).hasMeta"
                            class="d-flex align-center flex-wrap ga-2 mt-2"
                          >
                            <v-chip
                              v-for="tbl in extractSafeToolMeta(tc).tables"
                              :key="'tbl-' + tbl"
                              size="x-small"
                              color="#42A5F5"
                              variant="tonal"
                              class="ai-tool-meta-chip"
                              prepend-icon="mdi-table"
                            >
                              {{ tbl }}
                            </v-chip>
                            <v-chip
                              v-if="extractSafeToolMeta(tc).scope"
                              size="x-small"
                              color="#42A5F5"
                              variant="outlined"
                              class="ai-tool-meta-chip"
                            >
                              {{ $t('scope') }}: {{ extractSafeToolMeta(tc).scope }}
                            </v-chip>
                            <v-chip
                              v-if="canViewSql && extractSafeToolMeta(tc).columnsPreview"
                              size="x-small"
                              color="grey"
                              variant="tonal"
                              class="ai-tool-meta-chip"
                              prepend-icon="mdi-view-column-outline"
                            >
                              {{ $t('columns') }}: {{ extractSafeToolMeta(tc).columnsPreview }}
                            </v-chip>
                            <v-chip
                              v-for="uiType in extractSafeToolMeta(tc).uiTypes"
                              :key="'ui-' + uiType"
                              size="x-small"
                              color="#42A5F5"
                              variant="tonal"
                              class="ai-tool-meta-chip"
                              prepend-icon="mdi-widgets-outline"
                            >
                              {{ uiType }}
                            </v-chip>
                          </div>

                          <div
                            v-if="tc.error_message && shouldDisplayToolError(tc.error_message)"
                            class="ai-tool-error-box text-caption mt-2 pa-2 rounded-lg"
                          >
                            {{ sanitizeErrorText(tc.error_message) }}
                          </div>
                        </div>
                      </div>
                    </div>
                  </v-expand-transition>
                </div>

                <!-- 2) Live Markdown Answer Streaming & Synthesis Skeleton -->
                <AiSkeletonLoaders
                  v-if="message.isStreaming && !message.isThinking && !visibleContent && !hasUiComponents"
                  :variant="message.stage === 'synthesizing' ? 'chart' : 'answer'"
                  :chart-height="220"
                />

                <div
                  v-else-if="visibleContent"
                  class="ai-markdown-wrap"
                  :class="{ 'ai-msg-rtl': isArabicRtl }"
                  :dir="isArabicRtl ? 'rtl' : 'auto'"
                >
                  <div
                    class="ai-markdown"
                    v-html="sanitizedHtml"
                    @click="handleMarkdownClick"
                  ></div>
                  <span v-if="message.isStreaming && !message.isThinking" class="ai-stream-caret"></span>
                </div>

                <!-- Streaming Error Banner -->
                <v-alert
                  v-if="!message.isStreaming && message.stage === 'error' && errorDisplayText"
                  type="error"
                  variant="tonal"
                  density="compact"
                  rounded="xl"
                  border="start"
                  icon="mdi-alert-circle-outline"
                  class="ai-msg-alert text-caption"
                  :class="{ 'mt-3': Boolean(visibleContent) }"
                >
                  <div class="font-weight-bold mb-1">{{ $t('ai_generation_failed') }}</div>
                  <div>{{ errorDisplayText }}</div>
                  <div
                    v-if="message.vision_not_supported && message.available_vision_models?.length && store.canSelectModel"
                    class="d-flex flex-wrap ga-2 mt-2"
                  >
                    <v-btn
                      v-for="vm in message.available_vision_models"
                      :key="vm.id"
                      type="button"
                      size="x-small"
                      variant="flat"
                      color="#42A5F5"
                      rounded="pill"
                      prepend-icon="mdi-eye-outline"
                      class="text-white text-none font-weight-bold"
                      :loading="store.switchingModel"
                      @click.stop="store.selectAndLoadModel(vm.id)"
                    >
                      {{ $t('ai_switch_to_vision_model', { model: vm.label || vm.id }) }}
                    </v-btn>
                  </div>
                </v-alert>

                <!-- Streaming Synthesis Chart/Table Skeleton -->
                <AiSkeletonLoaders
                  v-if="message.isStreaming && !message.isThinking && visibleContent && message.stage === 'synthesizing' && !hasUiComponents"
                  variant="chart"
                  :chart-height="220"
                  class="mt-4"
                />

                <!-- 3) Dynamic Rendered UI Components (Charts, Tables, KPI Cards, Route Buttons, File Exports) -->
                <div v-if="hasUiComponents" class="mt-4 ai-dynamic-wrap">
                  <AiDynamicRenderer
                    :components="message.ui_components"
                    :loading="false"
                    :compact="!isBoxExpanded && compact"
                    :exporting-downloads="store.exportingDownloads"
                    @navigate="$emit('navigate', $event)"
                    @prompt="$emit('prompt', $event)"
                    @download-export="handleDownloadExport"
                    @table-exported="handleTableExported"
                  />
                </div>

                <!-- 4) Stage 4B / 4D / 4E / 4F / Data Entry Mutation Proposal Card OR Retired Legacy CRUD Card -->
                <v-card
                  v-if="isMutationProposal"
                  class="rounded-xl border pa-3 pa-sm-4 mt-4 ai-action-card ai-mutation-proposal-card"
                  :class="{
                    'ai-mutation-proposal-card--4b': Boolean(mutationProposal.executable) && !isChargesProposal && !isProductionProposal && !isShippingProposal && !isDataEntryProposal && !isTrashProposal,
                    'ai-mutation-proposal-card--charges': isChargesProposal,
                    'ai-mutation-proposal-card--production': isProductionProposal,
                    'ai-mutation-proposal-card--shippings': isShippingProposal,
                    'ai-mutation-proposal-card--data-entry': isDataEntryProposal,
                    'ai-mutation-proposal-card--soft-delete': isSoftDeleteProposal,
                    'ai-mutation-proposal-card--restore': isRestoreProposal,
                  }"
                  :dir="isCardRtl ? 'rtl' : 'auto'"
                  elevation="0"
                >
                  <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-3">
                    <div class="d-flex align-center ga-3 min-w-0">
                      <v-avatar
                        size="32"
                        rounded="lg"
                        :color="proposalAccentColor"
                        variant="tonal"
                        class="flex-shrink-0"
                      >
                        <v-icon size="18" :color="proposalAccentColor">
                          {{ isSoftDeleteProposal
                            ? 'mdi-trash-can-outline'
                            : (isRestoreProposal
                                ? 'mdi-restore'
                                : (isDataEntryProposal
                                    ? 'mdi-database-import-outline'
                                    : (isProductionProposal
                                        ? (mutationProposal.executable ? 'mdi-factory' : 'mdi-shield-check-outline')
                                        : (isShippingProposal
                                            ? (mutationProposal.executable ? 'mdi-truck-fast-outline' : 'mdi-shield-check-outline')
                                            : (isChargesProposal
                                                ? (mutationProposal.executable ? 'mdi-truck-check-outline' : 'mdi-shield-check-outline')
                                                : (mutationProposal.executable ? 'mdi-cog-sync-outline' : 'mdi-shield-check-outline')))))) }}
                        </v-icon>
                      </v-avatar>
                      <div class="min-w-0">
                        <div class="d-flex align-center flex-wrap ga-2">
                          <span class="text-subtitle-2 font-weight-bold" style="line-height: 1.25;">
                            {{ isSoftDeleteProposal
                              ? $t('ai_mutation_trash_soft_delete_title')
                              : (isRestoreProposal
                                  ? $t('ai_mutation_trash_restore_title')
                                  : (isDataEntryProposal ? $t('ai_mutation_data_entry_title') : $t('ai_mutation_card_title'))) }}
                          </span>
                          <v-chip
                            v-if="isSoftDeleteProposal"
                            size="x-small"
                            color="#D97706"
                            variant="flat"
                            class="font-weight-bold text-white"
                          >
                            <v-icon start size="11">mdi-restore-alert</v-icon>
                            {{ $t('ai_mutation_trash_recoverable_badge') }}
                          </v-chip>
                          <v-chip
                            v-else-if="mutationProposal.module_key"
                            size="x-small"
                            :color="proposalAccentColor"
                            variant="tonal"
                            class="font-weight-bold"
                          >
                            {{ mutationProposal.module_key }}
                          </v-chip>
                          <v-chip
                            v-if="mutationProposal.action_name || mutationProposal.operation_type"
                            size="x-small"
                            :color="proposalAccentColor"
                            variant="outlined"
                            class="font-weight-bold"
                          >
                            {{ mutationProposal.action_name || mutationProposal.operation_type }}
                          </v-chip>
                        </div>
                        <div class="text-caption ai-muted-text mt-1">
                          {{ isTrashProposal
                            ? (trashSummaryText || (isRestoreProposal ? $t('ai_mutation_trash_restore_banner_desc') : $t('ai_mutation_trash_soft_delete_banner_desc')))
                            : (isDataEntryProposal ? $t('ai_mutation_data_entry_subtitle') : (mutationProposal.domain_service || '—')) }}
                        </div>
                      </div>
                    </div>

                    <div class="d-flex align-center flex-wrap ga-2">
                      <v-chip
                        v-if="isDataEntryProposal && dataEntryBatch?.is_synthetic"
                        size="x-small"
                        color="#f59e0b"
                        variant="flat"
                        class="font-weight-bold text-white"
                      >
                        <v-icon start size="12">mdi-flask-outline</v-icon>
                        {{ $t('ai_mutation_data_entry_synthetic_badge') }}
                      </v-chip>
                      <v-chip
                        v-if="isDataEntryProposal && dataEntryBatchStatus === 'rolled_back'"
                        size="x-small"
                        color="#ef4444"
                        variant="flat"
                        class="font-weight-bold text-white"
                      >
                        <v-icon start size="12">mdi-undo-variant</v-icon>
                        {{ $t('ai_mutation_data_entry_rolled_back_badge') }}
                      </v-chip>
                      <v-chip
                        v-if="mutationProposal.risk_level"
                        size="x-small"
                        :color="mutationRiskColor"
                        variant="tonal"
                        class="font-weight-bold"
                      >
                        {{ mutationRiskLabel }}
                      </v-chip>
                      <v-chip
                        size="x-small"
                        :color="isDataEntryProposal && dataEntryBatchStatus ? dataEntryStatusColor : mutationStatusColor"
                        variant="flat"
                        class="font-weight-bold text-white"
                      >
                        {{ isDataEntryProposal && dataEntryBatchStatus ? dataEntryStatusLabel : mutationStatusLabel }}
                      </v-chip>
                    </div>
                  </div>

                  <!-- Governed Soft Delete / Trash Restore Inline Summary -->
                  <div v-if="isTrashProposal" class="mb-3">
                    <div class="d-flex align-center flex-wrap ga-2 mb-2">
                      <v-chip
                        v-if="trashEntityLabel"
                        size="x-small"
                        :color="proposalAccentColor"
                        variant="flat"
                        class="font-weight-bold text-white"
                      >
                        <v-icon start size="12">mdi-table</v-icon>
                        {{ trashEntityLabel }}
                      </v-chip>
                      <v-chip
                        v-if="trashAffectedDatesLabel"
                        size="x-small"
                        :color="proposalAccentColor"
                        variant="outlined"
                        class="font-weight-bold ai-mut-card-mono ai-tabular"
                        dir="ltr"
                      >
                        <v-icon start size="12">mdi-calendar-range</v-icon>
                        {{ trashAffectedDatesLabel }}
                      </v-chip>
                      <v-chip
                        v-if="trashTotalAmount !== null"
                        size="x-small"
                        :color="proposalAccentColor"
                        variant="tonal"
                        class="font-weight-bold ai-mut-card-mono ai-tabular"
                        dir="ltr"
                      >
                        <v-icon start size="12">mdi-cash-multiple</v-icon>
                        {{ formatChargeMoney(trashTotalAmount) }} {{ trashCurrency }}
                      </v-chip>
                    </div>

                    <div
                      v-if="trashPreviewRows.length > 0"
                      class="rounded-lg border pa-2 d-flex flex-column ga-1 ai-trash-inline-preview"
                    >
                      <div
                        v-for="(row, rIdx) in trashPreviewRows.slice(0, 3)"
                        :key="'t-inline-' + (row.id ?? rIdx)"
                        class="d-flex align-center justify-space-between ga-2 text-caption"
                      >
                        <span class="text-truncate">
                          <strong class="ai-mut-card-mono" dir="ltr">#{{ row.id ?? '—' }}</strong>
                          <span v-if="row.date" class="ms-1 ai-muted-text ai-mut-card-mono" dir="ltr">{{ row.date }}</span>
                          <span class="ms-1">{{ row.label }}</span>
                        </span>
                        <span v-if="row.amount !== null" class="font-weight-bold ai-mut-card-mono ai-tabular flex-shrink-0" dir="ltr">
                          {{ formatChargeMoney(row.amount) }} {{ row.currency || trashCurrency }}
                        </span>
                      </div>
                      <div v-if="trashPreviewRows.length > 3" class="text-caption ai-muted-text">
                        +{{ trashPreviewRows.length - 3 }} {{ $t('more') }}
                      </div>
                    </div>
                  </div>

                  <!-- AI Data Entry Batch Summary & Live Progress -->
                  <div v-if="isDataEntryProposal && dataEntryBatch" class="mb-3">
                    <v-alert
                      v-if="dataEntryBatch.is_synthetic"
                      color="#f59e0b"
                      variant="tonal"
                      density="compact"
                      rounded="lg"
                      icon="mdi-flask-outline"
                      class="mb-2 text-caption"
                    >
                      {{ $t('ai_mutation_data_entry_synthetic_warning') }}
                    </v-alert>

                    <v-alert
                      v-if="dataEntryBatchStatus === 'partial_completed'"
                      color="#f59e0b"
                      variant="tonal"
                      density="compact"
                      rounded="lg"
                      icon="mdi-alert-outline"
                      class="mb-2 text-caption"
                    >
                      {{ $t('ai_mutation_data_entry_partial_warning') }}
                    </v-alert>

                    <div class="d-flex align-center flex-wrap ga-2 mb-2">
                      <v-chip
                        v-if="dataEntryBatch.target_table"
                        size="x-small"
                        color="#42A5F5"
                        variant="flat"
                        class="font-weight-bold text-white ai-mut-card-mono"
                        dir="ltr"
                      >
                        <v-icon start size="12">mdi-table</v-icon>
                        {{ dataEntryBatch.target_table }}
                      </v-chip>

                      <v-chip
                        v-if="dataEntryBatch.source_type"
                        size="x-small"
                        color="#42A5F5"
                        variant="tonal"
                        class="font-weight-bold"
                      >
                        <v-icon start size="12">mdi-file-delimited-outline</v-icon>
                        {{ dataEntrySourceLabel }}
                      </v-chip>

                      <v-chip
                        v-if="dataEntryBatch.duplicate_policy"
                        size="x-small"
                        color="#42A5F5"
                        variant="outlined"
                        class="font-weight-bold"
                      >
                        <v-icon start size="12">mdi-content-duplicate</v-icon>
                        {{ dataEntryDuplicateLabel }}
                      </v-chip>

                      <v-chip
                        size="x-small"
                        color="#42A5F5"
                        variant="tonal"
                        class="font-weight-bold"
                      >
                        <span>{{ $t('ai_mutation_data_entry_total_rows') }}:</span>
                        <span class="ms-1 ai-mut-card-mono ai-tabular" dir="ltr">{{ formatChargeNum(dataEntryBatch.total_rows) }}</span>
                      </v-chip>

                      <v-chip
                        size="x-small"
                        color="#22c55e"
                        variant="tonal"
                        class="font-weight-bold"
                      >
                        <span>{{ $t('ai_mutation_data_entry_valid_rows') }}:</span>
                        <span class="ms-1 ai-mut-card-mono ai-tabular" dir="ltr">{{ formatChargeNum(dataEntryBatch.valid_rows) }}</span>
                      </v-chip>

                      <v-chip
                        v-if="Number(dataEntryBatch.invalid_rows) > 0"
                        size="x-small"
                        color="#ef4444"
                        variant="tonal"
                        class="font-weight-bold"
                      >
                        <span>{{ $t('ai_mutation_data_entry_invalid_rows') }}:</span>
                        <span class="ms-1 ai-mut-card-mono ai-tabular" dir="ltr">{{ formatChargeNum(dataEntryBatch.invalid_rows) }}</span>
                      </v-chip>
                    </div>

                    <!-- Live Chunk Progress Strip -->
                    <div
                      v-if="showDataEntryProgressStrip"
                      class="ai-data-entry-progress-card rounded-lg border pa-2 pa-sm-3 mb-2"
                    >
                      <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-1 text-caption">
                        <span class="font-weight-bold">
                          {{ $t('ai_mutation_data_entry_progress_chunks') }}:
                          <span class="ai-mut-card-mono ai-tabular" dir="ltr">
                            {{ formatChargeNum(dataEntryBatch.processed_chunks) }} / {{ formatChargeNum(dataEntryBatch.total_chunks) }}
                          </span>
                        </span>
                        <span class="font-weight-bold ai-mut-card-mono ai-tabular" dir="ltr">
                          {{ dataEntryProgressPct }}%
                        </span>
                      </div>
                      <v-progress-linear
                        :model-value="dataEntryProgressPct"
                        :color="dataEntryStatusColor"
                        :indeterminate="dataEntryBatchStatus === 'queued' && Number(dataEntryBatch.processed_chunks) === 0"
                        height="6"
                        rounded
                        class="mb-2"
                      />
                      <div class="d-flex align-center flex-wrap ga-2 text-caption">
                        <span class="font-weight-medium" style="color: #22c55e;">
                          {{ $t('ai_mutation_data_entry_inserted') }}:
                          <strong class="ai-mut-card-mono ai-tabular" dir="ltr">{{ formatChargeNum(dataEntryBatch.inserted_count) }}</strong>
                        </span>
                        <span v-if="Number(dataEntryBatch.updated_count) > 0" class="font-weight-medium" style="color: #42A5F5;">
                          {{ $t('ai_mutation_data_entry_updated') }}:
                          <strong class="ai-mut-card-mono ai-tabular" dir="ltr">{{ formatChargeNum(dataEntryBatch.updated_count) }}</strong>
                        </span>
                        <span v-if="Number(dataEntryBatch.skipped_count) > 0" class="font-weight-medium ai-muted-text">
                          {{ $t('ai_mutation_data_entry_skipped') }}:
                          <strong class="ai-mut-card-mono ai-tabular" dir="ltr">{{ formatChargeNum(dataEntryBatch.skipped_count) }}</strong>
                        </span>
                        <span v-if="Number(dataEntryBatch.failed_count) > 0" class="font-weight-medium" style="color: #ef4444;">
                          {{ $t('ai_mutation_data_entry_failed') }}:
                          <strong class="ai-mut-card-mono ai-tabular" dir="ltr">{{ formatChargeNum(dataEntryBatch.failed_count) }}</strong>
                        </span>
                        <span v-if="Number(dataEntryBatch.rolled_back_count) > 0" class="font-weight-medium" style="color: #ef4444;">
                          {{ $t('ai_mutation_data_entry_rolled_back_count') }}:
                          <strong class="ai-mut-card-mono ai-tabular" dir="ltr">{{ formatChargeNum(dataEntryBatch.rolled_back_count) }}</strong>
                        </span>
                      </div>
                    </div>
                  </div>

                  <!-- Charges Pilot Contextual Action Hint -->
                  <div v-if="isChargesProposal && chargesCardHint" class="mb-3">
                    <v-chip
                      size="small"
                      color="#42A5F5"
                      variant="tonal"
                      class="font-weight-medium ai-charges-hint-chip"
                    >
                      <v-icon start size="14" color="#42A5F5">mdi-truck-fast-outline</v-icon>
                      <span class="text-wrap">{{ chargesCardHint }}</span>
                    </v-chip>
                  </div>

                  <!-- Charges Pilot Financial Summary Pills -->
                  <div v-if="isChargesProposal && chargesFinancialSummary" class="mb-3">
                    <div class="d-flex align-center flex-wrap ga-2 mb-2">
                      <v-chip
                        v-if="chargesFinancialSummary.total_ttc !== undefined && chargesFinancialSummary.total_ttc !== null"
                        size="x-small"
                        color="#42A5F5"
                        variant="flat"
                        class="font-weight-bold text-white"
                      >
                        <v-icon start size="12">mdi-cash-multiple</v-icon>
                        <span>{{ $t('ai_mutation_charges_total_ttc') }}:</span>
                        <span class="ms-1 ai-mut-card-mono ai-tabular" dir="ltr">
                          {{ formatChargeMoney(chargesFinancialSummary.total_ttc) }} {{ chargesFinancialSummary.currency || 'MAD' }}
                        </span>
                      </v-chip>

                      <v-chip
                        v-if="chargesTotalWeight !== null"
                        size="x-small"
                        color="#42A5F5"
                        variant="tonal"
                        class="font-weight-bold"
                      >
                        <v-icon start size="12">mdi-scale</v-icon>
                        <span>{{ $t('ai_mutation_charges_total_weight') }}:</span>
                        <span class="ms-1 ai-mut-card-mono ai-tabular" dir="ltr">
                          {{ formatChargeNum(chargesTotalWeight) }} Kg
                        </span>
                      </v-chip>

                      <v-chip
                        size="x-small"
                        :color="chargesDraftStateColor"
                        variant="tonal"
                        class="font-weight-bold"
                      >
                        <v-icon start size="12">mdi-file-document-edit-outline</v-icon>
                        {{ chargesDraftStateLabel }}
                      </v-chip>

                      <v-chip
                        size="x-small"
                        color="#42A5F5"
                        variant="outlined"
                        class="font-weight-bold"
                      >
                        <v-icon start size="12">mdi-calculator-variant-outline</v-icon>
                        {{ $t('ai_mutation_charges_server_recomputed_badge') }}
                      </v-chip>

                      <v-chip
                        v-if="chargesHighValueExceeded"
                        size="x-small"
                        color="error"
                        variant="tonal"
                        class="font-weight-bold"
                      >
                        <v-icon start size="12">mdi-alert-decagram-outline</v-icon>
                        {{ $t('ai_mutation_charges_high_value_badge') }}
                      </v-chip>
                    </div>

                    <div class="ai-charges-notice-bar rounded-lg border px-3 py-2 text-caption d-flex align-start ga-2">
                      <v-icon size="15" color="#42A5F5" class="mt-0 flex-shrink-0">mdi-shield-check-outline</v-icon>
                      <span class="ai-muted-text">{{ $t('ai_mutation_charges_no_ledger_notice') }}</span>
                    </div>
                  </div>

                  <!-- Production Stage Contextual Action Hint -->
                  <div v-if="isProductionProposal && productionCardHint" class="mb-3">
                    <v-chip
                      size="small"
                      color="#00897B"
                      variant="tonal"
                      class="font-weight-medium ai-production-hint-chip"
                    >
                      <v-icon start size="14" color="#00897B">mdi-factory</v-icon>
                      <span class="text-wrap">{{ productionCardHint }}</span>
                    </v-chip>
                  </div>

                  <!-- Production Stage Summary & Equilibrium Pills -->
                  <div v-if="isProductionProposal && productionSummary" class="mb-3">
                    <div class="d-flex align-center flex-wrap ga-2 mb-2">
                      <v-chip
                        v-if="productionTotalWeight !== null"
                        size="x-small"
                        color="#00897B"
                        variant="flat"
                        class="font-weight-bold text-white"
                      >
                        <v-icon start size="12">mdi-scale</v-icon>
                        <span>{{ $t('ai_mutation_production_total_weight') }}:</span>
                        <span class="ms-1 ai-mut-card-mono ai-tabular" dir="ltr">
                          {{ formatChargeNum(productionTotalWeight) }} Kg
                        </span>
                      </v-chip>

                      <v-chip
                        v-if="productionTotalPrice !== null"
                        size="x-small"
                        color="#00897B"
                        variant="tonal"
                        class="font-weight-bold"
                      >
                        <v-icon start size="12">mdi-cash-multiple</v-icon>
                        <span>{{ $t('ai_mutation_production_total_value') }}:</span>
                        <span class="ms-1 ai-mut-card-mono ai-tabular" dir="ltr">
                          {{ formatChargeMoney(productionTotalPrice) }} {{ productionSummary.currency || 'MAD' }}
                        </span>
                      </v-chip>

                      <v-chip
                        v-if="productionEquilibriumStatus"
                        size="x-small"
                        :color="productionEquilibriumColor"
                        variant="tonal"
                        class="font-weight-bold"
                      >
                        <v-icon start size="12">{{ productionEquilibriumIcon }}</v-icon>
                        <span>{{ productionEquilibriumLabel }}</span>
                        <span
                          v-if="productionEquilibriumKg !== null"
                          class="ms-1 ai-mut-card-mono ai-tabular"
                          dir="ltr"
                        >
                          ({{ productionEquilibriumKg > 0 ? `+${formatChargeNum(productionEquilibriumKg)}` : formatChargeNum(productionEquilibriumKg) }} Kg)
                        </span>
                      </v-chip>

                      <v-chip
                        v-if="productionChargeId !== null"
                        size="x-small"
                        color="#00897B"
                        variant="outlined"
                        class="font-weight-bold ai-mut-card-mono"
                        dir="ltr"
                      >
                        <v-icon start size="12">mdi-link-variant</v-icon>
                        {{ $t('ai_mutation_production_linked_charge', { id: productionChargeId }) }}
                      </v-chip>

                      <v-chip
                        v-if="productionLotBadge"
                        size="x-small"
                        color="#00897B"
                        variant="outlined"
                        class="font-weight-bold ai-mut-card-mono"
                        dir="ltr"
                      >
                        <v-icon start size="12">mdi-barcode</v-icon>
                        {{ productionLotBadge }}
                      </v-chip>

                      <v-chip
                        size="x-small"
                        :color="productionDraftStateColor"
                        variant="tonal"
                        class="font-weight-bold"
                      >
                        <v-icon start size="12">mdi-file-document-edit-outline</v-icon>
                        {{ productionDraftStateLabel }}
                      </v-chip>

                      <v-chip
                        size="x-small"
                        color="#00897B"
                        variant="outlined"
                        class="font-weight-bold"
                      >
                        <v-icon start size="12">mdi-check-decagram-outline</v-icon>
                        {{ $t('ai_mutation_production_server_recomputed_badge') }}
                      </v-chip>
                    </div>

                    <div class="ai-production-notice-bar rounded-lg border px-3 py-2 text-caption d-flex align-start ga-2">
                      <v-icon size="15" color="#00897B" class="mt-0 flex-shrink-0">mdi-shield-check-outline</v-icon>
                      <span class="ai-muted-text">{{ $t('ai_mutation_production_no_ledger_notice') }}</span>
                    </div>
                  </div>

                  <!-- Shipping Stage Contextual Action Hint -->
                  <div v-if="isShippingProposal && shippingCardHint" class="mb-3">
                    <v-chip
                      size="small"
                      color="#4643a0"
                      variant="tonal"
                      class="font-weight-medium ai-shipping-hint-chip"
                    >
                      <v-icon start size="14" color="#4643a0">mdi-truck-fast-outline</v-icon>
                      <span class="text-wrap">{{ shippingCardHint }}</span>
                    </v-chip>
                  </div>

                  <!-- Shipping Stage Summary & Financial Pills -->
                  <div v-if="isShippingProposal && shippingSummary" class="mb-3">
                    <div class="d-flex align-center flex-wrap ga-2 mb-2">
                      <v-chip
                        v-if="shippingTotalTtc !== null"
                        size="x-small"
                        color="#4643a0"
                        variant="flat"
                        class="font-weight-bold text-white"
                      >
                        <v-icon start size="12">mdi-cash-multiple</v-icon>
                        <span>{{ $t('ai_mutation_shipping_total_ttc') }}:</span>
                        <span class="ms-1 ai-mut-card-mono ai-tabular" dir="ltr">
                          {{ formatChargeMoney(shippingTotalTtc) }} {{ shippingSummary.currency || 'MAD' }}
                        </span>
                      </v-chip>

                      <v-chip
                        v-if="shippingTotalWeight !== null"
                        size="x-small"
                        color="#4643a0"
                        variant="tonal"
                        class="font-weight-bold"
                      >
                        <v-icon start size="12">mdi-scale</v-icon>
                        <span>{{ $t('ai_mutation_shipping_total_weight') }}:</span>
                        <span class="ms-1 ai-mut-card-mono ai-tabular" dir="ltr">
                          {{ formatChargeNum(shippingTotalWeight) }} Kg
                        </span>
                      </v-chip>

                      <v-chip
                        v-if="shippingDirection"
                        size="x-small"
                        color="#4643a0"
                        variant="outlined"
                        class="font-weight-bold"
                      >
                        <v-icon start size="12">{{ shippingDirection === 'export' ? 'mdi-earth' : 'mdi-map-marker-path' }}</v-icon>
                        {{ shippingDirection === 'export' ? $t('ai_mutation_shipping_direction_export') : $t('ai_mutation_shipping_direction_local') }}
                      </v-chip>

                      <v-chip
                        v-if="shippingClientLabel"
                        size="x-small"
                        color="#4643a0"
                        variant="outlined"
                        class="font-weight-bold"
                      >
                        <v-icon start size="12">mdi-account-tie-outline</v-icon>
                        {{ $t('ai_mutation_shipping_client_label') }}: {{ shippingClientLabel }}
                      </v-chip>

                      <v-chip
                        v-if="shippingLotBadge"
                        size="x-small"
                        color="#4643a0"
                        variant="outlined"
                        class="font-weight-bold ai-mut-card-mono"
                        dir="ltr"
                      >
                        <v-icon start size="12">mdi-barcode</v-icon>
                        <span>{{ $t('ai_mutation_shipping_lot_traceability') }}:</span>
                        <span class="ms-1">{{ shippingLotBadge }}</span>
                      </v-chip>

                      <v-chip
                        size="x-small"
                        :color="shippingDraftStateColor"
                        variant="tonal"
                        class="font-weight-bold"
                      >
                        <v-icon start size="12">mdi-file-document-edit-outline</v-icon>
                        {{ shippingDraftStateLabel }}
                      </v-chip>

                      <v-chip
                        size="x-small"
                        color="#4643a0"
                        variant="outlined"
                        class="font-weight-bold"
                      >
                        <v-icon start size="12">mdi-calculator-variant-outline</v-icon>
                        {{ $t('ai_mutation_shipping_server_recomputed_badge') }}
                      </v-chip>

                      <v-chip
                        v-if="shippingPlafondWarning"
                        size="x-small"
                        color="warning"
                        variant="tonal"
                        class="font-weight-bold"
                      >
                        <v-icon start size="12">mdi-gauge</v-icon>
                        {{ $t('ai_mutation_shipping_plafond_warning') }}
                      </v-chip>
                    </div>

                    <div class="ai-shipping-notice-bar rounded-lg border px-3 py-2 text-caption d-flex align-start ga-2">
                      <v-icon size="15" color="#4643a0" class="mt-0 flex-shrink-0">mdi-shield-check-outline</v-icon>
                      <span class="ai-muted-text">{{ $t('ai_mutation_shipping_no_ledger_notice') }}</span>
                    </div>
                  </div>

                  <div class="d-flex align-center flex-wrap ga-2 mb-3">
                    <v-chip size="x-small" :color="isProductionProposal ? '#00897B' : (isShippingProposal ? '#4643a0' : '#42A5F5')" variant="tonal" class="font-weight-bold ai-tabular">
                      <v-icon start size="12">mdi-bullseye-arrow</v-icon>
                      {{ $t('ai_mutation_target_count') }}: {{ mutationProposal.target_count ?? 0 }}
                    </v-chip>

                    <v-chip
                      v-if="mutationProposal.expires_at"
                      size="x-small"
                      :color="mutationProposalExpired ? 'error' : (isProductionProposal ? '#00897B' : (isShippingProposal ? '#4643a0' : '#42A5F5'))"
                      variant="outlined"
                      class="font-weight-medium ai-tabular"
                    >
                      <v-icon start size="12">mdi-timer-sand</v-icon>
                      {{ $t('ai_mutation_expires_at_label') }}: {{ formatProposalExpiry(mutationProposal.expires_at) }}
                    </v-chip>

                    <v-chip
                      v-if="mutationAuditRef"
                      size="x-small"
                      color="success"
                      variant="tonal"
                      class="font-weight-bold ai-mut-card-mono"
                      dir="ltr"
                    >
                      <v-icon start size="12">mdi-file-document-check-outline</v-icon>
                      {{ $t('ai_mutation_audit_ref') }}: {{ mutationAuditRef }}
                    </v-chip>
                  </div>

                  <div class="ai-mutation-actions d-flex align-center justify-end flex-wrap ga-2">
                    <v-btn
                      v-if="mutationProposalStatus === 'awaiting_confirmation'"
                      type="button"
                      size="small"
                      variant="flat"
                      :color="isSoftDeleteProposal ? '#D97706' : (isRestoreProposal ? '#10B981' : (isProductionProposal ? '#00897B' : (isShippingProposal ? '#4643a0' : '#42A5F5')))"
                      rounded="pill"
                      class="ai-pressable ai-mutation-cta text-none text-white font-weight-bold px-4"
                      :prepend-icon="isSoftDeleteProposal ? 'mdi-trash-can-outline' : (isRestoreProposal ? 'mdi-restore' : 'mdi-shield-check-outline')"
                      @click.stop="$emit('review-mutation-proposal', mutationProposal)"
                    >
                      {{ $t('ai_mutation_review_confirm_btn') }}
                    </v-btn>
                    <v-btn
                      v-else
                      type="button"
                      size="small"
                      variant="flat"
                      :color="proposalAccentColor"
                      rounded="pill"
                      class="ai-pressable ai-mutation-cta text-none text-white font-weight-bold px-4"
                      prepend-icon="mdi-eye-outline"
                      @click.stop="$emit('review-mutation-proposal', mutationProposal)"
                    >
                      {{ $t('ai_mutation_view_details_btn') }}
                    </v-btn>
                  </div>
                </v-card>

                <!-- Stage 8A AI Charge Reminder Confirmation Card -->
                <v-card
                  v-else-if="isChargeReminderProposal"
                  class="rounded-xl border pa-3 pa-sm-4 mt-4 ai-action-card ai-mutation-proposal-card--charges"
                  elevation="0"
                >
                  <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-3">
                    <div class="d-flex align-center ga-3 min-w-0">
                      <v-avatar size="32" rounded="lg" color="#42A5F5" variant="tonal" class="flex-shrink-0">
                        <v-icon size="18" color="#42A5F5">mdi-bell-ring-outline</v-icon>
                      </v-avatar>
                      <div class="min-w-0">
                        <div class="text-subtitle-2 font-weight-bold" style="line-height: 1.25;">
                          {{ $t('charge_reminder_proposal_title') }}
                        </div>
                        <div class="text-caption ai-muted-text">
                          <span class="font-weight-medium">
                            {{ chargeReminderScopeLabel }}
                          </span>
                          <span v-if="chargeReminderProposal.owner_name">
                            · {{ $t('charge_reminder_owner') }}: <strong>{{ chargeReminderProposal.owner_name }}</strong>
                          </span>
                        </div>
                      </div>
                    </div>

                    <v-chip
                      size="x-small"
                      :color="chargeReminderStatusMeta.color"
                      variant="tonal"
                      class="font-weight-bold"
                    >
                      <v-icon start size="12">{{ chargeReminderStatusMeta.icon }}</v-icon>
                      {{ $t(chargeReminderStatusMeta.labelKey) }}
                    </v-chip>
                  </div>

                  <div class="d-flex align-center flex-wrap ga-2 mb-3">
                    <v-chip size="x-small" color="#42A5F5" variant="tonal" class="font-weight-bold">
                      <v-icon start size="12">{{ chargeReminderMetricIcon }}</v-icon>
                      {{ chargeReminderMetricLabel }}
                    </v-chip>
                    <v-chip size="x-small" color="#42A5F5" variant="flat" class="text-white font-weight-bold ai-tabular" dir="ltr">
                      <v-icon start size="12">mdi-gauge</v-icon>
                      {{ $t('charge_reminder_threshold') }}: {{ chargeReminderProposal.operator || '>=' }} {{ chargeReminderFormattedThreshold }}
                    </v-chip>
                    <v-chip size="x-small" color="success" variant="tonal" class="font-weight-bold ai-tabular" dir="ltr">
                      <v-icon start size="12">mdi-chart-line</v-icon>
                      {{ $t('charge_reminder_current_value') }}: {{ chargeReminderFormattedCurrent }}
                    </v-chip>
                  </div>

                  <div
                    v-if="chargeReminderProposal.natural_prompt"
                    class="text-caption ai-muted-text mb-3 px-3 py-2 rounded-lg border"
                  >
                    <v-icon size="13" color="#42A5F5" class="mr-1">mdi-format-quote-open</v-icon>
                    <span>{{ chargeReminderProposal.natural_prompt }}</span>
                  </div>

                  <div
                    v-if="chargeReminderProposal.status === 'confirmed'"
                    class="d-flex align-center justify-space-between flex-wrap ga-2 mb-2 px-3 py-2 rounded-lg border"
                  >
                    <span class="text-caption font-weight-bold text-success d-inline-flex align-center ga-1">
                      <v-icon size="15" color="success">mdi-check-decagram-outline</v-icon>
                      {{ $t('charge_reminder_proposal_confirmed_desc') }}
                    </span>
                    <v-btn
                      size="x-small"
                      color="#42A5F5"
                      variant="tonal"
                      rounded="pill"
                      prepend-icon="mdi-bell-ring-outline"
                      class="text-none font-weight-bold"
                      @click.stop="$emit('navigate', '/charges/list_charge?tab=reminders')"
                    >
                      {{ $t('my_reminders') }}
                    </v-btn>
                  </div>

                  <div
                    v-if="chargeReminderProposal.status === 'awaiting_confirmation'"
                    class="d-flex align-center justify-end flex-wrap ga-2 pt-2 border-t"
                  >
                    <v-btn
                      type="button"
                      size="small"
                      variant="tonal"
                      color="red-lighten-1"
                      rounded="pill"
                      class="text-none font-weight-bold"
                      prepend-icon="mdi-close-circle-outline"
                      :disabled="chargeReminderActionLoading"
                      @click.stop="$emit('cancel-charge-reminder', { message, proposal_uuid: chargeReminderProposal.proposal_uuid })"
                    >
                      {{ $t('cancel') }}
                    </v-btn>
                    <v-btn
                      type="button"
                      size="small"
                      variant="flat"
                      color="#42A5F5"
                      rounded="pill"
                      class="ai-pressable text-none text-white font-weight-bold px-4"
                      prepend-icon="mdi-bell-check-outline"
                      :loading="chargeReminderActionLoading"
                      @click.stop="$emit('confirm-charge-reminder', { message, proposal_uuid: chargeReminderProposal.proposal_uuid })"
                    >
                      {{ $t('charge_reminder_confirm_btn') }}
                    </v-btn>
                  </div>
                </v-card>

                <!-- Stage 8A AI Charge Reminder Event Card -->
                <v-card
                  v-else-if="isChargeReminderEvent"
                  class="rounded-xl border pa-3 pa-sm-4 mt-4 ai-action-card ai-mutation-proposal-card--charges"
                  elevation="0"
                >
                  <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-3">
                    <div class="d-flex align-center ga-3 min-w-0">
                      <v-avatar
                        size="32"
                        rounded="lg"
                        :color="chargeReminderEvent.operation === 'cancelled' ? 'red-lighten-1' : '#42A5F5'"
                        variant="tonal"
                        class="flex-shrink-0"
                      >
                        <v-icon size="18" :color="chargeReminderEvent.operation === 'cancelled' ? 'red-lighten-1' : '#42A5F5'">
                          {{ chargeReminderEvent.operation === 'cancelled' ? 'mdi-bell-cancel-outline' : 'mdi-bell-check-outline' }}
                        </v-icon>
                      </v-avatar>
                      <div class="min-w-0">
                        <div class="text-subtitle-2 font-weight-bold" style="line-height: 1.25;">
                          {{
                            chargeReminderEvent.snackbar?.title ||
                            (chargeReminderEvent.operation === 'cancelled'
                              ? $t('charge_reminder_snackbar_cancelled_title')
                              : $t('charge_reminder_snackbar_created_title'))
                          }}
                        </div>
                        <div class="text-caption ai-muted-text">
                          {{ chargeReminderEventScopeLabel }}
                        </div>
                      </div>
                    </div>

                    <v-chip
                      size="x-small"
                      :color="chargeReminderEvent.operation === 'cancelled' ? 'red-lighten-1' : '#42A5F5'"
                      variant="tonal"
                      class="font-weight-bold"
                    >
                      {{
                        chargeReminderEvent.operation === 'cancelled'
                          ? $t('charge_reminder_status_cancelled')
                          : $t('charge_reminder_status_active')
                      }}
                    </v-chip>
                  </div>

                  <div v-if="chargeReminderEvent.reminder" class="d-flex align-center justify-space-between flex-wrap ga-2">
                    <div class="d-flex align-center flex-wrap ga-2">
                      <v-chip size="x-small" color="#42A5F5" variant="tonal" class="font-weight-bold">
                        {{ resolveReminderMetricLabel(chargeReminderEvent.reminder.metric) }}
                      </v-chip>
                      <v-chip size="x-small" color="#42A5F5" variant="flat" class="text-white font-weight-bold ai-tabular" dir="ltr">
                        {{ chargeReminderEvent.reminder.operator || '>=' }}
                        {{ formatReminderVal(chargeReminderEvent.reminder.threshold_value, chargeReminderEvent.reminder.unit, chargeReminderEvent.reminder.metric) }}
                      </v-chip>
                    </div>
                    <v-btn
                      size="x-small"
                      color="#42A5F5"
                      variant="tonal"
                      rounded="pill"
                      prepend-icon="mdi-bell-ring-outline"
                      class="text-none font-weight-bold"
                      @click.stop="$emit('navigate', '/charges/list_charge?tab=reminders')"
                    >
                      {{ $t('my_reminders') }}
                    </v-btn>
                  </div>
                </v-card>

                <!-- Interactive AI Image Extraction-to-Form Card (CLAUDE.md exact module hex) -->
                <v-card
                  v-else-if="isImageExtractionDraft"
                  class="rounded-xl border pa-3 pa-sm-4 mt-4 ai-action-card ai-img-extract-card"
                  :style="{ borderInlineStart: `3.5px solid ${imgExtractAccent}` }"
                  elevation="0"
                >
                  <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-3">
                    <div class="d-flex align-center ga-3 min-w-0">
                      <v-avatar
                        size="34"
                        rounded="lg"
                        :color="imgExtractAccent"
                        variant="tonal"
                        class="flex-shrink-0"
                      >
                        <v-icon size="19" :color="imgExtractAccent">{{ imgExtractIcon }}</v-icon>
                      </v-avatar>
                      <div class="min-w-0">
                        <div class="d-flex align-center flex-wrap ga-2">
                          <span class="text-subtitle-2 font-weight-bold" style="line-height: 1.25;">
                            {{ $t('ai_img_extract_card_title') }}
                          </span>
                          <v-chip
                            size="x-small"
                            :color="imgExtractAccent"
                            variant="tonal"
                            class="font-weight-bold"
                          >
                            {{ $t(imgExtractModuleLabelKey) }}
                          </v-chip>
                        </div>
                        <div v-if="imageExtractionDraft.summary" class="text-caption ai-muted-text mt-1">
                          {{ imageExtractionDraft.summary }}
                        </div>
                      </div>
                    </div>

                    <div class="d-flex align-center flex-wrap ga-1 flex-shrink-0">
                      <v-chip
                        v-if="imgExtractConfidencePct !== null"
                        size="x-small"
                        :color="imgExtractConfidencePct >= 80 ? 'success' : (imgExtractConfidencePct >= 50 ? 'warning' : 'error')"
                        variant="tonal"
                        class="font-weight-bold ai-tabular"
                      >
                        <v-icon start size="11">mdi-target</v-icon>
                        {{ imgExtractConfidencePct }}%
                      </v-chip>
                      <v-chip
                        size="x-small"
                        :color="imgExtractIsSaved ? 'success' : imgExtractAccent"
                        :variant="imgExtractIsSaved ? 'flat' : 'tonal'"
                        :class="['font-weight-bold', { 'text-white': imgExtractIsSaved }]"
                      >
                        <v-icon start size="12">
                          {{ imgExtractIsSaved ? 'mdi-check-decagram-outline' : 'mdi-file-edit-outline' }}
                        </v-icon>
                        {{ imgExtractIsSaved ? $t('ai_img_extract_status_saved') : $t('ai_img_extract_status_draft') }}
                      </v-chip>
                    </div>
                  </div>

                  <!-- Extracted Key Metadata Chips -->
                  <div v-if="imgExtractMetaChips.length > 0" class="d-flex flex-wrap ga-2 mb-3">
                    <v-chip
                      v-for="(chip, cIdx) in imgExtractMetaChips"
                      :key="'img-ext-chip-' + cIdx"
                      size="x-small"
                      :color="chip.color || imgExtractAccent"
                      variant="tonal"
                      class="font-weight-medium ai-tabular"
                    >
                      <v-icon v-if="chip.icon" start size="12">{{ chip.icon }}</v-icon>
                      <span>{{ chip.label }}:</span>
                      <strong class="ml-1">{{ chip.value }}</strong>
                    </v-chip>
                  </div>

                  <!-- Warnings Alert -->
                  <v-alert
                    v-if="!imgExtractIsSaved && imgExtractWarnings.length > 0"
                    color="warning"
                    variant="tonal"
                    density="compact"
                    rounded="lg"
                    icon="mdi-alert-outline"
                    class="text-caption mb-3"
                  >
                    {{ imgExtractWarnings.slice(0, 2).join(' · ') }}
                  </v-alert>

                  <!-- Missing Permission Hint -->
                  <v-alert
                    v-if="!imgExtractIsSaved && imageExtractionDraft.can_save === false"
                    color="warning"
                    variant="tonal"
                    density="compact"
                    rounded="lg"
                    icon="mdi-shield-lock-outline"
                    class="text-caption mb-3"
                  >
                    {{ imageExtractionDraft.missing_permission_message || $t('ai_img_extract_no_permission_desc') }}
                  </v-alert>

                  <!-- Saved State Footer -->
                  <div
                    v-if="imgExtractIsSaved"
                    class="d-flex align-center justify-space-between flex-wrap ga-2 pt-2 border-t"
                  >
                    <div class="d-flex align-center flex-wrap ga-1">
                      <v-chip
                        v-for="(rec, rIdx) in (imageExtractionDraft.saved_records || [])"
                        :key="'saved-rec-' + rIdx"
                        size="x-small"
                        color="success"
                        variant="tonal"
                        class="font-weight-bold ai-tabular"
                      >
                        <v-icon start size="11">mdi-check</v-icon>
                        #{{ rec.id }}{{ rec.label ? ` · ${rec.label}` : '' }}
                      </v-chip>
                    </div>
                    <div class="d-flex align-center ga-2">
                      <v-btn
                        type="button"
                        size="small"
                        variant="tonal"
                        :color="imgExtractAccent"
                        rounded="pill"
                        prepend-icon="mdi-eye-outline"
                        class="text-none font-weight-bold"
                        @click.stop="$emit('open-image-extraction', { draft: imageExtractionDraft, message })"
                      >
                        {{ $t('ai_img_extract_view_form_btn') }}
                      </v-btn>
                      <v-btn
                        type="button"
                        size="small"
                        variant="flat"
                        :color="imgExtractAccent"
                        rounded="pill"
                        prepend-icon="mdi-open-in-new"
                        class="text-none text-white font-weight-bold px-4"
                        @click.stop="$emit('navigate', { name: imgExtractRouteName })"
                      >
                        {{ $t('ai_img_extract_open_in_module') }}
                      </v-btn>
                    </div>
                  </div>

                  <!-- Draft State Footer -->
                  <div
                    v-else
                    class="d-flex align-center justify-end flex-wrap ga-2 pt-2 border-t"
                  >
                    <v-btn
                      type="button"
                      size="small"
                      variant="flat"
                      :color="imgExtractAccent"
                      rounded="pill"
                      prepend-icon="mdi-form-select"
                      class="ai-pressable text-none text-white font-weight-bold px-4"
                      @click.stop="$emit('open-image-extraction', { draft: imageExtractionDraft, message })"
                    >
                      {{ $t('ai_img_extract_review_edit_btn') }}
                    </v-btn>
                  </div>
                </v-card>

                <!-- Legacy Direct CRUD Card (Permanently Retired - Read-Only Warning, NO Execute Button) -->
                <v-card
                  v-else-if="message.action_payload"
                  class="rounded-xl border pa-3 pa-sm-4 mt-4 ai-action-card"
                  elevation="0"
                >
                  <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-3">
                    <div class="d-flex align-center ga-3 min-w-0">
                      <v-avatar size="30" rounded="lg" color="warning" variant="tonal" class="flex-shrink-0">
                        <v-icon size="17" color="warning">mdi-shield-lock-outline</v-icon>
                      </v-avatar>
                      <div class="min-w-0">
                        <div class="text-subtitle-2 font-weight-bold" style="line-height: 1.25;">
                          {{ message.action_payload.title || $t('ai_crud_review_title') }}
                        </div>
                        <div class="text-caption ai-muted-text">
                          {{ $t('ai_crud_target_table') }}: <strong>{{ message.action_payload.table || '—' }}</strong>
                          <span v-if="actionRowCount !== null"> · {{ $t('rows_found', { count: actionRowCount }) }}</span>
                        </div>
                      </div>
                    </div>

                    <v-chip
                      size="x-small"
                      color="warning"
                      variant="flat"
                      class="font-weight-bold text-white"
                      prepend-icon="mdi-lock-outline"
                    >
                      {{ $t('ai_legacy_crud_retired_badge') }}
                    </v-chip>
                  </div>

                  <div v-if="message.action_payload.summary" class="text-body-2 mb-3">
                    {{ message.action_payload.summary }}
                  </div>

                  <!-- Action Preview Fields/Filter (Read-Only) -->
                  <div
                    v-if="actionPreviewEntries.length > 0"
                    class="d-flex flex-wrap ga-2 mb-3"
                  >
                    <v-chip
                      v-for="(entry, idx) in actionPreviewEntries"
                      :key="'act-f-' + idx"
                      size="x-small"
                      color="#42A5F5"
                      variant="tonal"
                      class="font-weight-medium"
                    >
                      {{ entry.label }}: <strong class="ml-1">{{ entry.value }}</strong>
                    </v-chip>
                  </div>

                  <v-alert
                    type="warning"
                    variant="tonal"
                    density="compact"
                    rounded="lg"
                    icon="mdi-shield-lock-outline"
                    class="text-caption ai-msg-alert"
                  >
                    <div class="font-weight-bold">{{ $t('ai_legacy_crud_retired_title') }}</div>
                    <div>{{ message.action_payload.error_message || $t('ai_legacy_crud_retired_desc') }}</div>
                  </v-alert>
                </v-card>

                <!-- 5) Trigger Created Card -->
                <v-card
                  v-if="message.trigger_payload"
                  class="ai-trigger-card rounded-xl border pa-3 pa-sm-4 mt-4"
                  elevation="0"
                >
                  <div class="d-flex align-center justify-space-between flex-wrap ga-3">
                    <div class="d-flex align-center ga-3 min-w-0 flex-grow-1">
                      <v-avatar size="32" rounded="lg" color="#42A5F5" variant="tonal" class="flex-shrink-0">
                        <v-icon size="17" color="#42A5F5">mdi-bell-ring-outline</v-icon>
                      </v-avatar>
                      <div class="min-w-0">
                        <div class="text-subtitle-2 font-weight-bold text-truncate">
                          {{ message.trigger_payload.title || $t('ai_trigger_created_title') }}
                        </div>
                        <div class="text-caption ai-muted-text">
                          <code dir="ltr">
                            {{ String(message.trigger_payload.metric_type || 'SUM').toUpperCase() }}({{ message.trigger_payload.metric_column || '*' }})
                            {{ message.trigger_payload.operator || '>=' }} {{ message.trigger_payload.threshold }}
                          </code>
                          · {{ message.trigger_payload.scope || 'daily' }}
                        </div>
                      </div>
                    </div>
                    <v-btn
                      v-if="auth.canViewAiTriggers"
                      type="button"
                      size="x-small"
                      variant="tonal"
                      color="#42A5F5"
                      rounded="pill"
                      class="ai-pressable text-none font-weight-bold px-3 flex-shrink-0"
                      prepend-icon="mdi-radar"
                      @click.stop="$emit('open-triggers')"
                    >
                      {{ $t('ai_triggers_tab') }}
                    </v-btn>
                  </div>
                </v-card>

                <!-- 6) Executed SQL Inspection Drawer (Gated on ai.view_sql) -->
                <div v-if="canViewSql && sqlQueriesList.length > 0" class="mt-4">
                  <div class="ai-sql-box ai-collapsible-card rounded-xl border">
                    <div
                      class="ai-sql-header d-flex align-center justify-space-between ga-2 cursor-pointer px-3 py-2"
                      role="button"
                      tabindex="0"
                      :aria-expanded="String(sqlExpanded)"
                      @click.stop="toggleSqlExpanded"
                      @keydown.enter.space.prevent.stop="toggleSqlExpanded"
                    >
                      <div class="d-flex align-center ga-2 min-w-0">
                        <div class="ai-tool-header-icon d-flex align-center justify-center flex-shrink-0">
                          <v-icon size="13" color="#42A5F5">mdi-database-search-outline</v-icon>
                        </div>
                        <span class="ai-collapsible-title text-caption font-weight-bold text-truncate">
                          {{ $t('executed_sql_query') }}
                          <span class="ai-tabular opacity-80">({{ sqlQueriesList.length }})</span>
                        </span>
                      </div>
                      <v-icon
                        size="17"
                        color="#42A5F5"
                        class="ai-chevron-rotatable flex-shrink-0"
                        :class="{ 'ai-chevron-rotatable--open': sqlExpanded }"
                      >
                        mdi-chevron-down
                      </v-icon>
                    </div>

                    <!-- CRITICAL: No .d-flex or display:!important on v-show element -->
                    <v-expand-transition>
                      <div v-show="sqlExpanded" class="ai-sql-collapse-body">
                        <div class="px-3 pb-3 pt-2 border-t d-flex flex-column ga-2 ai-collapsible-divider">
                          <div
                            v-for="(q, idx) in sqlQueriesList"
                            :key="'sql-' + idx"
                            class="ai-sql-query-card rounded-xl overflow-hidden"
                          >
                            <div class="ai-sql-card-bar d-flex align-center justify-space-between ga-2 px-3 py-2">
                              <div class="d-flex align-center flex-wrap ga-2 min-w-0">
                                <span class="ai-sql-badge-pill ai-tabular">SQL #{{ idx + 1 }}</span>
                                <span v-if="q.row_count !== undefined" class="text-caption ai-sql-meta ai-tabular">
                                  {{ $t('rows_found', { count: q.row_count }) }}
                                </span>
                                <span v-if="q.duration_ms !== undefined" class="text-caption ai-sql-meta ai-tabular">
                                  · {{ q.duration_ms }}ms
                                </span>
                              </div>
                              <button
                                type="button"
                                class="ai-sql-copy-btn ai-pressable d-inline-flex align-center ga-1 flex-shrink-0"
                                :class="{ 'ai-sql-copy-btn--copied': copiedSqlIdx === idx }"
                                :title="copiedSqlIdx === idx ? $t('ai_copied') : $t('copy_sql')"
                                :aria-label="copiedSqlIdx === idx ? $t('ai_copied') : $t('copy_sql')"
                                @click.stop="copySql(q, idx)"
                              >
                                <v-icon size="13">{{ copiedSqlIdx === idx ? 'mdi-check' : 'mdi-content-copy' }}</v-icon>
                                <span>{{ copiedSqlIdx === idx ? $t('ai_copied') : $t('copy') }}</span>
                              </button>
                            </div>
                            <pre class="ma-0 px-3 py-3 text-caption ai-sql-pre" dir="ltr">{{ typeof q === 'string' ? q : (q.sql || q.query || '') }}</pre>
                          </div>
                        </div>
                      </div>
                    </v-expand-transition>
                  </div>
                </div>
              </div>
            </div>
          </v-expand-transition>
        </template>
      </v-card>

      <!-- Practical Single-Row Message Action Bar -->
      <div
        v-if="!message.isStreaming"
        class="ai-msg-actions d-flex align-center ga-1 mt-2 px-1"
        :class="[
          isUser ? 'justify-end' : 'justify-start',
          { 'ai-msg-actions--pinned': copiedBody || Boolean(message.feedback) || isBoxExpanded }
        ]"
      >
        <!-- Copy (with inline Copied visual feedback) -->
        <button
          type="button"
          class="ai-action-btn ai-pressable d-inline-flex align-center justify-center ga-1"
          :class="{ 'ai-action-btn--copied': copiedBody }"
          :title="copiedBody ? $t('ai_copied') : $t('copy')"
          :aria-label="copiedBody ? $t('ai_copied') : $t('copy')"
          @click.stop="copyText(isUser ? message.content : (visibleContent || errorDisplayText), 'body')"
        >
          <v-icon size="15">{{ copiedBody ? 'mdi-check' : 'mdi-content-copy' }}</v-icon>
          <span v-if="copiedBody" class="ai-action-btn-label">{{ $t('ai_copied') }}</span>
        </button>

        <!-- Reply -->
        <button
          type="button"
          class="ai-action-btn ai-pressable d-inline-flex align-center justify-center"
          :title="$t('reply')"
          :aria-label="$t('reply')"
          @click.stop="$emit('reply', message)"
        >
          <v-icon size="15">mdi-reply-outline</v-icon>
        </button>

        <!-- Assistant Feedback & Expand Actions -->
        <template v-if="!isUser">
          <button
            type="button"
            class="ai-action-btn ai-pressable d-inline-flex align-center justify-center"
            :class="{ 'ai-action-btn--active': message.feedback === 'like' }"
            :title="$t('helpful')"
            :aria-label="$t('helpful')"
            :aria-pressed="String(message.feedback === 'like')"
            @click.stop="$emit('feedback', message, 'like')"
          >
            <v-icon size="15">
              {{ message.feedback === 'like' ? 'mdi-thumb-up' : 'mdi-thumb-up-outline' }}
            </v-icon>
          </button>

          <button
            type="button"
            class="ai-action-btn ai-action-btn--danger ai-pressable d-inline-flex align-center justify-center"
            :class="{ 'ai-action-btn--disliked': message.feedback === 'dislike' }"
            :title="$t('not_helpful')"
            :aria-label="$t('not_helpful')"
            :aria-pressed="String(message.feedback === 'dislike')"
            @click.stop="$emit('feedback', message, 'dislike')"
          >
            <v-icon size="15">
              {{ message.feedback === 'dislike' ? 'mdi-thumb-down' : 'mdi-thumb-down-outline' }}
            </v-icon>
          </button>

          <button
            type="button"
            class="ai-action-btn ai-pressable d-inline-flex align-center justify-center"
            :class="{ 'ai-action-btn--active': isBoxExpanded }"
            :title="isBoxExpanded ? $t('ai_collapse_message_box') : $t('ai_expand_message_box')"
            :aria-label="isBoxExpanded ? $t('ai_collapse_message_box') : $t('ai_expand_message_box')"
            :aria-pressed="String(isBoxExpanded)"
            @click.stop="handleToggleBoxExpand"
          >
            <v-icon size="15">{{ isBoxExpanded ? 'mdi-arrow-collapse' : 'mdi-arrow-expand' }}</v-icon>
          </button>
        </template>

        <span class="ai-action-sep" aria-hidden="true"></span>

        <!-- Delete -->
        <button
          type="button"
          class="ai-action-btn ai-action-btn--danger ai-pressable d-inline-flex align-center justify-center"
          :title="$t('delete')"
          :aria-label="$t('delete')"
          @click.stop="$emit('delete', message)"
        >
          <v-icon size="15">mdi-delete-outline</v-icon>
        </button>
      </div>
    </div>
  </div>
</template>

<script setup>
import { ref, computed, watch, onBeforeUnmount } from 'vue';
import { useI18n } from 'vue-i18n';
import { useTheme } from 'vuetify';
import DOMPurify from 'dompurify';
import { useAuth } from '@/stores/Auth';
import { useAiChat } from '@/stores/aiChat';
import { stripLeakedToolCallXml } from '@/utils/aiContentSanitizer';
import AiSkeletonLoaders from './AiSkeletonLoaders.vue';
import AiDynamicRenderer from './AiDynamicRenderer.vue';

const props = defineProps({
  message: { type: Object, required: true },
  allMessages: { type: Array, default: () => [] },
  userName: { type: String, default: '' },
  canViewThinking: { type: Boolean, default: true },
  canViewSql: { type: Boolean, default: true },
  showModelChip: { type: Boolean, default: true },
  multiSelectMode: { type: Boolean, default: false },
  isSelected: { type: Boolean, default: false },
  compact: { type: Boolean, default: false },
  boxExpanded: { type: [Boolean, null], default: null },
});

const emit = defineEmits([
  'feedback',
  'reply',
  'delete',
  'toggle-select',
  'cancel-action',
  'review-mutation-proposal',
  'confirm-charge-reminder',
  'cancel-charge-reminder',
  'open-image-extraction',
  'extract-from-attachments',
  'open-triggers',
  'navigate',
  'prompt',
  'scroll-to',
  'toggle-box-expand',
  'preview-attachment',
]);

const { t, locale } = useI18n();
const auth = useAuth();
const store = useAiChat();

let theme = null;
try {
  theme = useTheme();
} catch {
  theme = null;
}
const isDark = computed(() => Boolean(theme?.global?.current?.value?.dark));

const sqlExpanded = ref(false);
const toolTraceCollapsed = ref(true);
const manualToolTraceToggle = ref(false);
const localBoxExpanded = ref(false);
const isBodyCollapsed = ref(false);
const copiedBody = ref(false);
const copiedSqlIdx = ref(null);
const manualThinkingToggle = ref(null);

let resizeTimer = null;
let copyBodyTimer = null;
let copySqlTimer = null;
const codeCopyTimers = new Map();

const isUser = computed(() => props.message.role === 'user');
const userAttachments = computed(() =>
  Array.isArray(props.message?.attachments) ? props.message.attachments.filter(Boolean) : []
);
const userImageAttachments = computed(() =>
  userAttachments.value.filter((att) => String(att?.kind || '').toLowerCase() === 'image' && Boolean(att?.uuid))
);

watch(
  userAttachments,
  (list) => {
    for (const att of list) {
      if (att?.kind === 'image' && att?.uuid) {
        store.loadAttachmentPreviewUrl(att);
      }
    }
  },
  { immediate: true }
);

function getAttachmentPreview(att) {
  if (!att?.uuid) return null;
  return store.attachmentBlobCache[att.uuid] || null;
}

function attachmentIcon(kind) {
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

function attachmentBadge(att) {
  if (!att) return '';
  const summary = att.parsed_summary || {};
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

const isBoxExpanded = computed(() =>
  props.boxExpanded !== null ? Boolean(props.boxExpanded) : localBoxExpanded.value
);

const hasUiComponents = computed(
  () => Array.isArray(props.message.ui_components) && props.message.ui_components.length > 0
);

const sqlQueriesList = computed(() =>
  Array.isArray(props.message.sql_queries) ? props.message.sql_queries.filter(Boolean) : []
);

const toolCallsList = computed(() =>
  Array.isArray(props.message?.tool_calls) ? props.message.tool_calls.filter(Boolean) : []
);

const runningToolsCount = computed(() =>
  toolCallsList.value.filter((tc) => tc.status === 'running' || tc.status === 'pending').length
);

const succeededToolsCount = computed(() =>
  toolCallsList.value.filter((tc) => String(tc.status || '').toLowerCase() === 'success').length
);

const failedToolsCount = computed(() =>
  toolCallsList.value.filter((tc) =>
    ['error', 'timeout', 'validation_error', 'denied'].includes(String(tc.status || '').toLowerCase())
  ).length
);

watch(
  runningToolsCount,
  (count, prev = 0) => {
    if (manualToolTraceToggle.value) return;
    if (count > 0) {
      toolTraceCollapsed.value = false;
    } else if (prev > 0 && count === 0) {
      toolTraceCollapsed.value = true;
    }
  },
  { immediate: true }
);

function toggleToolTraceCollapsed() {
  manualToolTraceToggle.value = true;
  toolTraceCollapsed.value = !toolTraceCollapsed.value;
}

function revealToolTraceAccordion() {
  if (isBodyCollapsed.value) {
    isBodyCollapsed.value = false;
  }
  manualToolTraceToggle.value = true;
  toolTraceCollapsed.value = false;
}

function humanizeSnakeCase(str) {
  return String(str || '')
    .replace(/_/g, ' ')
    .replace(/\b\w/g, (c) => c.toUpperCase());
}

function formatToolName(name) {
  const raw = String(name || '').trim();
  if (!raw) return '';
  const key = `ai_tool_name_${raw}`;
  const translated = t(key);
  if (translated && translated !== key) {
    return translated;
  }
  return humanizeSnakeCase(raw);
}

function toolStatusColor(status) {
  switch (String(status || '').toLowerCase()) {
    case 'running':
      return '#42A5F5';
    case 'success':
      return 'success';
    case 'denied':
    case 'duplicate_blocked':
      return 'warning';
    case 'validation_error':
    case 'timeout':
    case 'error':
      return 'error';
    case 'aborted':
    case 'pending':
    default:
      return 'grey';
  }
}

function toolStatusIcon(status) {
  switch (String(status || '').toLowerCase()) {
    case 'success':
      return 'mdi-check-circle-outline';
    case 'denied':
      return 'mdi-shield-lock-outline';
    case 'duplicate_blocked':
      return 'mdi-content-duplicate';
    case 'validation_error':
      return 'mdi-alert-circle-outline';
    case 'timeout':
      return 'mdi-timer-alert-outline';
    case 'error':
      return 'mdi-close-circle-outline';
    case 'aborted':
      return 'mdi-stop-circle-outline';
    case 'pending':
    default:
      return 'mdi-clock-outline';
  }
}

function formatToolStatus(status) {
  const raw = String(status || 'pending').trim().toLowerCase();
  const key = `ai_tool_status_${raw}`;
  const translated = t(key);
  if (translated && translated !== key) {
    return translated;
  }
  return humanizeSnakeCase(raw);
}

function extractSafeToolMeta(tc) {
  const summary = tc?.result_summary && typeof tc.result_summary === 'object' ? tc.result_summary : {};
  const args = tc?.arguments_preview && typeof tc.arguments_preview === 'object' ? tc.arguments_preview : {};

  const rawTables = Array.isArray(summary.tables_referenced)
    ? summary.tables_referenced
    : (typeof args.table === 'string' && args.table ? [args.table] : []);
  const tables = [...new Set(rawTables.map((v) => String(v || '').trim()).filter(Boolean))].slice(0, 6);

  const scopeVal = summary.scope ?? args.scope ?? '';
  const scope = typeof scopeVal === 'string' ? scopeVal.trim() : '';

  const rawCols = props.canViewSql && Array.isArray(summary.columns)
    ? summary.columns.map((c) => String(c || '').trim()).filter(Boolean)
    : [];
  const columnsPreview = props.canViewSql && rawCols.length > 0
    ? `${rawCols.slice(0, 5).join(', ')}${rawCols.length > 5 ? ` +${rawCols.length - 5}` : ''}`
    : '';

  const uiTypes = Array.isArray(summary.ui_component_types)
    ? [...new Set(summary.ui_component_types.map((v) => String(v || '').trim()).filter(Boolean))].slice(0, 5)
    : [];

  return {
    tables,
    scope,
    columnsPreview,
    uiTypes,
    hasMeta: tables.length > 0 || Boolean(scope) || Boolean(columnsPreview) || uiTypes.length > 0,
  };
}

function shouldDisplayToolError(msg) {
  return Boolean(String(msg || '').trim());
}

function sanitizeErrorText(msg) {
  let text = String(msg || '').trim();
  if (!text) return '';
  if (!props.canViewSql) {
    text = text
      .replace(/\s*\(\s*Connection:\s*[^)]*?\bSQL:\s*[\s\S]*$/i, '')
      .replace(/\s*\(\s*SQL:\s*[\s\S]*$/i, '')
      .replace(/\b(?:SELECT|WITH)\b[\s\S]*?\bFROM\b[\s\S]*/gi, '[SQL redacted]')
      .replace(/\b(?:INSERT\s+INTO|UPDATE\s+[`"\w.]+\s+SET|DELETE\s+FROM)\b[\s\S]*/gi, '[SQL redacted]')
      .trim();
    if (!text || /\b(SELECT|FROM|JOIN|WHERE|GROUP\s+BY|ORDER\s+BY|HAVING|UNION)\b/i.test(text)) {
      return t('ai_tool_status_error');
    }
  }
  return text;
}

function scheduleChartReflow() {
  if (typeof window === 'undefined') return;
  if (resizeTimer) clearTimeout(resizeTimer);
  resizeTimer = setTimeout(() => {
    window.dispatchEvent(new Event('resize'));
    resizeTimer = null;
  }, 240);
}

function toggleSqlExpanded() {
  sqlExpanded.value = !sqlExpanded.value;
}

function revealSqlAccordion() {
  if (isBodyCollapsed.value) {
    isBodyCollapsed.value = false;
  }
  sqlExpanded.value = true;
}

function toggleBodyCollapsed() {
  isBodyCollapsed.value = !isBodyCollapsed.value;
  if (!isBodyCollapsed.value) {
    scheduleChartReflow();
  }
}

function handleToggleBoxExpand() {
  const nextExpanded = !isBoxExpanded.value;
  if (nextExpanded && isBodyCollapsed.value) {
    isBodyCollapsed.value = false;
  }
  if (props.boxExpanded === null) {
    localBoxExpanded.value = nextExpanded;
  }
  emit('toggle-box-expand', props.message);
  scheduleChartReflow();
}

watch(
  () => props.boxExpanded,
  (val, prev) => {
    if (val === prev) return;
    if (val && isBodyCollapsed.value) {
      isBodyCollapsed.value = false;
    }
    scheduleChartReflow();
  }
);

onBeforeUnmount(() => {
  if (resizeTimer) clearTimeout(resizeTimer);
  if (copyBodyTimer) clearTimeout(copyBodyTimer);
  if (copySqlTimer) clearTimeout(copySqlTimer);
  for (const timerId of codeCopyTimers.values()) {
    clearTimeout(timerId);
  }
  codeCopyTimers.clear();
});

const resolvedReply = computed(() => {
  if (props.message.reply_to && typeof props.message.reply_to === 'object') {
    return props.message.reply_to;
  }
  if (props.message.reply_to_id) {
    return props.allMessages.find((m) => Number(m.id) === Number(props.message.reply_to_id)) || null;
  }
  return null;
});

const DATE_LOCALE_MAP = { en: 'en-US', fr: 'fr-FR', es: 'es-ES' };
const resolvedIntlLocale = computed(() => {
  const code = String(locale.value || 'en').toLowerCase().split(/[-_]/)[0];
  return DATE_LOCALE_MAP[code] || 'en-US';
});

const formattedDateTime = computed(() => {
  const raw = props.message.created_at;
  if (!raw) return '';
  const d = new Date(raw);
  if (Number.isNaN(d.getTime())) return String(raw);
  return new Intl.DateTimeFormat(resolvedIntlLocale.value, {
    month: 'short',
    day: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
  }).format(d);
});

const fullDateTimeTitle = computed(() => {
  const raw = props.message.created_at;
  if (!raw) return '';
  const d = new Date(raw);
  if (Number.isNaN(d.getTime())) return String(raw);
  return new Intl.DateTimeFormat(resolvedIntlLocale.value, {
    dateStyle: 'medium',
    timeStyle: 'short',
  }).format(d);
});

const formattedThinkingDuration = computed(() => {
  const ms = Number(props.message.thinking_ms || 0);
  if (ms <= 0) return '';
  return (ms / 1000).toFixed(1);
});

const isThinkingCollapsed = computed(() => {
  if (props.message.isThinking) return false;
  if (manualThinkingToggle.value !== null) return manualThinkingToggle.value;
  return Boolean(props.message.thinkingCollapsed);
});

function toggleThinkingCollapse() {
  manualThinkingToggle.value = !isThinkingCollapsed.value;
}

const stageText = computed(() => {
  if (props.message.stageLabel) return props.message.stageLabel;
  switch (props.message.stage) {
    case 'loading_model':
      return t('ai_stage_loading_model');
    case 'running_tools':
      return t('ai_stage_running_tools');
    case 'querying_db':
      return t('ai_stage_querying');
    case 'analyzing_excel':
      return t('ai_stage_analyzing_excel');
    case 'extracting_image_form':
      return t('ai_img_extract_analyzing_image');
    case 'synthesizing':
      return t('ai_stage_synthesizing');
    case 'thinking':
      return t('ai_stage_reasoning');
    default:
      return '';
  }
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

const thinkingModeBadge = computed(() => {
  const mode = String(props.message?.thinking_mode || '').trim().toLowerCase();
  if (!mode || mode === 'off' || mode === 'none') return null;
  const key = THINKING_SHORT_KEY_MAP[mode];
  const label = key ? t(key) : mode;
  let icon = 'mdi-head-lightbulb-outline';
  if (mode === 'low') icon = 'mdi-brain';
  else if (mode === 'medium') icon = 'mdi-head-lightbulb';
  else if (mode === 'high') icon = 'mdi-creation';
  else if (mode === 'xhigh' || mode === 'max') icon = 'mdi-flare';
  return { icon, label };
});

function formatModelShort(id) {
  const s = String(id || '').trim();
  if (!s) return '';
  return (!s.includes(' ') && s.includes('/')) ? s.slice(s.lastIndexOf('/') + 1).trim() : s;
}

/* ── Safe Lightweight Markdown -> Sanitized HTML with Interactive Code Blocks ─── */
function escapeHtml(str) {
  return String(str)
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;');
}

function renderInlineMarkdown(text) {
  let out = escapeHtml(text);
  out = out.replace(/`([^`]+)`/g, '<code dir="ltr">$1</code>');
  out = out.replace(/\*\*([^*]+)\*\*/g, '<strong>$1</strong>');
  out = out.replace(/\*([^*]+)\*/g, '<em>$1</em>');
  out = out.replace(
    /\[([^\]]+)\]\((https?:\/\/[^\s)]+|\/[^\s)]*)\)/g,
    '<a href="$2" target="_blank" rel="noopener noreferrer">$1</a>'
  );
  return out;
}

function stripSpecialAiFences(text, streaming = false) {
  if (!text) return '';
  let cleaned = String(text).replace(/\r\n/g, '\n');
  cleaned = cleaned.replace(/```(?:ui-json|action-json|trigger-json)\b[\s\S]*?(?:```|$)/gi, '');
  cleaned = cleaned.replace(/(?:^|\n)[ \t]*(?:ui-json|action-json|trigger-json)[ \t]*\r?\n?[ \t]*[\[{][\s\S]*$/gi, '');
  cleaned = stripLeakedToolCallXml(cleaned, { streaming: Boolean(streaming) });
  cleaned = cleaned.replace(/\n{3,}/g, '\n\n');
  return streaming ? cleaned : cleaned.trim();
}

function buildMarkdownPayload(md, copyLabel, streaming = false) {
  const raw = stripSpecialAiFences(md, streaming);
  if (!raw) return { html: '', codeBlocks: [] };

  const codeBlocks = [];
  const codeBlockHtml = [];
  const safeCopyLabel = escapeHtml(copyLabel);

  const withPlaceholders = raw.replace(/```([a-zA-Z0-9_-]*)[ \t]*\n([\s\S]*?)```/g, (_, lang, code) => {
    const idx = codeBlocks.length;
    const rawCode = code.trimEnd();
    const safeLang = escapeHtml((lang || 'code').trim().toLowerCase());
    const langDisplay = escapeHtml((lang || 'TEXT').trim().toUpperCase());
    codeBlocks.push(rawCode);
    codeBlockHtml.push(
      `<div class="ai-code-block" dir="ltr">` +
        `<div class="ai-code-block-header">` +
          `<span class="ai-code-lang">${langDisplay}</span>` +
          `<button type="button" class="ai-code-copy-btn" data-code-idx="${idx}" aria-label="${safeCopyLabel}" title="${safeCopyLabel}">` +
            `<i class="mdi mdi-content-copy ai-code-copy-ico" aria-hidden="true"></i>` +
            `<span class="ai-code-copy-text">${safeCopyLabel}</span>` +
          `</button>` +
        `</div>` +
        `<pre class="ai-code-pre" dir="ltr"><code dir="ltr" class="language-${safeLang}">${escapeHtml(rawCode)}</code></pre>` +
      `</div>`
    );
    return `\n@@CODE_BLOCK_${idx}@@\n`;
  });

  const lines = withPlaceholders.split('\n');
  const htmlParts = [];
  let inUl = false;
  let inOl = false;
  let tableRows = [];

  const flushLists = () => {
    if (inUl) { htmlParts.push('</ul>'); inUl = false; }
    if (inOl) { htmlParts.push('</ol>'); inOl = false; }
  };

  const flushTable = () => {
    if (tableRows.length === 0) return;
    const isSeparator = (cells) => cells.every((c) => /^:?-{2,}:?$/.test(c.trim()));
    let bodyStart = 0;
    let headerHtml = '';
    if (tableRows.length >= 2 && isSeparator(tableRows[1])) {
      headerHtml = `<thead><tr>${tableRows[0].map((c) => `<th>${renderInlineMarkdown(c.trim())}</th>`).join('')}</tr></thead>`;
      bodyStart = 2;
    }
    const bodyHtml = tableRows
      .slice(bodyStart)
      .filter((r) => !isSeparator(r))
      .map((r) => `<tr>${r.map((c) => `<td>${renderInlineMarkdown(c.trim())}</td>`).join('')}</tr>`)
      .join('');
    htmlParts.push(`<div class="ai-md-table-wrap ai-table-scroll"><table>${headerHtml}<tbody>${bodyHtml}</tbody></table></div>`);
    tableRows = [];
  };

  for (const line of lines) {
    const trimmed = line.trim();

    if (/^@@CODE_BLOCK_(\d+)@@$/.test(trimmed)) {
      flushLists();
      flushTable();
      const idx = Number(trimmed.match(/^@@CODE_BLOCK_(\d+)@@$/)[1]);
      htmlParts.push(codeBlockHtml[idx] || '');
      continue;
    }

    if (trimmed.startsWith('|') && trimmed.endsWith('|') && trimmed.length > 2) {
      flushLists();
      const cells = trimmed.slice(1, -1).split('|');
      tableRows.push(cells);
      continue;
    } else {
      flushTable();
    }

    if (trimmed === '') {
      flushLists();
      continue;
    }

    if (/^([-*_])(?:\s*\1){2,}$/.test(trimmed)) {
      flushLists();
      htmlParts.push('<hr class="ai-md-hr" />');
      continue;
    }

    const hMatch = trimmed.match(/^(#{1,6})\s+(.+)$/);
    if (hMatch) {
      flushLists();
      const level = hMatch[1].length;
      htmlParts.push(`<h${level}>${renderInlineMarkdown(hMatch[2])}</h${level}>`);
      continue;
    }

    if (trimmed.startsWith('> ')) {
      flushLists();
      htmlParts.push(`<blockquote>${renderInlineMarkdown(trimmed.slice(2))}</blockquote>`);
      continue;
    }

    const ulMatch = trimmed.match(/^[-*•]\s+(.+)$/);
    if (ulMatch) {
      if (inOl) { htmlParts.push('</ol>'); inOl = false; }
      if (!inUl) { htmlParts.push('<ul>'); inUl = true; }
      htmlParts.push(`<li>${renderInlineMarkdown(ulMatch[1])}</li>`);
      continue;
    }

    const olMatch = trimmed.match(/^\d+\.\s+(.+)$/);
    if (olMatch) {
      if (inUl) { htmlParts.push('</ul>'); inUl = false; }
      if (!inOl) { htmlParts.push('<ol>'); inOl = true; }
      htmlParts.push(`<li>${renderInlineMarkdown(olMatch[1])}</li>`);
      continue;
    }

    flushLists();
    htmlParts.push(`<p>${renderInlineMarkdown(trimmed)}</p>`);
  }

  flushLists();
  flushTable();

  const html = DOMPurify.sanitize(htmlParts.join(''), {
    ADD_ATTR: ['dir', 'data-code-idx', 'type', 'aria-label', 'aria-hidden', 'title'],
  });

  return { html, codeBlocks };
}

const visibleContent = computed(() =>
  stripSpecialAiFences(props.message.content, Boolean(props.message.isStreaming))
);
const markdownPayload = computed(() =>
  buildMarkdownPayload(props.message.content, t('ai_copy_code'), Boolean(props.message.isStreaming))
);
const sanitizedHtml = computed(() => markdownPayload.value.html);
const errorDisplayText = computed(() => sanitizeErrorText(props.message.error_message || ''));

function handleDownloadExport({ block, format } = {}) {
  if (!block) return;
  store.downloadAiExport(block, format);
}

function handleTableExported({ title, filename, format, rowCount } = {}) {
  const safeFormat = format === 'xlsx' ? 'xlsx' : 'csv';
  const formatIcon = safeFormat === 'xlsx' ? 'mdi-microsoft-excel' : 'mdi-file-delimited-outline';
  const details = [
    ...(filename ? [{ label: t('ai_export_file_label'), value: filename, icon: formatIcon }] : []),
    {
      label: t('ai_export_format_label'),
      value: safeFormat === 'xlsx' ? t('ai_export_format_excel') : t('ai_export_format_csv'),
      icon: 'mdi-file-cog-outline',
    },
  ];
  if (Number(rowCount) > 0) {
    details.push({
      label: t('total_rows'),
      value: Number(rowCount).toLocaleString(),
      icon: 'mdi-table-row',
    });
  }
  store.showSummarySnackbar({
    title: t('ai_export_download_success'),
    subtitle: title || filename || '',
    icon: formatIcon,
    color: 'success',
    progressColor: '#42A5F5',
    details,
  });
}

async function handleMarkdownClick(event) {
  const btn = event?.target?.closest?.('[data-code-idx]');
  if (!btn) return;
  event.stopPropagation();
  const idx = Number(btn.getAttribute('data-code-idx'));
  const code = markdownPayload.value.codeBlocks[idx];
  if (typeof code !== 'string') return;
  try {
    await navigator.clipboard.writeText(code);
    btn.classList.add('ai-code-copy-btn--copied');
    const iconEl = btn.querySelector('.ai-code-copy-ico');
    const textEl = btn.querySelector('.ai-code-copy-text');
    if (iconEl) {
      iconEl.classList.remove('mdi-content-copy');
      iconEl.classList.add('mdi-check');
    }
    if (textEl) textEl.textContent = t('ai_copied');
    btn.setAttribute('aria-label', t('ai_copied'));
    btn.setAttribute('title', t('ai_copied'));

    const existingTimer = codeCopyTimers.get(btn);
    if (existingTimer) clearTimeout(existingTimer);
    const resetTimer = setTimeout(() => {
      btn.classList.remove('ai-code-copy-btn--copied');
      if (iconEl) {
        iconEl.classList.remove('mdi-check');
        iconEl.classList.add('mdi-content-copy');
      }
      if (textEl) textEl.textContent = t('ai_copy_code');
      btn.setAttribute('aria-label', t('ai_copy_code'));
      btn.setAttribute('title', t('ai_copy_code'));
      codeCopyTimers.delete(btn);
    }, 1800);
    codeCopyTimers.set(btn, resetTimer);
  } catch {
    // clipboard unavailable
  }
}

const isArabicRtl = computed(() => {
  const raw = isUser.value ? String(props.message.content || '') : String(visibleContent.value || '');
  if (!raw.trim()) return false;
  const prose = raw
    .replace(/```[\s\S]*?```/g, ' ')
    .replace(/`[^`]*`/g, ' ');
  const arabicMatches = prose.match(/[\u0600-\u06FF\u0750-\u077F\u08A0-\u08FF]/g) || [];
  if (arabicMatches.length === 0) return false;
  const latinMatches = prose.match(/[A-Za-z\u00C0-\u024F]/g) || [];
  return arabicMatches.length >= latinMatches.length;
});

const foldedPreviewText = computed(() => {
  const txt = visibleContent.value || errorDisplayText.value;
  if (!txt) return '';
  return txt
    .replace(/```[\s\S]*?```/g, ' ')
    .replace(/^[-*_]{3,}$/gm, ' ')
    .replace(/[#>*_`|\-]+/g, ' ')
    .replace(/\s+/g, ' ')
    .trim();
});

/* ── AI Image Extraction-to-Form Card Helpers ────── */
const IMG_EXTRACT_MODULE_STYLES = Object.freeze({
  charges: { accent: '#42A5F5', icon: 'mdi-truck-delivery-outline', labelKey: 'ai_img_extract_mod_charges', routeName: 'list_charge' },
  shippings: { accent: '#4643a0', icon: 'mdi-truck-fast-outline', labelKey: 'ai_img_extract_mod_shippings', routeName: 'list_shipping' },
  production: { accent: '#00897B', icon: 'mdi-factory', labelKey: 'ai_img_extract_mod_production', routeName: 'production_list' },
  fortnight: { accent: '#42A5F5', icon: 'mdi-account-hard-hat', labelKey: 'ai_img_extract_mod_fortnight', routeName: 'fortnight_management' },
  supplier_invoices: { accent: '#E65100', icon: 'mdi-file-document-outline', labelKey: 'ai_img_extract_mod_supplier_invoices', routeName: 'list_supplier_invoice' },
  client_invoices: { accent: '#00838F', icon: 'mdi-receipt-text-outline', labelKey: 'ai_img_extract_mod_client_invoices', routeName: 'list_client_invoice' },
  supplier_payments: { accent: '#E65100', icon: 'mdi-cash-minus', labelKey: 'ai_img_extract_mod_supplier_payments', routeName: 'supplier_settlement' },
  client_payments: { accent: '#00838F', icon: 'mdi-cash-plus', labelKey: 'ai_img_extract_mod_client_payments', routeName: 'client_settlement' },
});

const imageExtractionDraft = computed(() => {
  const act = props.message.action_payload;
  if (act && typeof act === 'object' && act.kind === 'image_extraction_draft') {
    return act;
  }
  return null;
});

const isImageExtractionDraft = computed(() => Boolean(imageExtractionDraft.value));

const imgExtractStyle = computed(() =>
  IMG_EXTRACT_MODULE_STYLES[imageExtractionDraft.value?.module] || IMG_EXTRACT_MODULE_STYLES.charges
);

const imgExtractAccent = computed(() =>
  imageExtractionDraft.value?.accent_color || imgExtractStyle.value.accent
);

const imgExtractIcon = computed(() =>
  imageExtractionDraft.value?.icon || imgExtractStyle.value.icon
);

const imgExtractModuleLabelKey = computed(() => imgExtractStyle.value.labelKey);

const imgExtractRouteName = computed(() =>
  imageExtractionDraft.value?.route_name || imgExtractStyle.value.routeName
);

const imgExtractIsSaved = computed(() =>
  String(imageExtractionDraft.value?.status || '').toLowerCase() === 'saved'
);

const imgExtractConfidencePct = computed(() => {
  const c = imageExtractionDraft.value?.confidence;
  if (c === null || c === undefined || Number.isNaN(Number(c))) return null;
  const val = Number(c);
  return Math.round(val <= 1 ? val * 100 : val);
});

const imgExtractWarnings = computed(() =>
  Array.isArray(imageExtractionDraft.value?.warnings)
    ? imageExtractionDraft.value.warnings.filter(Boolean)
    : []
);

const imgExtractMetaChips = computed(() => {
  const d = imageExtractionDraft.value;
  if (!d || typeof d !== 'object') return [];
  const fd = d.form_data && typeof d.form_data === 'object' ? d.form_data : {};
  const chips = [];
  if (fd.date) {
    chips.push({ label: t('date'), value: String(fd.date).slice(0, 10), icon: 'mdi-calendar' });
  }
  if (Array.isArray(fd.details) && fd.details.length > 0) {
    chips.push({ label: t('detail_lines'), value: String(fd.details.length), icon: 'mdi-format-list-bulleted' });
    const totWeight = fd.details.reduce((s, r) => s + (Number(r?.weight) || 0), 0);
    if (totWeight > 0) {
      chips.push({ label: t('total_weight'), value: `${totWeight.toLocaleString(locale.value || undefined, { maximumFractionDigits: 2 })} Kg`, icon: 'mdi-weight-kilogram' });
    }
    const totPrice = fd.details.reduce((s, r) => s + (Number(r?.total_price) || 0), 0);
    if (totPrice > 0) {
      chips.push({ label: t('total_price'), value: totPrice.toLocaleString(locale.value || undefined, { maximumFractionDigits: 2 }), icon: 'mdi-cash', color: 'success' });
    }
  }
  if (Array.isArray(fd.rows) && fd.rows.length > 0) {
    chips.push({ label: t('workforces_count'), value: String(fd.rows.length), icon: 'mdi-account-hard-hat' });
    const totPay = fd.rows.reduce((s, r) => s + (Number(r?.price) || 0), 0);
    if (totPay > 0) {
      chips.push({ label: t('total_price'), value: totPay.toLocaleString(locale.value || undefined, { maximumFractionDigits: 2 }), icon: 'mdi-cash', color: 'success' });
    }
  }
  if (Array.isArray(fd.tracking_numbers) && fd.tracking_numbers.length > 0) {
    chips.push({ label: t('ai_img_extract_invoice_numbers'), value: fd.tracking_numbers.join(', '), icon: 'mdi-pound' });
  }
  if (fd.amount && Number(fd.amount) > 0) {
    chips.push({ label: t('payment_amount'), value: Number(fd.amount).toLocaleString(locale.value || undefined, { maximumFractionDigits: 2 }), icon: 'mdi-cash', color: 'success' });
  }
  if (fd.reference) {
    chips.push({ label: t('payment_reference'), value: String(fd.reference), icon: 'mdi-pound' });
  }
  return chips.slice(0, 5);
});

/* ── Stage 8A Charge Reminder Card Helpers ───────── */
const chargeReminderProposal = computed(() => {
  const act = props.message.action_payload;
  if (act && typeof act === 'object' && act.kind === 'charge_reminder_proposal') {
    return act;
  }
  return null;
});

const isChargeReminderProposal = computed(() => Boolean(chargeReminderProposal.value));

const chargeReminderEvent = computed(() => {
  const act = props.message.action_payload;
  if (act && typeof act === 'object' && act.kind === 'charge_reminder_event') {
    return act;
  }
  return null;
});

const isChargeReminderEvent = computed(() => Boolean(chargeReminderEvent.value));

const chargeReminderActionLoading = computed(() =>
  Boolean(
    chargeReminderProposal.value?.proposal_uuid &&
    store.chargeReminderActionUuid === chargeReminderProposal.value.proposal_uuid
  )
);

function resolveReminderMetricLabel(metric, fallback = '') {
  if (metric === 'total_weight') return t('charge_reminder_metric_total_weight');
  if (metric === 'total_price') return t('charge_reminder_metric_total_price');
  if (metric === 'total_ttc') return t('charge_reminder_metric_total_ttc');
  return fallback || metric || '—';
}

function formatReminderVal(val, unit, metric) {
  if (val === null || val === undefined || val === '' || Number.isNaN(Number(val))) {
    return '—';
  }
  const numStr = Number(val).toLocaleString(locale.value || undefined, { maximumFractionDigits: 2 });
  const unitStr = (unit === 'kg' || unit === 'Kg' || metric === 'total_weight') ? 'Kg' : (unit || 'MAD');
  return `${numStr} ${unitStr}`;
}

const chargeReminderMetricLabel = computed(() =>
  resolveReminderMetricLabel(chargeReminderProposal.value?.metric, chargeReminderProposal.value?.metric_label)
);

const chargeReminderMetricIcon = computed(() => {
  const m = chargeReminderProposal.value?.metric;
  if (m === 'total_weight') return 'mdi-weight-kilogram';
  if (m === 'total_ttc') return 'mdi-cash-check';
  return 'mdi-cash';
});

const chargeReminderScopeLabel = computed(() => {
  const p = chargeReminderProposal.value;
  if (!p) return '—';
  if (p.charge_label) return p.charge_label;
  if (p.scope === 'specific' && p.charge_id) return `${t('charge')} #${p.charge_id}`;
  return t('charge_reminder_scope_global');
});

const chargeReminderEventScopeLabel = computed(() => {
  const r = chargeReminderEvent.value?.reminder;
  if (!r) return '—';
  if (r.scope === 'specific' && r.charge_id) {
    return `${t('charge')} #${r.charge_id}`;
  }
  return t('charge_reminder_scope_global');
});

const chargeReminderFormattedThreshold = computed(() =>
  formatReminderVal(
    chargeReminderProposal.value?.threshold_value,
    chargeReminderProposal.value?.unit,
    chargeReminderProposal.value?.metric
  )
);

const chargeReminderFormattedCurrent = computed(() =>
  formatReminderVal(
    chargeReminderProposal.value?.current_value,
    chargeReminderProposal.value?.unit,
    chargeReminderProposal.value?.metric
  )
);

const chargeReminderStatusMeta = computed(() => {
  const st = chargeReminderProposal.value?.status || 'awaiting_confirmation';
  if (st === 'confirmed') {
    return { color: 'success', icon: 'mdi-check-decagram-outline', labelKey: 'charge_reminder_status_confirmed' };
  }
  if (st === 'cancelled') {
    return { color: 'red-lighten-1', icon: 'mdi-close-circle-outline', labelKey: 'charge_reminder_status_cancelled' };
  }
  if (st === 'expired') {
    return { color: 'warning', icon: 'mdi-clock-alert-outline', labelKey: 'charge_reminder_status_expired' };
  }
  return { color: '#42A5F5', icon: 'mdi-bell-plus-outline', labelKey: 'charge_reminder_status_awaiting_confirmation' };
});

/* ── Stage 4B Mutation Proposal & Legacy Card Helpers ─ */
const mutationProposal = computed(() => {
  const act = props.message.action_payload;
  if (act && typeof act === 'object' && act.kind === 'mutation_proposal') {
    return act;
  }
  const direct = props.message.mutation_proposal;
  if (direct && typeof direct === 'object') {
    return { ...direct, kind: 'mutation_proposal' };
  }
  return null;
});

const isMutationProposal = computed(() => Boolean(mutationProposal.value));

const isChargesProposal = computed(() =>
  String(mutationProposal.value?.module_key || '').toLowerCase() === 'charges'
);

const isProductionProposal = computed(() =>
  String(mutationProposal.value?.module_key || '').toLowerCase() === 'production'
);

const isShippingProposal = computed(() =>
  String(mutationProposal.value?.module_key || '').toLowerCase() === 'shippings'
);

const isTrashProposal = computed(() => {
  const mod = String(mutationProposal.value?.module_key || '').toLowerCase();
  const op = String(mutationProposal.value?.operation_type || '').toLowerCase();
  const act = String(mutationProposal.value?.action_name || '').toLowerCase();
  return mod === 'trash' || ['soft_delete', 'restore'].includes(op) || act.startsWith('trash.');
});

const isRestoreProposal = computed(() => {
  if (!isTrashProposal.value) return false;
  const op = String(mutationProposal.value?.operation_type || mutationProposal.value?.preview_summary?.operation_type || '').toLowerCase();
  const act = String(mutationProposal.value?.action_name || '').toLowerCase();
  return op === 'restore' || act.includes('restore');
});

const isSoftDeleteProposal = computed(() => isTrashProposal.value && !isRestoreProposal.value);

const trashCurrency = computed(() =>
  String(mutationProposal.value?.preview_summary?.currency || 'MAD')
);

const trashEntityLabel = computed(() =>
  String(
    mutationProposal.value?.preview_summary?.entity_label
    || mutationProposal.value?.preview_summary?.model_name
    || mutationProposal.value?.preview_summary?.entity
    || ''
  ).trim()
);

const trashSummaryText = computed(() =>
  String(mutationProposal.value?.preview_summary?.summary || mutationProposal.value?.summary || '').trim()
);

const trashPreviewRows = computed(() => {
  if (!isTrashProposal.value) return [];
  const ps = mutationProposal.value?.preview_summary || {};
  const raw = Array.isArray(ps.rows) ? ps.rows : (Array.isArray(ps.records) ? ps.records : []);
  return raw.slice(0, 20).map((r) => {
    const amtRaw = r?.amount ?? r?.price ?? r?.total_ttc ?? r?.total_price ?? null;
    const amt = amtRaw !== null && amtRaw !== undefined && amtRaw !== '' && Number.isFinite(Number(amtRaw))
      ? Number(amtRaw)
      : null;
    return {
      id: r?.id ?? null,
      date: r?.date ? String(r.date).slice(0, 10) : '',
      label: String(r?.label || r?.workforce_name || r?.name || r?.reference || '').trim() || `#${r?.id ?? ''}`,
      amount: amt,
      currency: r?.currency || trashCurrency.value,
    };
  });
});

const trashAffectedDatesLabel = computed(() => {
  const ps = mutationProposal.value?.preview_summary || {};
  const list = Array.isArray(ps.affected_dates) && ps.affected_dates.length
    ? ps.affected_dates
    : [...new Set(trashPreviewRows.value.map((r) => r.date).filter(Boolean))].sort();
  if (!list.length) return '';
  return list.length <= 3 ? list.join(', ') : `${list[0]} → ${list[list.length - 1]}`;
});

const trashTotalAmount = computed(() => {
  if (!isTrashProposal.value) return null;
  const explicit = mutationProposal.value?.preview_summary?.total_amount ?? mutationProposal.value?.preview_summary?.total_price;
  if (explicit !== undefined && explicit !== null && Number.isFinite(Number(explicit))) {
    return Number(explicit);
  }
  const hasAmt = trashPreviewRows.value.some((r) => r.amount !== null);
  return hasAmt ? trashPreviewRows.value.reduce((acc, r) => acc + (r.amount ?? 0), 0) : null;
});

const dataEntryBatchFromProposal = computed(() => {
  const p = mutationProposal.value;
  if (!p || typeof p !== 'object') return null;
  return p.data_entry_batch
    || p.preview_summary?.data_entry_batch
    || p.execution_result?.data_entry_batch
    || null;
});

const isDataEntryProposal = computed(() =>
  String(mutationProposal.value?.module_key || '').toLowerCase() === 'data_entry'
  || Boolean(dataEntryBatchFromProposal.value)
);

const dataEntryBatch = computed(() => {
  const raw = dataEntryBatchFromProposal.value;
  if (!raw) return null;
  const cached = store.getDataEntryBatch?.(raw.uuid || raw.id);
  return cached ? { ...raw, ...cached } : raw;
});

const dataEntryBatchStatus = computed(() =>
  String(dataEntryBatch.value?.status || '').toLowerCase()
);

const dataEntryStatusColor = computed(() => {
  switch (dataEntryBatchStatus.value) {
    case 'completed':
      return '#22c55e';
    case 'partial_completed':
      return '#f59e0b';
    case 'failed':
    case 'rolled_back':
      return '#ef4444';
    default:
      return '#42A5F5';
  }
});

const dataEntryStatusLabel = computed(() => {
  const st = dataEntryBatchStatus.value;
  if (!st) return '';
  const key = `ai_mutation_data_entry_status_${st}`;
  const translated = t(key);
  return translated && translated !== key ? translated : st;
});

const dataEntrySourceLabel = computed(() => {
  const src = String(dataEntryBatch.value?.source_type || '').toLowerCase();
  if (!src) return '';
  const key = `ai_mutation_data_entry_source_${src}`;
  const translated = t(key);
  return translated && translated !== key ? translated : src.toUpperCase();
});

const dataEntryDuplicateLabel = computed(() => {
  const pol = String(dataEntryBatch.value?.duplicate_policy || '').toLowerCase();
  if (!pol) return '';
  const key = `ai_mutation_data_entry_duplicate_${pol}`;
  const translated = t(key);
  return translated && translated !== key ? translated : pol;
});

const dataEntryProgressPct = computed(() => {
  const b = dataEntryBatch.value;
  if (!b) return 0;
  const explicit = Number(b.progress_percentage);
  if (Number.isFinite(explicit)) return Math.min(100, Math.max(0, explicit));
  const total = Number(b.total_chunks || 0);
  const done = Number(b.processed_chunks || 0);
  if (total <= 0) return 0;
  return Math.min(100, Math.round((done / total) * 10000) / 100);
});

const showDataEntryProgressStrip = computed(() =>
  ['queued', 'running', 'completed', 'partial_completed', 'failed', 'rolled_back'].includes(dataEntryBatchStatus.value)
);

const proposalAccentColor = computed(() => {
  if (isSoftDeleteProposal.value) return '#D97706';
  if (isRestoreProposal.value) return '#10B981';
  if (isDataEntryProposal.value) return '#42A5F5';
  if (isProductionProposal.value) return '#00897B';
  if (isShippingProposal.value) return '#4643a0';
  if (isChargesProposal.value) return '#42A5F5';
  return mutationProposal.value?.executable ? '#2563EB' : '#42A5F5';
});

const isCardRtl = computed(() => {
  if (isArabicRtl.value) return true;
  const code = String(locale.value || '').toLowerCase().split(/[-_]/)[0];
  if (['ar', 'he', 'fa', 'ur'].includes(code)) return true;
  if (typeof document !== 'undefined') {
    return document.documentElement?.dir === 'rtl';
  }
  return false;
});

const chargesCardHint = computed(() => {
  if (!isChargesProposal.value) return '';
  const action = String(mutationProposal.value?.action_name || '').toLowerCase();
  if (action === 'submit_draft_charge') return t('ai_mutation_charges_card_submit_hint');
  if (action === 'cancel_draft_charge') return t('ai_mutation_charges_card_cancel_hint');
  if (action === 'bulk_create_draft_charges') return t('ai_mutation_charges_card_bulk_hint');
  return t('ai_mutation_charges_card_draft_hint');
});

const chargesFinancialSummary = computed(() => {
  if (!isChargesProposal.value) return null;
  const fs = mutationProposal.value?.preview_summary?.financial_summary;
  return fs && typeof fs === 'object' ? fs : null;
});

const chargesTotalWeight = computed(() => {
  const fs = chargesFinancialSummary.value;
  if (!fs) return null;
  const raw = fs.total_weight_kg ?? fs.total_weight ?? null;
  if (raw === null || raw === undefined) return null;
  const n = Number(raw);
  return Number.isFinite(n) ? n : null;
});

const chargesHighValueExceeded = computed(() => {
  const fs = chargesFinancialSummary.value;
  return Boolean(
    fs?.exceeds_high_value_threshold
    ?? mutationProposal.value?.preview_summary?.exceeds_high_value_threshold
  );
});

const chargesDraftStateKey = computed(() => {
  const fs = chargesFinancialSummary.value;
  const action = String(mutationProposal.value?.action_name || '').toLowerCase();
  if (action === 'cancel_draft_charge' || mutationProposalStatus.value === 'cancelled' || fs?.is_cancelled || fs?.deleted_at) {
    return 'cancelled';
  }
  if (Boolean(fs?.allow_invoice)) {
    return 'invoicing_ready';
  }
  return 'draft';
});

const chargesDraftStateLabel = computed(() => {
  if (chargesDraftStateKey.value === 'cancelled') return t('ai_mutation_charges_state_cancelled');
  if (chargesDraftStateKey.value === 'invoicing_ready') return t('ai_mutation_charges_state_invoicing_ready');
  return t('ai_mutation_charges_state_draft');
});

const chargesDraftStateColor = computed(() => {
  if (chargesDraftStateKey.value === 'cancelled') return 'error';
  if (chargesDraftStateKey.value === 'invoicing_ready') return 'success';
  return '#42A5F5';
});

function formatChargeNum(val) {
  const n = Number(val);
  if (!Number.isFinite(n)) return String(val ?? '0');
  return n.toLocaleString(resolvedIntlLocale.value, { maximumFractionDigits: 2 });
}

function formatChargeMoney(val) {
  const n = Number(val);
  if (!Number.isFinite(n)) return '0.00';
  return n.toLocaleString(resolvedIntlLocale.value, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}

const productionCardHint = computed(() => {
  if (!isProductionProposal.value) return '';
  const action = String(mutationProposal.value?.action_name || '').toLowerCase();
  if (action === 'submit_draft_production') return t('ai_mutation_production_card_submit_hint');
  if (action === 'cancel_draft_production') return t('ai_mutation_production_card_cancel_hint');
  if (action === 'bulk_create_draft_productions') return t('ai_mutation_production_card_bulk_hint');
  return t('ai_mutation_production_card_draft_hint');
});

const productionSummary = computed(() => {
  if (!isProductionProposal.value) return null;
  const ps = mutationProposal.value?.preview_summary?.production_summary;
  return ps && typeof ps === 'object' ? ps : null;
});

const productionTotalWeight = computed(() => {
  const ps = productionSummary.value;
  if (!ps) return null;
  const raw = ps.total_weight_kg ?? ps.total_weight ?? null;
  if (raw === null || raw === undefined) return null;
  const n = Number(raw);
  return Number.isFinite(n) ? n : null;
});

const productionTotalPrice = computed(() => {
  const ps = productionSummary.value;
  if (!ps) return null;
  const raw = ps.total_price_mad ?? ps.total_price ?? null;
  if (raw === null || raw === undefined) return null;
  const n = Number(raw);
  return Number.isFinite(n) ? n : null;
});

const productionEquilibriumKg = computed(() => {
  const ps = productionSummary.value;
  if (!ps) return null;
  const raw = ps.equilibrium_kg ?? ps.equilibrium ?? null;
  if (raw === null || raw === undefined) return null;
  const n = Number(raw);
  return Number.isFinite(n) ? n : null;
});

const productionEquilibriumStatus = computed(() => {
  const status = String(productionSummary.value?.equilibrium_status || '').toLowerCase();
  if (['surplus', 'shortage', 'balanced'].includes(status)) return status;
  return '';
});

const productionEquilibriumColor = computed(() => {
  if (productionEquilibriumStatus.value === 'surplus') return 'warning';
  if (productionEquilibriumStatus.value === 'shortage') return 'error';
  return 'success';
});

const productionEquilibriumIcon = computed(() => {
  if (productionEquilibriumStatus.value === 'surplus') return 'mdi-scale-unbalanced';
  if (productionEquilibriumStatus.value === 'shortage') return 'mdi-alert-circle-outline';
  return 'mdi-scale-balance';
});

const productionEquilibriumLabel = computed(() => {
  const st = productionEquilibriumStatus.value;
  if (st === 'surplus') return t('ai_mutation_production_eq_surplus');
  if (st === 'shortage') return t('ai_mutation_production_eq_shortage');
  if (st === 'balanced') return t('ai_mutation_production_eq_balanced');
  return '';
});

const productionChargeId = computed(() => {
  const ps = productionSummary.value;
  const target0 = Array.isArray(mutationProposal.value?.target_identifiers)
    ? mutationProposal.value.target_identifiers[0]
    : null;
  const raw = ps?.charge_id
    ?? mutationProposal.value?.normalized_payload?.production?.charge_id
    ?? target0?.charge_id
    ?? null;
  if (raw === null || raw === undefined || raw === '') return null;
  const n = Number(raw);
  return Number.isFinite(n) && n > 0 ? n : null;
});

const productionLotBadge = computed(() => {
  const prodPayload = mutationProposal.value?.normalized_payload?.production;
  const target0 = Array.isArray(mutationProposal.value?.target_identifiers)
    ? mutationProposal.value.target_identifiers[0]
    : null;
  const list = [
    ...(Array.isArray(prodPayload?.production_tracking_number) ? prodPayload.production_tracking_number : []),
    ...(Array.isArray(target0?.production_tracking_number) ? target0.production_tracking_number : []),
    ...(Array.isArray(prodPayload?.reception_tracking_number) ? prodPayload.reception_tracking_number : []),
  ].map((v) => String(v || '').trim()).filter(Boolean);
  if (list.length === 0) return '';
  return list.length > 1 ? `${list[0]} (+${list.length - 1})` : list[0];
});

const productionDraftStateKey = computed(() => {
  const ps = productionSummary.value;
  const action = String(mutationProposal.value?.action_name || '').toLowerCase();
  if (action === 'cancel_draft_production' || mutationProposalStatus.value === 'cancelled' || ps?.is_cancelled || ps?.deleted_at) {
    return 'cancelled';
  }
  if (Boolean(ps?.allow_invoice)) {
    return 'invoicing_ready';
  }
  return 'draft';
});

const productionDraftStateLabel = computed(() => {
  if (productionDraftStateKey.value === 'cancelled') return t('ai_mutation_production_state_cancelled');
  if (productionDraftStateKey.value === 'invoicing_ready') return t('ai_mutation_production_state_invoicing_ready');
  return t('ai_mutation_production_state_draft');
});

const productionDraftStateColor = computed(() => {
  if (productionDraftStateKey.value === 'cancelled') return 'error';
  if (productionDraftStateKey.value === 'invoicing_ready') return 'success';
  return '#00897B';
});

const shippingCardHint = computed(() => {
  if (!isShippingProposal.value) return '';
  const action = String(mutationProposal.value?.action_name || '').toLowerCase();
  if (action === 'submit_draft_shipping') return t('ai_mutation_shipping_card_submit_hint');
  if (action === 'cancel_draft_shipping') return t('ai_mutation_shipping_card_cancel_hint');
  if (action === 'bulk_create_draft_shippings') return t('ai_mutation_shipping_card_bulk_hint');
  return t('ai_mutation_shipping_card_draft_hint');
});

const shippingSummary = computed(() => {
  if (!isShippingProposal.value) return null;
  const ss = mutationProposal.value?.preview_summary?.shipping_summary;
  if (ss && typeof ss === 'object') return ss;
  const fs = mutationProposal.value?.preview_summary?.financial_summary;
  return fs && typeof fs === 'object' ? fs : null;
});

const shippingTotalTtc = computed(() => {
  const ss = shippingSummary.value;
  if (!ss) return null;
  const raw = ss.total_ttc ?? mutationProposal.value?.preview_summary?.financial_summary?.total_ttc ?? null;
  if (raw === null || raw === undefined) return null;
  const n = Number(raw);
  return Number.isFinite(n) ? n : null;
});

const shippingTotalWeight = computed(() => {
  const ss = shippingSummary.value;
  if (!ss) return null;
  const raw = ss.total_weight_kg ?? ss.total_weight ?? mutationProposal.value?.preview_summary?.financial_summary?.total_weight_kg ?? null;
  if (raw === null || raw === undefined) return null;
  const n = Number(raw);
  return Number.isFinite(n) ? n : null;
});

const shippingDirection = computed(() => {
  const ss = shippingSummary.value;
  const shipPayload = mutationProposal.value?.normalized_payload?.shipping;
  const target0 = Array.isArray(mutationProposal.value?.target_identifiers)
    ? mutationProposal.value.target_identifiers[0]
    : null;
  const raw = ss?.direction ?? shipPayload?.direction ?? target0?.direction ?? '';
  const dir = String(raw || '').toLowerCase();
  if (dir === 'export' || dir === 'local') return dir;
  return '';
});

const shippingClientLabel = computed(() => {
  const ss = shippingSummary.value;
  const ps = mutationProposal.value?.preview_summary;
  const shipPayload = mutationProposal.value?.normalized_payload?.shipping;
  const target0 = Array.isArray(mutationProposal.value?.target_identifiers)
    ? mutationProposal.value.target_identifiers[0]
    : null;
  const name = ss?.client_name || ps?.client_name || shipPayload?.client_name;
  if (name) return String(name);
  const id = ss?.client_id ?? ps?.client_id ?? shipPayload?.client_id ?? target0?.client_id;
  return id !== null && id !== undefined && id !== '' ? `#${id}` : '';
});

const shippingLotBadge = computed(() => {
  const ss = shippingSummary.value;
  const shipPayload = mutationProposal.value?.normalized_payload?.shipping;
  const targetList = Array.isArray(mutationProposal.value?.target_identifiers)
    ? mutationProposal.value.target_identifiers
    : [];
  const bulkItems = Array.isArray(mutationProposal.value?.normalized_payload?.items)
    ? mutationProposal.value.normalized_payload.items
    : [];
  const stockImpact = Array.isArray(mutationProposal.value?.preview_summary?.stock_impact)
    ? mutationProposal.value.preview_summary.stock_impact
    : [];

  const toList = (val) => (Array.isArray(val) ? val : (val ? [val] : []));
  const raw = [
    ...toList(ss?.shipping_tracking_number),
    ...toList(ss?.tracking_onp_numbers),
    ...toList(shipPayload?.shipping_tracking_number),
    ...toList(shipPayload?.tracking_onp_numbers),
    ...targetList.flatMap((tItem) => [
      ...toList(tItem?.shipping_tracking_number),
      ...toList(tItem?.tracking_onp_numbers),
    ]),
    ...bulkItems.flatMap((bItem) => [
      ...toList(bItem?.shipping_tracking_number),
      ...toList(bItem?.tracking_onp_numbers),
    ]),
    ...stockImpact.map((sItem) => sItem?.lot_number || (sItem?.selected_balance_id ? `Lot #${sItem.selected_balance_id}` : '')),
  ];
  const list = [...new Set(raw.map((v) => String(v || '').trim()).filter(Boolean))];
  if (list.length === 0) return '';
  return list.length > 1 ? `${list[0]} (+${list.length - 1})` : list[0];
});

const shippingPlafondWarning = computed(() => {
  const p = shippingSummary.value?.client_plafond
    || shippingSummary.value?.plafond
    || mutationProposal.value?.preview_summary?.financial_summary?.plafond;
  return Boolean(p && (p.is_reached || p.is_blocked));
});

const shippingDraftStateKey = computed(() => {
  const ss = shippingSummary.value;
  const action = String(mutationProposal.value?.action_name || '').toLowerCase();
  if (action === 'cancel_draft_shipping' || mutationProposalStatus.value === 'cancelled' || ss?.is_cancelled || ss?.deleted_at) {
    return 'cancelled';
  }
  if (Boolean(ss?.allow_invoice)) {
    return 'invoicing_ready';
  }
  return 'draft';
});

const shippingDraftStateLabel = computed(() => {
  if (shippingDraftStateKey.value === 'cancelled') return t('ai_mutation_shipping_state_cancelled');
  if (shippingDraftStateKey.value === 'invoicing_ready') return t('ai_mutation_shipping_state_invoicing_ready');
  return t('ai_mutation_shipping_state_draft');
});

const shippingDraftStateColor = computed(() => {
  if (shippingDraftStateKey.value === 'cancelled') return 'error';
  if (shippingDraftStateKey.value === 'invoicing_ready') return 'success';
  return '#4643a0';
});

const mutationProposalStatus = computed(() =>
  String(mutationProposal.value?.status || 'draft').toLowerCase()
);

const mutationProposalExpired = computed(() => {
  if (mutationProposalStatus.value === 'expired') return true;
  if (mutationProposal.value?.is_expired) return true;
  const raw = mutationProposal.value?.expires_at;
  if (!raw) return false;
  const parsed = Date.parse(raw);
  return Number.isFinite(parsed) && parsed <= Date.now();
});

const mutationRiskColor = computed(() => {
  const r = String(mutationProposal.value?.risk_level || 'medium').toLowerCase();
  if (r === 'high') return 'error';
  if (r === 'low') return 'success';
  return 'warning';
});

const mutationRiskLabel = computed(() => {
  const r = String(mutationProposal.value?.risk_level || 'medium').toLowerCase();
  if (r === 'high') return t('ai_mutation_risk_high');
  if (r === 'low') return t('ai_mutation_risk_low');
  return t('ai_mutation_risk_medium');
});

const mutationStatusColor = computed(() => {
  switch (mutationProposalStatus.value) {
    case 'executed':
    case 'confirmed':
      return 'success';
    case 'queued':
      return isProductionProposal.value ? '#00897B' : (isShippingProposal.value ? '#4643a0' : (isChargesProposal.value ? '#42A5F5' : '#2563EB'));
    case 'conflict':
      return 'warning';
    case 'cancelled':
      return 'grey-darken-1';
    case 'expired':
    case 'failed':
      return 'error';
    case 'awaiting_confirmation':
      return 'amber-darken-2';
    default:
      return '#42A5F5';
  }
});

const mutationStatusLabel = computed(() => {
  const key = `ai_mutation_status_${mutationProposalStatus.value}`;
  const translated = t(key);
  return translated && translated !== key ? translated : mutationProposalStatus.value;
});

const mutationAuditRef = computed(() =>
  mutationProposal.value?.audit_ref
  || mutationProposal.value?.execution_result?.audit_ref
  || mutationProposal.value?.preview_summary?.execution_result?.audit_ref
  || mutationProposal.value?.preview_summary?.audit_ref
  || ''
);

function formatProposalExpiry(iso) {
  if (!iso) return '—';
  const d = new Date(iso);
  if (Number.isNaN(d.getTime())) return String(iso);
  return new Intl.DateTimeFormat(resolvedIntlLocale.value, {
    month: 'short',
    day: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
  }).format(d);
}

const actionRowCount = computed(() => {
  const act = props.message.action_payload;
  if (!act) return null;
  const spec = act.spec || act;
  if (act.affected_count !== undefined) return act.affected_count;
  if (act.estimated_count !== undefined) return act.estimated_count;
  if (Array.isArray(spec.records)) return spec.records.length;
  if (spec.repeat_count) return spec.repeat_count;
  return null;
});

const actionPreviewEntries = computed(() => {
  const act = props.message.action_payload;
  if (!act) return [];
  const spec = act.spec || act;
  const dataObj = spec.data || spec.where || (Array.isArray(spec.records) ? spec.records[0] : null);
  if (!dataObj || typeof dataObj !== 'object') return [];
  return Object.entries(dataObj)
    .slice(0, 6)
    .map(([k, v]) => ({
      label: k,
      value: typeof v === 'object' ? JSON.stringify(v) : String(v),
    }));
});

/* ── Copy & Click Handlers ───────────────────────── */
async function copyText(text, kind) {
  if (!text) return;
  try {
    await navigator.clipboard.writeText(String(text));
    if (kind === 'body') {
      copiedBody.value = true;
      if (copyBodyTimer) clearTimeout(copyBodyTimer);
      copyBodyTimer = setTimeout(() => { copiedBody.value = false; }, 1800);
    }
  } catch {
    // clipboard fallback
  }
}

async function copySql(queryItem, idx) {
  const sql = typeof queryItem === 'string'
    ? queryItem
    : (queryItem?.sql || queryItem?.query || '');
  if (!sql) return;
  try {
    await navigator.clipboard.writeText(String(sql));
    copiedSqlIdx.value = idx;
    if (copySqlTimer) clearTimeout(copySqlTimer);
    copySqlTimer = setTimeout(() => { copiedSqlIdx.value = null; }, 1800);
  } catch {
    // clipboard fallback
  }
}

function handleRowClick() {
  if (props.multiSelectMode) {
    emit('toggle-select', props.message);
  }
}
</script>

<style scoped>
/* ═══ Container-Aware Feed Layout ═══ */
.ai-msg-row {
  width: 100%;
  max-width: 920px;
  margin-inline: auto;
  min-width: 0;
  transition: max-width 220ms cubic-bezier(0.23, 1, 0.32, 1);
}

.ai-msg-row--box-expanded {
  max-width: 100%;
}

.ai-tabular {
  font-variant-numeric: tabular-nums;
}

.ai-muted-text {
  color: var(--ai-text-muted, #64748B);
}

.ai-msg-row--dark .ai-muted-text {
  color: var(--ai-text-muted, #94A3B8);
}

.ai-msg-col--user {
  max-width: min(76%, 640px);
  min-width: 0;
}

.ai-msg-col--assistant {
  width: 100%;
  max-width: 100%;
  min-width: 0;
  flex: 1 1 auto;
}

/* ═══ User Meta & Elevated Gradient Bubble ═══ */
.ai-user-meta {
  color: var(--ai-text-muted, #64748B);
}

.ai-msg-row--dark .ai-user-meta {
  color: var(--ai-text-muted, #94A3B8);
}

.ai-user-meta-name {
  color: var(--ai-text-secondary, #475569);
  font-weight: 600;
}

.ai-msg-row--dark .ai-user-meta-name {
  color: var(--ai-text-secondary, #CBD5E1);
}

.ai-msg-timestamp {
  font-size: 0.72rem;
  color: var(--ai-text-muted, #64748B);
  font-variant-numeric: tabular-nums;
}

.ai-msg-row--dark .ai-msg-timestamp {
  color: var(--ai-text-muted, #94A3B8);
}

.ai-meta-dot {
  width: 3px;
  height: 3px;
  border-radius: 50%;
  background: currentColor;
  opacity: 0.5;
  display: inline-block;
}

.ai-msg-card {
  min-width: 0;
  max-width: 100%;
  overflow: hidden;
  transition:
    border-color 180ms cubic-bezier(0.23, 1, 0.32, 1),
    box-shadow 180ms cubic-bezier(0.23, 1, 0.32, 1),
    outline-color 180ms cubic-bezier(0.23, 1, 0.32, 1),
    background-color 180ms cubic-bezier(0.23, 1, 0.32, 1);
}

.ai-msg-card--user {
  padding: 12px 16px;
  border-radius: 18px 18px 4px 18px !important;
  background: linear-gradient(135deg, #1565C0 0%, #1E88E5 55%, #42A5F5 100%) !important;
  color: #FFFFFF !important;
  box-shadow: 0 6px 20px rgba(21, 101, 192, 0.22), 0 1px 3px rgba(13, 71, 161, 0.16) !important;
}

.ai-msg-row--dark .ai-msg-card--user {
  background: linear-gradient(135deg, #1565C0 0%, #1976D2 52%, #2563EB 100%) !important;
  border: 1px solid rgba(144, 202, 249, 0.28);
  box-shadow: 0 8px 24px rgba(2, 6, 23, 0.42) !important;
}

.ai-user-excel-pill {
  background: rgba(255, 255, 255, 0.16);
  border: 1px solid rgba(255, 255, 255, 0.28);
}

/* ═══ Assistant Refined Card Surface ═══ */
.ai-msg-card--assistant {
  padding: 16px 20px;
  border-radius: 18px !important;
  background: var(--ai-surface, #FFFFFF) !important;
  border-color: var(--ai-border, rgba(21, 101, 192, 0.12)) !important;
  box-shadow:
    0 1px 3px rgba(15, 23, 42, 0.04),
    0 6px 20px rgba(21, 101, 192, 0.04) !important;
}

.ai-msg-row--dark .ai-msg-card--assistant {
  background: var(--ai-surface, #131B2E) !important;
  border-color: var(--ai-border, rgba(66, 165, 245, 0.18)) !important;
  box-shadow:
    0 6px 24px rgba(0, 0, 0, 0.30),
    inset 0 1px 0 rgba(255, 255, 255, 0.04) !important;
}

.ai-msg-card--box-expanded {
  padding: 20px 24px;
  border-color: #42A5F5 !important;
  outline: 2px solid rgba(66, 165, 245, 0.45);
  outline-offset: 2px;
  box-shadow:
    0 14px 36px rgba(21, 101, 192, 0.14),
    0 3px 10px rgba(15, 23, 42, 0.06) !important;
}

.ai-msg-row--dark .ai-msg-card--box-expanded {
  box-shadow:
    0 18px 44px rgba(0, 0, 0, 0.50),
    0 0 0 1px rgba(66, 165, 245, 0.32) !important;
}

.ai-msg-card--selected {
  outline: 2px solid #42A5F5;
  outline-offset: 2px;
}

.ai-msg-body-inner {
  min-width: 0;
  max-width: 100%;
}

/* ═══ Assistant Integrated Header Metadata Bar ═══ */
.ai-msg-topbar {
  border-color: var(--ai-border, rgba(21, 101, 192, 0.10)) !important;
}

.ai-msg-row--dark .ai-msg-topbar {
  border-color: var(--ai-border, rgba(66, 165, 245, 0.14)) !important;
}

.ai-msg-avatar-inline {
  width: 26px;
  height: 26px;
  border-radius: 9px;
  background: linear-gradient(135deg, #1565C0 0%, #1E88E5 48%, #42A5F5 100%);
  box-shadow: 0 2px 8px rgba(21, 101, 192, 0.28);
  position: relative;
}

.ai-msg-avatar-inline--streaming {
  animation: ai-avatar-glow 1.8s ease-in-out infinite;
}

@keyframes ai-avatar-glow {
  0%, 100% {
    box-shadow: 0 0 0 0 rgba(66, 165, 245, 0.42);
  }
  50% {
    box-shadow: 0 0 0 5px rgba(66, 165, 245, 0);
  }
}

.ai-assistant-name {
  color: var(--ai-text-primary, #0F172A);
  letter-spacing: -0.01em;
}

.ai-msg-row--dark .ai-assistant-name {
  color: var(--ai-text-primary, #F1F5F9);
}

.ai-meta-pill {
  display: inline-flex;
  align-items: center;
  height: 21px;
  padding: 0 8px;
  border-radius: 9999px;
  font-size: 0.69rem;
  font-weight: 600;
  line-height: 1;
  max-width: 160px;
  border: 1px solid var(--ai-border, rgba(21, 101, 192, 0.16));
  background: var(--ai-surface-subtle, #F1F5F9);
  color: var(--ai-text-secondary, #475569);
  white-space: nowrap;
}

.ai-msg-row--dark .ai-meta-pill {
  border-color: var(--ai-border, rgba(66, 165, 245, 0.20));
  background: var(--ai-surface-elevated, #1E293B);
  color: var(--ai-text-secondary, #CBD5E1);
}

.ai-meta-pill--model {
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
  font-size: 0.67rem;
}

.ai-meta-pill--accent {
  background: var(--ai-accent-soft, rgba(66, 165, 245, 0.11));
  border-color: rgba(66, 165, 245, 0.24);
  color: #1565C0;
}

.ai-msg-row--dark .ai-meta-pill--accent {
  background: var(--ai-accent-soft, rgba(66, 165, 245, 0.16));
  border-color: rgba(66, 165, 245, 0.30);
  color: #90CAF9;
}

.ai-meta-pill--solid {
  background: #42A5F5;
  border-color: #42A5F5;
  color: #FFFFFF;
}

.ai-meta-pill--interactive {
  cursor: pointer;
  background: var(--ai-accent-soft, rgba(66, 165, 245, 0.10));
  border-color: rgba(66, 165, 245, 0.24);
  color: #1565C0;
  transition: background-color 140ms ease, border-color 140ms ease, transform 140ms cubic-bezier(0.23, 1, 0.32, 1);
}

.ai-msg-row--dark .ai-meta-pill--interactive {
  color: #90CAF9;
}

.ai-meta-pill--interactive:active {
  transform: scale(0.96);
}

.ai-meta-pill--interactive:focus-visible {
  outline: 2px solid #42A5F5;
  outline-offset: 1px;
}

.ai-msg-expand-btn {
  min-width: 28px !important;
  height: 26px !important;
  padding: 0 10px !important;
}

.ai-msg-fold-btn {
  width: 26px !important;
  height: 26px !important;
}

/* Smooth Chevron Rotation */
.ai-chevron-rotatable {
  transition: transform 180ms cubic-bezier(0.23, 1, 0.32, 1);
}

.ai-chevron-rotatable--open {
  transform: rotate(180deg);
}

/* ═══ Live Pulse Indicator ═══ */
.ai-live-stage-pill {
  padding: 4px 10px;
  border-radius: 9999px;
  background: var(--ai-accent-soft, rgba(66, 165, 245, 0.12));
  border: 1px solid rgba(66, 165, 245, 0.25);
  color: #1565C0;
}

.ai-msg-row--dark .ai-live-stage-pill {
  color: #90CAF9;
}

.ai-live-pulse-dot {
  width: 8px;
  height: 8px;
  border-radius: 50%;
  background: #42A5F5;
  display: inline-block;
  position: relative;
  animation: ai-pulse-dot 1.4s cubic-bezier(0.23, 1, 0.32, 1) infinite;
}

@keyframes ai-pulse-dot {
  0%, 100% {
    opacity: 1;
    transform: scale(0.92);
    box-shadow: 0 0 0 0 rgba(66, 165, 245, 0.55);
  }
  50% {
    opacity: 0.85;
    transform: scale(1.1);
    box-shadow: 0 0 0 5px rgba(66, 165, 245, 0);
  }
}

/* ═══ Folded Message Bar & Reply Quote ═══ */
.ai-msg-folded-bar {
  background: var(--ai-surface-subtle, #F8FAFC);
  border: 1px dashed var(--ai-border-strong, rgba(66, 165, 245, 0.36));
  transition: background-color 160ms cubic-bezier(0.23, 1, 0.32, 1), border-color 160ms cubic-bezier(0.23, 1, 0.32, 1);
}

.ai-msg-row--dark .ai-msg-folded-bar {
  background: var(--ai-surface-subtle, #1A243B);
}

.ai-msg-folded-bar:focus-visible,
.ai-sql-header:focus-visible,
.ai-cot-header:focus-visible,
.ai-tool-trace-header:focus-visible {
  outline: 2px solid #42A5F5;
  outline-offset: 2px;
  border-radius: 10px;
}

.ai-user-text {
  white-space: pre-wrap;
  overflow-wrap: anywhere;
  word-break: break-word;
  line-height: 1.56;
}

.ai-user-text.ai-msg-rtl {
  text-align: right;
  direction: rtl;
}

.ai-reply-quote {
  background: var(--ai-accent-soft, rgba(66, 165, 245, 0.10));
  border-left: 3px solid #42A5F5;
}

.ai-reply-quote--user {
  background: rgba(255, 255, 255, 0.15);
  border-left-color: rgba(255, 255, 255, 0.9);
}

.ai-reply-quote--user * {
  color: #FFFFFF !important;
}

/* ═══ Collapsible CoT, Tool Trace & SQL Cards ═══ */
.ai-collapsible-card {
  background: var(--ai-surface-subtle, #F8FAFC);
  border: 1px solid var(--ai-border, rgba(21, 101, 192, 0.13)) !important;
  overflow: hidden;
  transition: border-color 180ms cubic-bezier(0.23, 1, 0.32, 1), box-shadow 180ms cubic-bezier(0.23, 1, 0.32, 1);
}

.ai-msg-row--dark .ai-collapsible-card {
  background: var(--ai-surface-subtle, #1A243B);
  border-color: var(--ai-border, rgba(66, 165, 245, 0.20)) !important;
}

.ai-cot-panel {
  border-left: 3px solid #42A5F5 !important;
}

.ai-cot-panel--streaming,
.ai-tool-trace-panel--running {
  border-color: rgba(66, 165, 245, 0.50) !important;
  box-shadow: 0 0 0 2px rgba(66, 165, 245, 0.10);
}

.ai-collapsible-title {
  color: #1565C0;
}

.ai-msg-row--dark .ai-collapsible-title {
  color: #90CAF9;
}

.ai-collapsible-toggle-cue {
  color: #1565C0;
}

.ai-msg-row--dark .ai-collapsible-toggle-cue {
  color: #90CAF9;
}

.ai-collapsible-divider {
  border-color: var(--ai-border, rgba(21, 101, 192, 0.12)) !important;
}

.ai-msg-row--dark .ai-collapsible-divider {
  border-color: var(--ai-border, rgba(66, 165, 245, 0.16)) !important;
}

.ai-cot-pre {
  margin: 0;
  max-height: 240px;
  overflow-y: auto;
  white-space: pre-wrap;
  word-break: break-word;
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
  font-size: 0.76rem;
  line-height: 1.58;
  color: var(--ai-text-secondary, #475569);
  scrollbar-width: thin;
}

.ai-msg-row--dark .ai-cot-pre {
  color: var(--ai-text-secondary, #CBD5E1);
}

.ai-msg-card--box-expanded .ai-cot-pre {
  max-height: none;
}

.ai-tool-header-icon {
  width: 22px;
  height: 22px;
  border-radius: 7px;
  background: var(--ai-accent-soft, rgba(66, 165, 245, 0.14));
}

.ai-tool-summary-dot {
  font-size: 0.7rem;
  font-weight: 700;
  color: var(--ai-text-secondary, #475569);
}

.ai-msg-row--dark .ai-tool-summary-dot {
  color: var(--ai-text-secondary, #CBD5E1);
}

.ai-tool-trace-item {
  background: var(--ai-surface, #FFFFFF);
  border-color: var(--ai-border, rgba(21, 101, 192, 0.12)) !important;
  min-width: 0;
  max-width: 100%;
}

.ai-msg-row--dark .ai-tool-trace-item {
  background: var(--ai-surface, #131B2E);
  border-color: var(--ai-border, rgba(66, 165, 245, 0.18)) !important;
}

.ai-tool-trace-list {
  max-height: 360px;
  overflow-y: auto;
  scrollbar-width: thin;
}

.ai-msg-card--box-expanded .ai-tool-trace-list {
  max-height: none;
  overflow-y: visible;
}

.ai-tool-name {
  color: var(--ai-text-primary, #0F172A);
  min-width: 0;
  max-width: 100%;
  white-space: normal;
  overflow-wrap: anywhere;
  word-break: break-word;
  line-height: 1.35;
}

.ai-msg-row--dark .ai-tool-name {
  color: var(--ai-text-primary, #F1F5F9);
}

.ai-tool-meta-chip {
  max-width: 100%;
}

.ai-tool-meta-chip :deep(.v-chip__content) {
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.ai-tool-error-box {
  max-width: 100%;
  white-space: pre-wrap;
  overflow-wrap: anywhere;
  word-break: break-word;
  background: rgba(var(--v-theme-error), 0.08);
  border: 1px solid rgba(var(--v-theme-error), 0.24);
  color: rgb(var(--v-theme-error));
}

/* ═══ SQL Inspection Drawer ═══ */
.ai-sql-query-card {
  background: #0B1221;
  color: #E2E8F0;
  border: 1px solid rgba(66, 165, 245, 0.22);
}

.ai-sql-card-bar {
  background: #131E35;
  border-bottom: 1px solid rgba(66, 165, 245, 0.16);
}

.ai-sql-badge-pill {
  font-size: 0.68rem;
  font-weight: 700;
  letter-spacing: 0.03em;
  padding: 2px 7px;
  border-radius: 6px;
  background: rgba(66, 165, 245, 0.18);
  color: #90CAF9;
}

.ai-sql-meta {
  color: #94A3B8;
  font-size: 0.72rem;
}

.ai-sql-copy-btn {
  border: 1px solid rgba(144, 202, 249, 0.24);
  background: rgba(30, 41, 59, 0.72);
  color: #CBD5E1;
  border-radius: 9999px;
  padding: 3px 9px;
  font-size: 0.7rem;
  font-weight: 600;
  cursor: pointer;
}

.ai-sql-copy-btn--copied {
  border-color: rgba(16, 185, 129, 0.48);
  background: rgba(16, 185, 129, 0.16);
  color: #34D399;
}

.ai-sql-pre {
  max-height: 260px;
  overflow: auto;
  white-space: pre-wrap;
  word-break: break-word;
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
  font-size: 0.76rem;
  line-height: 1.55;
  scrollbar-width: thin;
}

.ai-msg-card--box-expanded .ai-sql-pre {
  max-height: none;
}

/* ═══ Embedded Mutation, Batch & Trigger Cards ═══ */
.ai-action-card {
  border-color: var(--ai-border, rgba(66, 165, 245, 0.24)) !important;
  background: rgba(66, 165, 245, 0.04);
  min-width: 0;
  max-width: 100%;
}

.ai-msg-row--dark .ai-action-card {
  background: rgba(66, 165, 245, 0.08);
  border-color: rgba(66, 165, 245, 0.28) !important;
}

.ai-trigger-card {
  border-color: rgba(66, 165, 245, 0.28) !important;
  background: rgba(66, 165, 245, 0.05);
}

.ai-msg-row--dark .ai-trigger-card {
  border-color: rgba(66, 165, 245, 0.30) !important;
  background: rgba(66, 165, 245, 0.10);
}

.ai-mutation-proposal-card--4b {
  border-color: rgba(37, 99, 235, 0.32) !important;
  background: rgba(37, 99, 235, 0.04);
}

.ai-msg-row--dark .ai-mutation-proposal-card--4b {
  background: rgba(37, 99, 235, 0.12);
  border-color: rgba(96, 165, 250, 0.36) !important;
}

.ai-mutation-proposal-card--charges {
  border-color: rgba(66, 165, 245, 0.42) !important;
  background: linear-gradient(135deg, rgba(13, 71, 161, 0.03) 0%, rgba(21, 101, 192, 0.04) 40%, rgba(66, 165, 245, 0.07) 100%);
}

.ai-msg-row--dark .ai-mutation-proposal-card--charges {
  background: linear-gradient(135deg, rgba(13, 71, 161, 0.16) 0%, rgba(21, 101, 192, 0.14) 40%, rgba(66, 165, 245, 0.11) 100%);
  border-color: rgba(66, 165, 245, 0.40) !important;
}

.ai-charges-hint-chip,
.ai-production-hint-chip,
.ai-shipping-hint-chip {
  height: auto !important;
  min-height: 24px;
  padding-top: 3px;
  padding-bottom: 3px;
}

.ai-charges-notice-bar {
  border-color: rgba(66, 165, 245, 0.28) !important;
  background: rgba(66, 165, 245, 0.06);
}

.ai-msg-row--dark .ai-charges-notice-bar {
  border-color: rgba(66, 165, 245, 0.32) !important;
  background: rgba(66, 165, 245, 0.12);
}

.ai-mutation-proposal-card--production {
  border-color: rgba(0, 137, 123, 0.42) !important;
  background: linear-gradient(135deg, rgba(0, 105, 92, 0.03) 0%, rgba(0, 137, 123, 0.05) 40%, rgba(38, 166, 154, 0.07) 100%);
}

.ai-msg-row--dark .ai-mutation-proposal-card--production {
  background: linear-gradient(135deg, rgba(0, 105, 92, 0.18) 0%, rgba(0, 137, 123, 0.14) 40%, rgba(38, 166, 154, 0.11) 100%);
  border-color: rgba(38, 166, 154, 0.42) !important;
}

.ai-production-notice-bar {
  border-color: rgba(0, 137, 123, 0.28) !important;
  background: rgba(0, 137, 123, 0.06);
}

.ai-msg-row--dark .ai-production-notice-bar {
  border-color: rgba(38, 166, 154, 0.34) !important;
  background: rgba(0, 137, 123, 0.14);
}

.ai-mutation-proposal-card--shippings {
  border-color: rgba(70, 67, 160, 0.42) !important;
  background: linear-gradient(135deg, rgba(55, 46, 125, 0.03) 0%, rgba(70, 67, 160, 0.05) 40%, rgba(108, 102, 187, 0.07) 100%);
}

.ai-msg-row--dark .ai-mutation-proposal-card--shippings {
  background: linear-gradient(135deg, rgba(55, 46, 125, 0.22) 0%, rgba(70, 67, 160, 0.16) 40%, rgba(108, 102, 187, 0.13) 100%);
  border-color: rgba(108, 102, 187, 0.46) !important;
}

.ai-shipping-notice-bar {
  border-color: rgba(70, 67, 160, 0.30) !important;
  background: rgba(70, 67, 160, 0.06);
}

.ai-msg-row--dark .ai-shipping-notice-bar {
  border-color: rgba(108, 102, 187, 0.36) !important;
  background: rgba(70, 67, 160, 0.16);
}

.ai-mutation-proposal-card--data-entry {
  border-color: rgba(66, 165, 245, 0.42) !important;
  background: linear-gradient(135deg, rgba(13, 71, 161, 0.03) 0%, rgba(21, 101, 192, 0.05) 40%, rgba(66, 165, 245, 0.07) 100%);
}

.ai-msg-row--dark .ai-mutation-proposal-card--data-entry {
  background: linear-gradient(135deg, rgba(13, 71, 161, 0.18) 0%, rgba(21, 101, 192, 0.14) 40%, rgba(66, 165, 245, 0.11) 100%);
  border-color: rgba(66, 165, 245, 0.44) !important;
}

.ai-data-entry-progress-card {
  border-color: rgba(66, 165, 245, 0.26) !important;
  background: var(--ai-surface, #FFFFFF);
}

.ai-msg-row--dark .ai-data-entry-progress-card {
  border-color: rgba(66, 165, 245, 0.32) !important;
  background: rgba(15, 23, 42, 0.65);
}

.ai-mut-card-mono {
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
}

.ai-msg-alert {
  max-width: 100%;
  overflow-wrap: anywhere;
  word-break: break-word;
}

.ai-dynamic-wrap {
  width: 100%;
  min-width: 0;
}

/* ═══ Markdown Prose, Wide Scrollable Tables & Code Blocks ═══ */
.ai-markdown-wrap {
  min-width: 0;
  max-width: 100%;
}

.ai-markdown {
  min-width: 0;
  max-width: 100%;
  color: var(--ai-text-primary, #0F172A);
  font-size: 0.905rem;
  line-height: 1.66;
  overflow-wrap: anywhere;
  word-break: break-word;
}

.ai-msg-row--dark .ai-markdown {
  color: var(--ai-text-primary, #F1F5F9);
}

.ai-markdown :deep(a),
.ai-markdown :deep(p),
.ai-markdown :deep(li),
.ai-markdown :deep(blockquote) {
  overflow-wrap: anywhere;
  word-break: break-word;
}

.ai-markdown :deep(a) {
  color: #1565C0;
  text-decoration: underline;
  text-underline-offset: 2px;
}

.ai-msg-row--dark .ai-markdown :deep(a) {
  color: #64B5F6;
}

.ai-markdown :deep(pre),
.ai-markdown :deep(code),
.ai-sql-pre {
  direction: ltr;
  unicode-bidi: isolate;
  text-align: left;
}

.ai-markdown-wrap.ai-msg-rtl {
  text-align: right;
  direction: rtl;
}

.ai-markdown-wrap.ai-msg-rtl .ai-markdown :deep(ul),
.ai-markdown-wrap.ai-msg-rtl .ai-markdown :deep(ol) {
  padding-left: 0;
  padding-right: 1.4rem;
}

.ai-markdown-wrap.ai-msg-rtl .ai-markdown :deep(blockquote) {
  border-left: none;
  border-right: 3px solid #42A5F5;
  border-radius: 8px 0 0 8px;
}

.ai-markdown-wrap.ai-msg-rtl .ai-markdown :deep(th),
.ai-markdown-wrap.ai-msg-rtl .ai-markdown :deep(td) {
  text-align: right;
  border-right: none;
  border-left: 1px solid rgba(var(--v-border-color), 0.06);
}

.ai-markdown-wrap.ai-msg-rtl .ai-markdown :deep(th:last-child),
.ai-markdown-wrap.ai-msg-rtl .ai-markdown :deep(td:last-child) {
  border-left: none;
}

.ai-markdown-wrap.ai-msg-rtl .ai-stream-caret {
  margin-left: 0;
  margin-right: 2px;
}

.ai-markdown :deep(p) {
  margin: 0.55em 0;
  line-height: 1.66;
}

.ai-markdown :deep(p:first-child) {
  margin-top: 0;
}

.ai-markdown :deep(p:last-child) {
  margin-bottom: 0;
}

.ai-markdown :deep(h1),
.ai-markdown :deep(h2),
.ai-markdown :deep(h3),
.ai-markdown :deep(h4),
.ai-markdown :deep(h5),
.ai-markdown :deep(h6) {
  font-weight: 700;
  letter-spacing: -0.015em;
  line-height: 1.32;
  margin: 0.9em 0 0.45em;
}

.ai-markdown :deep(h1:first-child),
.ai-markdown :deep(h2:first-child),
.ai-markdown :deep(h3:first-child),
.ai-markdown :deep(h4:first-child) {
  margin-top: 0;
}

.ai-markdown :deep(.ai-md-hr) {
  border: 0;
  height: 1px;
  margin: 16px 0;
  background: linear-gradient(90deg, rgba(66, 165, 245, 0.34), rgba(66, 165, 245, 0.12), transparent);
}

/* Polished Fenced Code Block Card with Header Bar & Copy Feedback */
.ai-markdown :deep(.ai-code-block) {
  margin: 0.75em 0;
  border-radius: 12px;
  overflow: hidden;
  border: 1px solid rgba(66, 165, 245, 0.22);
  background: #0B1221;
  color: #E2E8F0;
}

.ai-markdown :deep(.ai-code-block-header) {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  padding: 6px 12px;
  background: #131E35;
  border-bottom: 1px solid rgba(66, 165, 245, 0.16);
}

.ai-markdown :deep(.ai-code-lang) {
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
  font-size: 0.68rem;
  font-weight: 700;
  letter-spacing: 0.05em;
  color: #90CAF9;
}

.ai-markdown :deep(.ai-code-copy-btn) {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  padding: 3px 9px;
  border-radius: 9999px;
  border: 1px solid rgba(144, 202, 249, 0.24);
  background: rgba(30, 41, 59, 0.72);
  color: #CBD5E1;
  font-size: 0.7rem;
  font-weight: 600;
  cursor: pointer;
  transition:
    background-color 140ms ease,
    border-color 140ms ease,
    color 140ms ease,
    transform 140ms cubic-bezier(0.23, 1, 0.32, 1);
}

.ai-markdown :deep(.ai-code-copy-btn:active) {
  transform: scale(0.96);
}

.ai-markdown :deep(.ai-code-copy-btn--copied) {
  border-color: rgba(16, 185, 129, 0.5);
  background: rgba(16, 185, 129, 0.16);
  color: #34D399;
}

.ai-markdown :deep(.ai-code-copy-ico) {
  font-size: 13px;
  line-height: 1;
}

.ai-markdown :deep(.ai-code-pre) {
  margin: 0;
  padding: 12px 14px;
  max-height: 360px;
  overflow: auto;
  border: none;
  border-radius: 0;
  background: transparent;
  color: #E2E8F0;
  font-size: 0.79rem;
  line-height: 1.55;
  scrollbar-width: thin;
}

.ai-markdown :deep(.ai-code-pre code),
.ai-msg-row--dark .ai-markdown :deep(.ai-code-pre code) {
  background: transparent !important;
  color: #E2E8F0 !important;
  padding: 0 !important;
  border-radius: 0 !important;
  font-size: inherit;
}

.ai-msg-card--box-expanded .ai-markdown :deep(.ai-code-pre) {
  max-height: none;
}

/* Horizontally Scrollable Markdown Table with Sticky Header & Crisp Striping */
.ai-markdown :deep(.ai-md-table-wrap) {
  width: 100%;
  max-width: 100%;
  max-height: 420px;
  overflow: auto;
  -webkit-overflow-scrolling: touch;
  margin: 0.8em 0;
  border-radius: 12px;
  border: 1px solid var(--ai-border, rgba(21, 101, 192, 0.15));
  background: var(--ai-surface, #FFFFFF);
}

.ai-msg-row--dark .ai-markdown :deep(.ai-md-table-wrap) {
  border-color: var(--ai-border, rgba(66, 165, 245, 0.22));
  background: var(--ai-surface, #131B2E);
}

.ai-msg-card--box-expanded .ai-markdown :deep(.ai-md-table-wrap) {
  max-height: none;
}

.ai-markdown :deep(table) {
  width: 100%;
  border-collapse: separate;
  border-spacing: 0;
  margin: 0;
  font-size: 0.835rem;
  font-variant-numeric: tabular-nums;
}

.ai-markdown :deep(thead th) {
  position: sticky;
  top: 0;
  z-index: 2;
  background: #EFF6FF !important;
  color: #0F172A !important;
  font-weight: 700;
  font-size: 0.78rem;
  white-space: nowrap;
  padding: 9px 13px;
  text-align: left;
  border-bottom: 1px solid rgba(21, 101, 192, 0.16);
  border-right: 1px solid rgba(21, 101, 192, 0.08);
}

.ai-msg-row--dark .ai-markdown :deep(thead th) {
  background: #182338 !important;
  color: #E2E8F0 !important;
  border-bottom-color: rgba(66, 165, 245, 0.24);
  border-right-color: rgba(66, 165, 245, 0.12);
}

.ai-markdown :deep(td) {
  padding: 8px 13px;
  border-bottom: 1px solid rgba(21, 101, 192, 0.08);
  border-right: 1px solid rgba(21, 101, 192, 0.06);
  text-align: left;
  vertical-align: middle;
}

.ai-msg-row--dark .ai-markdown :deep(td) {
  border-bottom-color: rgba(66, 165, 245, 0.12);
  border-right-color: rgba(66, 165, 245, 0.08);
}

.ai-markdown :deep(th:last-child),
.ai-markdown :deep(td:last-child) {
  border-right: none;
}

.ai-markdown :deep(tbody tr:last-child td) {
  border-bottom: none;
}

.ai-markdown :deep(tbody tr:nth-child(even) td) {
  background: rgba(241, 245, 249, 0.65);
}

.ai-msg-row--dark .ai-markdown :deep(tbody tr:nth-child(even) td) {
  background: rgba(30, 41, 59, 0.40);
}

.ai-markdown :deep(tbody tr td) {
  transition: background-color 140ms cubic-bezier(0.23, 1, 0.32, 1);
}

/* ═══ Practical Single-Row Message Action Bar ═══ */
.ai-msg-actions {
  width: 100%;
  flex-wrap: nowrap;
  overflow-x: auto;
  scrollbar-width: none;
  transition: opacity 160ms cubic-bezier(0.23, 1, 0.32, 1);
}

.ai-msg-actions::-webkit-scrollbar {
  display: none;
}

.ai-action-btn {
  min-width: 30px;
  height: 30px;
  padding: 0 7px;
  border: 1px solid transparent;
  border-radius: 9px;
  background: transparent;
  color: var(--ai-text-muted, #64748B);
  cursor: pointer;
  flex-shrink: 0;
  white-space: nowrap;
}

.ai-msg-row--dark .ai-action-btn {
  color: var(--ai-text-muted, #94A3B8);
}

.ai-action-btn:focus-visible {
  outline: 2px solid #42A5F5;
  outline-offset: 1px;
}

.ai-action-btn-label {
  font-size: 0.72rem;
  font-weight: 600;
  line-height: 1;
}

.ai-action-btn--active {
  color: #1565C0;
  background: var(--ai-accent-soft, rgba(66, 165, 245, 0.14));
  border-color: rgba(66, 165, 245, 0.24);
}

.ai-msg-row--dark .ai-action-btn--active {
  color: #64B5F6;
  background: rgba(66, 165, 245, 0.18);
  border-color: rgba(66, 165, 245, 0.30);
}

.ai-action-btn--copied {
  color: #059669;
  background: rgba(16, 185, 129, 0.12);
  border-color: rgba(16, 185, 129, 0.28);
  padding: 0 10px;
}

.ai-msg-row--dark .ai-action-btn--copied {
  color: #34D399;
  background: rgba(16, 185, 129, 0.18);
  border-color: rgba(16, 185, 129, 0.34);
}

.ai-action-btn--disliked {
  color: #DC2626;
  background: rgba(239, 68, 68, 0.10);
  border-color: rgba(239, 68, 68, 0.24);
}

.ai-msg-row--dark .ai-action-btn--disliked {
  color: #F87171;
  background: rgba(239, 68, 68, 0.16);
}

.ai-action-sep {
  width: 1px;
  height: 14px;
  background: var(--ai-border, rgba(21, 101, 192, 0.16));
  margin: 0 2px;
  flex-shrink: 0;
}

/* ═══ User Attachment Cards ═══ */
.ai-user-att-thumb {
  width: 86px;
  height: 70px;
  border: 1px solid rgba(255, 255, 255, 0.35);
  background: rgba(255, 255, 255, 0.14);
  transition: transform 150ms cubic-bezier(0.23, 1, 0.32, 1), border-color 150ms ease;
}

.ai-user-att-thumb-img {
  width: 100%;
  height: 100%;
  object-fit: cover;
  display: block;
}

.ai-user-att-thumb-placeholder {
  width: 100%;
  height: 100%;
}

.ai-user-att-thumb-badge {
  position: absolute;
  left: 0;
  right: 0;
  bottom: 0;
  padding: 2px 5px;
  font-size: 0.62rem;
  font-weight: 600;
  color: #FFFFFF;
  background: rgba(15, 23, 42, 0.64);
}

.ai-user-att-pill {
  background: rgba(255, 255, 255, 0.18);
  border: 1px solid rgba(255, 255, 255, 0.32);
  transition: background-color 150ms ease, transform 150ms cubic-bezier(0.23, 1, 0.32, 1);
}

/* ═══ Tactile Press Transitions ═══ */
.ai-pressable {
  transition:
    transform 140ms cubic-bezier(0.23, 1, 0.32, 1),
    background-color 150ms cubic-bezier(0.23, 1, 0.32, 1),
    border-color 150ms cubic-bezier(0.23, 1, 0.32, 1),
    color 150ms ease;
}

.ai-pressable:active {
  transform: scale(0.96);
}

/* ═══ Container-Width Responsive Breakpoints (@container ai-workspace) ═══ */
@container ai-workspace (max-width: 600px) {
  .ai-msg-col--user {
    max-width: 88%;
  }

  .ai-msg-card--assistant {
    padding: 14px 15px;
    border-radius: 16px !important;
  }

  .ai-msg-card--box-expanded {
    padding: 15px 16px;
  }

  .ai-meta-pill--model {
    max-width: 118px;
  }
}

@container ai-workspace (max-width: 500px) {
  .ai-expand-btn-label {
    display: none;
  }

  .ai-msg-expand-btn {
    padding: 0 7px !important;
  }

  .ai-collapsible-toggle-text {
    display: none;
  }
}

@container ai-workspace (max-width: 440px) {
  .ai-msg-col--user {
    max-width: 94%;
  }

  .ai-msg-card--user {
    padding: 10px 13px;
  }

  .ai-msg-card--assistant {
    padding: 12px 13px;
    border-radius: 14px !important;
  }

  .ai-mutation-actions {
    justify-content: stretch !important;
  }

  .ai-mutation-cta {
    width: 100%;
  }
}

/* Fallback viewport media query if rendered outside .ai-chat-workspace container */
@media (max-width: 520px) {
  .ai-msg-col--user {
    max-width: 92%;
  }

  .ai-expand-btn-label {
    display: none;
  }
}

/* Touch Device Ergonomics */
@media (pointer: coarse) {
  .ai-action-btn {
    min-width: 34px;
    height: 34px;
  }

  .ai-msg-actions {
    opacity: 1 !important;
  }
}

/* Desktop Fine-Pointer Hover Polish & Subtle Action Reveal */
@media (hover: hover) and (pointer: fine) {
  .ai-msg-actions {
    opacity: 0.46;
  }

  .ai-msg-row:hover .ai-msg-actions,
  .ai-msg-row:focus-within .ai-msg-actions,
  .ai-msg-actions--pinned {
    opacity: 1;
  }

  .ai-action-btn:hover {
    background: var(--ai-surface-hover, rgba(66, 165, 245, 0.10));
    color: #1565C0;
  }

  .ai-msg-row--dark .ai-action-btn:hover {
    background: var(--ai-surface-hover, rgba(66, 165, 245, 0.16));
    color: #90CAF9;
  }

  .ai-action-btn--danger:hover {
    background: rgba(239, 68, 68, 0.12) !important;
    color: #DC2626 !important;
  }

  .ai-msg-row--dark .ai-action-btn--danger:hover {
    background: rgba(239, 68, 68, 0.18) !important;
    color: #F87171 !important;
  }

  .ai-meta-pill--interactive:hover {
    background: rgba(66, 165, 245, 0.18);
    border-color: rgba(66, 165, 245, 0.42);
  }

  .ai-markdown :deep(tbody tr:hover td) {
    background: var(--ai-surface-hover, rgba(66, 165, 245, 0.08));
  }

  .ai-msg-row--dark .ai-markdown :deep(tbody tr:hover td) {
    background: var(--ai-surface-hover, rgba(66, 165, 245, 0.15));
  }

  .ai-markdown :deep(.ai-code-copy-btn:hover),
  .ai-sql-copy-btn:hover {
    background: rgba(66, 165, 245, 0.22);
    border-color: rgba(144, 202, 249, 0.48);
    color: #FFFFFF;
  }

  .ai-msg-folded-bar:hover {
    background: var(--ai-accent-soft, rgba(66, 165, 245, 0.11));
    border-color: rgba(66, 165, 245, 0.5);
  }

  .ai-user-att-thumb:hover {
    transform: translateY(-1px);
    border-color: rgba(255, 255, 255, 0.65);
  }

  .ai-user-att-pill:hover {
    background: rgba(255, 255, 255, 0.28);
    transform: translateY(-1px);
  }
}

/* Reduced Motion Respect */
@media (prefers-reduced-motion: reduce) {
  .ai-msg-row,
  .ai-msg-card,
  .ai-msg-folded-bar,
  .ai-collapsible-card,
  .ai-chevron-rotatable,
  .ai-pressable,
  .ai-msg-actions,
  .ai-markdown :deep(tbody tr td),
  .ai-markdown :deep(.ai-code-copy-btn),
  .ai-user-att-thumb,
  .ai-user-att-pill {
    transition-duration: 0.01ms !important;
  }

  .ai-msg-avatar-inline--streaming,
  .ai-live-pulse-dot {
    animation: none !important;
  }

  .ai-pressable:active,
  .ai-markdown :deep(.ai-code-copy-btn:active),
  .ai-user-att-thumb:hover,
  .ai-user-att-pill:hover {
    transform: none !important;
  }
}

.ai-mutation-proposal-card--soft-delete {
  border-color: rgba(217, 119, 6, 0.36) !important;
  background: linear-gradient(135deg, rgba(217, 119, 6, 0.04) 0%, rgba(225, 29, 72, 0.04) 100%);
}

.ai-mutation-proposal-card--restore {
  border-color: rgba(16, 185, 129, 0.36) !important;
  background: linear-gradient(135deg, rgba(5, 150, 105, 0.04) 0%, rgba(16, 185, 129, 0.06) 100%);
}

.ai-msg-row--dark .ai-mutation-proposal-card--soft-delete {
  border-color: rgba(251, 191, 36, 0.38) !important;
  background: linear-gradient(135deg, rgba(217, 119, 6, 0.14) 0%, rgba(225, 29, 72, 0.10) 100%);
}

.ai-msg-row--dark .ai-mutation-proposal-card--restore {
  border-color: rgba(52, 211, 153, 0.38) !important;
  background: linear-gradient(135deg, rgba(5, 150, 105, 0.14) 0%, rgba(16, 185, 129, 0.10) 100%);
}

.ai-trash-inline-preview {
  background: var(--ai-surface, rgba(255, 255, 255, 0.72));
  border-color: var(--ai-border, rgba(15, 23, 42, 0.12)) !important;
}
</style>
