import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import { Link, useNavigate, useParams } from 'react-router';
import { z } from 'zod';
import { ApiForm, type Field } from '../../components/ui/ApiForm';
import { Button } from '../../components/ui/Button';
import { Modal } from '../../components/ui/Modal';
import { ErrorState, LoadingState } from '../../components/ui/states';
import { useToast } from '../../components/ui/Toast';
import { api, ApiError, inCompany, unwrap, type Schemas } from '../../lib/api';
import { t } from '../../lib/i18n';
import { formatMoney } from '../../lib/money';
import { required } from '../auth/schemas';
import { LeaseBilling } from '../billing/LeaseBilling';
import { can, useCompany } from '../company/session';
import { Documents } from '../document/Documents';
import { blank } from '../people/forms';
import { LeaseForm } from './LeaseForm';

type Open = 'edit' | 'amend' | 'terminate' | 'renew';

export function LeasePage() {
  const { id = '' } = useParams();
  const { company } = useCompany();
  const header = inCompany(company.id);
  const queryClient = useQueryClient();
  const navigate = useNavigate();
  const toast = useToast();
  const [open, setOpen] = useState<Open>();
  const params = { header, path: { id } };
  const detail = useQuery({
    queryKey: [company.id, 'lease', id],
    queryFn: async () => (await unwrap(api.GET('/leases/{id}', { params }))).data,
  });
  const reload = async () => {
    setOpen(undefined);
    await queryClient.invalidateQueries({ queryKey: [company.id] });
  };
  const change = async (action: () => Promise<unknown>) => {
    try {
      await action();
      await reload();
    } catch (error) {
      toast(
        error instanceof ApiError
          ? (Object.values(error.fields)[0]?.[0] ?? error.message)
          : t('error.unexpected'),
      );
    }
  };

  if (detail.isPending) return <LoadingState />;
  if (detail.isError) {
    return <ErrorState message={t('lease.unavailable')} onRetry={() => void detail.refetch()} />;
  }
  const lease = detail.data;
  const money = (value: { amount: number; currency: string }) =>
    formatMoney(value, navigator.language);
  const draft = lease.state === 'draft';
  const running = !draft && lease.terminated_on === null;
  const manage = can(company, 'leases.manage');
  const approve = can(company, 'leases.approve');
  const terms: [string, string][] = [
    [t('lease.tenants'), lease.tenants.map((tenant) => tenant.name).join(', ')],
    [t('lease.type'), t(`lease.type.${lease.type}`)],
    [t('lease.term'), `${lease.starts_on} – ${lease.ends_on ?? t('ownership.ongoing')}`],
    [t('lease.rent'), `${money(lease.rent)} ${t(`lease.frequency.${lease.frequency}`)}`],
    ...lease.charges.map((c): [string, string] => [c.name, money(c.amount)]),
    [t('lease.deposit'), `${money(lease.deposit)} · ${t(`lease.holder.${lease.deposit_holder}`)}`],
    [
      t('lease.lateFee'),
      lease.late_fee_type === 'none'
        ? t('lease.lateFee.none')
        : `${lease.late_fee ? money(lease.late_fee) : `${(lease.late_fee_bps ?? 0) / 100}%`} · ${t('lease.graceDays')}: ${lease.grace_days}`,
    ],
  ];
  if (lease.terminated_on) {
    terms.push([t('lease.terminatedOn'), `${lease.terminated_on} · ${lease.termination_reason}`]);
  }

  return (
    <section className="max-w-3xl space-y-6">
      <div>
        <h1 className="text-2xl font-semibold">
          <Link className="underline" to={`/properties/${lease.property_id}`}>
            {lease.property_name}
          </Link>
          , {t('unit.number')} {lease.unit_number}
        </h1>
        <p data-testid="lease-state">{t(`lease.state.${lease.state}`)}</p>
        {lease.previous_lease_id && (
          <Link className="text-brand underline" to={`/leases/${lease.previous_lease_id}`}>
            {t('lease.previous')}
          </Link>
        )}
      </div>
      <dl className="divide-y divide-line">
        {terms.map(([label, value]) => (
          <div key={label} className="flex justify-between gap-3 py-2">
            <dt className="text-muted">{label}</dt>
            <dd className="text-right">{value}</dd>
          </div>
        ))}
      </dl>
      <div className="flex flex-wrap gap-2">
        {draft && approve && (
          <Button
            onClick={() => void change(() => unwrap(api.POST('/leases/{id}/activate', { params })))}
          >
            {t('lease.activate')}
          </Button>
        )}
        {draft && manage && (
          <>
            <Button variant="secondary" onClick={() => setOpen('edit')}>
              {t('company.edit')}
            </Button>
            <Button
              variant="secondary"
              onClick={() =>
                void change(async () => {
                  await unwrap(api.DELETE('/leases/{id}', { params }));
                  await navigate('/leases');
                })
              }
            >
              {t('roles.delete')}
            </Button>
          </>
        )}
        {running && approve && (
          <>
            {lease.state !== 'ended' && (
              <>
                <Button variant="secondary" onClick={() => setOpen('amend')}>
                  {t('lease.amend')}
                </Button>
                <Button variant="secondary" onClick={() => setOpen('terminate')}>
                  {t('lease.terminate')}
                </Button>
              </>
            )}
            {lease.ends_on && (
              <Button variant="secondary" onClick={() => setOpen('renew')}>
                {t('lease.renew')}
              </Button>
            )}
          </>
        )}
      </div>

      <div className="space-y-2">
        <h2 className="text-lg font-semibold">{t('lease.signature')}</h2>
        {lease.signature && (
          <p className="rounded border border-line bg-surface p-2 text-sm">
            {lease.signature.is_test && <strong>{t('application.testDriver')} </strong>}
            {lease.signature.summary}
          </p>
        )}
        {manage && (
          <Button
            variant="secondary"
            onClick={() =>
              void change(() => unwrap(api.POST('/leases/{id}/signature-requests', { params })))
            }
          >
            {t('lease.requestSignature')}
          </Button>
        )}
      </div>

      {lease.amendments.length > 0 && (
        <div>
          <h2 className="mb-2 text-lg font-semibold">{t('lease.amendments')}</h2>
          <ul className="divide-y divide-line">
            {lease.amendments.map((a, index) => (
              <li key={index} className="py-2">
                {[
                  a.effective_on,
                  a.rent && money(a.rent),
                  a.ends_on && `${t('lease.end')}: ${a.ends_on}`,
                  a.note,
                ]
                  .filter(Boolean)
                  .join(' · ')}
              </li>
            ))}
          </ul>
        </div>
      )}

      <ScheduleList id={id} />

      {!draft && can(company, 'invoices.view') && <LeaseBilling leaseId={id} />}

      {can(company, 'documents.view') && (
        <div>
          <h2 className="mb-2 text-lg font-semibold">{t('nav.documents')}</h2>
          <Documents leaseId={id} />
        </div>
      )}

      <Modal
        open={open !== undefined}
        title={t(open === 'edit' ? 'company.edit' : `lease.${open ?? 'amend'}`)}
        onClose={() => setOpen(undefined)}
      >
        {open === 'edit' && <LeaseForm start={{ lease }} done={reload} />}
        {open && open !== 'edit' && <Step key={open} step={open} lease={lease} done={reload} />}
      </Modal>
    </section>
  );
}

