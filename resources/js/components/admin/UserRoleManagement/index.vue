<template>
<v-card class="urm-card" elevation="0">
  <!-- Hero Header -->
  <div class="urm-hero">
    <div class="urm-hero-inner">
      <div class="d-flex align-center ga-4">
        <div class="urm-hero-icon"><v-icon size="28" color="white">mdi-shield-account</v-icon></div>
        <div>
          <div class="urm-hero-title">{{ $t('user_role_management') }}</div>
          <div class="text-white text-caption" style="opacity:.75">{{ $t('user_role_management_desc') }}</div>
        </div>
      </div>
    </div>
  </div>

  <!-- KPI Overview Strip -->
  <div class="urm-kpi-row mx-4 mt-3 mb-1 d-flex flex-wrap ga-3">
    <div class="urm-kpi-tile">
      <div class="urm-kpi-icon-pill" style="background: rgba(173, 20, 87, 0.12); color: #AD1457;">
        <v-icon size="20">mdi-account-multiple</v-icon>
      </div>
      <div class="urm-kpi-info">
        <span class="urm-kpi-label">{{ $t('user_management_kpi_users') }}</span>
        <span class="urm-kpi-val">{{ users.length }}</span>
      </div>
    </div>

    <div class="urm-kpi-tile">
      <div class="urm-kpi-icon-pill" style="background: rgba(46, 125, 50, 0.12); color: #2E7D32;">
        <v-icon size="20">mdi-account-check</v-icon>
      </div>
      <div class="urm-kpi-info">
        <span class="urm-kpi-label">{{ $t('user_management_kpi_active') }}</span>
        <span class="urm-kpi-val">{{ activeUsersCount }}</span>
      </div>
    </div>

    <div class="urm-kpi-tile">
      <div class="urm-kpi-icon-pill" style="background: rgba(21, 101, 192, 0.12); color: #1565C0;">
        <v-icon size="20">mdi-shield-lock-outline</v-icon>
      </div>
      <div class="urm-kpi-info">
        <span class="urm-kpi-label">{{ $t('user_management_kpi_roles') }}</span>
        <span class="urm-kpi-val">{{ roles.length }}</span>
      </div>
    </div>

    <div class="urm-kpi-tile">
      <div class="urm-kpi-icon-pill" style="background: rgba(230, 81, 0, 0.12); color: #E65100;">
        <v-icon size="20">mdi-crown</v-icon>
      </div>
      <div class="urm-kpi-info">
        <span class="urm-kpi-label">{{ $t('user_management_kpi_super') }}</span>
        <span class="urm-kpi-val">{{ superAdminRolesCount }}</span>
      </div>
    </div>
  </div>

  <!-- ============================================================
       Period Toggle + Filter Chips + Search Toolbar
       ============================================================ -->
  <div class="urm-toolbar-card mx-4 mt-2 mb-2 pa-2 rounded-xl border d-flex flex-wrap align-center justify-space-between ga-3">
    <!-- Left Section: Entity Pill Toggle + Dividers + Status Chips -->
    <div class="d-flex flex-wrap align-center ga-3">
      <SegmentedPillToggle
        v-model="activeTab"
        :items="tabItems"
        color="#AD1457"
      />

      <v-divider v-if="activeTab !== 2" vertical class="mx-1 d-none d-sm-block" style="height:28px;"></v-divider>

      <!-- Status Chips for Users -->
      <div v-if="activeTab === 0" class="d-flex align-center ga-2">
        <v-chip
          :variant="userStatusFilter === 'all' ? 'flat' : 'outlined'"
          color="#AD1457"
          size="small"
          class="cursor-pointer font-weight-medium"
          @click="userStatusFilter = 'all'"
        >
          {{ $t('all') }}
        </v-chip>
        <v-chip
          :variant="userStatusFilter === 'active' ? 'flat' : 'outlined'"
          color="#2E7D32"
          size="small"
          class="cursor-pointer font-weight-medium"
          @click="userStatusFilter = userStatusFilter === 'active' ? 'all' : 'active'"
        >
          <v-icon start size="14">{{ userStatusFilter === 'active' ? 'mdi-check-circle' : 'mdi-checkbox-blank-circle-outline' }}</v-icon>
          {{ $t('active') }}
        </v-chip>
        <v-chip
          :variant="userStatusFilter === 'disabled' ? 'flat' : 'outlined'"
          color="#E65100"
          size="small"
          class="cursor-pointer font-weight-medium"
          @click="userStatusFilter = userStatusFilter === 'disabled' ? 'all' : 'disabled'"
        >
          <v-icon start size="14">{{ userStatusFilter === 'disabled' ? 'mdi-close-circle' : 'mdi-checkbox-blank-circle-outline' }}</v-icon>
          {{ $t('disabled') }}
        </v-chip>
      </div>

      <!-- Filter Chips for Roles -->
      <div v-else-if="activeTab === 1" class="d-flex align-center ga-2">
        <v-chip
          :variant="roleFilter === 'all' ? 'flat' : 'outlined'"
          color="#AD1457"
          size="small"
          class="cursor-pointer font-weight-medium"
          @click="roleFilter = 'all'"
        >
          {{ $t('all') }}
        </v-chip>
        <v-chip
          :variant="roleFilter === 'super_admin' ? 'flat' : 'outlined'"
          color="#AD1457"
          size="small"
          class="cursor-pointer font-weight-medium"
          @click="roleFilter = roleFilter === 'super_admin' ? 'all' : 'super_admin'"
        >
          <v-icon start size="14">mdi-crown</v-icon>
          {{ $t('super_admin') }}
        </v-chip>
      </div>
    </div>

    <!-- Right Section: Search Toolbar (AddCharge style) + Clear Filters + Action Button -->
    <div v-if="activeTab === 0 || activeTab === 1" class="d-flex align-center ga-2 flex-grow-1 flex-sm-grow-0 justify-end flex-wrap">
      <v-btn
        v-if="activeTab === 0 && hasUserHeaderFilters"
        type="button"
        variant="tonal"
        color="warning"
        rounded="lg"
        size="small"
        class="text-none font-weight-bold"
        prepend-icon="mdi-filter-off"
        @click="clearUserHeaderFilters"
      >
        {{ $t('clear_header_filters') }}
        <v-badge
          :content="activeUserHeaderFilterCount"
          color="warning"
          inline
          class="ml-1"
        ></v-badge>
      </v-btn>

      <v-text-field
        v-model="searchQuery"
        :placeholder="activeTab === 0 ? $t('search_users') : $t('search_roles')"
        variant="outlined"
        density="compact"
        rounded="lg"
        color="#AD1457"
        prepend-inner-icon="mdi-magnify"
        clearable
        hide-details
        style="min-width: 220px; max-width: 280px;"
      ></v-text-field>

      <v-btn
        v-if="activeTab === 0"
        color="#AD1457"
        variant="flat"
        rounded="lg"
        class="urm-add-btn"
        prepend-icon="mdi-account-plus"
        @click="openUserDialog(null)"
      >
        {{ $t('add_user') }}
      </v-btn>
      <v-btn
        v-else-if="activeTab === 1"
        color="#AD1457"
        variant="flat"
        rounded="lg"
        class="urm-add-btn"
        prepend-icon="mdi-shield-plus"
        @click="openRoleDialog(null)"
      >
        {{ $t('add_role') }}
      </v-btn>
    </div>

    <div v-else-if="activeTab === 2 && auth.isSuperAdmin" class="d-flex align-center ga-2">
      <v-chip color="#AD1457" variant="tonal" size="small" class="font-weight-bold" prepend-icon="mdi-crown">
        {{ $t('super_admin') }}
      </v-chip>
    </div>
  </div>

  <v-divider class="mx-4 mt-1" color="#AD1457" style="opacity: 0.35;"></v-divider>

  <!-- ==================== TAB 0: USERS ==================== -->
  <v-card-text v-if="activeTab === 0" class="pa-4">
    <v-data-table
      :headers="userHeaders"
      :items="filteredUsers"
      :loading="loadingUsers ? '#AD1457' : false"
      density="comfortable"
      class="rounded-xl border urm-table param-table"
      hover
    >
      <template v-slot:headers="{ columns, isSorted, getSortIcon, toggleSort }">
        <tr>
          <th
            v-for="col in columns"
            :key="col.key"
            class="urm-th"
            :class="col.align === 'right' || col.align === 'end' ? 'text-right' : (col.align === 'center' ? 'text-center' : 'text-left')"
            :style="col.width ? { width: col.width, minWidth: col.minWidth || col.width } : {}"
          >
            <div
              class="d-inline-flex align-center ga-1"
              :class="col.align === 'center' ? 'justify-center' : (col.align === 'right' || col.align === 'end' ? 'justify-end' : 'justify-start')"
            >
              <span
                class="urm-th-title"
                :class="{ 'cursor-pointer': col.sortable !== false }"
                @click="col.sortable !== false ? toggleSort(col) : null"
              >
                {{ col.title }}
              </span>
              <v-icon v-if="isSorted(col)" size="13" color="#AD1457">{{ getSortIcon(col) }}</v-icon>
              <TableColumnFilter
                v-if="col.key !== 'actions'"
                v-model="userHeaderFilters[col.key]"
                :options="getUserHeaderFilterOptions(col.key)"
                :title="col.title"
                color="#AD1457"
              />
            </div>
          </th>
        </tr>
      </template>

      <template v-slot:loading>
        <tr v-for="r in 6" :key="'urm-usr-skel-' + r" class="app-skeleton-table-row">
          <td
            v-for="(col, cIdx) in userHeaders"
            :key="'urm-usr-c-' + col.key + '-' + r"
            :class="col.align === 'right' || col.align === 'end' ? 'text-right' : (col.align === 'left' || col.align === 'start' ? 'text-left' : 'text-center')"
            :style="col.width ? { width: col.width, minWidth: col.minWidth || col.width } : {}"
          >
            <div v-if="col.key === 'name'" class="d-flex align-center ga-2 py-1">
              <v-skeleton-loader
                type="avatar"
                width="32"
                height="32"
                class="app-skel-cell flex-shrink-0"
              />
              <v-skeleton-loader
                type="text"
                :width="getNameSkeletonWidth(r)"
                class="app-skel-cell"
              />
            </div>
            <div v-else-if="col.key === 'actions'" class="d-flex align-center justify-center ga-1">
              <v-skeleton-loader
                v-for="a in (auth.isSuperAdmin ? 3 : 2)"
                :key="'urm-usr-act-' + r + '-' + a"
                type="avatar"
                width="26"
                height="26"
                class="app-skel-cell"
              />
            </div>
            <v-skeleton-loader
              v-else-if="isUserChipCol(col.key)"
              type="chip"
              :width="getUserChipWidth(col.key)"
              height="22"
              :class="['app-skel-cell', col.align === 'right' || col.align === 'end' ? 'ml-auto' : (col.align === 'left' || col.align === 'start' ? '' : 'mx-auto')]"
            />
            <v-skeleton-loader
              v-else
              type="text"
              :width="getTextSkeletonWidth(r, cIdx)"
              :class="['app-skel-cell', col.align === 'right' || col.align === 'end' ? 'ml-auto' : (col.align === 'left' || col.align === 'start' ? '' : 'mx-auto')]"
            />
          </td>
        </tr>
      </template>
      <template v-slot:[`item.name`]="{ item }">
        <div class="d-flex align-center ga-2 py-1">
          <v-avatar size="32" color="rgba(173, 20, 87, 0.12)">
            <span class="text-caption font-weight-bold" style="color: #AD1457;">
              {{ (item.name || 'U').charAt(0).toUpperCase() }}
            </span>
          </v-avatar>
          <div class="font-weight-medium">{{ item.name }}</div>
        </div>
      </template>

      <template v-slot:[`item.role`]="{ item }">
        <v-chip :color="item.role?.is_super_admin ? '#AD1457' : 'indigo'" size="small" variant="tonal" class="font-weight-medium">
          <v-icon v-if="item.role?.is_super_admin" size="14" class="mr-1">mdi-crown</v-icon>
          <v-icon v-else size="14" class="mr-1">mdi-shield-outline</v-icon>
          {{ item.role?.name || '-' }}
        </v-chip>
      </template>

      <template v-slot:[`item.ai_model_access`]="{ item }">
        <div class="d-flex align-center justify-center">
          <v-chip
            v-if="item.role?.is_super_admin"
            size="small"
            color="#AD1457"
            variant="tonal"
            class="font-weight-medium"
          >
            <v-icon start size="13">mdi-crown</v-icon>
            {{ $t('all_models_super_admin') }}
          </v-chip>
          <v-chip
            v-else-if="item.can_select_ai_model_computed"
            size="small"
            color="#1565C0"
            variant="tonal"
            class="font-weight-medium"
          >
            <v-icon start size="13">mdi-tune-vertical</v-icon>
            {{ (item.effective_allowed_ai_models && item.effective_allowed_ai_models.length < allAiModels.length) ? item.effective_allowed_ai_models.length + ' ' + $t('models_allowed') : $t('all_models') }}
          </v-chip>
          <v-chip
            v-else
            size="small"
            color="blue-grey"
            variant="tonal"
            class="font-weight-medium"
          >
            <v-icon start size="13">mdi-lock-outline</v-icon>
            {{ getModelName(item.effective_default_ai_model) }}
          </v-chip>
        </div>
      </template>

      <template v-slot:[`item.can_recover_password`]="{ item }">
        <div class="d-inline-flex align-center justify-center flex-wrap ga-1">
          <v-chip
            size="x-small"
            :color="item.can_recover_password !== false ? 'success' : 'error'"
            variant="tonal"
            class="font-weight-bold"
            :prepend-icon="item.can_recover_password !== false ? 'mdi-shield-check-outline' : 'mdi-shield-off-outline'"
          >
            {{ item.can_recover_password !== false ? $t('recovery_access_enabled') : $t('recovery_access_blocked_spam') }}
          </v-chip>
          <v-chip
            size="x-small"
            :color="getUserQuotaColor(item)"
            variant="tonal"
            class="font-weight-bold fnm-currency-num"
          >
            {{ Number(item.sent_today ?? 0) }} / {{ Number(item.daily_recovery_limit ?? 10) }}
          </v-chip>
        </div>
      </template>

      <template v-slot:[`item.is_active`]="{ item }">
        <v-chip :color="item.is_active ? 'success' : 'error'" size="small" variant="tonal" :prepend-icon="item.is_active ? 'mdi-check-circle' : 'mdi-close-circle'">
          {{ item.is_active ? $t('active') : $t('disabled') }}
        </v-chip>
      </template>

      <template v-slot:[`item.created_date`]="{ item }">
        <span class="text-caption text-medium-emphasis">
          {{ item.created_at ? new Date(item.created_at).toLocaleDateString() : '-' }}
        </span>
      </template>

      <template v-slot:[`item.actions`]="{ item }">
        <v-btn icon size="x-small" variant="tonal" color="#AD1457" class="mr-1" @click="openUserDialog(item)">
          <v-icon size="14">mdi-pencil</v-icon>
        </v-btn>
        <v-tooltip v-if="auth.isSuperAdmin" :text="quickLinkDisabledReason(item) || $t('generate_and_copy_reset_link')" location="top">
          <template #activator="{ props }">
            <span v-bind="props" class="d-inline-block mr-1">
              <v-btn
                icon
                size="x-small"
                variant="tonal"
                :color="copiedQuickLinkUserId === item.id ? 'success' : '#AD1457'"
                :disabled="Boolean(quickLinkDisabledReason(item))"
                :loading="generatingQuickLinkUserId === item.id"
                :aria-label="$t('generate_and_copy_reset_link')"
                @click="execQuickGenerateLink(item)"
              >
                <v-icon size="14">{{ copiedQuickLinkUserId === item.id ? 'mdi-check' : 'mdi-link-variant-plus' }}</v-icon>
              </v-btn>
            </span>
          </template>
        </v-tooltip>
        <v-tooltip v-if="auth.isSuperAdmin" :text="quickRecoveryDisabledReason(item) || $t('send_recovery_email')" location="top">
          <template #activator="{ props }">
            <span v-bind="props" class="d-inline-block mr-1">
              <v-btn
                icon
                size="x-small"
                variant="tonal"
                color="#1565C0"
                :disabled="Boolean(quickRecoveryDisabledReason(item))"
                :loading="sendingRecoveryUserId === item.id"
                @click="openQuickRecoveryDialog(item)"
              >
                <v-icon size="14">mdi-email-fast-outline</v-icon>
              </v-btn>
            </span>
          </template>
        </v-tooltip>
        <v-tooltip :text="item.is_active ? $t('disable_user') : $t('enable_user')" location="top">
          <template #activator="{ props }">
            <v-btn
              v-bind="props"
              icon
              size="x-small"
              variant="tonal"
              :color="item.is_active ? 'warning' : 'success'"
              @click="toggleUserActive(item)"
              :disabled="item.id === auth.user?.id"
              :loading="togglingUserId === item.id"
            >
              <v-icon size="14">{{ item.is_active ? 'mdi-account-lock' : 'mdi-account-check' }}</v-icon>
            </v-btn>
          </template>
        </v-tooltip>
      </template>

      <template #no-data>
        <TableEmptyState
          icon="mdi-account-search-outline"
          color="#AD1457"
          :title="$t('no_data')"
          :has-filters="hasAnyUserTabFilter"
          :clear-filters-label="$t('clear_filters')"
          @clear-filters="clearAllUserTabFilters"
        />
      </template>
    </v-data-table>
  </v-card-text>

  <!-- ==================== TAB 1: ROLES ==================== -->
  <v-card-text v-else-if="activeTab === 1" class="pa-4">
    <v-data-table
      :headers="roleHeaders"
      :items="filteredRoles"
      :loading="loadingRoles ? '#AD1457' : false"
      density="comfortable"
      class="rounded-xl border urm-table param-table"
      hover
    >
      <template v-slot:loading>
        <tr v-for="r in 6" :key="'urm-role-skel-' + r" class="app-skeleton-table-row">
          <td
            v-for="(col, cIdx) in roleHeaders"
            :key="'urm-role-c-' + col.key + '-' + r"
            :class="col.align === 'right' || col.align === 'end' ? 'text-right' : (col.align === 'left' || col.align === 'start' ? 'text-left' : 'text-center')"
            :style="col.width ? { width: col.width, minWidth: col.minWidth || col.width } : {}"
          >
            <div v-if="col.key === 'name'" class="d-flex align-center ga-2 py-1">
              <v-skeleton-loader
                type="avatar"
                width="32"
                height="32"
                class="app-skel-cell flex-shrink-0"
              />
              <v-skeleton-loader
                type="text"
                :width="getNameSkeletonWidth(r)"
                class="app-skel-cell"
              />
            </div>
            <div v-else-if="col.key === 'actions'" class="d-flex align-center justify-center ga-1">
              <v-skeleton-loader
                v-for="a in 2"
                :key="'urm-role-act-' + r + '-' + a"
                type="avatar"
                width="26"
                height="26"
                class="app-skel-cell"
              />
            </div>
            <v-skeleton-loader
              v-else-if="isRoleChipCol(col.key)"
              type="chip"
              :width="getRoleChipWidth(col.key)"
              height="22"
              :class="['app-skel-cell', col.align === 'right' || col.align === 'end' ? 'ml-auto' : (col.align === 'left' || col.align === 'start' ? '' : 'mx-auto')]"
            />
            <v-skeleton-loader
              v-else
              type="text"
              :width="getTextSkeletonWidth(r, cIdx)"
              :class="['app-skel-cell', col.align === 'right' || col.align === 'end' ? 'ml-auto' : (col.align === 'left' || col.align === 'start' ? '' : 'mx-auto')]"
            />
          </td>
        </tr>
      </template>
      <template v-slot:[`item.name`]="{ item }">
        <div class="d-flex align-center ga-2 py-1">
          <v-avatar size="32" :color="item.is_super_admin ? 'rgba(173, 20, 87, 0.15)' : 'rgba(21, 101, 192, 0.12)'">
            <v-icon size="17" :color="item.is_super_admin ? '#AD1457' : '#1565C0'">
              {{ item.is_super_admin ? 'mdi-crown' : 'mdi-shield-lock-outline' }}
            </v-icon>
          </v-avatar>
          <span class="font-weight-bold">{{ item.name }}</span>
        </div>
      </template>

      <template v-slot:[`item.is_super_admin`]="{ item }">
        <v-chip v-if="item.is_super_admin" color="#AD1457" size="small" variant="tonal" prepend-icon="mdi-crown" class="font-weight-bold">
          {{ $t('super_admin') }}
        </v-chip>
        <span v-else class="text-grey">-</span>
      </template>

      <template v-slot:[`item.permissions_count`]="{ item }">
        <v-chip size="small" :color="item.is_super_admin ? '#AD1457' : '#1565C0'" variant="tonal" class="font-weight-medium">
          <v-icon start size="14">{{ item.is_super_admin ? 'mdi-all-inclusive' : 'mdi-key-chain' }}</v-icon>
          {{ item.is_super_admin ? $t('all_permissions') : (item.permissions?.length || 0) + ' / ' + totalSystemPermissionsCount }}
        </v-chip>
      </template>

      <template v-slot:[`item.users_count`]="{ item }">
        <v-chip size="small" color="#1565C0" variant="tonal" prepend-icon="mdi-account-multiple">
          {{ item.users_count || 0 }}
        </v-chip>
      </template>

      <template v-slot:[`item.actions`]="{ item }">
        <v-btn icon size="x-small" variant="tonal" color="#AD1457" class="mr-1" @click="openRoleDialog(item)">
          <v-icon size="14">mdi-pencil</v-icon>
        </v-btn>
        <v-btn
          icon
          size="x-small"
          variant="tonal"
          color="error"
          @click="confirmDeleteRole(item)"
          :disabled="item.users_count > 0 || item.is_super_admin"
        >
          <v-icon size="14">mdi-delete</v-icon>
        </v-btn>
      </template>

      <template #no-data>
        <TableEmptyState
          icon="mdi-shield-off-outline"
          color="#AD1457"
          :title="$t('no_data')"
          :has-filters="roleFilter !== 'all' || Boolean(String(searchQuery || '').trim())"
          :clear-filters-label="$t('clear_filters')"
          @clear-filters="roleFilter = 'all'; searchQuery = ''"
        />
      </template>
    </v-data-table>
  </v-card-text>

  <!-- ==================== TAB 2: MAIL & ACCOUNT RECOVERY (SUPER ADMIN) ==================== -->
  <v-card-text v-else-if="activeTab === 2 && auth.isSuperAdmin" class="pa-4">
    <MailRecoveryPanel
      v-if="activeTab === 2 && auth.isSuperAdmin"
      ref="mailRecoveryPanel"
      :users="users"
      @summary="onMailRecoverySummary"
      @user-updated="onPanelUserUpdated"
      @users-refresh="fetchUsers(true)"
    />
  </v-card-text>
