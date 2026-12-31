import { useAuth } from "@/stores/Auth";

const routes = [
    {
        path: "/error",
        name: "error",
        component: () => import("@/layouts/default.vue"),
        redirect: { name: "error404" },
        children: [
            {
                path: "404",
                name: "error404",
                component: () => import("@/components/errors/Error404.vue")
            }
        ],
    },

    {
        path: "/reset-password",
        redirect: (to) => ({ name: "reset_password", query: to.query })
    },

    {
        path: "/:pathMatch(.*)*",
        name: "NotFound",
        beforeEnter: function (to, from, next) {
            next({ name: "error404" })
        }
    },
    {
        path: "/",
        meta: { keeplive: true },
        component: () => import("@/layouts/default.vue"),
        children: [
            {
                path: "/",
                beforeEnter: function (to, from, next) {
                    if (useAuth().is_auth) next();
                    else next({ name: "login" });
                },
                children: [
                    {
                        path: "/",
                        name: "index",
                        keeplive: true,
                        component: () => import("@/components/dashboard/index.vue")
                    },
                    {
                        path: "/main-dashboard",
                        name: "main_dashboard",
                        keeplive: true,
                        component: () => import("@/components/dashboard/MainDashboard.vue")
                    },
                    {
                        path: "/jupiter-dashboard",
                        name: "jupiter_dashboard",
                        keeplive: true,
                        component: () => import("@/components/jupiter_dashboard/index.vue")
                    },
                    {
                        path: "/kpi-dashboard",
                        name: "kpi_dashboard",
                        keeplive: true,
                        component: () => import("@/components/kpi_dashboard/index.vue"),
                        beforeEnter: (to, from, next) => {
                            const auth = useAuth();
                            if (auth.hasExplicitPermission('dashboard.view')) next();
                            else next({ name: 'index' });
                        }
                    },
                    {
                        path: "/user-statistics",
                        name: "user_statistics",
                        keeplive: false,
                        component: () => import("@/components/dashboard/UserStatistics.vue"),
                        beforeEnter: (to, from, next) => {
                            const auth = useAuth();
                            if (auth.hasPermission('user_statistics.view')) next();
                            else next({ name: 'index' });
                        }
                    },
                    {
                        path: "/profile",
                        name: "profile_settings",
                        keeplive: false,
                        component: () => import("@/components/auth/ProfileSettings/index.vue")
                    },
                    {
                        path: "/admin/users",
                        name: "admin_users",
                        keeplive: false,
                        component: () => import("@/components/admin/UserRoleManagement/index.vue"),
                        beforeEnter: (to, from, next) => {
                            const auth = useAuth();
                            if (auth.isAdmin) next();
                            else next({ name: 'index' });
                        }
                    },
                    {
                        path: "/audit-logs",
                        name: "audit_logs",
                        keeplive: true,
                        component: () => import("@/components/audit_logs/index.vue"),
                        beforeEnter: (to, from, next) => {
                            const auth = useAuth();
                            const allowed = [
                                'users.manage',
                                'ai.mutations.view_audit',
                                'accounting.fec.view',
                                'ai_prompt.view',
                            ].some((perm) => auth.hasExplicitPermission(perm));
                            if (allowed) next();
                            else next({ name: 'index' });
                        }
                    },
                    {
                        path: "/command",
                        name: "command",
                        keeplive: true,
                        redirect: { name: "command.list" },
                    },
                    // =======================================
                    //  CHARGES
                    // =======================================
                    {
                        path: "/charges",
                        keeplive: true,
                        name: "charges",
                        redirect: { name: "list_charge" },
                        children: [
                            {
                                path: "list",
                                redirect: { name: "list_charge" }
                            },
                            {
                                path: "create",
                                redirect: { name: "add_charge" }
                            },
                            {
                                path: "add_charge",
                                keeplive: true,
                                name: "add_charge",
                                component: () => import("@/components/charges/AddCharge/index.vue"),
                                beforeEnter: (to, from, next) => { useAuth().hasPermission('charges.create') ? next() : next({ name: 'list_charge' }); }
                            },
                            {
                                path: "edit_charge/:id",
                                keeplive: false,
                                name: "edit_charge",
                                component: () => import("@/components/charges/EditCharge/index.vue"),
                                beforeEnter: (to, from, next) => { useAuth().hasPermission('charges.edit') ? next() : next({ name: 'list_charge' }); }
                            },
                            {
                                path: "list_charge",
                                name: "list_charge",
                                keeplive: true,
                                component: () => import("@/components/charges/ListCharge/index.vue")
                            },
                            {
                                path: "view_charge/:id",
                                name: "view_charge",
                                keeplive: false,
                                component: () => import("@/components/charges/ViewCharge/index.vue")
                            },
                        ]
                    },
                    // =======================================
                    //  PRODUCTIONS
                    // =======================================
                    {
                        path: '/production',
                        name: 'production',
                        redirect: { name: 'production_list' },
                        children: [
                            {
                                path: 'list',
                                name: 'production_list',
                                keeplive: true,
                                component: () => import('@/components/production/ListProduction/index.vue')
                            },
                            {
                                path: 'create',
                                redirect: { name: 'add_production' }
                            },
                            {
                                path: 'add',
                                name: 'add_production',
                                keeplive: false,
                                component: () => import('@/components/production/AddProduction/index.vue'),
                                beforeEnter: (to, from, next) => { useAuth().hasPermission('production.create') ? next() : next({ name: 'production_list' }); }
                            },
                            {
                                path: 'edit/:id',
                                name: 'edit_production',
                                keeplive: false,
                                component: () => import('@/components/production/EditProduction/index.vue'),
                                beforeEnter: (to, from, next) => { useAuth().hasPermission('production.edit') ? next() : next({ name: 'production_list' }); }
                            },
                            {
                                path: 'view/:id',
                                name: 'view_production',
                                keeplive: false,
                                component: () => import('@/components/production/ViewProduction/index.vue')
                            },
                            {
                                path: 'charge-management',
                                name: 'charge_production_management',
                                component: () => import('@/components/production/ChargeProductionManagement/index.vue'),
                                beforeEnter: (to, from, next) => {
                                    useAuth().hasPermission('production.charge_management') ? next() : next({ name: 'production_list' });
                                }
                            },
                            {
                                path: 'packaging-statistics',
                                name: 'production_packaging_statistics',
                                keeplive: true,
                                meta: { requiresAuth: true, keeplive: true },
                                component: () => import('@/components/production/ListProduction/index.vue'),
                                beforeEnter: (to, from, next) => {
                                    const auth = useAuth();
                                    if (!auth.hasPermission('production.view')) {
                                        return next({ name: 'index' });
                                    }
                                    if (to.query?.tab !== 'packaging_statistics') {
                                        return next({
                                            name: 'production_packaging_statistics',
                                            query: { ...to.query, tab: 'packaging_statistics' },
                                            replace: true,
                                        });
                                    }
                                    return next();
                                }
                            },
                        ]
                    },
                    {
                        path: '/productions',
                        redirect: '/production/list',
                    },
                    {
                        path: '/productions/list',
                        redirect: '/production/list',
                    },
                    {
                        path: '/productions/create',
                        redirect: '/production/add',
                    },
                    {
                        path: '/productions/add',
                        redirect: '/production/add',
                    },
                    // =======================================
                    //  SHIPPINGS
                    // =======================================
                    {
                        path: "/shippings",
                        keeplive: true,
                        name: "shippings",
                        redirect: { name: "list_shipping" },
                        children: [
                            {
                                path: "list",
                                redirect: { name: "list_shipping" }
                            },
                            {
                                path: "create",
                                redirect: { name: "add_shipping" }
                            },
                            {
                                path: "add_shipping",
                                keeplive: true,
                                name: "add_shipping",
                                component: () => import("@/components/shippings/AddShipping/index.vue"),
                                beforeEnter: (to, from, next) => { useAuth().hasPermission('shippings.create') ? next() : next({ name: 'list_shipping' }); }
                            },
                            {
                                path: "edit_shipping/:id",
                                name: "edit_shipping",
                                keeplive: false,
                                component: () => import("@/components/shippings/EditShipping/index.vue"),
                                beforeEnter: (to, from, next) => { useAuth().hasPermission('shippings.edit') ? next() : next({ name: 'list_shipping' }); }
                            },
                            {
                                path: "list_shipping",
                                name: "list_shipping",
                                keeplive: true,
                                component: () => import("@/components/shippings/ListShipping/index.vue")
                            },
                            {
                                path: "view_shipping/:id",
                                name: "view_shipping",
                                keeplive: false,
                                component: () => import("@/components/shippings/ViewShipping/index.vue")
                            },
                        ]
                    },
                    // =======================================
                    //  INVENTORY
                    // =======================================
                    {
                        path: '/inventory',
                        name: 'inventory',
                        redirect: '/inventory/list',
                        children: [
                            {
                                path: 'list',
                                name: 'list_inventory',
                                component: () => import('@/components/inventory/AddInventory/index.vue')
                            },
                            {
                                path: 'add',
                                name: 'add_inventory',
                                keeplive: true,
                                component: () => import('@/components/inventory/AddInventory/index.vue'),
                                beforeEnter: (to, from, next) => { useAuth().hasPermission('inventory.create') ? next() : next({ name: 'list_inventory' }); }
                            },
                            {
                                path: 'edit/:id',
                                name: 'edit_inventory',
                                component: () => import('@/components/inventory/AddInventory/index.vue'),
                                beforeEnter: (to, from, next) => { useAuth().hasPermission('inventory.edit') ? next() : next({ name: 'list_inventory' }); }
                            },
                        ]
                    },
                    // =======================================
                    //  WAREHOUSE TRANSFERS
                    // =======================================
                    {
                        path: '/warehouse-transfers',
                        name: 'warehouse_transfers',
                        redirect: { name: 'list_warehouse_transfer' },
                        children: [
                            {
                                path: 'list',
                                name: 'list_warehouse_transfer',
                                keeplive: true,
                                component: () => import('@/components/warehouse_transfers/AddWarehouseTransfer/index.vue')
                            },
                            {
                                path: 'edit/:id',
                                name: 'edit_warehouse_transfer',
                                component: () => import('@/components/warehouse_transfers/EditWarehouseTransfer/index.vue'),
                                beforeEnter: (to, from, next) => { useAuth().hasPermission('warehouse_transfers.edit') ? next() : next({ name: 'list_warehouse_transfer' }); }
                            },
                        ]
                    },
                    // =======================================
                    //  SUPPLIER INVOICE
                    // =======================================
                    {
                        path: "/supplier_invoice",
                        keeplive: true,
                        name: "supplier_invoice",
                        redirect: { name: "list_supplier_invoice" },
                        children: [
                            {
                                path: "view_supplier_invoice",
                                name: "view_supplier_invoice",
                                component: () => import("@/components/SupplierInvoice/ViewSupplierInvoice/index.vue")
                            },
                            {
                                path: "list_supplier_invoice",
                                name: "list_supplier_invoice",
                                component: () => import("@/components/SupplierInvoice/ListSupplierInvoice/index.vue")
                            },
                            {
                                path: "payment_orders",
                                name: "supplier_payment_orders",
                                component: () => import("@/components/SupplierInvoice/ListSupplierInvoice/index.vue"),
                                beforeEnter: (to, from, next) => {
                                    if (!useAuth().hasPermission('supplier_invoices.view')) {
                                        return next({ name: 'list_supplier_invoice' });
                                    }
                                    if (to.query.tab !== 'payment_orders') {
                                        return next({ name: 'supplier_payment_orders', query: { ...to.query, tab: 'payment_orders' }, replace: true });
                                    }
                                    return next();
                                }
                            },
                            {
                                path: "payment_orders/view",
                                name: "view_supplier_payment_order",
                                component: () => import("@/components/SupplierInvoice/PaymentOrder/ViewPaymentOrder.vue"),
                                beforeEnter: (to, from, next) => {
                                    useAuth().hasPermission('supplier_invoices.view') ? next() : next({ name: 'list_supplier_invoice' });
                                }
                            },
                            {
                                path: "supplier_settlement",
                                name: "supplier_settlement",
                                component: () => import("@/components/SupplierPayment/SupplierSettlement/index.vue"),
                                beforeEnter: (to, from, next) => {
                                    useAuth().hasPermission('supplier_invoices.settlement') ? next() : next({ name: 'list_supplier_invoice' });
                                }
                            },
                        ]
                    },
                    // =======================================
                    //  CLIENT INVOICE
                    // =======================================
                    {
                        path: "/client_invoice",
                        keeplive: true,
                        name: "client_invoice",
                        redirect: { name: "list_client_invoice" },
                        children: [
                            {
                                path: "view_client_invoice",
                                name: "view_client_invoice",
                                component: () => import("@/components/ClientInvoice/ViewClientInvoice/index.vue")
                            },
                            {
                                path: "list_client_invoice",
                                name: "list_client_invoice",
                                component: () => import("@/components/ClientInvoice/ListClientInvoice/index.vue")
                            },
                            {
                                path: "client_settlement",
                                name: "client_settlement",
                                component: () => import("@/components/ClientPayment/ClientSettlement/index.vue"),
                                beforeEnter: (to, from, next) => {
                                    useAuth().hasPermission('client_invoices.settlement') ? next() : next({ name: 'list_client_invoice' });
                                }
                            },
                        ]
                    },
                    // - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - 
                    //  ORDER TRANSFER
                    // - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - 
                    {
                        path: '/order-transfers',
                        name: 'order_transfers_page',
                        keeplive: true,
                        component: () => import('@/components/OrderTransfer/index.vue')
                    },
                    // - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - 
                    //  ACCOUNTING & FEC EXPORT (STAGE 8B)
                    // - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - 
                    {
                        path: '/accounting',
                        redirect: { name: 'accounting_fec' }
                    },
                    {
                        path: '/accounting/fec',
                        name: 'accounting_fec',
                        keeplive: true,
                        component: () => import('@/components/accounting/FecAccountingWorkspace/index.vue'),
                        beforeEnter: (to, from, next) => {
                            useAuth().hasPermission('accounting.fec.view') ? next() : next({ name: 'index' });
                        }
                    },
                    // - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - 
                    //  WAREHOUSES
                    // - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - 
                    {
                        path: "/warehouses",
                        name: "warehouses",
                        redirect: { name: "warehouses_company" }
                    },
                    {
                        path: "/warehouses/company",
                        name: "warehouses_company",
                        keeplive: true,
                        meta: { warehouseScope: "company" },
                        component: () => import("@/components/warehouses/index.vue"),
                        beforeEnter: (to, from, next) => {
                            useAuth().hasPermission("warehouses.view") ? next() : next({ name: "index" });
                        }
                    },
                    {
                        path: "/warehouses/clients",
                        name: "warehouses_client",
                        keeplive: true,
                        meta: { warehouseScope: "client" },
                        component: () => import("@/components/warehouses/index.vue"),
                        beforeEnter: (to, from, next) => {
                            useAuth().hasPermission("warehouses.view") ? next() : next({ name: "index" });
                        }
                    },
                    {
                        path: "/warehouses/packaging",
                        name: "warehouses_packaging",
                        keeplive: true,
                        meta: { warehouseScope: "packaging" },
                        component: () => import("@/components/warehouses/index.vue"),
                        beforeEnter: (to, from, next) => {
                            useAuth().hasPermission("warehouses.view") ? next() : next({ name: "index" });
                        }
                    },
                    {
                        path: "/warehouses/wap-analytics",
                        name: "warehouses_wap_analytics",
                        keeplive: true,
                        component: () => import("@/components/warehouses/wap/WarehouseWapAnalytics.vue"),
                        beforeEnter: (to, from, next) => {
                            useAuth().hasPermission("warehouses.view") ? next() : next({ name: "index" });
                        }
                    },
                    {
                        path: "/storage-invoices",
                        name: "storage_invoices",
                        keeplive: true,
                        component: () => import("@/components/StorageInvoice/index.vue"),
                        beforeEnter: (to, from, next) => {
                            useAuth().hasPermission('warehouses.storage_invoices') ? next() : next({ name: 'warehouses' });
                        }
                    },
                    // - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - 
                    //  SPARE PARTS STOREKEEPER
                    // - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - 
                    {
                        path: "/spare-parts",
                        name: "spare_parts_management",
                        keeplive: true,
                        component: () => import("@/components/spare_parts/SparePartsManagement/index.vue"),
                        beforeEnter: (to, from, next) => {
                            useAuth().hasPermission('spare_parts.view') ? next() : next({ name: 'index' });
                        }
                    },
                    {
                        path: "/spare-parts/movements",
                        redirect: { name: "spare_parts_management", query: { tab: "movements" } }
                    },
                    {
                        path: "/spare-parts/categories",
                        redirect: { name: "spare_parts_management", query: { tab: "categories" } }
                    },
                    {
                        path: "/magasin-pieces",
                        redirect: "/spare-parts"
                    },
                    {
                        path: "/spare_parts",
                        redirect: "/spare-parts"
                    },
                    // - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - 
                    //  QUALITY CONTROL
                    // - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - 
                    {
                        path: "/quality-control",
                        name: "quality_control",
                        keeplive: true,
                        meta: { requiresAuth: true, keeplive: true },
                        component: () => import("@/components/quality_control/ListQualityControl/index.vue"),
                        beforeEnter: (to, from, next) => {
                            useAuth().hasPermission('quality_control.view') ? next() : next({ name: 'index' });
                        }
                    },
                    {
                        path: "/quality-control/list",
                        redirect: (to) => ({ path: "/quality-control", query: to.query })
                    },
                    {
                        path: "/quality-controls",
                        redirect: (to) => ({ path: "/quality-control", query: to.query })
                    },
                    // - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - 
                    //  PARAMETERS
                    // - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - 
                    {
                        path: "/parameters",
                        name: "parameters",
                        redirect: { name: "company_settings" },
                        children: [
                            {
                                path: "warehouse-management",
                                name: "warehouse_management",
                                keeplive: true,
                                component: () => import("@/components/parameters/WarehouseManagement/index.vue")
                            },
                            {
                                path: "fish-management",
                                name: "fish_management",
                                keeplive: true,
                                component: () => import("@/components/parameters/FishManagement/index.vue")
                            },
                            {
                                path: "charge-management",
                                name: "charge_management",
                                keeplive: true,
                                component: () => import("@/components/parameters/ChargeManagement/index.vue")
                            },
                            {
                                path: "shipping-management",
                                name: "shipping_management",
                                keeplive: true,
                                component: () => import("@/components/parameters/ShippingManagement/index.vue")
                            },
                            {
                                path: "production-management",
                                name: "production_management",
                                keeplive: true,
                                component: () => import("@/components/parameters/ProductionManagement/index.vue")
                            },
                            {
                                path: "quality-management",
                                name: "quality_management",
                                keeplive: true,
                                meta: { requiresAuth: true, keeplive: true },
                                component: () => import("@/components/parameters/QualityManagement/index.vue"),
                                beforeEnter: (to, from, next) => {
                                    useAuth().hasPermission('settings.quality') ? next() : next({ name: 'index' });
                                }
                            },
                            {
                                path: "detail-inventory-category-management",
                                name: "detail_inventory_category_management",
                                keeplive: true,
                                component: () => import("@/components/parameters/DetailInventoryCategoryManagement/index.vue")
                            },
                            {
                                path: "warehouse-transfer-category-management",
                                name: "warehouse_transfer_category_management",
                                keeplive: true,
                                component: () => import("@/components/parameters/WarehouseTransferCategoryManagement/index.vue")
                            },
                            {
                                path: "guano-management",
                                name: "guano_management",
                                keeplive: true,
                                component: () => import("@/components/parameters/GuanoManagement/index.vue")
                            },
                            {
                                path: "package-management",
                                name: "package_management",
                                keeplive: true,
                                component: () => import("@/components/parameters/PackageManagement/index.vue")
                            },
                            {
                                path: "bank-name-management",
                                name: "bank_name_management",
                                keeplive: true,
                                component: () => import("@/components/parameters/BankNameManagement/index.vue")
                            },
                            {
                                path: "company-settings",
                                name: "company_settings",
                                keeplive: true,
                                component: () => import("@/components/parameters/CompanySettings/index.vue")
                            },
                            {
                                path: "fortnight-settings",
                                name: "fortnight_settings",
                                keeplive: true,
                                component: () => import("@/components/parameters/FortnightSettings/index.vue")
                            },
                            {
                                path: "chart-management",
                                name: "chart_management",
                                keeplive: true,
                                component: () => import("@/components/parameters/ChartManagement/index.vue")
                            },
                            {
                                path: "static-charge-management",
                                name: "static_charge_management",
                                keeplive: true,
                                component: () => import("@/components/parameters/StaticChargeManagement/index.vue")
                            },
                            {
                                path: "cost-configuration-management",
                                name: "cost_configuration_management",
                                keeplive: true,
                                component: () => import("@/components/parameters/CostConfigurationManagement/index.vue"),
                                beforeEnter: (to, from, next) => {
                                    useAuth().hasPermission('settings.cost_configuration') ? next() : next({ name: 'index' });
                                }
                            },
                            {
                                path: "client-management",
                                name: "client_management",
                                keeplive: true,
                                component: () => import("@/components/parameters/ClientManagement/index.vue")
                            },
                            {
                                path: "clients",
                                redirect: { name: "client_management" }
                            },
                            {
                                path: "supplier-management",
                                name: "supplier_management",
                                keeplive: true,
                                component: () => import("@/components/parameters/SupplierManagement/index.vue")
                            },
                            {
                                path: "suppliers",
                                redirect: { name: "supplier_management" }
                            },
                        ]
                    },
                    // =======================================
                    //  WORKFORCE
                    // =======================================
                    {
                        path: '/workforce',
                        name: 'workforce',
                        redirect: { name: 'workforce_management' },
                        children: [
                            {
                                path: 'management',
                                name: 'workforce_management',
                                keeplive: true,
                                component: () => import('@/components/workforce/WorkforceManagement/index.vue'),
                                beforeEnter: (to, from, next) => {
                                    useAuth().hasPermission('workforce.view') ? next() : next({ name: 'index' });
                                }
                            },
                            {
                                path: 'corporals',
                                name: 'corporal_management',
                                keeplive: true,
                                component: () => import('@/components/workforce/CorporalManagement/index.vue'),
                                beforeEnter: (to, from, next) => {
                                    useAuth().hasPermission('workforce.corporals') ? next() : next({ name: 'index' });
                                }
                            },
                            {
                                path: 'teams',
                                name: 'team_management',
                                keeplive: true,
                                component: () => import('@/components/workforce/TeamManagement/index.vue'),
                                beforeEnter: (to, from, next) => {
                                    useAuth().hasPermission('workforce.teams') ? next() : next({ name: 'index' });
                                }
                            },
                            {
                                path: 'sections',
                                name: 'section_management',
                                keeplive: true,
                                component: () => import('@/components/workforce/SectionManagement/index.vue'),
                                beforeEnter: (to, from, next) => {
                                    useAuth().hasPermission('workforce.sections') ? next() : next({ name: 'index' });
                                }
                            },
                            {
                                path: 'fortnight',
                                name: 'fortnight_management',
                                keeplive: true,
                                component: () => import('@/components/workforce/FortnightManagement/index.vue'),
                                beforeEnter: (to, from, next) => {
                                    useAuth().hasPermission('workforce.fortnight') ? next() : next({ name: 'index' });
                                }
                            },
                            {
                                path: 'statistics',
                                name: 'workforce_statistics',
                                keeplive: true,
                                component: () => import('@/components/workforce/WorkforceStatistics/index.vue'),
                                beforeEnter: (to, from, next) => {
                                    useAuth().hasPermission('workforce.statistics') ? next() : next({ name: 'index' });
                                }
                            },
                            {
                                path: 'absence-movement',
                                name: 'workforce_absence_movement',
                                keeplive: true,
                                component: () => import('@/components/workforce/WorkforceAbsenceManagement/index.vue'),
                                beforeEnter: (to, from, next) => {
                                    useAuth().hasPermission('workforce.absence') ? next() : next({ name: 'index' });
                                }
                            },
                        ]
                    },
                    {
                        path: '/workforce_absence_movement',
                        redirect: '/workforce/absence-movement',
                    },
                    // =======================================
                    //  COMMON NAVIGATION ALIAS REDIRECTS
                    // =======================================
                    {
                        path: '/fortnight',
                        redirect: '/workforce/fortnight',
                    },
                    {
                        path: '/fortnights',
                        redirect: '/workforce/fortnight',
                    },
                    {
                        path: '/workforce/fortnights',
                        redirect: '/workforce/fortnight',
                    },
                    {
                        path: '/workforces',
                        redirect: '/workforce/management',
                    },
                    {
                        path: '/dashboard',
                        redirect: '/main-dashboard',
                    },
                    {
                        path: '/dashboards',
                        redirect: '/main-dashboard',
                    },
                    {
                        path: '/clients',
                        redirect: '/parameters/client-management',
                    },
                    {
                        path: '/suppliers',
                        redirect: '/parameters/supplier-management',
                    },
                    {
                        path: '/warehouse_transfer',
                        redirect: '/warehouse-transfers/list',
                    },
                    {
                        path: '/warehouse_transfers',
                        redirect: '/warehouse-transfers/list',
                    },
                    {
                        path: '/charge_category',
                        redirect: '/parameters/charge-management',
                    },
                    {
                        path: '/shipping_category',
                        redirect: '/parameters/shipping-management',
                    },
                    {
                        path: '/production_category',
                        redirect: '/parameters/production-management',
                    },
                    {
                        path: '/production/add_production',
                        redirect: '/production/add',
                    },
                    {
                        path: '/list_supplier_invoice',
                        redirect: '/supplier_invoice/list_supplier_invoice',
                    },
                    {
                        path: '/list_client_invoice',
                        redirect: '/client_invoice/list_client_invoice',
                    },
                ]
            },
            {
                path: "auth",
                name: "auth",
                redirect: { name: 'login' },
                children: [
                    {
                        path: "login",
                        name: "login",
                        beforeEnter: function (to, from, next) {
                            if (useAuth().is_auth) next({ name: 'index' });
                            else next();
                        },
                        component: () => import("@/components/auth/login/Layout.vue")
                    },
                    {
                        path: "reset-password",
                        name: "reset_password",
                        component: () => import("@/components/auth/reset/ResetPassword.vue")
                    }
                ]
            }
        ]
    }
]

export default routes;

