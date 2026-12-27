import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import { z } from 'zod';
import { ApiForm, type Field } from '../../components/ui/ApiForm';
import { Button } from '../../components/ui/Button';
import { Modal } from '../../components/ui/Modal';
import { ErrorState, LoadingState } from '../../components/ui/states';
import { useToast } from '../../components/ui/Toast';
import { api, ApiError, inCompany, unwrap } from '../../lib/api';
import { t } from '../../lib/i18n';
import { formatMoney } from '../../lib/money';
import { required } from '../auth/schemas';
import { can, useCompany } from '../company/session';
import { blank } from '../people/forms';

type Type = 'ownerships' | 'agreements' | 'head-leases';
type Record_ = { id: string; owner_name: string; starts_on: string; ends_on: string | null };
type Open = { kind: Type } | { kind: 'end'; type: Type; id: string };

const FEES = ['rent_collected', 'rent_invoiced', 'flat_monthly', 'per_unit_monthly'] as const;
const FREQUENCIES = ['monthly', 'quarterly', 'yearly'] as const;

export function Ownership({ propertyId, editable }: { propertyId: string; editable: boolean }) {
  const { company } = useCompany();
  const header = inCompany(company.id);
  const queryClient = useQueryClient();
  const toast = useToast();
  const [open, setOpen] = useState<Open>();
  const manage = editable && can(company, 'owners.manage');
  const data = useQuery({
    queryKey: [company.id, 'ownership', propertyId],
    queryFn: async () =>
      (
        await unwrap(
          api.GET('/properties/{propertyId}/ownership', {
            params: { header, path: { propertyId } },
          }),
        )
      ).data,
  });
  const reload = async () => {
    setOpen(undefined);
    await queryClient.invalidateQueries({ queryKey: [company.id] });
  };

  if (data.isPending) return <LoadingState />;
  if (data.isError) {
    return <ErrorState message={t('error.unexpected')} onRetry={() => void data.refetch()} />;
  }

  const money = (value: { amount: number; currency: string }) =>
    formatMoney(value, navigator.language);
  const section = <T extends Record_>(type: Type, rows: T[], describe: (row: T) => string) => (
    <div>
      <h3 className="font-medium">{t(`ownership.${type}`)}</h3>
      <ul className="divide-y divide-line">
        {rows.map((row) => (
          <li key={row.id} className="flex flex-wrap items-center justify-between gap-2 py-2">
            <span>
              {row.owner_name}: {describe(row)}
              <span className="block text-sm text-muted">
                {row.starts_on} – {row.ends_on ?? t('ownership.ongoing')}
              </span>
            </span>
            {manage && (
              <span className="flex gap-2">
                <Button
                  variant="secondary"
                  onClick={() => setOpen({ kind: 'end', type, id: row.id })}
                >
                  {t('ownership.end')}
                </Button>
                <Button
                  variant="secondary"
                  onClick={() =>
                    void unwrap(
                      api.DELETE('/properties/{propertyId}/{type}/{id}', {
                        params: { header, path: { propertyId, type, id: row.id } },
                      }),
                    )
                      .then(reload)
                      .catch((error: unknown) =>
                        toast(error instanceof ApiError ? error.message : t('error.unexpected')),
                      )
                  }
                >
                  {t('roles.delete')}
                </Button>
              </span>
            )}
          </li>
        ))}
      </ul>
      {manage && (
        <Button variant="secondary" onClick={() => setOpen({ kind: type })}>
          {t(`ownership.add.${type}`)}
        </Button>
      )}
    </div>
  );

  return (
    <div className="space-y-4">
      <p data-testid="structure">{t(`ownership.structure.${data.data.structure}`)}</p>
      {section('ownerships', data.data.ownerships, (row) => `${row.share_bps / 100}%`)}
      {section('agreements', data.data.agreements, (row) =>
        [
          t(`ownership.fee.${row.fee_basis as (typeof FEES)[number]}`),
          row.fee_rate_bps === null ? row.fee && money(row.fee) : `${row.fee_rate_bps / 100}%`,
          `${t('ownership.reserve')} ${money(row.reserve)}`,
          `${t('ownership.approvalLimit')} ${money(row.approval_limit)}`,
        ]
          .filter(Boolean)
          .join(' · '),
      )}
      {section(
        'head-leases',
        data.data.head_leases,
        (row) =>
          `${money(row.rent)} ${t(`ownership.frequency.${row.frequency as (typeof FREQUENCIES)[number]}`)}`,
      )}
      <Modal
        open={open !== undefined}
        title={t(
          open?.kind === 'end' ? 'ownership.end' : `ownership.add.${open?.kind ?? 'ownerships'}`,
        )}
        onClose={() => setOpen(undefined)}
      >
        {open?.kind === 'end' && (
          <ApiForm
            key={open.id}
            fields={[{ name: 'ends_on', label: t('ownership.lastDay'), type: 'date' }]}
            schema={z.object({ ends_on: required })}
            submitLabel={t('company.save')}
            onSubmit={async (values) => {
              await unwrap(
                api.POST('/properties/{propertyId}/{type}/{id}/end', {
                  params: { header, path: { propertyId, type: open.type, id: open.id } },
                  body: { ends_on: values.ends_on ?? '' },
                }),
              );
              await reload();
            }}
          />
        )}
        {open && open.kind !== 'end' && (
          <AddForm key={open.kind} type={open.kind} propertyId={propertyId} done={reload} />
        )}
      </Modal>
    </div>
  );
}