</v-card>

<!-- ==================== USER DIALOG ==================== -->
<v-dialog v-model="userDialog" max-width="560" persistent scrollable>
  <v-card class="rounded-xl">
    <div class="urm-dialog-header">
      <v-icon size="22" color="white" class="mr-2">{{ editingUser ? 'mdi-account-edit' : 'mdi-account-plus' }}</v-icon>
      {{ editingUser ? $t('edit_user') : $t('add_user') }}
      <v-spacer></v-spacer>
      <v-btn icon variant="text" color="white" size="small" @click="userDialog = false"><v-icon>mdi-close</v-icon></v-btn>
    </div>
    <v-card-text class="pa-5" style="max-height: 75vh; overflow-y: auto;">
      <v-row dense>
        <v-col cols="12">
          <v-text-field
            v-model="userForm.name"
            :label="$t('name')"
            variant="outlined"
            density="compact"
            rounded="lg"
            color="#AD1457"
            class="text-urm"
            prepend-inner-icon="mdi-account"
            hide-details
          ></v-text-field>
        </v-col>
        <v-col cols="12" class="mt-2">
          <v-text-field
            v-model="userForm.email"
            :label="$t('email')"
            type="email"
            variant="outlined"
            density="compact"
            rounded="lg"
            color="#AD1457"
            class="text-urm"
            prepend-inner-icon="mdi-email"
            hide-details
          ></v-text-field>
        </v-col>
        <v-col cols="12" class="mt-2">
          <v-text-field
            v-model="userForm.password"
            :label="editingUser ? $t('new_password') + ' (' + $t('optional') + ')' : $t('password')"
            type="password"
            variant="outlined"
            density="compact"
            rounded="lg"
            color="#AD1457"
            class="text-urm"
            prepend-inner-icon="mdi-lock"
            hide-details
          ></v-text-field>
        </v-col>
        <v-col cols="12" class="mt-2">
          <v-select
            v-model="userForm.role_id"
            :items="roles"
            item-title="name"
            item-value="id"
            :label="$t('role')"
            variant="outlined"
            density="compact"
            rounded="lg"
            color="#AD1457"
            class="text-urm"
            prepend-inner-icon="mdi-shield-account"
            hide-details
          >
            <template #item="{ item, props: p }">
              <v-list-item v-bind="p">
                <template #prepend>
                  <v-icon v-if="item.raw.is_super_admin" color="#AD1457" size="18">mdi-crown</v-icon>
                  <v-icon v-else size="18" color="#1565C0">mdi-shield-outline</v-icon>
                </template>
              </v-list-item>
            </template>
          </v-select>
        </v-col>

        <!-- Password Recovery Access & Daily Quota Section -->
        <v-col cols="12" class="mt-2">
          <div class="pa-3 rounded-lg border" style="background: rgba(21, 101, 192, 0.04); border-color: rgba(21, 101, 192, 0.24) !important;">
            <div class="d-flex align-center ga-2 mb-2">
              <v-icon color="#1565C0" size="18">mdi-email-lock-outline</v-icon>
              <span class="text-caption font-weight-bold" style="color: #1565C0;">{{ $t('recovery_access_col') }} &amp; {{ $t('daily_quota_col') }}</span>
            </div>
            <v-row dense align="center">
              <v-col cols="12" sm="7">
                <v-switch
                  v-model="userForm.can_recover_password"
                  :label="$t('recovery_access_col')"
                  color="#AD1457"
                  density="compact"
                  inset
                  hide-details
                ></v-switch>
                <div class="text-caption text-medium-emphasis" style="font-size: 11px !important;">
                  {{ $t('recovery_user_access_hint') }}
                </div>
              </v-col>
              <v-col cols="12" sm="5">
                <v-text-field
                  v-model.number="userForm.daily_recovery_limit"
                  :label="$t('daily_recovery_limit')"
                  :hint="$t('daily_recovery_limit_hint')"
                  persistent-hint
                  type="number"
                  min="1"
                  max="500"
                  :suffix="$t('per_day_unit')"
                  variant="outlined"
                  density="compact"
                  rounded="lg"
                  color="#AD1457"
                  prepend-inner-icon="mdi-speedometer"
                ></v-text-field>
              </v-col>
            </v-row>
          </div>
        </v-col>

        <!-- AI Model Access Control Section -->
        <v-col cols="12" class="mt-2">
          <div class="pa-3 rounded-lg border" style="background: rgba(var(--v-theme-surface), 0.6); border-color: rgba(173, 20, 87, 0.25) !important;">
            <div class="d-flex align-center justify-space-between mb-2">
              <div class="d-flex align-center ga-2">
                <v-icon color="#AD1457" size="18">mdi-robot-outline</v-icon>
                <span class="text-caption font-weight-bold" style="color: #AD1457;">{{ $t('ai_model_access_control') }}</span>
              </div>
              <v-chip v-if="selectedUserRole?.is_super_admin" size="x-small" color="#AD1457" variant="flat" class="font-weight-bold">
                <v-icon start size="12">mdi-crown</v-icon>
                {{ $t('super_admin_all_models') }}
              </v-chip>
            </div>

            <!-- Super Admin Notice -->
            <div v-if="selectedUserRole?.is_super_admin" class="text-caption text-medium-emphasis py-1 d-flex align-center ga-1">
              <v-icon size="14" color="#AD1457">mdi-information-outline</v-icon>
              <span>{{ $t('super_admin_model_access_notice') }}</span>
            </div>

            <!-- Non-Super Admin Configuration -->
            <div v-else class="d-flex flex-column ga-2">
              <v-switch
                v-model="userForm.can_select_ai_model"
                :label="$t('allow_ai_model_selection')"
                color="#AD1457"
                density="compact"
                inset
                hide-details
              ></v-switch>
              <div class="text-caption text-medium-emphasis" style="font-size: 11px !important; margin-top: -6px;">
                {{ userForm.can_select_ai_model ? $t('allow_ai_model_selection_desc') : $t('ai_model_locked_desc') }}
              </div>

              <!-- Default or Locked AI Model -->
              <v-select
                v-model="userForm.default_ai_model"
                :items="allAiModels"
                item-title="name"
                item-value="id"
                :label="userForm.can_select_ai_model ? $t('default_ai_model') : $t('assigned_locked_model')"
                variant="outlined"
                density="compact"
                rounded
                color="#AD1457"
                class="text-urm mt-1"
                prepend-inner-icon="mdi-brain"
                hide-details
              >
                <template #item="{ item, props: p }">
                  <v-list-item v-bind="p" title="">
                    <v-list-item-title class="text-body-2 font-weight-medium">
                      {{ item.raw?.name || item.title }}
                    </v-list-item-title>
                    <v-list-item-subtitle
                      v-if="item.raw?.quantization || item.raw?.max_context_length"
                      class="text-caption d-flex align-center ga-1 flex-wrap"
                    >
                      <span v-if="item.raw?.quantization">{{ item.raw.quantization }}</span>
                      <span v-if="item.raw?.max_context_length">
                        <template v-if="item.raw?.quantization">· </template>{{ $t('ai_model_ctx', { ctx: formatAiContextLength(item.raw.max_context_length) }) }}
                      </span>
                    </v-list-item-subtitle>
                    <template #append>
                      <div class="d-flex align-center ga-1">
                        <v-chip
                          v-if="item.raw?.is_loaded"
                          size="x-small"
                          color="success"
                          variant="tonal"
                          class="font-weight-bold"
                        >
                          {{ $t('ai_model_loaded') }}
                        </v-chip>
                        <v-chip
                          size="x-small"
                          color="#AD1457"
                          variant="tonal"
                        >
                          {{ item.raw?.tag || 'LLM' }}
                        </v-chip>
                      </div>
                    </template>
                  </v-list-item>
                </template>
              </v-select>

              <!-- Allowed AI Models List (Active only if model selection is allowed) -->
              <div v-if="userForm.can_select_ai_model" class="mt-1">
                <v-select
                  v-model="userForm.allowed_ai_models"
                  :items="allAiModels"
                  item-title="name"
                  item-value="id"
                  :label="$t('authorized_ai_models')"
                  multiple
                  chips
                  closable-chips
                  variant="outlined"
                  density="compact"
                  rounded
                  color="#AD1457"
                  class="text-urm"
                  prepend-inner-icon="mdi-format-list-checks"
                  :hint="$t('leave_empty_for_all')"
                  persistent-hint
                >
                  <template #chip="{ item, props: p }">
                    <v-chip v-bind="p" size="small" color="#AD1457" variant="tonal" class="font-weight-medium">
                      {{ item.raw.name }}
                    </v-chip>
                  </template>
                  <template #item="{ item, props: p }">
                    <v-list-item v-bind="p" title="">
                      <v-list-item-title class="text-body-2 font-weight-medium">
                        {{ item.raw?.name || item.title }}
                      </v-list-item-title>
                      <v-list-item-subtitle
                        v-if="item.raw?.quantization || item.raw?.max_context_length"
                        class="text-caption d-flex align-center ga-1 flex-wrap"
                      >
                        <span v-if="item.raw?.quantization">{{ item.raw.quantization }}</span>
                        <span v-if="item.raw?.max_context_length">
                          <template v-if="item.raw?.quantization">· </template>{{ $t('ai_model_ctx', { ctx: formatAiContextLength(item.raw.max_context_length) }) }}
                        </span>
                      </v-list-item-subtitle>
                      <template #append>
                        <div class="d-flex align-center ga-1">
                          <v-chip
                            v-if="item.raw?.is_loaded"
                            size="x-small"
                            color="success"
                            variant="tonal"
                            class="font-weight-bold"
                          >
                            {{ $t('ai_model_loaded') }}
                          </v-chip>
                          <v-chip
                            size="x-small"
                            color="#AD1457"
                            variant="tonal"
                          >
                            {{ item.raw?.tag || 'LLM' }}
                          </v-chip>
                        </div>
                      </template>
                    </v-list-item>
                  </template>
                </v-select>
              </div>

              <!-- Read-only Role AI Thinking & SQL Visibility Status -->
              <div
                v-if="selectedUserRole"
                class="mt-2 pa-2 rounded-lg border"
                style="background: rgba(66, 165, 245, 0.05); border-color: rgba(66, 165, 245, 0.28) !important;"
              >
                <div class="d-flex flex-column ga-2">
                  <div class="d-flex align-center justify-space-between ga-2 flex-wrap">
                    <div class="d-flex align-center ga-2" style="min-width: 0;">
                      <v-icon size="16" color="#42A5F5">mdi-head-lightbulb-outline</v-icon>
                      <span class="text-caption font-weight-medium">{{ $t('ai_thinking_accordion_access') }}</span>
                    </div>
                    <v-chip
                      size="x-small"
                      :color="selectedUserRoleCanViewThinking ? 'success' : 'grey'"
                      variant="tonal"
                      class="font-weight-bold flex-shrink-0"
                    >
                      <v-icon start size="12">
                        {{ selectedUserRoleCanViewThinking ? 'mdi-check-circle-outline' : 'mdi-eye-off-outline' }}
                      </v-icon>
                      {{ selectedUserRoleCanViewThinking ? $t('granted_by_role') : $t('restricted_by_role') }}
                    </v-chip>
                  </div>

                  <div class="d-flex align-center justify-space-between ga-2 flex-wrap">
                    <div class="d-flex align-center ga-2" style="min-width: 0;">
                      <v-icon size="16" color="#42A5F5">mdi-database-eye-outline</v-icon>
                      <span class="text-caption font-weight-medium">{{ $t('ai_sql_box_access') }}</span>
                    </div>
                    <v-chip
                      size="x-small"
                      :color="selectedUserRoleCanViewSql ? 'success' : 'grey'"
                      variant="tonal"
                      class="font-weight-bold flex-shrink-0"
                    >
                      <v-icon start size="12">
                        {{ selectedUserRoleCanViewSql ? 'mdi-check-circle-outline' : 'mdi-eye-off-outline' }}
                      </v-icon>
                      {{ selectedUserRoleCanViewSql ? $t('granted_by_role') : $t('restricted_by_role') }}
                    </v-chip>
                  </div>

                  <div class="text-caption text-medium-emphasis d-flex align-start ga-1" style="font-size: 11px !important;">
                    <v-icon size="13" color="#42A5F5" class="mt-0.5 flex-shrink-0">mdi-information-outline</v-icon>
                    <span>{{ $t('ai_visibility_role_hint') }}</span>
                  </div>
                </div>
              </div>
            </div>
          </div>
        </v-col>
      </v-row>
    </v-card-text>
    <v-card-actions class="pa-5 pt-0">
      <v-spacer></v-spacer>
      <v-btn @click="userDialog = false" variant="text" rounded>{{ $t('cancel') }}</v-btn>
      <v-btn color="#AD1457" variant="flat" rounded @click="saveUser" :loading="savingUser" :disabled="!userFormValid" class="urm-action-btn">
        {{ $t('save') }}
      </v-btn>
    </v-card-actions>
  </v-card>
