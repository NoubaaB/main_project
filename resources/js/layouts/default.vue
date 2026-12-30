<template>
  <v-app
    :theme="main.is_dark ? 'dark' : 'light'"
    :class="[
      auth.is_auth ? (main.sidebar_mini ? 'app-drawer-rail' : 'app-drawer-expanded') : 'app-drawer-none',
      isMobileViewport ? 'app-drawer-mobile' : 'app-drawer-desktop'
    ]"
  >
    <!-- snack-bar start -->
    <SnackBar/>
    <!-- snack-bar end -->
    <!-- notification toast -->
    <NotificationToast/>
    <!-- unresolved issues snackbars & dialog -->
    <UnresolvedIssuesSnackbar v-if="auth.is_auth"/>
    <UnresolvedIssuesDialog v-if="auth.is_auth"/>
    <!-- due invoice settlement alerts & dialog -->
    <DueInvoicesSnackbar v-if="auth.is_auth"/>
    <!-- futuristic AI Assistant widget -->
    <AiAssistantWidget v-if="auth.is_auth && auth.canAccessAnyAiSegment" />
    <!-- navigation drawer start -->
    <NavigationDrawer v-if="auth.is_auth"/>
    <!-- navigation drawer end -->
    <!-- system bar start -->
    <SystemBar/>
    <!-- system bar end -->

    <!-- main start -->
    <v-main>
      <PwaStatusBanner />
      <v-container
        fluid
        :class="[!auth.is_auth ? 'pa-0 fill-height auth-page-container' : 'pt-4']"
      >
        <router-view v-slot="{ Component, route }">
          <keep-alive :include="keepAliveInclude" :max="40">
            <component :is="Component" :key="resolveRouteViewKey(Component, route)"/>
          </keep-alive>
        </router-view>
      </v-container>
    </v-main>
    <v-snackbar
      v-model="main.snackbar.show"
    >
      {{ main.snackbar.message }}

      <template v-slot:actions>
        <v-btn
          :color="main.snackbar.color"
          variant="text"
          @click="main.snackbar.show = false"
        >
          {{ $t("close") }}
        </v-btn>
      </template>
    </v-snackbar>
    <!-- main end -->
  </v-app>
</template>

