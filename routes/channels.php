<?php

use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('App.Models.User.{id}', function ($user, $id) {
    return (bool) ($user->is_active ?? true) && (int) $user->id === (int) $id;
});

Broadcast::channel('online-users', function ($user) {
    return ['id' => $user->id, 'name' => $user->name];
});

Broadcast::channel('model-changes', fn ($user) => (bool) ($user->is_active ?? true));

Broadcast::channel('charges', function ($user) {
    return (bool) ($user->is_active ?? true) && $user->hasPermission('charges.view');
});

Broadcast::channel('productions', function ($user) {
    return (bool) ($user->is_active ?? true) && $user->hasPermission('production.view');
});

Broadcast::channel('quality-control', fn ($user) => (bool) ($user->is_active ?? true) && ($user->hasPermission('quality_control.view') || $user->hasPermission('production.view')));

Broadcast::channel('shippings', function ($user) {
    return (bool) ($user->is_active ?? true) && $user->hasPermission('shippings.view');
});

Broadcast::channel('warehouses', function ($user) {
    return (bool) ($user->is_active ?? true) && $user->hasPermission('warehouses.view');
});

Broadcast::channel('spare-parts', fn ($user) => (bool) ($user->is_active ?? true) && $user->hasPermission('spare_parts.view'));

Broadcast::channel('workforce', fn ($user) => (bool) ($user->is_active ?? true) && $user->hasPermission('workforce.view'));

Broadcast::channel('accounting', function ($user) {
    if (!($user->is_active ?? true)) {
        return false;
    }
    return $user->isSuperAdmin()
        || $user->hasPermission('accounting.chef')
        || $user->hasPermission('supplier_invoices.view')
        || $user->hasPermission('client_invoices.view')
        || app(\App\Services\RapportANouveauService::class)->isChefAccountingUser($user);
});

Broadcast::channel('accounting-fec', function ($user) {
    return app(\App\Services\Accounting\AccountingFecPermissionGuard::class)
        ->hasExplicitPermission($user, \App\Services\Accounting\AccountingFecPermissionGuard::PERM_VIEW);
});

Broadcast::channel('ai-business-knowledge', fn ($user) => app(\App\Services\Ai\BusinessKnowledge\BusinessKnowledgePermissionGuard::class)->hasExplicitPermission($user, 'ai.business_knowledge.view'));

Broadcast::channel('supplier-invoices', function ($user) {
    return (bool) ($user->is_active ?? true) && (
        $user->hasPermission('supplier_invoices.view')
        || $user->hasPermission('supplier_invoices.settlement')
        || $user->hasPermission('accounting.chef')
        || app(\App\Services\RapportANouveauService::class)->isChefAccountingUser($user)
    );
});

Broadcast::channel('client-invoices', function ($user) {
    return (bool) ($user->is_active ?? true) && (
        $user->hasPermission('client_invoices.view')
        || $user->hasPermission('client_invoices.settlement')
        || $user->hasPermission('accounting.chef')
        || app(\App\Services\RapportANouveauService::class)->isChefAccountingUser($user)
    );
});