</v-dialog>

<!-- ==================== ROLE DIALOG (GRANULAR MODULE PERMISSIONS) ==================== -->
<v-dialog v-model="roleDialog" max-width="880" persistent scrollable>
  <v-card class="rounded-xl">
    <div class="urm-dialog-header">
      <v-icon size="22" color="white" class="mr-2">{{ editingRole ? 'mdi-shield-edit' : 'mdi-shield-plus' }}</v-icon>
      {{ editingRole ? $t('edit_role') : $t('add_role') }}
      <v-spacer></v-spacer>
      <v-btn icon variant="text" color="white" size="small" @click="roleDialog = false"><v-icon>mdi-close</v-icon></v-btn>
    </div>

    <v-card-text class="pa-5" style="max-height: 70vh; overflow-y: auto;">
      <!-- Role Basic Info Form -->
      <v-row dense class="mb-2">
        <v-col cols="12" sm="7">
          <v-text-field
            v-model="roleForm.name"
            :label="$t('role_name')"
            variant="outlined"
            density="compact"
            rounded
            color="#AD1457"
            class="text-urm"
            prepend-inner-icon="mdi-tag"
            hide-details
          ></v-text-field>
        </v-col>
        <v-col cols="12" sm="5" class="d-flex align-center justify-end">
          <v-switch
            v-model="roleForm.is_super_admin"
            :label="$t('super_admin')"
            color="#AD1457"
            hide-details
            density="compact"
            inset
            :disabled="!auth.isSuperAdmin"
          ></v-switch>
        </v-col>
      </v-row>

      <v-divider class="my-3" color="#AD1457" style="opacity: 0.25;"></v-divider>

      <!-- Super Admin Callout + Explicit Opt-In FEC Permissions (ZERO Super Admin Bypass) -->
      <div v-if="roleForm.is_super_admin">
        <div class="text-center pa-5 rounded-xl mb-3" style="background: rgba(173,20,87,.06); border: 1.5px solid rgba(173,20,87,.2);">
          <v-icon size="44" color="#AD1457">mdi-crown</v-icon>
          <div class="text-subtitle-1 font-weight-bold mt-2" style="color: #AD1457;">{{ $t('super_admin') }}</div>
          <div class="text-body-2 font-weight-medium text-medium-emphasis mt-1">{{ $t('super_admin_all_permissions') }}</div>
        </div>

        <div class="perm-group-card mb-3 rounded-xl border" style="border-left: 4px solid #7B1FA2 !important;">
          <div class="perm-group-header d-flex align-center justify-space-between pa-3" style="background: rgba(123, 31, 162, 0.06);">
            <div class="d-flex align-center ga-2">
              <div class="perm-group-icon-pill" style="background: rgba(123, 31, 162, 0.14); color: #7B1FA2;">
                <v-icon size="18">mdi-book-open-page-variant-outline</v-icon>
              </div>
              <div>
                <div class="text-subtitle-2 font-weight-bold">{{ $t('perm_group_accounting') }} — {{ $t('fec_explicit_opt_in_title') }}</div>
                <div class="text-caption text-medium-emphasis">{{ $t('fec_explicit_opt_in_hint') }}</div>
              </div>
            </div>
            <v-chip size="x-small" color="#7B1FA2" variant="tonal" class="font-weight-bold">
              {{ accountingFecExplicitSelectedCount }} / {{ accountingFecPermissionKeys.length }}
            </v-chip>
          </div>
          <div class="perm-group-body pa-3">
            <div class="perm-tiles-grid">
              <div
                v-for="perm in accountingFecPermissionKeys"
                :key="'sa-fec-' + perm"
                class="perm-tile rounded-lg border pa-2"
                :class="{ 'perm-tile-selected': roleForm.permissions.includes(perm) }"
              >
                <v-checkbox
                  v-model="roleForm.permissions"
                  :value="perm"
                  color="#7B1FA2"
                  hide-details
                  density="compact"
                >
                  <template #label>
                    <span class="perm-tile-label">{{ $t('perm_' + perm.replace(/\./g, '_')) }}</span>
                  </template>
                </v-checkbox>
              </div>
            </div>
          </div>
        </div>

        <div
          v-for="aiGroup in superAdminExplicitAiGroups"
          :key="'sa-ai-' + aiGroup.key"
          class="perm-group-card mb-3 rounded-xl border"
          style="border-left: 4px solid #42A5F5 !important;"
        >
          <div class="perm-group-header d-flex align-center justify-space-between pa-3" style="background: rgba(66, 165, 245, 0.08);">
            <div class="d-flex align-center ga-2">
              <v-checkbox
                :model-value="isExplicitKeysFullySelected(aiGroup.keys)"
                :indeterminate="isExplicitKeysPartiallySelected(aiGroup.keys)"
                @update:model-value="toggleExplicitKeys(aiGroup.keys, $event)"
                color="#42A5F5"
                hide-details
                density="compact"
                class="flex-shrink-0"
              ></v-checkbox>
              <div class="perm-group-icon-pill" style="background: rgba(66, 165, 245, 0.16); color: #42A5F5;">
                <v-icon size="18">{{ aiGroup.icon }}</v-icon>
              </div>
              <div>
                <div class="text-subtitle-2 font-weight-bold">{{ $t('perm_group_' + aiGroup.key) }} — {{ $t('fec_explicit_opt_in_title') }}</div>
                <div class="text-caption text-medium-emphasis">{{ $t(aiGroup.hintKey) }}</div>
              </div>
            </div>
            <v-chip size="x-small" color="#42A5F5" variant="tonal" class="font-weight-bold">
              {{ countSelectedExplicitKeys(aiGroup.keys) }} / {{ aiGroup.keys.length }}
            </v-chip>
          </div>
          <div class="perm-group-body pa-3">
            <div class="perm-tiles-grid">
              <div
                v-for="perm in aiGroup.keys"
                :key="'sa-' + aiGroup.key + '-' + perm"
                class="perm-tile rounded-lg border pa-2"
                :class="{ 'perm-tile-selected': roleForm.permissions.includes(perm) }"
              >
                <v-checkbox
                  v-model="roleForm.permissions"
                  :value="perm"
                  color="#42A5F5"
                  hide-details
                  density="compact"
                >
                  <template #label>
                    <span class="perm-tile-label">{{ $t('perm_' + perm.replace(/\./g, '_')) }}</span>
                  </template>
                </v-checkbox>
              </div>
            </div>
          </div>
        </div>
      </div>

      <!-- Granular Permission Matrix -->
      <div v-else>
        <!-- Permissions Toolbar -->
        <div class="d-flex flex-wrap align-center justify-space-between ga-2 mb-3 pa-2 rounded-lg" style="background: rgba(var(--v-theme-surface), 0.7); border: 1px solid rgba(var(--v-theme-on-surface), 0.08);">
          <div class="d-flex align-center ga-2">
            <v-icon color="#AD1457" size="20">mdi-key-chain</v-icon>
            <span class="text-subtitle-2 font-weight-bold">{{ $t('permissions') }}</span>
            <v-chip size="small" color="#AD1457" variant="tonal" class="font-weight-bold">
              {{ roleForm.permissions.length }} / {{ totalSystemPermissionsCount }}
            </v-chip>
          </div>

          <div class="d-flex align-center ga-2 flex-grow-1 flex-sm-grow-0 justify-end">
            <!-- Search permissions -->
            <div class="urm-search-wrap" style="min-width: 190px; padding: 3px 10px;">
              <v-icon size="14" class="urm-search-icon">mdi-magnify</v-icon>
              <input
                v-model="permissionSearch"
                type="text"
                class="urm-search-input text-caption"
                :placeholder="$t('search_permissions')"
                spellcheck="false"
              />
              <v-btn v-if="permissionSearch" icon size="16" variant="text" class="urm-search-clear" @click="permissionSearch = ''">
                <v-icon size="10">mdi-close</v-icon>
              </v-btn>
            </div>

            <v-btn size="x-small" variant="tonal" color="#AD1457" rounded @click="selectAllPermissions" class="font-weight-medium">
              {{ $t('select_all') }}
            </v-btn>
            <v-btn size="x-small" variant="tonal" color="grey" rounded @click="clearAllPermissions" class="font-weight-medium">
              {{ $t('clear_all') }}
            </v-btn>
          </div>
        </div>

        <!-- Groups Cards Loop -->
        <div
          v-for="(perms, group) in filteredPermissionGroups"
          :key="group"
          class="perm-group-card mb-3 rounded-xl border"
          :style="{ borderLeft: '4px solid ' + getGroupColor(group) + ' !important' }"
        >
          <!-- Group Header -->
          <div class="perm-group-header d-flex align-center justify-space-between pa-3" :style="{ background: hexToRgba(getGroupColor(group), 0.05) }">
            <div class="d-flex align-center ga-2 flex-grow-1">
              <v-checkbox
                :model-value="isGroupFullySelected(group)"
                :indeterminate="isGroupPartiallySelected(group)"
                @update:model-value="toggleGroup(group, $event)"
                :color="getGroupColor(group)"
                hide-details
                density="compact"
                class="flex-shrink-0"
              ></v-checkbox>

              <div class="perm-group-icon-pill" :style="{ background: hexToRgba(getGroupColor(group), 0.14), color: getGroupColor(group) }">
                <v-icon size="18">{{ getGroupIcon(group) }}</v-icon>
              </div>

              <div>
                <span class="text-subtitle-2 font-weight-bold">{{ $t('perm_group_' + group) }}</span>
              </div>
            </div>

            <div class="d-flex align-center ga-2">
              <v-chip size="x-small" :color="isGroupFullySelected(group) ? getGroupColor(group) : 'grey'" variant="tonal" class="font-weight-bold">
                {{ getGroupSelectedCount(group) }} / {{ perms.length }}
              </v-chip>
            </div>
          </div>

          <!-- Group Body: Master Banner + Sub-permissions Grid -->
          <div class="perm-group-body pa-3">
            <!-- Master Permission Callout (if module has master key) -->
            <div
              v-if="getMasterKeyForGroup(group)"
              class="perm-master-banner mb-3 pa-2 rounded-lg d-flex align-center justify-space-between"
              :class="{ 'master-banner-active': roleForm.permissions.includes(getMasterKeyForGroup(group)) }"
            >
              <div class="d-flex align-center ga-2">
                <v-icon size="18" color="amber-darken-3">mdi-shield-crown-outline</v-icon>
                <v-checkbox
                  v-model="roleForm.permissions"
                  :value="getMasterKeyForGroup(group)"
                  :color="getGroupColor(group)"
                  hide-details
                  density="compact"
                  class="font-weight-bold text-caption"
                >
                  <template #label>
                    <span class="font-weight-bold" style="font-size: 0.85rem;">
                      {{ $t('perm_' + getMasterKeyForGroup(group).replace(/\./g, '_')) }}
                    </span>
                  </template>
                </v-checkbox>
                <v-chip size="x-small" color="amber-darken-3" variant="flat" class="text-white font-weight-bold ml-1">
                  {{ $t('master_permission') }}
                </v-chip>
              </div>
              <span class="text-caption text-medium-emphasis d-none d-sm-inline">
                {{ $t('master_permission_hint') }}
              </span>
            </div>

            <!-- Granular Permissions Grid -->
            <div class="perm-tiles-grid">
              <div
                v-for="perm in getNonMasterPerms(group, perms)"
                :key="perm"
                class="perm-tile rounded-lg border pa-2"
                :class="{
                  'perm-tile-selected': roleForm.permissions.includes(perm),
                  'perm-tile-mastered': isCoveredByMaster(group)
                }"
              >
                <v-checkbox
                  v-model="roleForm.permissions"
                  :value="perm"
                  :color="getGroupColor(group)"
                  hide-details
                  density="compact"
                  :disabled="isCoveredByMaster(group)"
                >
                  <template #label>
                    <div class="d-flex align-center ga-1 flex-wrap">
                      <span class="perm-tile-label">{{ $t('perm_' + perm.replace(/\./g, '_')) }}</span>
                      <v-chip
                        v-if="isExplicitOptInPermission(perm)"
                        size="x-small"
                        :color="String(perm).startsWith('ai.') ? '#42A5F5' : '#7B1FA2'"
                        variant="tonal"
                        class="font-weight-bold"
                      >
                        {{ $t('fec_explicit_badge') }}
                      </v-chip>
                    </div>
                  </template>
                </v-checkbox>
              </div>
            </div>
          </div>
        </div>
      </div>
    </v-card-text>

    <v-card-actions class="pa-5 pt-2">
      <v-spacer></v-spacer>
      <v-btn @click="roleDialog = false" variant="text" rounded>{{ $t('cancel') }}</v-btn>
      <v-btn color="#AD1457" variant="flat" rounded @click="saveRole" :loading="savingRole" :disabled="!roleForm.name" class="urm-action-btn">
        {{ $t('save') }}
      </v-btn>
    </v-card-actions>
  </v-card>
