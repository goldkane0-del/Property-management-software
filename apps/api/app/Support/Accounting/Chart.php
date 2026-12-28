<?php

namespace App\Support\Accounting;

/** The generic starting chart and the built-in posting rules. Both can be changed per company. */
final class Chart
{
    /** Role => [code, name, type]. Posting rules name roles, never account codes. */
    public const ROLES = [
        'trust_bank' => ['1000', 'Trust bank', 'asset'],
        'operating_bank' => ['1010', 'Operating bank', 'asset'],
        'gateway_clearing' => ['1050', 'Payment gateway clearing', 'asset'],
        'tenant_receivable' => ['1200', 'Tenant receivables', 'asset'],
        'deposit_uncollected' => ['2100', 'Deposits not yet collected', 'liability'],
        'owner_rent_uncollected' => ['2110', 'Owner rent not yet collected', 'liability'],
        'owner_funds' => ['2200', 'Owner funds available', 'liability'],
        'deposits_held' => ['2210', 'Tenant deposits held', 'liability'],
        'tenant_credit' => ['2220', 'Tenant credit balances', 'liability'],
        'accounts_payable' => ['2300', 'Accounts payable', 'liability'],
        'tax_payable' => ['2400', 'Tax payable', 'liability'],
        'fx_clearing' => ['2900', 'Currency exchange clearing', 'liability'],
        'retained_earnings' => ['3000', 'Retained earnings', 'equity'],
        'rental_income' => ['4000', 'Rental income', 'income'],
        'fee_income' => ['4100', 'Management fee income', 'income'],
        'fx_gain' => ['4900', 'Currency exchange gains', 'income'],
        'rent_expense' => ['5000', 'Rent paid to landlords', 'expense'],
        'gateway_fee_expense' => ['5100', 'Payment gateway fees', 'expense'],
        'fx_loss' => ['5900', 'Currency exchange losses', 'expense'],
    ];

    /**
     * Event => [debit role, credit role]. "managed" is property held for an owner; "owned" is
     * the company's own. An event made of two entries appears as two rules.
     */
    public const RULES = [
        'managed.rent_invoiced' => ['tenant_receivable', 'owner_rent_uncollected'],
        'managed.rent_paid' => ['gateway_clearing', 'tenant_receivable'],
        'managed.rent_released' => ['owner_rent_uncollected', 'owner_funds'],
        'managed.deposit_invoiced' => ['tenant_receivable', 'deposit_uncollected'],
        'managed.deposit_paid' => ['gateway_clearing', 'tenant_receivable'],
        'managed.deposit_held' => ['deposit_uncollected', 'deposits_held'],
        'managed.overpayment' => ['gateway_clearing', 'tenant_credit'],
        'managed.gateway_settlement' => ['trust_bank', 'gateway_clearing'],
        'managed.management_fee' => ['owner_funds', 'fee_income'],
        'managed.fee_transfer' => ['operating_bank', 'trust_bank'],
        'managed.repair_billed' => ['owner_funds', 'accounts_payable'],
        'managed.vendor_paid' => ['accounts_payable', 'trust_bank'],
        'managed.owner_distribution' => ['owner_funds', 'trust_bank'],
        'managed.gateway_fee_to_owner' => ['owner_funds', 'gateway_clearing'],
        'company.gateway_fee' => ['gateway_fee_expense', 'gateway_clearing'],
        'owned.rent_invoiced' => ['tenant_receivable', 'rental_income'],
        'owned.rent_paid' => ['gateway_clearing', 'tenant_receivable'],
        // Money recorded by staff goes straight to the bank, first as the tenant's credit.
        'managed.payment_received' => ['trust_bank', 'tenant_credit'],
        'managed.credit_applied' => ['tenant_credit', 'tenant_receivable'],
        'managed.refund' => ['tenant_credit', 'trust_bank'],
        'managed.deposit_returned' => ['deposits_held', 'trust_bank'],
        'owned.payment_received' => ['operating_bank', 'tenant_credit'],
        'owned.credit_applied' => ['tenant_credit', 'tenant_receivable'],
        'owned.refund' => ['tenant_credit', 'operating_bank'],
        'owned.deposit_invoiced' => ['tenant_receivable', 'deposit_uncollected'],
        'owned.deposit_held' => ['deposit_uncollected', 'deposits_held'],
        'owned.deposit_returned' => ['deposits_held', 'operating_bank'],
        // Money taken online waits with the provider until it is paid out to the bank.
        'managed.gateway_received' => ['gateway_clearing', 'tenant_credit'],
        'owned.gateway_received' => ['gateway_clearing', 'tenant_credit'],
        'owned.vendor_paid' => ['accounts_payable', 'operating_bank'],
        'owned.gateway_settlement' => ['operating_bank', 'gateway_clearing'],
        'head_lease.rent_due' => ['rent_expense', 'accounts_payable'],
    ];
}
