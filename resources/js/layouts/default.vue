<template>
  <v-app :theme="main.is_dark ? 'dark' : 'light'">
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
    <AiAssistantWidget v-if="auth.is_auth && auth.hasPermission('ai_prompt.view')" />
    <!-- navigation drawer start -->
    <NavigationDrawer v-if="auth.is_auth"/>
    <!-- navigation drawer end -->
    <!-- system bar start -->
    <SystemBar/>
    <!-- system bar end -->

    <!-- main start -->
    <v-main @click="collapseSidebar">
      <v-container
        fluid
        :class="[!auth.is_auth ? 'pa-0 fill-height auth-page-container' : 'mt-15']"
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
  import  { useAuth } from "@/stores/Auth";
  import {useMain} from "@/stores/Main";
  import pinia from "@/stores";

  // Canonical list of singleton-keyed components preserved across navigation
  const KEEP_ALIVE_COMPONENTS = [
    'HomeDashboard',
    'ListCharge',
    'ListShipping',
    'ListProduction',
    'AddInventory',
    'AddWarehouseTransfer',
    'SparePartsManagement',
    'ChargeProductionManagement',
    'WarehouseDashboard',
    'ListSupplierInvoice',
    'ListClientInvoice',
    'SupplierSettlement',
    'ClientSettlement',
    'OrderTransferPage',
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
        AiAssistantWidget
      },
      data() {
        return {
          keepAliveNames: KEEP_ALIVE_COMPONENTS,
          keepAliveInclude: KEEP_ALIVE_INCLUDE,
        };
      },
      computed:{
        auth() { return useAuth(pinia) },
        main() { return useMain(pinia) }
      },
      methods: {
        resolveRouteViewKey(Component, route) {
          const compName = Component?.type?.name || Component?.type?.__name;
          if (compName && this.keepAliveNames.includes(compName)) {
            return compName;
          }
          return route.fullPath;
        },
        collapseSidebar() {
          if (!this.main.sidebar_mini) {
            this.main.sidebar_mini = true;
          }
        }
      }
  }
</script>

<style>
:root {
  --nav-ease-drawer: cubic-bezier(0.32, 0.72, 0, 1);
  --nav-ease-out: cubic-bezier(0.23, 1, 0.32, 1);
  --nav-ease-in-out: cubic-bezier(0.65, 0, 0.35, 1);
  --nav-drawer-open-ms: 300ms;
  --nav-drawer-close-ms: 260ms;
}

.v-application .v-main {
  transition: padding-left var(--nav-drawer-open-ms) var(--nav-ease-drawer) !important;
}

.v-application:has(.pro-nav-drawer.drawer-is-rail) .v-main {
  transition-duration: var(--nav-drawer-close-ms) !important;
}

@media (prefers-reduced-motion: reduce) {
  .v-application .v-main,
  .v-application:has(.pro-nav-drawer.drawer-is-rail) .v-main {
    transition: padding-left 140ms ease !important;
  }
}

/* Table Expanded Workspace Mode Rules */
html.table-expanded-active,
body.table-expanded-active {
  overflow: hidden !important;
}
</style>

