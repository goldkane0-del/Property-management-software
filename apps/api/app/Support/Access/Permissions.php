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

    public const ROLES_MANAGE = 'roles.manage';

    public const PROPERTIES_VIEW = 'properties.view';

    /** Edit properties, buildings and units that are in scope. */
    public const PROPERTIES_MANAGE = 'properties.manage';

    /** Add, archive and delete properties. */
    public const PROPERTIES_CREATE = 'properties.create';

    /** See every property, not only assigned ones. */
    public const PROPERTIES_ALL = 'properties.all';

    public const PORTFOLIOS_VIEW = 'portfolios.view';

    public const PORTFOLIOS_EDIT = 'portfolios.edit';

    /** Create portfolios and decide which properties are in them. */
    public const PORTFOLIOS_MANAGE = 'portfolios.manage';

    public const DOCUMENTS_VIEW = 'documents.view';

    public const DOCUMENTS_MANAGE = 'documents.manage';

    public const VALUATIONS_VIEW = 'valuations.view';

    public const OWNERS_VIEW = 'owners.view';

    /** Edit owners and record who holds each property. */
    public const OWNERS_MANAGE = 'owners.manage';

    public const TENANTS_VIEW = 'tenants.view';

    public const TENANTS_MANAGE = 'tenants.manage';

    public const APPLICATIONS_DECIDE = 'applications.decide';

    public const APPLICATIONS_VIEW = 'applications.view';

    public const LEASES_VIEW = 'leases.view';

    /** Prepare and edit draft leases, and ask for signatures. */
    public const LEASES_MANAGE = 'leases.manage';

    /** Activate, amend, renew and terminate. */
    public const LEASES_APPROVE = 'leases.approve';

    public const LEDGER_VIEW = 'ledger.view';

    /** Set up the books, post and reverse journals, close periods. */
    public const LEDGER_MANAGE = 'ledger.manage';

    public const MAINTENANCE_VIEW = 'maintenance.view';

    /** Raise, assign and approve work, and manage contractors. */
    public const MAINTENANCE_MANAGE = 'maintenance.manage';

    /** Report problems, and do work and inspections assigned to oneself. */
    public const MAINTENANCE_WORK = 'maintenance.work';

    public const INSPECTIONS_VIEW = 'inspections.view';

    public const INSPECTIONS_MANAGE = 'inspections.manage';

    public const INVOICES_VIEW = 'invoices.view';

    /** Bill leases, record payments, credit and refund. */
    public const INVOICES_MANAGE = 'invoices.manage';

    /** Holding the key permission is meaningless without the ones it lists. */
    public const IMPLIES = [
        self::TEAM_MANAGE => [self::TEAM_VIEW],
        self::ROLES_MANAGE => [self::TEAM_VIEW],
        self::LEGAL_ENTITIES_MANAGE => [self::LEGAL_ENTITIES_VIEW],
        self::PROPERTIES_MANAGE => [self::PROPERTIES_VIEW],
        self::DOCUMENTS_VIEW => [self::PROPERTIES_VIEW],
        self::VALUATIONS_VIEW => [self::PROPERTIES_VIEW],
        self::OWNERS_VIEW => [self::PROPERTIES_VIEW],
        self::OWNERS_MANAGE => [self::OWNERS_VIEW, self::PROPERTIES_VIEW, self::PROPERTIES_ALL],
        self::TENANTS_VIEW => [self::PROPERTIES_VIEW],
        self::TENANTS_MANAGE => [self::TENANTS_VIEW, self::PROPERTIES_VIEW],
        self::APPLICATIONS_VIEW => [self::TENANTS_VIEW, self::PROPERTIES_VIEW],
        self::LEASES_VIEW => [self::PROPERTIES_VIEW],
        self::INVOICES_VIEW => [self::LEASES_VIEW, self::PROPERTIES_VIEW],
        self::INVOICES_MANAGE => [self::INVOICES_VIEW, self::LEASES_VIEW, self::PROPERTIES_VIEW],
        // Books cover a whole legal entity, so they are only for those who see every property.
        self::LEDGER_VIEW => [self::LEGAL_ENTITIES_VIEW, self::PROPERTIES_VIEW, self::PROPERTIES_ALL],
        self::LEDGER_MANAGE => [self::LEDGER_VIEW, self::LEGAL_ENTITIES_VIEW, self::PROPERTIES_VIEW, self::PROPERTIES_ALL],
        self::MAINTENANCE_VIEW => [self::PROPERTIES_VIEW],
        self::MAINTENANCE_MANAGE => [self::MAINTENANCE_VIEW, self::MAINTENANCE_WORK, self::PROPERTIES_VIEW],
        self::MAINTENANCE_WORK => [self::MAINTENANCE_VIEW, self::PROPERTIES_VIEW],
        self::INSPECTIONS_VIEW => [self::PROPERTIES_VIEW],
        self::INSPECTIONS_MANAGE => [self::INSPECTIONS_VIEW, self::PROPERTIES_VIEW],
        self::LEASES_MANAGE => [self::LEASES_VIEW, self::TENANTS_VIEW, self::PROPERTIES_VIEW],
        self::LEASES_APPROVE => [self::LEASES_MANAGE, self::LEASES_VIEW, self::TENANTS_VIEW, self::PROPERTIES_VIEW],
        self::APPLICATIONS_DECIDE => [self::APPLICATIONS_VIEW, self::TENANTS_MANAGE, self::TENANTS_VIEW, self::PROPERTIES_VIEW],
        self::DOCUMENTS_MANAGE => [self::DOCUMENTS_VIEW, self::PROPERTIES_VIEW],
        self::PROPERTIES_CREATE => [self::PROPERTIES_VIEW, self::PROPERTIES_MANAGE, self::PROPERTIES_ALL, self::LEGAL_ENTITIES_VIEW],
        self::PROPERTIES_ALL => [self::PROPERTIES_VIEW],
        self::PORTFOLIOS_EDIT => [self::PORTFOLIOS_VIEW],
        self::PORTFOLIOS_MANAGE => [self::PORTFOLIOS_VIEW, self::PORTFOLIOS_EDIT],
    ];

    public const OWNER_ROLE = 'company_owner';

    private const COMPANY_ADMINISTRATOR = [
        self::ORGANISATION_UPDATE, self::BRANCHES_MANAGE, self::LEGAL_ENTITIES_VIEW,
        self::LEGAL_ENTITIES_MANAGE, self::TEAM_VIEW, self::TEAM_MANAGE, self::AUDIT_VIEW,
        self::ROLES_MANAGE, self::PROPERTIES_VIEW, self::PROPERTIES_MANAGE, self::PROPERTIES_CREATE,
        self::PROPERTIES_ALL, self::PORTFOLIOS_VIEW, self::PORTFOLIOS_EDIT, self::PORTFOLIOS_MANAGE,
        self::DOCUMENTS_VIEW, self::DOCUMENTS_MANAGE,
        self::VALUATIONS_VIEW,
        self::OWNERS_VIEW, self::OWNERS_MANAGE, self::TENANTS_VIEW, self::TENANTS_MANAGE, self::APPLICATIONS_DECIDE,
        self::APPLICATIONS_VIEW, self::LEASES_VIEW, self::LEASES_MANAGE, self::LEASES_APPROVE,
        self::LEDGER_VIEW, self::INVOICES_VIEW, self::INVOICES_MANAGE,
        self::MAINTENANCE_VIEW, self::MAINTENANCE_MANAGE, self::MAINTENANCE_WORK,
        self::INSPECTIONS_VIEW, self::INSPECTIONS_MANAGE,
    ];

    /** Everything. Writing to the books is for the owner and accountants. */
    private const ADMINISTRATION = [...self::COMPANY_ADMINISTRATOR, self::LEDGER_MANAGE];

    /** @var array<string, array{string, list<string>}> */
    public const ROLES = [
        self::OWNER_ROLE => ['Company Owner', self::ADMINISTRATION],
        'company_admin' => ['Company Administrator', self::COMPANY_ADMINISTRATOR],
        'property_manager' => ['Property Manager', [self::PROPERTIES_VIEW, self::PROPERTIES_MANAGE, self::PORTFOLIOS_VIEW,
            self::DOCUMENTS_VIEW, self::DOCUMENTS_MANAGE,
            self::VALUATIONS_VIEW, self::OWNERS_VIEW, self::TENANTS_VIEW, self::TENANTS_MANAGE,
            self::APPLICATIONS_DECIDE, self::APPLICATIONS_VIEW, self::LEASES_VIEW, self::LEASES_MANAGE,
            self::LEASES_APPROVE, self::INVOICES_VIEW, self::INVOICES_MANAGE, self::MAINTENANCE_VIEW,
            self::MAINTENANCE_MANAGE, self::MAINTENANCE_WORK, self::INSPECTIONS_VIEW, self::INSPECTIONS_MANAGE]],
        'portfolio_manager' => ['Portfolio Manager', [
            self::PROPERTIES_VIEW, self::PROPERTIES_MANAGE, self::PORTFOLIOS_VIEW, self::PORTFOLIOS_EDIT,
            self::DOCUMENTS_VIEW, self::VALUATIONS_VIEW,
            self::OWNERS_VIEW, self::TENANTS_VIEW, self::APPLICATIONS_VIEW, self::LEASES_VIEW,
            self::INVOICES_VIEW, self::MAINTENANCE_VIEW, self::INSPECTIONS_VIEW,
        ]],
        'accountant' => ['Accountant', [
            self::LEGAL_ENTITIES_VIEW, self::PROPERTIES_VIEW, self::PROPERTIES_ALL, self::PORTFOLIOS_VIEW,
            self::DOCUMENTS_VIEW, self::DOCUMENTS_MANAGE, self::VALUATIONS_VIEW,
            self::OWNERS_VIEW, self::OWNERS_MANAGE, self::TENANTS_VIEW, self::APPLICATIONS_VIEW, self::LEASES_VIEW,
            self::LEDGER_VIEW, self::LEDGER_MANAGE, self::INVOICES_VIEW, self::INVOICES_MANAGE,
            self::MAINTENANCE_VIEW,
        ]],
        'leasing_agent' => ['Leasing Agent', [self::PROPERTIES_VIEW, self::DOCUMENTS_VIEW, self::DOCUMENTS_MANAGE,
            self::TENANTS_VIEW, self::TENANTS_MANAGE, self::APPLICATIONS_VIEW, self::LEASES_VIEW, self::LEASES_MANAGE,
            self::INVOICES_VIEW, self::INSPECTIONS_VIEW]],
        'maintenance_staff' => ['Maintenance Staff', [self::PROPERTIES_VIEW, self::DOCUMENTS_VIEW, self::TENANTS_VIEW,
            self::MAINTENANCE_VIEW, self::MAINTENANCE_WORK, self::INSPECTIONS_VIEW]],
    ];

    /** @return list<string> Every permission that can be granted. The owner holds them all. */
    public static function all(): array
    {
        return self::ADMINISTRATION;
    }
}
