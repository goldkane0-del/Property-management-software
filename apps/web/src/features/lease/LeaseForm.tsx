import { useQuery } from '@tanstack/react-query';
import { useState, type FormEvent, type ReactNode } from 'react';
import { Button } from '../../components/ui/Button';
import { TextField } from '../../components/ui/TextField';
import { api, ApiError, inCompany, unwrap, type Schemas } from '../../lib/api';
import { t } from '../../lib/i18n';
import { toDecimalString } from '../../lib/money';
import { useCompany } from '../company/session';

const TYPES = ['residential_fixed', 'residential_periodic', 'commercial', 'short_term'] as const;
const FREQUENCIES = ['weekly', 'monthly', 'quarterly', 'yearly'] as const;
const HOLDERS = ['manager', 'owner', 'scheme'] as const;
const LATE_FEES = ['none', 'flat', 'percent'] as const;
const select = 'mt-1 block w-full rounded border border-line bg-surface p-2 font-normal';

export type LeaseStart = {
  lease?: Schemas['LeaseDetail'];
  applicationId?: string;
  propertyId?: string;
  unitId?: string;
  tenantId?: string;
};

const plain = (value: string) => value.replaceAll(',', '').trim();
const money = (value?: { amount: number; currency: string } | null) =>
  value ? toDecimalString(value) : '';

function Choice({
  label,
  value,
  onChange,
  children,
}: {
  label: string;
  value: string;
  onChange: (value: string) => void;
  children: ReactNode;
}) {
  return (
    <label className="block font-medium">
      {label}
      <select className={select} value={value} onChange={(event) => onChange(event.target.value)}>
        {children}
      </select>
    </label>
  );
}