</v-dialog>

<!-- Delete Role Confirmation Dialog -->
<v-dialog v-model="deleteRoleDialog" max-width="420">
  <v-card class="rounded-xl">
    <v-card-title class="pa-5 pb-2 d-flex align-center">
      <v-icon color="error" class="mr-2">mdi-alert-circle-outline</v-icon>
      {{ $t('confirm_delete') }}
    </v-card-title>
    <v-card-text class="pa-5 pt-2">{{ $t('confirm_delete_role_message') }}</v-card-text>
    <v-card-actions class="pa-5 pt-0">
      <v-spacer></v-spacer>
      <v-btn @click="deleteRoleDialog = false" variant="text" rounded>{{ $t('cancel') }}</v-btn>
      <v-btn color="error" variant="flat" rounded @click="execDeleteRole" :loading="deleting">{{ $t('delete') }}</v-btn>
    </v-card-actions>
  </v-card>
</v-dialog>

<!-- Quick Send Password Recovery Email Confirmation Dialog (Super Admin) -->
<v-dialog v-model="quickRecoveryDialog" max-width="460">
  <v-card class="rounded-xl">
    <div class="urm-dialog-header">
      <v-icon size="20" color="white" class="mr-2">mdi-email-fast-outline</v-icon>
      {{ $t('confirm_send_recovery_title') }}
      <v-spacer></v-spacer>
      <v-btn icon variant="text" color="white" size="small" @click="quickRecoveryDialog = false">
        <v-icon>mdi-close</v-icon>
      </v-btn>
    </div>
    <v-card-text class="pa-5">
      <p class="text-body-2 mb-4">
        {{ $t('confirm_send_recovery_desc', { name: quickRecoveryUser?.name || '', email: quickRecoveryUser?.email || '' }) }}
      </p>
      <v-select
        v-model="quickRecoveryLocale"
        :items="recoveryLocaleOptions"
        item-title="title"
        item-value="value"
        :label="$t('email_language')"
        variant="outlined"
        density="compact"
        rounded="lg"
        color="#AD1457"
        class="text-urm"
        prepend-inner-icon="mdi-translate"
        hide-details
      ></v-select>

      <v-expand-transition>
        <v-alert
          v-if="quickRecoveryErrorMeta"
          color="warning"
          variant="tonal"
          rounded="lg"
          density="compact"
          :icon="quickRecoveryErrorMeta.icon || 'mdi-shield-alert-outline'"
          class="mt-4"
        >
          <div class="text-caption font-weight-bold mb-1">
            {{ quickRecoveryErrorMeta.title }}
          </div>
          <div class="text-caption" style="line-height: 1.45; word-break: break-word;">
            {{ quickRecoveryErrorMeta.body }}
          </div>
        </v-alert>
      </v-expand-transition>
    </v-card-text>
    <v-card-actions class="pa-5 pt-0">
      <v-spacer></v-spacer>
      <v-btn @click="quickRecoveryDialog = false" variant="text" rounded="lg" class="text-none">{{ $t('cancel') }}</v-btn>
      <v-btn
        color="#1565C0"
        variant="flat"
        rounded="lg"
        class="text-none font-weight-bold text-white"
        prepend-icon="mdi-email-fast-outline"
        :loading="sendingRecoveryUserId !== null"
        @click="execQuickRecovery"
      >
        {{ $t('send_recovery_email') }}
      </v-btn>
    </v-card-actions>
  </v-card>
</v-dialog>

<ManualResetLinkDialog
  v-model="manualLinkDialog"
  :user="manualLinkState.user"
  :reset-url="manualLinkState.resetUrl"
  :whatsapp-text="manualLinkState.whatsappText"
  :expire-minutes="manualLinkState.expireMinutes"
  :auto-copied="manualLinkState.autoCopied"
/>

<!-- ============================================================
     Summary Snackbar with Countdown Progress Bar (Rule 5)
     ============================================================ -->
<v-snackbar
  v-model="summarySnackbar.show"
  :timeout="7000"
  location="top right"
  color="surface"
  rounded="lg"
  elevation="12"
  min-width="360"
  max-width="440"
  @update:modelValue="onSnackbarModelChange"
>
  <v-progress-linear :model-value="snackbarProgress" color="#AD1457" height="3" class="mb-2" rounded></v-progress-linear>
  <div class="d-flex align-center justify-space-between mb-2">
    <div class="d-flex align-center">
      <v-icon :color="summarySnackbar.type === 'error' ? 'error' : '#AD1457'" class="mr-2">
        {{ summarySnackbar.icon || 'mdi-check-circle' }}
      </v-icon>
      <span class="text-subtitle-2 font-weight-bold">{{ summarySnackbar.title }}</span>
    </div>
    <v-chip v-if="summarySnackbar.isRemote" size="x-small" color="#1565C0" variant="flat" class="font-weight-bold text-white">
      <v-icon start size="12">mdi-access-point</v-icon>
      {{ $t('realtime_update') }}
    </v-chip>
  </div>
  <v-divider class="mb-2"></v-divider>

  <!-- User Details -->
  <div v-if="summarySnackbar.entity === 'User'" class="d-flex flex-column ga-1 text-body-2">
    <div v-if="summarySnackbar.details.name">
      <v-icon size="14" color="#AD1457" class="mr-1">mdi-account</v-icon>
      <span class="text-medium-emphasis">{{ $t('name') }}:</span>
      <strong>{{ summarySnackbar.details.name }}</strong>
    </div>
    <div v-if="summarySnackbar.details.email">
      <v-icon size="14" color="#AD1457" class="mr-1">mdi-email</v-icon>
      <span class="text-medium-emphasis">{{ $t('email') }}:</span>
      <strong>{{ summarySnackbar.details.email }}</strong>
    </div>
    <div v-if="summarySnackbar.details.role">
      <v-icon size="14" color="#AD1457" class="mr-1">mdi-shield-account</v-icon>
      <span class="text-medium-emphasis">{{ $t('role') }}:</span>
      <strong class="text-urm">{{ summarySnackbar.details.role }}</strong>
    </div>
    <div v-if="summarySnackbar.details.aiModelAccess">
      <v-icon size="14" color="#AD1457" class="mr-1">mdi-robot-outline</v-icon>
      <span class="text-medium-emphasis">{{ $t('ai_model_access') }}:</span>
      <strong>{{ summarySnackbar.details.aiModelAccess }}</strong>
    </div>
  </div>

  <!-- Role Details -->
  <div v-else-if="summarySnackbar.entity === 'Role'" class="d-flex flex-column ga-1 text-body-2">
    <div v-if="summarySnackbar.details.name">
      <v-icon size="14" color="#AD1457" class="mr-1">mdi-tag</v-icon>
      <span class="text-medium-emphasis">{{ $t('role_name') }}:</span>
      <strong>{{ summarySnackbar.details.name }}</strong>
    </div>
    <div v-if="summarySnackbar.details.permissionsCount !== undefined">
      <v-icon size="14" color="#AD1457" class="mr-1">mdi-key-chain</v-icon>
      <span class="text-medium-emphasis">{{ $t('permissions') }}:</span>
      <strong>{{ summarySnackbar.details.permissionsCount }}</strong>
    </div>
  </div>

  <!-- Generic message fallback -->
  <div v-else class="text-body-2">
    {{ summarySnackbar.message }}
  </div>

  <template #actions>
    <v-btn variant="text" size="small" icon="mdi-close" @click="summarySnackbar.show = false"></v-btn>
  </template>
</v-snackbar>
</template>

<script>
import axios from 'axios';
import {
  useAuth,
  ACCOUNTING_FEC_PERMISSIONS,
  AI_CHAT_PERMISSIONS,
  AI_TRIGGER_PERMISSIONS,
  AI_PROACTIVE_PERMISSIONS,
  AI_MUTATION_PERMISSIONS,
  AI_BUSINESS_KNOWLEDGE_PERMISSIONS,
} from '@/stores/Auth';
import { useMain } from '@/stores/Main';
import mitt from '@/plugins/mitt';
import SegmentedPillToggle from '@/components/common/SegmentedPillToggle.vue';
import TableColumnFilter from '@/components/common/TableColumnFilter.vue';
import TableEmptyState from '@/components/common/TableEmptyState.vue';
import MailRecoveryPanel from './MailRecoveryPanel.vue';
import ManualResetLinkDialog from './ManualResetLinkDialog.vue';
import { requestManualRecoveryLink } from '@/utils/recoveryLinkHelper';
import {
  extractWsPayload,
  patchUnscopedList,
  getWsReconnectSeq,
  hasMissedWsSince,
} from '@/utils/wsTablePatch.js';
import { createSegmentedTabMixin } from '@/composables/useSegmentedTabRoute';

const userRoleTabMixin = createSegmentedTabMixin({
  routeNames: 'admin_users',
  prop: 'activeTab',
  defaultTab: 0,
  toQuery: (val) => (val === 1 ? 'roles' : (val === 2 ? 'mail' : null)),
  fromQuery: (q) => (q === 'roles' ? 1 : (q === 'mail' ? 2 : 0)),
  isAllowed: (val) => (val === 2 ? useAuth().isSuperAdmin : true),
});

const DEFAULT_AI_MODEL_ID = '';
const EMBEDDING_AI_MODEL_RE = /(?:embedding|embeddings|embed|nomic|\bbge|\be5|rerank|minilm)/i;
const INTERNAL_ENGINE_BRAND_RE = /\bstudio\b/i;
const FALLBACK_AI_MODELS = [];

function sanitizeAiModelTag(rawTag, raw = {}) {
  const cleaned = String(rawTag || '').trim();
  if (cleaned && !INTERNAL_ENGINE_BRAND_RE.test(cleaned)) {
    return cleaned;
  }
  return raw?.supports_vision ? 'VLM' : 'LLM';
}

function sanitizeAiModelDisplayName(rawName, slug, id) {
  const candidate = String(rawName || slug || id || '').trim();
  if (candidate.includes('/')) {
    return candidate.slice(candidate.lastIndexOf('/') + 1).replace(/[-_]gguf$/i, '').trim() || candidate;
  }
  return candidate;
}

function isEmbeddingAiModel(item) {
  if (!item) return false;
  if (typeof item === 'string') return EMBEDDING_AI_MODEL_RE.test(item);
  if (typeof item !== 'object') return false;
  if (item.is_embedding === true) return true;
  const typeStr = String(item.type || item.model_type || '').trim().toLowerCase();
  if (['embedding', 'embeddings', 'rerank', 'reranker'].includes(typeStr)) return true;
  const archStr = String(item.arch || item.architecture || '').trim();
  if (/(?:bert|nomic|bge|e5|rerank|minilm)/i.test(archStr)) return true;
  const probe = [item.id, item.slug, item.model_key, item.name, item.tag].filter(Boolean).join(' ');
  return EMBEDDING_AI_MODEL_RE.test(probe);
}

