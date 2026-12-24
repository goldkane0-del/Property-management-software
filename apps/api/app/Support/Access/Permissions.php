<?php

namespace App\Support\Access;

/**
 * Permissions that exist so far, and the default roles of a new organisation.
 * Each stage adds the permissions its modules need. Property owner and tenant roles
 * arrive with their records, and Super Administrator is a platform role.
 */
final class Permissions
{
    public const ORGANISATION_UPDATE = 'organisation.update';

    public const BRANCHES_MANAGE = 'branches.manage';

    public const LEGAL_ENTITIES_VIEW = 'legal_entities.view';

    public const LEGAL_ENTITIES_MANAGE = 'legal_entities.manage';

    public const TEAM_VIEW = 'team.view';

    public const TEAM_MANAGE = 'team.manage';

    public const AUDIT_VIEW = 'audit.view';

    public const OWNER_ROLE = 'company_owner';

    private const ADMINISTRATION = [
        self::ORGANISATION_UPDATE, self::BRANCHES_MANAGE, self::LEGAL_ENTITIES_VIEW,
        self::LEGAL_ENTITIES_MANAGE, self::TEAM_VIEW, self::TEAM_MANAGE, self::AUDIT_VIEW,
    ];

    /** @var array<string, array{string, list<string>}> */
    public const ROLES = [
        self::OWNER_ROLE => ['Company Owner', self::ADMINISTRATION],
        'company_admin' => ['Company Administrator', self::ADMINISTRATION],
        'property_manager' => ['Property Manager', []],
        'portfolio_manager' => ['Portfolio Manager', []],
        'accountant' => ['Accountant', [self::LEGAL_ENTITIES_VIEW]],
        'leasing_agent' => ['Leasing Agent', []],
        'maintenance_staff' => ['Maintenance Staff', []],
    ];
}
