<?php

// Not read from the environment: a deployment cannot switch this off.
return [
    // Roles with full access to money in the approved permission matrix.
    'mfa_roles' => ['company_owner', 'company_admin', 'accountant'],
];