function filterNonEmbeddingAiModels(list) {
  if (!Array.isArray(list)) return [];
  const seen = new Set();
  const clean = [];
  for (const raw of list) {
    if (!raw || isEmbeddingAiModel(raw)) continue;
    const id = typeof raw === 'string' ? raw.trim() : String(raw.id || raw.key || raw.slug || '').trim();
    if (!id || seen.has(id)) continue;
    seen.add(id);
    if (typeof raw === 'string') {
      const slug = id.includes('/') ? id.slice(id.lastIndexOf('/') + 1) : id;
      clean.push({ id, slug, name: sanitizeAiModelDisplayName(slug, slug, id), tag: 'LLM', type: 'llm', is_embedding: false });
    } else {
      const slug = String(raw.slug || (id.includes('/') ? id.slice(id.lastIndexOf('/') + 1) : id));
      const isLoaded = Boolean(
        raw.is_loaded
        || raw.loaded === true
        || raw.status?.value === 'loaded'
        || (Array.isArray(raw.loaded_instances) && raw.loaded_instances.length > 0)
        || raw.state === 'loaded'
      );
      clean.push({
        ...raw,
        id,
        slug,
        name: sanitizeAiModelDisplayName(raw.name || raw.display_name || raw.display_label, slug, id),
        is_loaded: isLoaded,
        quantization: String(raw.quantization || raw.quant || ''),
        max_context_length: raw.max_context_length ?? raw.native_context_length ?? raw.context_length ?? null,
        tag: sanitizeAiModelTag(raw.tag, raw),
        is_embedding: false,
      });
    }
  }
  return clean;
}

