<?php

/*
|--------------------------------------------------------------------------
| Permission matrix (business-rules.md 3.2, BR-PER-03)
|--------------------------------------------------------------------------
|
| Single versioned source of the catalog, of the role grants and of the parity test.
| Columns of every row: module, phase in which the permission takes effect, and one cell per role
| (owner, administrator, dispatcher, technician, customer). A cell is null (not granted), a scope
| ('all', 'own' or 'portal') or [scope, phase] when the grant only starts in a later phase.
| A role_permissions row is seeded only when the permission phase and the grant phase are not after
| config('serviceflow.rbac_phase').
|
*/

return [

    'roles' => ['owner', 'administrator', 'dispatcher', 'technician', 'customer'],

    'permissions' => [
        'company.settings' => ['company', 'F4', ['all', 'all', null, null, null]],
        'company.transfer_ownership' => ['company', 'F6', ['all', null, null, null, null]],
        'billing.manage' => ['billing', 'F6', ['all', null, null, null, null]],
        'webhooks.manage' => ['webhooks', 'F6', ['all', 'all', null, null, null]],
        'users.view' => ['users', 'F4', ['all', 'all', null, null, null]],
        'users.manage' => ['users', 'F4', ['all', 'all', null, null, null]],
        'audit.view' => ['audit', 'F5', ['all', 'all', null, null, null]],
        'customers.view' => ['customers', 'F4', ['all', 'all', 'all', null, null]],
        'customers.create' => ['customers', 'F4', ['all', 'all', 'all', null, null]],
        'customers.update' => ['customers', 'F4', ['all', 'all', 'all', null, null]],
        'customers.delete' => ['customers', 'F4', ['all', 'all', null, null, null]],
        'customers.assets' => ['customers', 'F4', ['all', 'all', 'all', null, null]],
        'customers.view_sensitive' => ['customers', 'F4', ['all', 'all', null, null, null]],
        'services.view' => ['services', 'F4', ['all', 'all', 'all', 'all', null]],
        'services.manage' => ['services', 'F4', ['all', 'all', null, null, null]],
        'technicians.view' => ['technicians', 'F4', ['all', 'all', 'all', 'own', null]],
        'technicians.manage' => ['technicians', 'F4', ['all', 'all', null, null, null]],
        'teams.manage' => ['teams', 'F5', ['all', 'all', null, null, null]],
        'work_orders.view' => ['work_orders', 'F4', ['all', 'all', 'all', 'own', null]],
        'work_orders.create' => ['work_orders', 'F4', ['all', 'all', 'all', null, null]],
        'work_orders.update' => ['work_orders', 'F4', ['all', 'all', 'all', null, null]],
        'work_orders.assign' => ['work_orders', 'F4', ['all', 'all', 'all', null, null]],
        'work_orders.update_status' => ['work_orders', 'F4', ['all', 'all', 'all', 'own', null]],
        'work_orders.cancel' => ['work_orders', 'F4', ['all', 'all', 'all', null, null]],
        'work_orders.close' => ['work_orders', 'F4', ['all', 'all', 'all', null, null]],
        'work_orders.reopen' => ['work_orders', 'F4', ['all', 'all', 'all', null, null]],
        'work_orders.comment' => ['work_orders', 'F4', ['all', 'all', 'all', 'own', null]],
        'work_orders.comment_public' => ['work_orders', 'F4', ['all', 'all', 'all', null, null]],
        'work_orders.attach' => ['work_orders', 'F4', ['all', 'all', 'all', 'own', null]],
        'work_orders.materials' => ['work_orders', 'F4', ['all', 'all', 'all', 'own', null]],
        'finance.view' => ['finance', 'F4', ['all', 'all', ['all', 'F5'], null, null]],
        'schedule.view' => ['schedule', 'F4', ['all', 'all', 'all', 'own', null]],
        'schedule.manage' => ['schedule', 'F4', ['all', 'all', 'all', null, null]],
        'schedule.manage_own' => ['schedule', 'F5', ['all', 'all', 'all', 'all', null]],
        'schedule.override' => ['schedule', 'F5', ['all', 'all', null, null, null]],
        'quotes.view' => ['quotes', 'F5', ['all', 'all', ['all', 'F5'], null, 'portal']],
        'quotes.manage' => ['quotes', 'F5', ['all', 'all', ['all', 'F5'], null, null]],
        'quotes.approve' => ['quotes', 'F5', [null, null, null, null, 'portal']],
        'quotes.record_decision' => ['quotes', 'F5', ['all', 'all', null, null, null]],
        'payments.manage' => ['payments', 'F5', ['all', 'all', null, null, null]],
        'dashboard.view' => ['dashboard', 'F4', ['all', 'all', 'all', 'own', null]],
        'reports.view' => ['reports', 'F5', ['all', 'all', 'all', null, null]],
        'reports.export' => ['reports', 'F5', ['all', 'all', null, null, null]],
        'notifications.view' => ['notifications', 'F5', ['all', 'all', null, null, null]],
        'portal.view' => ['portal', 'F5', [null, null, null, null, 'portal']],
        'portal.requests.create' => ['portal', 'F5', [null, null, null, null, 'portal']],
        'portal.comment' => ['portal', 'F5', [null, null, null, null, 'portal']],
        'portal.attach' => ['portal', 'F5', [null, null, null, null, 'portal']],
    ],

];
