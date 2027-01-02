<?php

return [
    'app_role' => 'pms_app',

    // Tables that deliberately have no organisation. Adding one is a reviewed decision.
    'global_tables' => ['migrations', 'failed_jobs', 'users', 'password_reset_tokens', 'gateway_routes'],

    // Read-only exceptions that apply before an organisation has been chosen.
    'read_policies' => ['memberships' => 'own_rows', 'organisations' => 'member_read', 'portal_accounts' => 'own_rows'],

];