function Step({
  step,
  lease,
  done,
}: {
  step: Exclude<Open, 'edit'>;
  lease: Schemas['LeaseDetail'];
  done: () => Promise<void>;
}) {
  const { company } = useCompany();
  const params = { header: inCompany(company.id), path: { id: lease.id } };
  const navigate = useNavigate();
  const amount = (value?: string) => blank(value?.replaceAll(',', ''));
  const rent = `${t('lease.rent')} (${lease.rent.currency})`;
  const forms: Record<typeof step, { fields: Field[]; needs: string[] }> = {
    amend: {
      fields: [
        { name: 'effective_on', label: t('lease.effective'), type: 'date' },
        { name: 'rent_amount', label: rent },
        { name: 'ends_on', label: t('lease.newEnd'), type: 'date' },
        { name: 'note', label: t('lease.reason') },
      ],
      needs: ['effective_on', 'note'],
    },
    terminate: {
      fields: [
        { name: 'terminated_on', label: t('ownership.lastDay'), type: 'date' },
        { name: 'reason', label: t('lease.reason') },
      ],
      needs: ['terminated_on', 'reason'],
    },
    renew: {
      fields: [
        { name: 'rent_amount', label: rent },
        { name: 'ends_on', label: t('lease.end'), type: 'date' },
      ],
      needs: ['rent_amount'],
    },
  };
  const { fields, needs } = forms[step];
  const schema = z.object(
    Object.fromEntries(fields.map((f) => [f.name, needs.includes(f.name) ? required : z.string()])),
  ) as unknown as z.ZodType<Record<string, string>, Record<string, string>>;

  return (
    <ApiForm
      fields={fields}
      schema={schema}
      submitLabel={t('company.save')}
      onSubmit={async (values) => {
        if (step === 'amend') {
          await unwrap(
            api.POST('/leases/{id}/amend', {
              params,
              body: {
                effective_on: values.effective_on ?? '',
                rent_amount: amount(values.rent_amount),
                ends_on: blank(values.ends_on),
                note: values.note ?? '',
              },
            }),
          );
        } else if (step === 'terminate') {
          await unwrap(
            api.POST('/leases/{id}/terminate', {
              params,
              body: { terminated_on: values.terminated_on ?? '', reason: values.reason ?? '' },
            }),
          );
        } else {
          const next = await unwrap(
            api.POST('/leases/{id}/renew', {
              params,
              body: {
                rent_amount: amount(values.rent_amount) ?? '',
                ends_on: blank(values.ends_on),
              },
            }),
          );
          await done();
          await navigate(`/leases/${next.data.id}`);
          return;
        }
        await done();
      }}
    />
  );
}

function ScheduleList({ id }: { id: string }) {
  const { company } = useCompany();
  const schedule = useQuery({
    queryKey: [company.id, 'lease-schedule', id],
    queryFn: async () =>
      (
        await unwrap(
          api.GET('/leases/{id}/schedule', {
            params: { header: inCompany(company.id), path: { id } },
          }),
        )
      ).data,
  });

  return (
    <div>
      <h2 className="mb-1 text-lg font-semibold">{t('lease.schedule')}</h2>
      <p className="mb-2 text-sm text-muted">{t('lease.scheduleNote')}</p>
      {schedule.isPending && <LoadingState />}
      {schedule.isError && (
        <ErrorState message={t('error.unexpected')} onRetry={() => void schedule.refetch()} />
      )}
      <ul className="max-h-80 divide-y divide-line overflow-y-auto">
        {schedule.data?.map((row) => (
          <li key={row.due_on} className="flex justify-between gap-3 py-2">
            <span>
              {row.due_on}
              {row.part_period && ` (${t('lease.partPeriod')})`}
            </span>
            <span>{formatMoney(row.total, navigator.language)}</span>
          </li>
        ))}
      </ul>
    </div>
  );
}