<script>
  import SnackBar from "@/components/schema/SnackBar.vue" ;
  import NotificationToast from "@/components/schema/NotificationToast.vue" ;
  import NavigationDrawer from "@/components/schema/NavigationDrawer.vue" ;
  import SystemBar from "@/components/schema/SystemBar.vue" ;
  import UnresolvedIssuesSnackbar from "@/components/shared/UnresolvedIssuesSnackbar.vue";
  import UnresolvedIssuesDialog from "@/components/shared/UnresolvedIssuesDialog.vue";
  import DueInvoicesSnackbar from "@/components/shared/DueInvoicesSnackbar.vue";
  import AiAssistantWidget from "@/components/ai/AiAssistantWidget.vue";
  import PwaStatusBanner from "@/components/pwa/PwaStatusBanner.vue";
  import  { useAuth } from "@/stores/Auth";
  import {useMain} from "@/stores/Main";
  import pinia from "@/stores";

  // Canonical list of singleton-keyed components preserved across navigation
  const KEEP_ALIVE_COMPONENTS = [
    'HomeDashboard',
    'KpiDashboard',
    'AuditLogCenter',
    'ListCharge',
    'ListShipping',
    'ListProduction',
    'AddInventory',
    'AddWarehouseTransfer',
    'SparePartsManagement',
    'ListQualityControl',
    'QualityControlWorkspace',
    'ChargeProductionManagement',
    'WarehouseDashboard',
    'ListSupplierInvoice',
    'ListClientInvoice',
    'SupplierSettlement',
    'ClientSettlement',
    'OrderTransferPage',
    'FecAccountingWorkspace',
    'StorageInvoiceList',
    'FortnightManagement',
    'WorkforceStatistics',
    'WorkforceManagement',
    'TeamManagement',
    'CorporalManagement',
    'SectionManagement',
    'WorkforceAbsenceManagement',
    'UserStatistics',
    'UserRoleManagement',
    'ClientManagement',
    'SupplierManagement',
    'WarehouseManagement',
    'FishManagement',
    'ChargeManagement',
    'ShippingManagement',
    'ProductionManagement',
    'QualityManagement',
    'ChargeCategoryManagement',
    'DetailChargeCategoryManagement',
    'ShippingCategoryManagement',
    'DetailShippingCategoryManagement',
    'ProductionCategoryManagement',
    'DetailProductionCategoryManagement',
    'DetailInventoryCategoryManagement',
    'WarehouseTransferCategoryManagement',
    'WarehouseCategoryOperationManagement',
    'GuanoManagement',
    'PackageManagement',
    'BankNameManagement',
    'StaticChargeManagement',
    'CostConfigurationManagement',
    'ChartManagement',
    'FortnightSettings',
  ];

  // Parameter-keyed View components cached per route.fullPath (never collapsed to a single key)
  const PARAM_KEEP_ALIVE_COMPONENTS = [
    'ViewCharge',
    'ViewProduction',
    'ViewShipping',
  ];

  const KEEP_ALIVE_INCLUDE = [...KEEP_ALIVE_COMPONENTS, ...PARAM_KEEP_ALIVE_COMPONENTS];

  export default {
      components: {
        SnackBar,
        NotificationToast,
        NavigationDrawer,
        SystemBar,
        UnresolvedIssuesSnackbar,
        UnresolvedIssuesDialog,
        DueInvoicesSnackbar,
        AiAssistantWidget,
        PwaStatusBanner
      },
      data() {
        return {
          keepAliveNames: KEEP_ALIVE_COMPONENTS,
          keepAliveInclude: KEEP_ALIVE_INCLUDE,
        };
      },
      computed:{
        auth() { return useAuth(pinia) },
        main() { return useMain(pinia) },
        isMobileViewport() {
          const w = this.$vuetify?.display?.width;
          if (typeof w === 'number' && w > 0) return w < 960;
          return typeof window !== 'undefined' ? window.innerWidth < 960 : false;
        }
      },
      watch: {
        'main.sidebar_mini'(val) {
          if (typeof this.main.persistSidebarMini === 'function') {
            this.main.persistSidebarMini(val);
          }
        },
        isMobileViewport(isMobile, wasMobile) {
          if (isMobile && !wasMobile && !this.main.sidebar_mini) {
            this.main.sidebar_mini = true;
          }
        }
      },
      methods: {
        resolveRouteViewKey(Component, route) {
          const compName = Component?.type?.name || Component?.type?.__name;
          if (compName && this.keepAliveNames.includes(compName)) {
            return compName;
          }
          return route.fullPath;
        }
      }
  }
</script>

<style>
:root {
  --nav-ease-drawer: cubic-bezier(0.42, 0, 0.58, 1);
  --nav-ease-out: cubic-bezier(0.23, 1, 0.32, 1);
  --nav-ease-in-out: cubic-bezier(0.42, 0, 0.58, 1);
  --nav-drawer-open-ms: 340ms;
  --nav-drawer-close-ms: 300ms;
}

.v-application__wrap {
  overflow-x: clip;
}

.v-application .v-main {
  transition: padding-left var(--nav-drawer-open-ms) var(--nav-ease-drawer) !important;
}

.v-application.app-drawer-rail .v-main {
  transition-duration: var(--nav-drawer-close-ms) !important;
}

.v-application.app-drawer-mobile .v-main {
  padding-left: 0 !important;
  transition: none !important;
}

@media (prefers-reduced-motion: reduce) {
  .v-application .v-main,
  .v-application.app-drawer-rail .v-main {
    transition: padding-left 240ms cubic-bezier(0.42, 0, 0.58, 1) !important;
  }
  .v-application.app-drawer-mobile .v-main {
    transition: none !important;
  }
}

/* Table Expanded Workspace Mode Rules */
html.table-expanded-active,
body.table-expanded-active {
  overflow: hidden !important;
}
</style>