/** Drafts a new lease, or rewrites a draft. */
export function LeaseForm({
  start,
  done,
}: {
  start: LeaseStart;
  done: (id: string) => Promise<void>;
}) {
  const { company } = useCompany();
  const header = inCompany(company.id);
  const lease = start.lease;
  const primary = lease?.tenants.find((tenant) => tenant.is_primary)?.id ?? start.tenantId ?? '';
  const [values, setValues] = useState({
    property: lease?.property_id ?? start.propertyId ?? '',
    unit_id: lease?.unit_id ?? start.unitId ?? '',
    tenant: primary,
    type: lease?.type ?? 'residential_fixed',
    starts_on: lease?.starts_on ?? '',
    ends_on: lease?.ends_on ?? '',
    rent_amount: money(lease?.rent),
    frequency: lease?.frequency ?? 'monthly',
    deposit_amount: money(lease?.deposit),
    deposit_holder: lease?.deposit_holder ?? 'manager',
    late_fee_type: lease?.late_fee_type ?? 'none',
    late_fee: lease?.late_fee_bps ? String(lease.late_fee_bps / 100) : money(lease?.late_fee),
    grace_days: String(lease?.grace_days ?? 0),
  });
  const [others, setOthers] = useState<string[]>(
    lease?.tenants.filter((tenant) => !tenant.is_primary).map((tenant) => tenant.id) ?? [],
  );
  const [charges, setCharges] = useState(
    lease?.charges.map((c) => ({ name: c.name, amount: money(c.amount) })) ?? [],
  );
  const [failure, setFailure] = useState<string>();
  const [busy, setBusy] = useState(false);
  const set = (key: keyof typeof values) => (value: string) =>
    setValues((current) => ({ ...current, [key]: value }));

  const properties = useQuery({
    queryKey: [company.id, 'properties', 1, '', false],
    queryFn: () => unwrap(api.GET('/properties', { params: { header } })),
  });
  const detail = useQuery({
    queryKey: [company.id, 'property', values.property],
    queryFn: async () =>
      (
        await unwrap(
          api.GET('/properties/{id}', { params: { header, path: { id: values.property } } }),
        )
      ).data,
    enabled: values.property !== '',
  });
  const tenants = useQuery({
    queryKey: [company.id, 'tenants', 1, ''],
    queryFn: () => unwrap(api.GET('/tenants', { params: { header } })),
  });
  const unit = values.unit_id || (detail.data?.units[0]?.id ?? '');

  const submit = async (event: FormEvent) => {
    event.preventDefault();
    setBusy(true);
    setFailure(undefined);
    const body = {
      unit_id: unit,
      application_id: start.applicationId ?? null,
      type: values.type as (typeof TYPES)[number],
      starts_on: values.starts_on,
      ends_on: values.ends_on || null,
      rent_amount: plain(values.rent_amount),
      frequency: values.frequency as (typeof FREQUENCIES)[number],
      deposit_amount: plain(values.deposit_amount) || null,
      deposit_holder: values.deposit_holder as (typeof HOLDERS)[number],
      late_fee_type: values.late_fee_type as (typeof LATE_FEES)[number],
      late_fee: plain(values.late_fee) || null,
      grace_days: Number(values.grace_days) || 0,
      tenant_ids: [values.tenant, ...others.filter((id) => id !== values.tenant)],
      charges: charges.map((c) => ({ name: c.name.trim(), amount: plain(c.amount) })),
    };
    try {
      const saved = await unwrap(
        lease
          ? api.PATCH('/leases/{id}', { params: { header, path: { id: lease.id } }, body })
          : api.POST('/leases', { params: { header }, body }),
      );
      await done(saved.data.id);
    } catch (error) {
      setBusy(false);
      setFailure(
        error instanceof ApiError
          ? (Object.values(error.fields)[0]?.[0] ?? error.message)
          : t('error.unexpected'),
      );
    }
  };

  const currency = detail.data?.currency ?? '';
  const ready = unit && values.tenant && values.starts_on && values.rent_amount;
  const text = (key: keyof typeof values, label: string, type = 'text') => (
    <TextField
      label={label}
      type={type}
      value={values[key]}
      onChange={(event) => set(key)(event.target.value)}
    />
  );

  return (
    <form className="space-y-3" onSubmit={submit}>
      <Choice
        label={t('document.property')}
        value={values.property}
        onChange={(value) => setValues((c) => ({ ...c, property: value, unit_id: '' }))}
      >
        <option value="">{t('document.pickProperty')}</option>
        {properties.data?.data.map((p) => (
          <option key={p.id} value={p.id}>
            {p.name}
          </option>
        ))}
      </Choice>
      {detail.data && (
        <Choice label={t('unit.number')} value={unit} onChange={set('unit_id')}>
          {detail.data.units.map((u) => (
            <option key={u.id} value={u.id}>
              {u.number}
            </option>
          ))}
        </Choice>
      )}
      <Choice label={t('lease.primaryTenant')} value={values.tenant} onChange={set('tenant')}>
        <option value="">–</option>
        {tenants.data?.data.map((p) => (
          <option key={p.id} value={p.id}>
            {p.name}
          </option>
        ))}
      </Choice>
      {(tenants.data?.data.length ?? 0) > 1 && (
        <fieldset>
          <legend className="font-medium">{t('lease.coTenants')}</legend>
          {tenants.data?.data
            .filter((p) => p.id !== values.tenant)
            .map((p) => (
              <label key={p.id} className="flex items-center gap-2">
                <input
                  type="checkbox"
                  checked={others.includes(p.id)}
                  onChange={(event) =>
                    setOthers((ids) =>
                      event.target.checked ? [...ids, p.id] : ids.filter((id) => id !== p.id),
                    )
                  }
                />
                {p.name}
              </label>
            ))}
        </fieldset>
      )}
      <Choice label={t('lease.type')} value={values.type} onChange={set('type')}>
        {TYPES.map((value) => (
          <option key={value} value={value}>
            {t(`lease.type.${value}`)}
          </option>
        ))}
      </Choice>
      {text('starts_on', t('lease.start'), 'date')}
      {text('ends_on', t('lease.end'), 'date')}
      {text('rent_amount', `${t('lease.rent')} ${currency && `(${currency})`}`)}
      <Choice label={t('lease.frequency')} value={values.frequency} onChange={set('frequency')}>
        {FREQUENCIES.map((value) => (
          <option key={value} value={value}>
            {t(`lease.frequency.${value}`)}
          </option>
        ))}
      </Choice>
      {text('deposit_amount', t('lease.deposit'))}
      <Choice
        label={t('lease.depositHolder')}
        value={values.deposit_holder}
        onChange={set('deposit_holder')}
      >
        {HOLDERS.map((value) => (
          <option key={value} value={value}>
            {t(`lease.holder.${value}`)}
          </option>
        ))}
      </Choice>
      <Choice
        label={t('lease.lateFee')}
        value={values.late_fee_type}
        onChange={set('late_fee_type')}
      >
        {LATE_FEES.map((value) => (
          <option key={value} value={value}>
            {t(`lease.lateFee.${value}`)}
          </option>
        ))}
      </Choice>
      {values.late_fee_type !== 'none' && (
        <>
          {text('late_fee', t('lease.lateFeeValue'))}
          {text('grace_days', t('lease.graceDays'), 'number')}
        </>
      )}
      <fieldset className="space-y-2">
        <legend className="font-medium">{t('lease.charges')}</legend>
        {charges.map((charge, index) => (
          <div key={index} className="flex flex-wrap items-end gap-2">
            {(['name', 'amount'] as const).map((key) => (
              <TextField
                key={key}
                label={t(`lease.charge.${key}`)}
                value={charge[key]}
                onChange={(event) =>
                  setCharges((all) =>
                    all.map((c, i) => (i === index ? { ...c, [key]: event.target.value } : c)),
                  )
                }
              />
            ))}
            <Button
              type="button"
              variant="secondary"
              onClick={() => setCharges((all) => all.filter((_, i) => i !== index))}
            >
              {t('roles.delete')}
            </Button>
          </div>
        ))}
        <Button
          type="button"
          variant="secondary"
          onClick={() => setCharges((all) => [...all, { name: '', amount: '' }])}
        >
          {t('lease.addCharge')}
        </Button>
      </fieldset>
      {failure && (
        <p role="alert" className="text-danger">
          {failure}
        </p>
      )}
      <Button type="submit" disabled={!ready || busy}>
        {t('company.save')}
      </Button>
    </form>
  );
}
