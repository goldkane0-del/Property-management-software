import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useRef } from 'react';
import { z } from 'zod';
import { ApiForm } from '../../components/ui/ApiForm';
import { Modal } from '../../components/ui/Modal';
import { ErrorState, LoadingState } from '../../components/ui/states';
import { api, inCompany, unwrap } from '../../lib/api';
import { t } from '../../lib/i18n';
import { useCompany } from '../company/session';

export const today = () => new Date().toISOString().slice(0, 10);

const required = z.string().min(1, t('billing.required'));

export function useRefresh() {
  const { company } = useCompany();
  const client = useQueryClient();
  return () => client.invalidateQueries({ queryKey: [company.id] });
}

/** Leases that can be billed or paid, named by where they are. */
function useLeaseOptions() {
  const { company } = useCompany();
  const header = inCompany(company.id);
  return useQuery({
    queryKey: [company.id, 'lease-options'],
    queryFn: async () => {
      const pages = await Promise.all(
        (['current', 'past'] as const).map((state) =>
          unwrap(api.GET('/leases', { params: { header, query: { state } } })),
        ),
      );
      return pages
        .flatMap((page) => page.data)
        .map((lease) => ({
          value: lease.id,
          label: `${lease.property_name}, ${lease.unit_number} · ${lease.tenants.map((x) => x.name).join(', ')}`,
        }));
    },
  });
}

export function RecordPayment({ onClose }: { onClose: () => void }) {
  const { company } = useCompany();
  const leases = useLeaseOptions();
  const refresh = useRefresh();
  // One key for this form, so pressing twice or retrying records the money once.
  const key = useRef(crypto.randomUUID());

  return (
    <Modal open title={t('billing.recordPayment')} onClose={onClose}>
      {leases.isPending && <LoadingState />}
      {leases.isError && (
        <ErrorState message={t('error.unexpected')} onRetry={() => void leases.refetch()} />
      )}
      {leases.data && (
        <ApiForm
          fields={[
            {
              name: 'lease_id',
              label: t('billing.lease'),
              options: [{ value: '', label: t('billing.choose') }, ...leases.data],
            },
            { name: 'amount', label: t('billing.amount') },
            { name: 'received_on', label: t('billing.receivedOn'), type: 'date' },
            {
              name: 'method',
              label: t('billing.method'),
              options: (['bank_transfer', 'cash', 'cheque'] as const).map((value) => ({
                value,
                label: t(`billing.method.${value}`),
              })),
            },
            { name: 'reference', label: t('billing.reference') },
          ]}
          initial={{
            lease_id: '',
            amount: '',
            received_on: today(),
            method: 'bank_transfer',
            reference: '',
          }}
          schema={z.object({
            lease_id: required,
            amount: required,
            received_on: required,
            method: required,
            reference: z.string(),
          })}
          submitLabel={t('billing.recordPayment')}
          onSubmit={async (values) => {
            await unwrap(
              api.POST('/payments', {
                params: {
                  header: { ...inCompany(company.id), 'Idempotency-Key': key.current },
                },
                body: {
                  lease_id: values.lease_id!,
                  amount: values.amount!,
                  received_on: values.received_on!,
                  method: values.method as 'cash' | 'bank_transfer' | 'cheque',
                  reference: values.reference || null,
                },
              }),
            );
            await refresh();
            onClose();
          }}
        />
      )}
    </Modal>
  );
}

export function NewCharge({ onClose }: { onClose: () => void }) {
  const { company } = useCompany();
  const leases = useLeaseOptions();
  const refresh = useRefresh();

  return (
    <Modal open title={t('billing.newCharge')} onClose={onClose}>
      {leases.isPending && <LoadingState />}
      {leases.isError && (
        <ErrorState message={t('error.unexpected')} onRetry={() => void leases.refetch()} />
      )}
      {leases.data && (
        <ApiForm
          fields={[
            {
              name: 'lease_id',
              label: t('billing.lease'),
              options: [{ value: '', label: t('billing.choose') }, ...leases.data],
            },
            { name: 'description', label: t('billing.description') },
            { name: 'amount', label: t('billing.amount') },
            { name: 'due_on', label: t('billing.dueOn'), type: 'date' },
          ]}
          initial={{ lease_id: '', description: '', amount: '', due_on: today() }}
          schema={z.object({
            lease_id: required,
            description: required,
            amount: required,
            due_on: required,
          })}
          submitLabel={t('billing.newCharge')}
          onSubmit={async (values) => {
            await unwrap(
              api.POST('/invoices', {
                params: { header: inCompany(company.id) },
                body: values as {
                  lease_id: string;
                  description: string;
                  amount: string;
                  due_on: string;
                },
              }),
            );
            await refresh();
            onClose();
          }}
        />
      )}
    </Modal>
  );
}

/** An amount, a date and a reason: credit notes, refunds, deposit returns. */
export function AmountForm({
  title,
  amount,
  onClose,
  send,
}: {
  title: string;
  amount: string;
  onClose: () => void;
  send: (body: { amount: string; date: string; reason: string }, key: string) => Promise<unknown>;
}) {
  const refresh = useRefresh();
  const key = useRef(crypto.randomUUID());

  return (
    <Modal open title={title} onClose={onClose}>
      <ApiForm
        fields={[
          { name: 'amount', label: t('billing.amount') },
          { name: 'date', label: t('billing.date'), type: 'date' },
          { name: 'reason', label: t('billing.reason') },
        ]}
        initial={{ amount, date: today(), reason: '' }}
        schema={z.object({ amount: required, date: required, reason: required })}
        submitLabel={title}
        onSubmit={async (values) => {
          await send(values as { amount: string; date: string; reason: string }, key.current);
          await refresh();
          onClose();
        }}
      />
    </Modal>
  );
}