export default {
  name: 'UserRoleManagement',
  mixins: [userRoleTabMixin],
  components: { SegmentedPillToggle, TableColumnFilter, TableEmptyState, MailRecoveryPanel, ManualResetLinkDialog },
  data() {
    return {
      _isActive: true,
      _hasLoaded: false,
      _lastWsSeq: 0,
      activeTab: 0,
      searchQuery: '',
      userStatusFilter: 'all', // 'all', 'active', 'disabled'
      userHeaderFilters: {},
      roleFilter: 'all', // 'all', 'super_admin'
      // AI Models (synced live from RoleController / UserManagementController; strictly non-embedding)
      allAiModels: filterNonEmbeddingAiModels(FALLBACK_AI_MODELS),
      // Users
      users: [],
      loadingUsers: false,
      userDialog: false,
      editingUser: null,
      userForm: {
        name: '',
        email: '',
        password: '',
        role_id: null,
        can_select_ai_model: true,
        allowed_ai_models: [],
        default_ai_model: DEFAULT_AI_MODEL_ID,
        can_recover_password: true,
        daily_recovery_limit: 10,
      },
      savingUser: false,
      togglingUserId: null,
      // Quick Password Recovery Dialog (Super Admin Tab 0)
      quickRecoveryDialog: false,
      quickRecoveryUser: null,
      quickRecoveryLocale: 'en',
      quickRecoveryErrorMeta: null,
      sendingRecoveryUserId: null,
      generatingQuickLinkUserId: null,
      copiedQuickLinkUserId: null,
      manualLinkDialog: false,
      manualLinkState: {
        user: null,
        resetUrl: '',
        whatsappText: '',
        expireMinutes: 60,
        autoCopied: false,
      },
      // Roles
      roles: [],
      loadingRoles: false,
      roleDialog: false,
      editingRole: null,
      roleForm: {
        name: '',
        is_super_admin: false,
        permissions: [],
      },
      savingRole: false,
      deleteRoleDialog: false,
      deleteRoleId: null,
      deleting: false,
      permissionGroups: {},
      permissionSearch: '',
      // Summary Snackbar with countdown (Rule 5)
      summarySnackbar: {
        show: false,
        title: '',
        message: '',
        type: 'success',
        icon: 'mdi-check-circle',
        entity: '',
        isRemote: false,
        details: {},
      },
      snackbarProgress: 100,
      snackbarTimer: null,
    };
  },
  computed: {
    auth() { return useAuth(); },
    main() { return useMain(); },

    tabItems() {
      const items = [
        { value: 0, label: this.$t('users'), icon: 'mdi-account-multiple', badge: this.users.length },
        { value: 1, label: this.$t('roles'), icon: 'mdi-shield-lock-outline', badge: this.roles.length },
      ];
      if (this.auth.isSuperAdmin) {
        items.push({ value: 2, label: this.$t('mail_and_recovery'), icon: 'mdi-email-lock-outline' });
      }
      return items;
    },

    recoveryLocaleOptions() {
      return [
        { title: 'English (EN)', value: 'en' },
        { title: 'Français (FR)', value: 'fr' },
        { title: 'Español (ES)', value: 'es' },
      ];
    },

    activeUserHeaderFilterCount() {
      return Object.values(this.userHeaderFilters || {}).filter((arr) => Array.isArray(arr) && arr.length > 0).length;
    },
    hasUserHeaderFilters() {
      return this.activeUserHeaderFilterCount > 0;
    },
    hasAnyUserTabFilter() {
      return (
        this.userStatusFilter !== 'all' ||
        Boolean(String(this.searchQuery || '').trim()) ||
        this.hasUserHeaderFilters
      );
    },

    activeUsersCount() {
      return (this.users || []).filter(u => u.is_active).length;
    },
    superAdminRolesCount() {
      return (this.roles || []).filter(r => r.is_super_admin).length;
    },

    totalSystemPermissionsCount() {
      const all = Object.values(this.permissionGroups || {}).flat();
      return [...new Set(all)].length;
    },

    accountingFecPermissionKeys() {
      return [...ACCOUNTING_FEC_PERMISSIONS];
    },

    accountingFecExplicitSelectedCount() {
      const perms = Array.isArray(this.roleForm?.permissions) ? this.roleForm.permissions : [];
      return this.accountingFecPermissionKeys.filter((p) => perms.includes(p)).length;
    },

    aiChatPermissionKeys() {
      return [...AI_CHAT_PERMISSIONS];
    },

    aiTriggerPermissionKeys() {
      return [...AI_TRIGGER_PERMISSIONS];
    },

    aiProactivePermissionKeys() {
      return [...AI_PROACTIVE_PERMISSIONS];
    },

    aiMutationPermissionKeys() {
      return [...AI_MUTATION_PERMISSIONS];
    },

    aiBusinessKnowledgePermissionKeys() {
      return [...AI_BUSINESS_KNOWLEDGE_PERMISSIONS];
    },

    aiBusinessKnowledgeExplicitSelectedCount() {
      const perms = Array.isArray(this.roleForm?.permissions) ? this.roleForm.permissions : [];
      return this.aiBusinessKnowledgePermissionKeys.filter((p) => perms.includes(p)).length;
    },

    superAdminExplicitAiGroups() {
      return [
        {
          key: 'ai_chat',
          icon: 'mdi-chat-processing-outline',
          hintKey: 'ai_chat_explicit_opt_in_hint',
          keys: this.aiChatPermissionKeys,
        },
        {
          key: 'ai_triggers',
          icon: 'mdi-radar',
          hintKey: 'ai_triggers_explicit_opt_in_hint',
          keys: this.aiTriggerPermissionKeys,
        },
        {
          key: 'ai_proactive',
          icon: 'mdi-shield-search',
          hintKey: 'ai_proactive_explicit_opt_in_hint',
          keys: this.aiProactivePermissionKeys,
        },
        {
          key: 'ai_mutations',
          icon: 'mdi-shield-alert-outline',
          hintKey: 'ai_mutations_explicit_opt_in_hint',
          keys: this.aiMutationPermissionKeys,
        },
        {
          key: 'ai_business_knowledge',
          icon: 'mdi-book-education-outline',
          hintKey: 'ai_bk_explicit_opt_in_hint',
          keys: this.aiBusinessKnowledgePermissionKeys,
        },
      ];
    },

    filteredPermissionGroups() {
      if (!this.permissionSearch.trim()) return this.permissionGroups;
      const q = this.permissionSearch.toLowerCase();
      const filtered = {};

      Object.entries(this.permissionGroups).forEach(([group, perms]) => {
        const groupMatches = this.$t('perm_group_' + group).toLowerCase().includes(q);
        const matchingPerms = perms.filter(p => {
          const permLabel = this.$t('perm_' + p.replace(/\./g, '_')).toLowerCase();
          return p.toLowerCase().includes(q) || permLabel.includes(q);
        });

        if (groupMatches || matchingPerms.length > 0) {
          filtered[group] = groupMatches ? perms : matchingPerms;
        }
      });

      return filtered;
    },

    filteredUsers() {
      let list = this.users || [];
      if (this.userStatusFilter === 'active') {
        list = list.filter(u => u.is_active);
      } else if (this.userStatusFilter === 'disabled') {
        list = list.filter(u => !u.is_active);
      }
      if (this.searchQuery && this.searchQuery.trim()) {
        const q = this.searchQuery.toLowerCase();
        list = list.filter(u =>
          (u.name && u.name.toLowerCase().includes(q)) ||
          (u.email && u.email.toLowerCase().includes(q)) ||
          (u.role?.name && u.role.name.toLowerCase().includes(q))
        );
      }
      const filters = this.userHeaderFilters || {};
      for (const [key, selected] of Object.entries(filters)) {
        if (Array.isArray(selected) && selected.length > 0) {
          list = list.filter(u => selected.includes(this.getUserHeaderFilterValue(u, key)));
        }
      }
      return list;
    },

    filteredRoles() {
      let list = this.roles || [];
      if (this.roleFilter === 'super_admin') {
        list = list.filter(r => r.is_super_admin);
      }
      if (this.searchQuery.trim()) {
        const q = this.searchQuery.toLowerCase();
        list = list.filter(r =>
          (r.name && r.name.toLowerCase().includes(q))
        );
      }
      return list;
    },

    selectedUserRole() {
      if (!this.userForm.role_id) return null;
      return (this.roles || []).find(r => r.id === this.userForm.role_id);
    },
    selectedUserRoleCanViewThinking() {
      const role = this.selectedUserRole;
      if (!role) return false;
      if (role.is_super_admin) return true;
      return Array.isArray(role.permissions) && role.permissions.includes('ai.view_thinking');
    },
    selectedUserRoleCanViewSql() {
      const role = this.selectedUserRole;
      if (!role) return false;
      if (role.is_super_admin) return true;
      return Array.isArray(role.permissions) && role.permissions.includes('ai.view_sql');
    },

    userHeaders() {
      return [
        { title: this.$t('name'), key: 'name', align: 'start' },
        { title: this.$t('email'), key: 'email', align: 'start' },
        { title: this.$t('role'), key: 'role', align: 'center' },
        { title: this.$t('ai_model_access'), key: 'ai_model_access', align: 'center' },
        { title: this.$t('recovery_access_col'), key: 'can_recover_password', align: 'center' },
        { title: this.$t('status'), key: 'is_active', align: 'center' },
        { title: this.$t('created_at'), key: 'created_date', align: 'center' },
        { title: this.$t('actions'), key: 'actions', align: 'center', sortable: false, width: '148px' },
      ];
    },

    roleHeaders() {
      return [
        { title: this.$t('role_name'), key: 'name', align: 'start' },
        { title: this.$t('super_admin'), key: 'is_super_admin', align: 'center' },
        { title: this.$t('permissions'), key: 'permissions_count', align: 'center' },
        { title: this.$t('users_count'), key: 'users_count', align: 'center' },
        { title: this.$t('actions'), key: 'actions', align: 'center', sortable: false, width: '192px' },
      ];
    },

    userFormValid() {
      if (!this.userForm.name || !this.userForm.email || !this.userForm.role_id) return false;
      if (!this.editingUser && !this.userForm.password) return false;
      const limit = Number(this.userForm.daily_recovery_limit);
      if (!Number.isInteger(limit) || limit < 1 || limit > 500) return false;
      return true;
    },
  },
  watch: {
    'auth.isSuperAdmin'(isSuper) {
      if (!isSuper && this.activeTab === 2) {
        this.activeTab = 0;
      }
    },
    'roleForm.permissions': {
      handler(newPerms, oldPerms) {
        if (!oldPerms) return;
        // Master-key modules: .manage grants all sub-permissions
        const masterModules = ['settings', 'workforce', 'supplier_invoices', 'client_invoices', 'quality_control', 'users'];
        masterModules.forEach(mod => {
          const groupPerms = this.permissionGroups[mod] || [];
          const subPerms = groupPerms.filter(p => p !== mod + '.manage');
          if (subPerms.length === 0) return;

          const hadMaster = oldPerms.includes(mod + '.manage');
          const hasMaster = newPerms.includes(mod + '.manage');

          // Master was just checked → add all sub-permissions
          if (!hadMaster && hasMaster) {
            subPerms.forEach(p => {
              if (!this.roleForm.permissions.includes(p)) this.roleForm.permissions.push(p);
            });
          }
          // Master was just unchecked → remove all sub-permissions
          else if (hadMaster && !hasMaster) {
            this.roleForm.permissions = this.roleForm.permissions.filter(p => !subPerms.includes(p));
          }
        });
      },
      deep: true,
    },
  },
  mounted() {
    this._isActive = true;
    Promise.all([this.fetchUsers(true), this.fetchRoles(true)]).then(() => {
      this._hasLoaded = true;
      this._lastWsSeq = getWsReconnectSeq();
    });
    mitt.on('model-changed', this._onMC);
  },
  activated() {
    this._isActive = true;
    if (!this._hasLoaded || hasMissedWsSince(this._lastWsSeq)) {
      Promise.all([this.fetchUsers(true), this.fetchRoles(true)]).then(() => {
        this._hasLoaded = true;
        this._lastWsSeq = getWsReconnectSeq();
      });
    }
  },
  deactivated() {
    this._isActive = false;
  },
  beforeUnmount() {
    clearInterval(this.snackbarTimer);
    mitt.off('model-changed', this._onMC);
  },
  methods: {
    isUserChipCol(key) {
      return ['role', 'ai_model_access', 'can_recover_password', 'is_active'].includes(key);
    },
    getUserChipWidth(key) {
      if (key === 'role') return 96;
      if (key === 'ai_model_access') return 120;
      if (key === 'can_recover_password') return 142;
      if (key === 'is_active') return 80;
      return 84;
    },
    getUserAiLabel(u) {
      if (u.role?.is_super_admin) return this.$t('all_models_super_admin');
      if (u.can_select_ai_model_computed) {
        return (u.effective_allowed_ai_models && u.effective_allowed_ai_models.length < this.allAiModels.length)
          ? `${u.effective_allowed_ai_models.length} ${this.$t('models_allowed')}`
          : this.$t('all_models');
      }
      return this.getModelName(u.effective_default_ai_model);
    },
    getUserHeaderFilterValue(u, key) {
      if (key === 'name') return String(u.name || '-');
      if (key === 'email') return String(u.email || '-');
      if (key === 'role') return String(u.role?.name || '-');
      if (key === 'ai_model_access') return String(this.getUserAiLabel(u) || '-');
      if (key === 'can_recover_password') return u.can_recover_password !== false ? 'enabled' : 'blocked';
      if (key === 'is_active') return u.is_active ? 'active' : 'disabled';
      if (key === 'created_date') return u.created_at ? String(u.created_at).slice(0, 10) : '-';
      return String(u[key] ?? '-');
    },
    getUserHeaderFilterLabel(key, val) {
      if (key === 'can_recover_password') {
        return val === 'enabled' ? this.$t('recovery_access_enabled') : this.$t('recovery_access_blocked_spam');
      }
      if (key === 'is_active') return val === 'active' ? this.$t('active') : this.$t('disabled');
      return val;
    },
    getUserHeaderFilterOptions(key) {
      const allVals = new Set();
      (this.users || []).forEach((u) => allVals.add(this.getUserHeaderFilterValue(u, key)));
      const counts = {};
      const q = String(this.searchQuery || '').trim().toLowerCase();
      const filters = this.userHeaderFilters || {};
      (this.users || []).forEach((u) => {
        if (this.userStatusFilter === 'active' && !u.is_active) return;
        if (this.userStatusFilter === 'disabled' && u.is_active) return;
        if (q && !(
          (u.name && u.name.toLowerCase().includes(q)) ||
          (u.email && u.email.toLowerCase().includes(q)) ||
          (u.role?.name && u.role.name.toLowerCase().includes(q))
        )) return;
        for (const [fk, sel] of Object.entries(filters)) {
          if (fk === key) continue;
          if (Array.isArray(sel) && sel.length > 0 && !sel.includes(this.getUserHeaderFilterValue(u, fk))) return;
        }
        const val = this.getUserHeaderFilterValue(u, key);
        counts[val] = (counts[val] || 0) + 1;
      });
      const keys = [...allVals];
      if (key === 'created_date') {
        keys.sort((a, b) => b.localeCompare(a));
      } else {
        keys.sort((a, b) => this.getUserHeaderFilterLabel(key, a).localeCompare(this.getUserHeaderFilterLabel(key, b), undefined, { numeric: true, sensitivity: 'base' }));
      }
      return keys.map((val) => ({
        value: val,
        label: this.getUserHeaderFilterLabel(key, val),
        count: counts[val] ?? 0,
      }));
    },
    clearUserHeaderFilters() {
      this.userHeaderFilters = {};
    },
    clearAllUserTabFilters() {
      this.searchQuery = '';
      this.userStatusFilter = 'all';
      this.userHeaderFilters = {};
    },
    isUserAtDailyLimit(u) {
      const limit = Math.max(1, Number(u?.daily_recovery_limit ?? 10));
      const sent = Math.max(0, Number(u?.sent_today ?? 0));
      return sent >= limit;
    },
    getUserQuotaColor(u) {
      const limit = Math.max(1, Number(u?.daily_recovery_limit ?? 10));
      const sent = Math.max(0, Number(u?.sent_today ?? 0));
      if (sent >= limit) return 'error';
      if (sent >= Math.ceil(limit * 0.8)) return 'warning';
      return '#059669';
    },
    quickRecoveryDisabledReason(u) {
      if (!u) return '';
      if (!u.is_active) return this.$t('recovery_send_disabled_inactive');
      if (u.can_recover_password === false) return this.$t('recovery_send_disabled_blocked');
      if (this.isUserAtDailyLimit(u)) return this.$t('recovery_send_disabled_limit');
      return '';
    },
    quickLinkDisabledReason(u) {
      if (!u) return '';
      if (!u.is_active) return this.$t('recovery_send_disabled_inactive');
      if (u.can_recover_password === false) return this.$t('recovery_send_disabled_blocked');
      return '';
    },
    onPanelUserUpdated(updatedUser) {
      if (!updatedUser || !updatedUser.id) return;
      patchUnscopedList(this.users, {
        action: 'updated',
        record_id: Number(updatedUser.id),
        record_data: updatedUser,
      });
      this._syncRoleCountsAndRefs();
    },
    isRoleChipCol(key) {
      return ['is_super_admin', 'permissions_count', 'users_count'].includes(key);
    },
    getRoleChipWidth(key) {
      if (key === 'is_super_admin') return 96;
      if (key === 'permissions_count') return 110;
      if (key === 'users_count') return 64;
      return 84;
    },
    getNameSkeletonWidth(row) {
      const widths = [132, 114, 144, 120, 128, 108];
      return widths[(row - 1) % widths.length];
    },
    getTextSkeletonWidth(row, colIdx) {
      const widths = ['60%', '75%', '85%', '55%'];
      return widths[(row + colIdx) % widths.length];
    },
    formatAiContextLength(ctx) {
      const n = Number(ctx || 0);
      if (!n) return '';
      return n >= 1000 ? `${Math.round(n / 1024)}K` : String(n);
    },
    getModelName(modelId) {
      if (!modelId) return '-';
      const normalize = (v) => String(v || '')
        .trim()
        .toLowerCase()
        .replace(/^.*\//, '')
        .replace(/[-_]gguf$/i, '');
      const targetNorm = normalize(modelId);
      const m = this.allAiModels.find((item) => (
        item.id === modelId
        || item.key === modelId
        || item.slug === modelId
        || (targetNorm && (normalize(item.id) === targetNorm || normalize(item.slug) === targetNorm))
      ));
      return m ? m.name : String(modelId).replace(/^.*\//, '').replace(/[-_]gguf$/i, '');
    },

    _syncRoleCountsAndRefs() {
      const counts = new Map();
      (this.users || []).forEach(u => {
        const rid = Number(u.role_id || u.role?.id || 0);
        if (rid) counts.set(rid, (counts.get(rid) || 0) + 1);
      });
      this.roles = (this.roles || []).map(r => ({
        ...r,
        users_count: counts.get(Number(r.id)) ?? r.users_count ?? 0,
      }));
    },
    _onMC(d) {
      if (!d) return;
      const { model, action, recordId, isBulk, isLocal } = extractWsPayload(d);

      if (model === 'User') {
        const userPayload = (d.record_data && typeof d.record_data === 'object')
          ? d.record_data
          : (d.data?.user || (d.data && typeof d.data === 'object' ? d.data : null));

        if (isBulk || (!userPayload && action !== 'deleted')) {
          this.fetchUsers(true);
        } else {
          patchUnscopedList(this.users, {
            action: action || 'updated',
            record_id: recordId || Number(userPayload?.id || 0),
            record_data: userPayload,
          });
          this._syncRoleCountsAndRefs();
          this._lastWsSeq = getWsReconnectSeq();
        }

        if (!isLocal && this._isActive && userPayload && Number(userPayload.id) !== Number(this.auth.user?.id)) {
          this.triggerSummarySnackbar({
            title: this.$t('realtime_update'),
            message: `${userPayload.name} (${action})`,
            type: 'success',
            icon: 'mdi-account-sync',
            entity: 'User',
            isRemote: true,
            details: {
              name: userPayload.name,
              email: userPayload.email,
              role: userPayload.role?.name,
              aiModelAccess: userPayload.can_select_ai_model_computed
                ? (userPayload.effective_allowed_ai_models?.length
                    ? userPayload.effective_allowed_ai_models.length + ' ' + this.$t('models_allowed')
                    : this.$t('all_models'))
                : (this.$t('assigned_locked_model') + ': ' + this.getModelName(userPayload.effective_default_ai_model)),
            },
          });
        }
        return;
      }

      if (model === 'PasswordResetLog') {
        const logPayload = (d.record_data && typeof d.record_data === 'object') ? d.record_data : null;
        if (!isLocal && logPayload && logPayload.user_id && logPayload.status === 'sent') {
          const uid = Number(logPayload.user_id);
          const idx = (this.users || []).findIndex((u) => Number(u.id) === uid);
          if (idx !== -1) {
            const cur = this.users[idx];
            const nextSent = Number(cur.sent_today ?? 0) + 1;
            const limit = Number(cur.daily_recovery_limit ?? 10);
            this.users.splice(idx, 1, {
              ...cur,
              sent_today: nextSent,
              remaining_today: Math.max(0, limit - nextSent),
              limit_reached: nextSent >= limit,
            });
          }
        }
        return;
      }

      if (model === 'Role') {
        const rolePayload = (d.record_data && typeof d.record_data === 'object')
          ? d.record_data
          : (d.data?.role || (d.data && typeof d.data === 'object' ? d.data : null));

        if (isBulk || (!rolePayload && action !== 'deleted')) {
          this.fetchRoles(true);
        } else {
          const res = patchUnscopedList(this.roles, {
            action: action || 'updated',
            record_id: recordId || Number(rolePayload?.id || 0),
            record_data: rolePayload,
          }, {
            mergeFieldsFn: (mapped, prev) => ({
              ...prev,
              ...mapped,
              users_count: mapped.users_count ?? prev.users_count ?? 0,
            }),
          });
          if (res.record && res.record.id) {
            this.users = (this.users || []).map(u => (
              Number(u.role_id) === Number(res.record.id)
                ? { ...u, role: { ...(u.role || {}), ...res.record } }
                : u
            ));
          }
          this._lastWsSeq = getWsReconnectSeq();
        }

        if (!isLocal && this._isActive && rolePayload) {
          this.triggerSummarySnackbar({
            title: this.$t('realtime_update'),
            message: `${rolePayload.name} (${action})`,
            type: 'success',
            icon: 'mdi-shield-sync',
            entity: 'Role',
            isRemote: true,
            details: {
              name: rolePayload.name,
              permissionsCount: rolePayload.is_super_admin ? this.$t('all_permissions') : (rolePayload.permissions?.length || 0),
            },
          });
        }
      }
    },

    // ============ USERS ============
    async fetchUsers(force = false) {
      if (!force && this._hasLoaded && !hasMissedWsSince(this._lastWsSeq)) return;
      this.loadingUsers = true;
      try {
        const r = await axios.get('/api/admin/users');
        this.users = r.data.users;
        if (r.data.all_ai_models && Array.isArray(r.data.all_ai_models)) {
          const cleanModels = filterNonEmbeddingAiModels(r.data.all_ai_models);
          if (cleanModels.length > 0) {
            this.allAiModels = cleanModels;
          }
        }
        this._lastWsSeq = getWsReconnectSeq();
      } catch (e) { console.error(e); }
      this.loadingUsers = false;
    },

    openUserDialog(user) {
      this.editingUser = user;
      const fallbackDefault = this.allAiModels[0]?.id || DEFAULT_AI_MODEL_ID;
      if (user) {
        this.userForm = {
          name: user.name,
          email: user.email,
          password: '',
          role_id: user.role_id,
          can_select_ai_model: user.can_select_ai_model !== null ? !!user.can_select_ai_model : !!user.can_select_ai_model_computed,
          allowed_ai_models: Array.isArray(user.allowed_ai_models) ? [...user.allowed_ai_models] : (Array.isArray(user.effective_allowed_ai_models) ? [...user.effective_allowed_ai_models] : []),
          default_ai_model: user.default_ai_model || user.effective_default_ai_model || fallbackDefault,
          can_recover_password: user.can_recover_password !== false,
          daily_recovery_limit: Number(user.daily_recovery_limit ?? 10),
        };
      } else {
        this.userForm = {
          name: '',
          email: '',
          password: '',
          role_id: this.roles.length ? this.roles[0].id : null,
          can_select_ai_model: true,
          allowed_ai_models: [],
          default_ai_model: fallbackDefault,
          can_recover_password: true,
          daily_recovery_limit: 10,
        };
      }
      this.userDialog = true;
    },

    async saveUser() {
      this.savingUser = true;
      try {
        const payload = {
          name: this.userForm.name,
          email: this.userForm.email,
          role_id: this.userForm.role_id,
          can_select_ai_model: this.userForm.can_select_ai_model,
          allowed_ai_models: this.userForm.allowed_ai_models && this.userForm.allowed_ai_models.length ? this.userForm.allowed_ai_models : null,
          default_ai_model: this.userForm.default_ai_model || this.allAiModels[0]?.id || DEFAULT_AI_MODEL_ID || null,
          can_recover_password: Boolean(this.userForm.can_recover_password),
          daily_recovery_limit: Math.max(1, Math.min(500, Number(this.userForm.daily_recovery_limit || 10))),
        };
        if (this.userForm.password) {
          payload.password = this.userForm.password;
        }
        let response;
        let savedUser;
        const wasEdit = Boolean(this.editingUser);
        if (wasEdit) {
          response = await axios.put(`/api/admin/users/${this.editingUser.id}`, payload);
          const updated = response.data.user;
          savedUser = updated;
          this.triggerSummarySnackbar({
            title: this.$t('user_updated'),
            type: 'success',
            icon: 'mdi-account-check',
            entity: 'User',
            isRemote: false,
            details: {
              name: updated.name,
              email: updated.email,
              role: updated.role?.name,
              aiModelAccess: updated.can_select_ai_model_computed ? (updated.effective_allowed_ai_models?.length ? updated.effective_allowed_ai_models.length + ' ' + this.$t('models_allowed') : this.$t('all_models')) : (this.$t('assigned_locked_model') + ': ' + this.getModelName(updated.effective_default_ai_model)),
            }
          });
        } else {
          response = await axios.post('/api/admin/users', payload);
          const created = response.data.user;
          savedUser = created;
          this.triggerSummarySnackbar({
            title: this.$t('user_created'),
            type: 'success',
            icon: 'mdi-account-plus',
            entity: 'User',
            isRemote: false,
            details: {
              name: created.name,
              email: created.email,
              role: created.role?.name,
              aiModelAccess: created.can_select_ai_model_computed ? (created.effective_allowed_ai_models?.length ? created.effective_allowed_ai_models.length + ' ' + this.$t('models_allowed') : this.$t('all_models')) : (this.$t('assigned_locked_model') + ': ' + this.getModelName(created.effective_default_ai_model)),
            }
          });
        }
        this.userDialog = false;
        if (savedUser && savedUser.id) {
          patchUnscopedList(this.users, {
            action: wasEdit ? 'updated' : 'created',
            record_id: Number(savedUser.id),
            record_data: savedUser,
          });
          this._syncRoleCountsAndRefs();
          mitt.emit('model-changed', {
            model: 'User',
            action: wasEdit ? 'updated' : 'created',
            record_id: Number(savedUser.id),
            record_data: savedUser,
            _local: true,
          });
        }
      } catch (e) {
        const msg = e.response?.data?.message || this.$t('error');
        this.triggerSummarySnackbar({
          title: this.$t('error'),
          message: msg,
          type: 'error',
          icon: 'mdi-alert-circle',
          entity: '',
        });
      }
      this.savingUser = false;
    },

    async toggleUserActive(user) {
      this.togglingUserId = user.id;
      try {
        const r = await axios.patch(`/api/admin/users/${user.id}/toggle-active`);
        const updatedUser = r.data?.user || { ...user, is_active: !user.is_active };
        patchUnscopedList(this.users, {
          action: 'updated',
          record_id: Number(user.id),
          record_data: updatedUser,
        });
        mitt.emit('model-changed', {
          model: 'User',
          action: 'updated',
          record_id: Number(user.id),
          record_data: updatedUser,
          _local: true,
        });
        this.triggerSummarySnackbar({
          title: r.data.message || this.$t('user_saved'),
          type: 'success',
          icon: user.is_active ? 'mdi-account-lock' : 'mdi-account-check',
          entity: 'User',
          isRemote: false,
          details: {
            name: updatedUser.name,
            email: updatedUser.email,
            role: updatedUser.role?.name,
          }
        });
      } catch (e) {
        const msg = e.response?.data?.message || this.$t('error');
        this.triggerSummarySnackbar({
          title: this.$t('error'),
          message: msg,
          type: 'error',
          icon: 'mdi-alert-circle',
          entity: '',
        });
      }
      this.togglingUserId = null;
    },

    openQuickRecoveryDialog(user) {
      if (!this.auth.isSuperAdmin || !user || this.quickRecoveryDisabledReason(user)) return;
      const uiLang = String(this.main.lang?.code || 'en').toLowerCase().slice(0, 2);
      this.quickRecoveryUser = user;
      this.quickRecoveryLocale = ['en', 'fr', 'es'].includes(uiLang) ? uiLang : 'en';
      this.quickRecoveryErrorMeta = null;
      this.quickRecoveryDialog = true;
    },

    async execQuickRecovery() {
      const user = this.quickRecoveryUser;
      if (!this.auth.isSuperAdmin || !user) return;
      this.sendingRecoveryUserId = user.id;
      this.quickRecoveryErrorMeta = null;
      try {
        const res = await axios.post(`/api/admin/users/${user.id}/send-password-reset`, {
          locale: this.quickRecoveryLocale || 'en',
        });
        const data = res.data || {};
        if (data.summary && typeof data.summary === 'object') {
          this.onPanelUserUpdated({
            ...user,
            sent_today: data.summary.sent_today ?? user.sent_today,
            daily_recovery_limit: data.summary.daily_recovery_limit ?? user.daily_recovery_limit,
            can_recover_password: data.summary.can_recover_password ?? user.can_recover_password,
          });
        }
        const log = data.log || null;
        if (log) {
          mitt.emit('model-changed', {
            model: 'PasswordResetLog',
            action: 'created',
            record_id: Number(log.id || 0),
            record_data: log,
            _local: true,
          });
        }
        this.quickRecoveryDialog = false;
        this.triggerSummarySnackbar({
          title: this.$t('recovery_email_dispatched'),
          type: 'success',
          icon: 'mdi-email-fast-outline',
          entity: 'User',
          isRemote: false,
          details: {
            name: user.name,
            email: user.email,
            role: user.role?.name,
          },
        });
      } catch (e) {
        const data = e.response?.data || {};
        if (data.log) {
          mitt.emit('model-changed', {
            model: 'PasswordResetLog',
            action: 'created',
            record_id: Number(data.log.id || 0),
            record_data: data.log,
            _local: true,
          });
        }
        const errMsg = data.error || data.message || this.$t('recovery_email_failed');
        const gmailHintText = typeof data.gmail_app_password_hint === 'string'
          ? data.gmail_app_password_hint
          : (data.gmail_app_password_hint ? this.$t('gmail_smtp_hint_body') : '');
        if (data.smtp_port_blocked || data.gmail_app_password_hint || data.recovery_disabled || data.daily_limit_reached) {
          let alertTitle = this.$t('recovery_email_failed');
          let alertBody = errMsg;
          let alertIcon = 'mdi-shield-alert-outline';
          if (data.smtp_port_blocked) {
            alertTitle = this.$t('test_email_failed');
            alertBody = this.$t('smtp_env_blocked_hint');
          } else if (data.gmail_app_password_hint) {
            alertTitle = this.$t('gmail_smtp_hint_title');
            alertBody = gmailHintText || this.$t('gmail_smtp_hint_body');
            alertIcon = 'mdi-google';
          } else if (data.recovery_disabled) {
            alertTitle = this.$t('recovery_access_blocked_spam');
            alertBody = this.$t('recovery_send_disabled_blocked');
          } else if (data.daily_limit_reached) {
            alertTitle = this.$t('daily_quota_at_limit');
            alertBody = this.$t('recovery_send_disabled_limit');
          }
          this.quickRecoveryErrorMeta = {
            title: alertTitle,
            body: alertBody,
            icon: alertIcon,
          };
        } else {
          this.quickRecoveryDialog = false;
        }
        this.triggerSummarySnackbar({
          title: this.$t('recovery_email_failed'),
          message: gmailHintText ? `${errMsg} — ${gmailHintText}` : errMsg,
          type: 'error',
          icon: 'mdi-email-alert-outline',
          entity: '',
        });
      } finally {
        this.sendingRecoveryUserId = null;
      }
    },

    async execQuickGenerateLink(user) {
      if (!this.auth.isSuperAdmin || !user || this.quickLinkDisabledReason(user)) return;
      this.generatingQuickLinkUserId = user.id;
      try {
        const uiLang = String(this.main.lang?.code || 'en').toLowerCase().slice(0, 2);
        const locale = ['en', 'fr', 'es'].includes(uiLang) ? uiLang : 'en';
        const data = await requestManualRecoveryLink(user.id, locale);
        if (data.log) {
          mitt.emit('model-changed', {
            model: 'PasswordResetLog',
            action: 'created',
            record_id: Number(data.log.id || 0),
            record_data: data.log,
            _local: true,
          });
        }
        if (data.copied) {
          this.copiedQuickLinkUserId = user.id;
          setTimeout(() => {
            if (this.copiedQuickLinkUserId === user.id) {
              this.copiedQuickLinkUserId = null;
            }
          }, 2500);
        }
        this.manualLinkState = {
          user,
          resetUrl: data.reset_url,
          whatsappText: data.whatsapp_text || '',
          expireMinutes: Number(data.expire_minutes || 60),
          autoCopied: Boolean(data.copied),
        };
        this.manualLinkDialog = true;
        this.triggerSummarySnackbar({
          title: data.copied ? this.$t('reset_link_generated_copied') : this.$t('manual_reset_link_modal_title'),
          type: 'success',
          icon: data.copied ? 'mdi-check-circle' : 'mdi-link-variant-plus',
          entity: 'User',
          isRemote: false,
          details: {
            name: user.name,
            email: user.email,
            role: user.role?.name,
          },
        });
      } catch (e) {
        const data = e.response?.data || {};
        if (data.log) {
          mitt.emit('model-changed', {
            model: 'PasswordResetLog',
            action: 'created',
            record_id: Number(data.log.id || 0),
            record_data: data.log,
            _local: true,
          });
        }
        const errMsg = data.error || data.message || this.$t('recovery_link_generate_failed');
        this.triggerSummarySnackbar({
          title: this.$t('recovery_link_generate_failed'),
          message: errMsg,
          type: 'error',
          icon: 'mdi-alert-circle',
          entity: '',
        });
      } finally {
        this.generatingQuickLinkUserId = null;
      }
    },

    onMailRecoverySummary(snap) {
      if (!snap || snap._handledLocally) return;
      this.triggerSummarySnackbar(snap);
    },

    // ============ ROLES ============
    async fetchRoles(force = false) {
      if (!force && this._hasLoaded && !hasMissedWsSince(this._lastWsSeq)) return;
      this.loadingRoles = true;
      try {
        const r = await axios.get('/api/admin/roles');
        this.roles = r.data.roles;
        const incomingGroups = { ...(r.data.permission_groups || {}) };
        const existingAccounting = Array.isArray(incomingGroups.accounting) ? incomingGroups.accounting : ['accounting.chef'];
        incomingGroups.accounting = [...new Set([...existingAccounting, ...this.accountingFecPermissionKeys])];
        const allIncomingFlat = Object.values(incomingGroups).flat();
        if (!incomingGroups.ai_chat && !allIncomingFlat.includes('ai.chat.view')) {
          incomingGroups.ai_chat = [...this.aiChatPermissionKeys];
        }
        if (!incomingGroups.ai_triggers) {
          incomingGroups.ai_triggers = [...this.aiTriggerPermissionKeys];
        }
        if (!incomingGroups.ai_proactive) {
          incomingGroups.ai_proactive = [...this.aiProactivePermissionKeys];
        }
        if (!incomingGroups.ai_mutations) {
          incomingGroups.ai_mutations = [...this.aiMutationPermissionKeys];
        }
        if (!incomingGroups.ai_business_knowledge) {
          incomingGroups.ai_business_knowledge = [...this.aiBusinessKnowledgePermissionKeys];
        }
        this.permissionGroups = incomingGroups;
        if (r.data.all_ai_models && Array.isArray(r.data.all_ai_models)) {
          const cleanModels = filterNonEmbeddingAiModels(r.data.all_ai_models);
          if (cleanModels.length > 0) {
            this.allAiModels = cleanModels;
          }
        }
        this._lastWsSeq = getWsReconnectSeq();
      } catch (e) { console.error(e); }
      this.loadingRoles = false;
    },

    openRoleDialog(role) {
      this.editingRole = role;
      this.permissionSearch = '';
      if (role) {
        const perms = [...(role.permissions || [])];
        // For all master-key modules, expand sub-permissions if master is set
        const masterModules = ['settings', 'workforce', 'supplier_invoices', 'client_invoices', 'quality_control', 'users'];
        masterModules.forEach(mod => {
          if (perms.includes(mod + '.manage')) {
            const subPerms = (this.permissionGroups[mod] || []).filter(p => p !== mod + '.manage');
            subPerms.forEach(p => { if (!perms.includes(p)) perms.push(p); });
          }
        });
        this.roleForm = {
          name: role.name,
          is_super_admin: !!role.is_super_admin,
          permissions: perms,
        };
      } else {
        this.roleForm = {
          name: '',
          is_super_admin: false,
          permissions: [],
        };
      }
      this.roleDialog = true;
    },

    async saveRole() {
      this.savingRole = true;
      try {
        const payload = {
          name: this.roleForm.name,
          is_super_admin: this.roleForm.is_super_admin,
          permissions: [...this.roleForm.permissions],
        };
        // If a master key is checked, strip individual sub-permissions to keep DB clean
        const masterModules = ['settings', 'workforce', 'supplier_invoices', 'client_invoices', 'quality_control', 'users'];
        masterModules.forEach(mod => {
          if (payload.permissions.includes(mod + '.manage')) {
            const subPerms = (this.permissionGroups[mod] || []).filter(p => p !== mod + '.manage');
            payload.permissions = payload.permissions.filter(p => !subPerms.includes(p));
          }
        });

        let response;
        let savedRole;
        const wasEditRole = Boolean(this.editingRole);
        if (wasEditRole) {
          response = await axios.put(`/api/admin/roles/${this.editingRole.id}`, payload);
          const updated = response.data.role;
          savedRole = updated;
          this.triggerSummarySnackbar({
            title: this.$t('role_updated'),
            type: 'success',
            icon: 'mdi-shield-check',
            entity: 'Role',
            isRemote: false,
            details: {
              name: updated.name,
              permissionsCount: updated.is_super_admin ? this.$t('all_permissions') : (updated.permissions?.length || 0),
            }
          });
        } else {
          response = await axios.post('/api/admin/roles', payload);
          const created = response.data.role;
          savedRole = created;
          this.triggerSummarySnackbar({
            title: this.$t('role_created'),
            type: 'success',
            icon: 'mdi-shield-plus',
            entity: 'Role',
            isRemote: false,
            details: {
              name: created.name,
              permissionsCount: created.is_super_admin ? this.$t('all_permissions') : (created.permissions?.length || 0),
            }
          });
        }
        this.roleDialog = false;
        if (savedRole && savedRole.id) {
          patchUnscopedList(this.roles, {
            action: wasEditRole ? 'updated' : 'created',
            record_id: Number(savedRole.id),
            record_data: savedRole,
          }, {
            mergeFieldsFn: (mapped, prev) => ({
              ...prev,
              ...mapped,
              users_count: mapped.users_count ?? prev.users_count ?? 0,
            }),
          });
          this._syncRoleCountsAndRefs();
          this.users = (this.users || []).map(u => (
            Number(u.role_id) === Number(savedRole.id)
              ? { ...u, role: { ...(u.role || {}), ...savedRole } }
              : u
          ));
          mitt.emit('model-changed', {
            model: 'Role',
            action: wasEditRole ? 'updated' : 'created',
            record_id: Number(savedRole.id),
            record_data: savedRole,
            _local: true,
          });
          if (Number(this.auth.user?.role_id) === Number(savedRole.id)) {
            this.auth.attemp();
          }
        }
      } catch (e) {
        const msg = e.response?.data?.message || this.$t('error');
        this.triggerSummarySnackbar({
          title: this.$t('error'),
          message: msg,
          type: 'error',
          icon: 'mdi-alert-circle',
          entity: '',
        });
      }
      this.savingRole = false;
    },

    confirmDeleteRole(role) {
      this.deleteRoleId = role.id;
      this.deleteRoleDialog = true;
    },

    async execDeleteRole() {
      this.deleting = true;
      const targetId = Number(this.deleteRoleId);
      try {
        await axios.delete(`/api/admin/roles/${targetId}`);
        this.roles = (this.roles || []).filter(r => Number(r.id) !== targetId);
        this.triggerSummarySnackbar({
          title: this.$t('role_deleted'),
          message: this.$t('role_deleted'),
          type: 'success',
          icon: 'mdi-delete-alert',
          entity: '',
        });
        this.deleteRoleDialog = false;
        mitt.emit('model-changed', {
          model: 'Role',
          action: 'deleted',
          record_id: targetId,
          _local: true,
        });
      } catch (e) {
        const msg = e.response?.data?.message || this.$t('error');
        this.triggerSummarySnackbar({
          title: this.$t('error'),
          message: msg,
          type: 'error',
          icon: 'mdi-alert-circle',
          entity: '',
        });
      }
      this.deleting = false;
    },

    // ============ PERMISSION HELPERS ============
    isExplicitOptInPermission(perm) {
      const key = String(perm || '');
      return (
        key.startsWith('accounting.fec.') ||
        key.startsWith('ai.chat.') ||
        key.startsWith('ai.triggers.') ||
        key.startsWith('ai.proactive.') ||
        key.startsWith('ai.mutations.') ||
        key.startsWith('ai.business_knowledge.')
      );
    },

    countSelectedExplicitKeys(keys) {
      const perms = Array.isArray(this.roleForm?.permissions) ? this.roleForm.permissions : [];
      return (keys || []).filter((p) => perms.includes(p)).length;
    },

    isExplicitKeysFullySelected(keys) {
      const list = Array.isArray(keys) ? keys : [];
      const perms = Array.isArray(this.roleForm?.permissions) ? this.roleForm.permissions : [];
      return list.length > 0 && list.every((p) => perms.includes(p));
    },

    isExplicitKeysPartiallySelected(keys) {
      const list = Array.isArray(keys) ? keys : [];
      const perms = Array.isArray(this.roleForm?.permissions) ? this.roleForm.permissions : [];
      const some = list.some((p) => perms.includes(p));
      return some && !this.isExplicitKeysFullySelected(list);
    },

    toggleExplicitKeys(keys, val) {
      const list = Array.isArray(keys) ? keys : [];
      if (val) {
        list.forEach((p) => {
          if (!this.roleForm.permissions.includes(p)) this.roleForm.permissions.push(p);
        });
      } else {
        this.roleForm.permissions = this.roleForm.permissions.filter((p) => !list.includes(p));
      }
    },

    getMasterKeyForGroup(group) {
      const candidates = [group + '.manage', 'users.manage'];
      const perms = this.permissionGroups[group] || [];
      for (const c of candidates) {
        if (perms.includes(c)) return c;
      }
      return null;
    },

    isCoveredByMaster(group) {
      const masterKey = this.getMasterKeyForGroup(group);
      return masterKey && this.roleForm.permissions.includes(masterKey);
    },

    getNonMasterPerms(group, perms) {
      const masterKey = this.getMasterKeyForGroup(group);
      if (!masterKey) return perms;
      return perms.filter(p => p !== masterKey);
    },

    getGroupSelectedCount(group) {
      const perms = this.permissionGroups[group] || [];
      return perms.filter(p => this.roleForm.permissions.includes(p)).length;
    },

    isGroupFullySelected(group) {
      const perms = this.permissionGroups[group] || [];
      return perms.length > 0 && perms.every(p => this.roleForm.permissions.includes(p));
    },

    isGroupPartiallySelected(group) {
      const perms = this.permissionGroups[group] || [];
      const some = perms.some(p => this.roleForm.permissions.includes(p));
      return some && !this.isGroupFullySelected(group);
    },

    toggleGroup(group, val) {
      const perms = this.permissionGroups[group] || [];
      if (val) {
        perms.forEach(p => { if (!this.roleForm.permissions.includes(p)) this.roleForm.permissions.push(p); });
      } else {
        this.roleForm.permissions = this.roleForm.permissions.filter(p => !perms.includes(p));
      }
    },

    selectAllPermissions() {
      const all = Object.values(this.permissionGroups).flat();
      this.roleForm.permissions = [...new Set(all)];
    },

    clearAllPermissions() {
      this.roleForm.permissions = [];
    },

    // Claude.md Design System Module Icons
    getGroupIcon(group) {
      const icons = {
        dashboard: 'mdi-view-dashboard-outline',
        user_statistics: 'mdi-chart-timeline-variant-shimmer',
        user_management: 'mdi-shield-account',
        charges: 'mdi-truck-cargo-container',
        production: 'mdi-factory',
        quality_control: 'mdi-clipboard-check-outline',
        shippings: 'mdi-package-variant-closed',
        warehouses: 'mdi-warehouse',
        warehouse_transfers: 'mdi-swap-horizontal',
        spare_parts: 'mdi-tools',
        inventory: 'mdi-clipboard-text-clock-outline',
        workforce: 'mdi-account-hard-hat',
        supplier_invoices: 'mdi-file-document-check',
        client_invoices: 'mdi-account-cash',
        accounting: 'mdi-book-open-page-variant-outline',
        order_transfers: 'mdi-bank-transfer',
        ai_prompt: 'mdi-robot-outline',
        ai_chat: 'mdi-chat-processing-outline',
        ai_triggers: 'mdi-radar',
        ai_proactive: 'mdi-shield-search',
        ai_mutations: 'mdi-shield-alert-outline',
        ai_business_knowledge: 'mdi-book-education-outline',
        settings: 'mdi-cog-outline',
      };
      return icons[group] || 'mdi-key';
    },

    // Claude.md Design System Module Colors
    getGroupColor(group) {
      const colors = {
        dashboard: '#1565C0',
        user_statistics: '#3949AB',
        user_management: '#AD1457',
        charges: '#42A5F5',
        production: '#00897B',
        quality_control: '#26A69A',
        shippings: '#4643A0',
        warehouses: '#A21EE5',
        warehouse_transfers: '#F9A825',
        spare_parts: '#2563EB',
        inventory: '#6D4C41',
        workforce: '#1565C0',
        supplier_invoices: '#E65100',
        client_invoices: '#00838F',
        accounting: '#7B1FA2',
        order_transfers: '#00897B',
        ai_prompt: '#42A5F5',
        ai_chat: '#42A5F5',
        ai_triggers: '#42A5F5',
        ai_proactive: '#42A5F5',
        ai_mutations: '#42A5F5',
        ai_business_knowledge: '#42A5F5',
        settings: '#546E7A',
      };
      return colors[group] || '#AD1457';
    },

    hexToRgba(hex, alpha = 0.1) {
      if (!hex || !hex.startsWith('#')) return `rgba(173, 20, 87, ${alpha})`;
      const r = parseInt(hex.slice(1, 3), 16);
      const g = parseInt(hex.slice(3, 5), 16);
      const b = parseInt(hex.slice(5, 7), 16);
      return `rgba(${r}, ${g}, ${b}, ${alpha})`;
    },

    /** Clear the summary snackbar countdown timer when the snackbar closes. */
    onSnackbarModelChange(val) {
      if (!val && this.snackbarTimer) {
        clearInterval(this.snackbarTimer);
        this.snackbarTimer = null;
      }
    },

    triggerSummarySnackbar(snap) {
      clearInterval(this.snackbarTimer);
      this.summarySnackbar = { show: true, ...snap };
      this.snackbarProgress = 100;
      this.snackbarTimer = setInterval(() => {
        this.snackbarProgress -= 1.4;
        if (this.snackbarProgress <= 0) {
          clearInterval(this.snackbarTimer);
          this.summarySnackbar.show = false;
        }
      }, 100);
    },
  },
};
</script>

<style scoped>
.urm-card { border-radius: 20px !important; font-family: 'Inter', sans-serif; }
.urm-hero { background: linear-gradient(135deg, #B71C1C 0%, #880E4F 40%, #AD1457 100%); border-radius: inherit; border-bottom-left-radius: 0; border-bottom-right-radius: 0; min-height: 80px; }
.urm-hero-inner { position: relative; z-index: 1; padding: 22px 26px; color: #fff; display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 12px; }
.urm-hero-icon { width: 52px; height: 52px; border-radius: 14px; background: rgba(255,255,255,.18); backdrop-filter: blur(6px); display: flex; align-items: center; justify-content: center; border: 1px solid rgba(255,255,255,.15); }
.urm-hero-title { font-size: 19px; font-weight: 800; letter-spacing: .3px; }
.text-urm { color: #AD1457 !important; }

/* KPI Overview Strip */
.urm-kpi-row {
  display: flex;
}
.urm-kpi-tile {
  flex: 1 1 180px;
  background: rgba(var(--v-theme-surface), 0.7);
  border: 1px solid rgba(var(--v-theme-on-surface), 0.08);
  border-radius: 14px;
  padding: 10px 14px;
  display: flex;
  align-items: center;
  gap: 12px;
  transition: all 0.2s ease;
}
.urm-kpi-tile:hover {
  transform: translateY(-1px);
  border-color: rgba(173, 20, 87, 0.25);
}
.urm-kpi-icon-pill {
  width: 40px;
  height: 40px;
  border-radius: 10px;
  display: flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
}
.urm-kpi-info {
  display: flex;
  flex-direction: column;
}
.urm-kpi-label {
  font-size: 0.73rem;
  color: rgba(var(--v-theme-on-surface), 0.6);
  font-weight: 600;
  text-transform: uppercase;
  letter-spacing: 0.4px;
}
.urm-kpi-val {
  font-size: 1.25rem;
  font-weight: 800;
  line-height: 1.2;
}

.urm-dialog-header { background: linear-gradient(135deg, #B71C1C 0%, #880E4F 40%, #AD1457 100%); color: white; padding: 16px 22px; display: flex; align-items: center; font-size: 16px; font-weight: 700; border-radius: inherit; border-bottom-left-radius: 0; border-bottom-right-radius: 0; }
.urm-th { padding: 10px 12px !important; white-space: nowrap; border-bottom: thin solid rgba(var(--v-border-color), var(--v-border-opacity)); background: rgba(var(--v-theme-surface), 1); }
.urm-th-title { font-size: 11.5px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.35px; opacity: 0.78; }

.urm-manual-user-bar {
  background: rgba(var(--v-theme-on-surface), 0.035);
  border: 1px solid rgba(var(--v-theme-on-surface), 0.1);
}
.urm-url-textarea :deep(textarea) {
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
  font-size: 12.5px;
  line-height: 1.45;
  word-break: break-all;
}
.urm-whatsapp-btn {
  background-color: #25D366 !important;
  color: #062814 !important;
}
@media (hover: hover) and (pointer: fine) {
  .urm-whatsapp-btn:hover {
    background-color: #1EBE5D !important;
  }
}

/* Granular Permission Group Card */
.perm-group-card {
  background: rgba(var(--v-theme-surface), 1);
  border-color: rgba(var(--v-theme-on-surface), 0.09) !important;
  overflow: hidden;
  transition: all 0.2s ease;
}
.perm-group-header {
  border-bottom: 1px solid rgba(var(--v-theme-on-surface), 0.06);
}
.perm-group-icon-pill {
  width: 32px;
  height: 32px;
  border-radius: 8px;
  display: flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
}

/* Master Permission Banner */
.perm-master-banner {
  background: rgba(255, 179, 0, 0.08);
  border: 1.5px dashed rgba(255, 179, 0, 0.4);
  transition: all 0.2s ease;
}
.master-banner-active {
  background: rgba(255, 179, 0, 0.16);
  border: 1.5px solid rgba(255, 179, 0, 0.8);
  box-shadow: 0 2px 8px rgba(255, 179, 0, 0.15);
}

/* Granular Permissions Grid */
.perm-tiles-grid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(240px, 1fr));
  gap: 8px;
}
.perm-tile {
  background: rgba(var(--v-theme-surface), 0.6);
  border-color: rgba(var(--v-theme-on-surface), 0.08) !important;
  transition: all 0.18s ease;
}
.perm-tile:hover {
  background: rgba(var(--v-theme-on-surface), 0.03);
  border-color: rgba(173, 20, 87, 0.25) !important;
}
.perm-tile-selected {
  background: rgba(var(--v-theme-surface), 1);
  border-color: rgba(173, 20, 87, 0.35) !important;
}
.perm-tile-mastered {
  opacity: 0.8;
  background: rgba(255, 179, 0, 0.05);
}
.perm-tile-label {
  font-size: 0.82rem;
  font-weight: 500;
  line-height: 1.25;
}

/* Toolbar styling */
.urm-toolbar-card {
  background: rgba(var(--v-theme-surface), 0.7);
  backdrop-filter: blur(8px);
  border-color: rgba(173, 20, 87, 0.15) !important;
}

.urm-search-wrap {
  display: flex;
  align-items: center;
  gap: 8px;
  background: rgba(var(--v-theme-surface), 0.9);
  border: 1.5px solid rgba(var(--v-theme-on-surface), 0.12);
  border-radius: 9999px;
  padding: 5px 14px;
  min-width: 220px;
  transition: all 0.25s cubic-bezier(0.4, 0, 0.2, 1);
}

.urm-search-wrap:focus-within {
  border-color: #AD1457;
  box-shadow: 0 0 0 3px rgba(173, 20, 87, 0.18);
  background: rgb(var(--v-theme-surface));
}

.urm-search-icon {
  color: #AD1457;
  opacity: 0.7;
}

.urm-search-input {
  flex: 1;
  background: transparent;
  border: none;
  outline: none;
  font-size: 0.82rem;
  font-family: inherit;
  color: inherit;
}
.urm-search-input::placeholder {
  opacity: 0.55;
}

.urm-search-clear {
  opacity: 0.6;
}

.urm-add-btn {
  font-weight: 600 !important;
  text-transform: none !important;
  box-shadow: 0 3px 10px rgba(173, 20, 87, 0.25) !important;
}

.urm-action-btn {
  font-weight: 600 !important;
  text-transform: none !important;
  box-shadow: 0 2px 8px rgba(173, 20, 87, 0.3) !important;
}

/* Segmented Pill Toggle */
:deep(.v-slide-group__content) {
  display: flex !important;
  align-items: center !important;
  gap: 6px !important;
  padding: 4px 6px !important;
  border-radius: 9999px !important;
  background: rgba(173, 20, 87, 0.08) !important;
  border: 1px solid rgba(173, 20, 87, 0.28) !important;
  width: fit-content !important;
}

:deep(.v-slide-group__content .v-tab) {
  border-radius: 9999px !important;
  font-weight: 600 !important;
  font-size: 0.84rem !important;
  min-height: 36px !important;
  height: 36px !important;
  padding: 0 18px !important;
  text-transform: none !important;
  color: rgba(var(--v-theme-on-surface), 0.75) !important;
  transition: all 0.25s cubic-bezier(0.4, 0, 0.2, 1) !important;
}

:deep(.v-slide-group__content .v-tab--selected) {
  background: #AD1457 !important;
  color: #ffffff !important;
  box-shadow: 0 2px 8px rgba(173, 20, 87, 0.35) !important;
}

:deep(.v-slide-group__content .v-tab__slider) {
  display: none !important;
}

/* Data Table Skeleton Loader (matches Warehouse Management exact pattern) */
.urm-table :deep(.v-data-table-rows-loading),
.urm-table :deep(.v-data-table-rows-loading > td) {
  display: contents !important;
}
.urm-table :deep(.app-skeleton-table-row > td) {
  height: var(--v-table-row-height, 44px);
  vertical-align: middle;
}
.urm-table :deep(.app-skeleton-table-row:not(:last-child) > td) {
  border-bottom: thin solid rgba(var(--v-border-color), var(--v-border-opacity));
}
.urm-table :deep(.app-skeleton-table-row .app-skel-cell) {
  overflow: hidden;
  background: transparent !important;
}
.urm-table :deep(.app-skeleton-table-row .app-skel-cell .v-skeleton-loader__avatar) {
  width: 100% !important;
  height: 100% !important;
  min-width: 0 !important;
  min-height: 0 !important;
  max-width: 100% !important;
  max-height: 100% !important;
  margin: 0 !important;
}
.urm-table :deep(.app-skeleton-table-row .app-skel-cell .v-skeleton-loader__chip) {
  width: 100% !important;
  max-width: 100% !important;
  height: 22px !important;
  border-radius: 999px !important;
  margin: 0 !important;
}
.urm-table :deep(.app-skeleton-table-row .app-skel-cell .v-skeleton-loader__text) {
  height: 12px !important;
  border-radius: 6px !important;
  margin: 0 !important;
}
</style>