function AddForm({
  type,
  propertyId,
  done,
}: {
  type: Type;
  propertyId: string;
  done: () => Promise<void>;
}) {
  const { company } = useCompany();
  const header = inCompany(company.id);
  const owners = useQuery({
    queryKey: [company.id, 'owners', 1, ''],
    queryFn: () => unwrap(api.GET('/owners', { params: { header } })),
  });

  if (owners.isPending) return <LoadingState />;
  if (owners.isError) {
    return <ErrorState message={t('error.unexpected')} onRetry={() => void owners.refetch()} />;
  }
  if (owners.data.total === 0) return <p>{t('ownership.noOwners')}</p>;

  const extra: Record<Type, Field[]> = {
    ownerships: [{ name: 'share', label: t('ownership.share') }],
    agreements: [
      {
        name: 'fee_basis',
        label: t('ownership.feeBasis'),
        options: FEES.map((f) => ({ value: f, label: t(`ownership.fee.${f}`) })),
      },
      { name: 'fee_rate', label: t('ownership.feeRate') },
      { name: 'fee_amount', label: t('ownership.feeAmount') },
      { name: 'reserve_amount', label: t('ownership.reserve') },
      { name: 'approval_limit', label: t('ownership.approvalLimit') },
    ],
    'head-leases': [
      { name: 'rent_amount', label: t('ownership.rent') },
      {
        name: 'frequency',
        label: t('ownership.frequency'),
        options: FREQUENCIES.map((f) => ({ value: f, label: t(`ownership.frequency.${f}`) })),
      },
    ],
  };
  const fields: Field[] = [
    {
      name: 'owner_id',
      label: t(type === 'head-leases' ? 'ownership.landlord' : 'ownership.owner'),
      options: owners.data.data.map((o) => ({ value: o.id, label: o.name })),
    },
    { name: 'starts_on', label: t('ownership.from'), type: 'date' },
    { name: 'ends_on', label: t('ownership.to'), type: 'date' },
    ...extra[type],
  ];
  const shape = Object.fromEntries(fields.map((f) => [f.name, z.string()]));
  const initial = {
    ...Object.fromEntries(fields.map((f) => [f.name, f.options?.[0]?.value ?? ''])),
  };
  const path = { params: { header, path: { propertyId } } };

  return (
    <ApiForm
      fields={fields}
      initial={initial}
      schema={
        z.object({ ...shape, starts_on: required }) as z.ZodType<
          Record<string, string>,
          Record<string, string>
        >
      }
      submitLabel={t('company.save')}
      onSubmit={async (values) => {
        const base = {
          owner_id: values.owner_id ?? '',
          starts_on: values.starts_on ?? '',
          ends_on: blank(values.ends_on),
        };
        const amount = (value?: string) => blank(value?.replaceAll(',', ''));
        if (type === 'ownerships') {
          await unwrap(
            api.POST('/properties/{propertyId}/ownerships', {
              ...path,
              body: { ...base, share: values.share?.trim() ?? '' },
            }),
          );
        } else if (type === 'agreements') {
          await unwrap(
            api.POST('/properties/{propertyId}/agreements', {
              ...path,
              body: {
                ...base,
                fee_basis: values.fee_basis as (typeof FEES)[number],
                fee_rate: blank(values.fee_rate),
                fee_amount: amount(values.fee_amount),
                reserve_amount: amount(values.reserve_amount),
                approval_limit: amount(values.approval_limit),
              },
            }),
          );
        } else {
          await unwrap(
            api.POST('/properties/{propertyId}/head-leases', {
              ...path,
              body: {
                ...base,
                rent_amount: amount(values.rent_amount) ?? '',
                frequency: values.frequency as (typeof FREQUENCIES)[number],
              },
            }),
          );
        }
        await done();
      }}
    />
  );
}
