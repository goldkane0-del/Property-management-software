import { useQuery } from '@tanstack/react-query';
import { useState } from 'react';
import { z } from 'zod';
import { ApiForm } from '../../components/ui/ApiForm';
import { Button } from '../../components/ui/Button';
import { Modal } from '../../components/ui/Modal';
import { Pager } from '../../components/ui/Pager';
import { EmptyState, ErrorState, LoadingState } from '../../components/ui/states';
import { api, inCompany, unwrap, type Schemas } from '../../lib/api';
import { t } from '../../lib/i18n';
import { formatMoney, toDecimalString } from '../../lib/money';
import { can, useCompany } from '../company/session';
import { AmountForm, today, useRefresh } from './forms';

/** Payments received, each one a receipt. */
export function PaymentList({ leaseId }: { leaseId?: string }) {
  const { company } = useCompany();
  const header = inCompany(company.id);
  const refresh = useRefresh();
  const [page, setPage] = useState(1);
  const [refunding, setRefunding] = useState<Schemas['Payment']>();
  const [reversing, setReversing] = useState<string>();
  const list = useQuery({
    queryKey: [company.id, 'payments', leaseId ?? '', page],
    queryFn: () =>
      unwrap(api.GET('/payments', { params: { header, query: { lease_id: leaseId, page } } })),
  });

  if (list.isPending) return <LoadingState />;
  if (list.isError) {
    return <ErrorState message={t('error.unexpected')} onRetry={() => void list.refetch()} />;
  }
  if (list.data.total === 0) return <EmptyState message={t('billing.noPayments')} />;
  const money = (value: { amount: number; currency: string }) =>
    formatMoney(value, navigator.language);
  const manage = can(company, 'invoices.manage');
  const required = z.string().min(1, t('billing.required'));

  return (
    <>
      <ul className="space-y-2">
        {list.data.data.map((payment) => (
          <li key={payment.id} className="rounded border border-line bg-surface p-3">
            <p className="flex flex-wrap justify-between gap-x-3 font-medium">
              <span>
                {payment.number} · {payment.received_on}
              </span>
              <span>{money(payment.amount)}</span>
            </p>
            <p className="text-sm">
              {t(`billing.method.${payment.method}`)}
              {payment.reference && ` · ${payment.reference}`}
              {payment.reversed && ` · ${t('billing.reversed')}`}
              {payment.unused.amount > 0 && ` · ${t('billing.unused')} ${money(payment.unused)}`}
            </p>
            <ul className="text-sm text-muted">
              {payment.allocations.map((allocation, index) => (
                <li key={index}>
                  {allocation.invoice}: {money(allocation.amount)}
                </li>
              ))}
            </ul>
            {manage && !payment.reversed && (
              <div className="mt-2 flex flex-wrap gap-2">
                {payment.unused.amount > 0 && !['stripe', 'paystack'].includes(payment.method) && (
                  <Button variant="secondary" onClick={() => setRefunding(payment)}>
                    {t('billing.refund')}
                  </Button>
                )}
                <Button variant="secondary" onClick={() => setReversing(payment.id)}>
                  {t('billing.reverse')}
                </Button>
              </div>
            )}
          </li>
        ))}
      </ul>
      <Pager page={page} lastPage={list.data.last_page} onPage={setPage} />
      {refunding && (
        <AmountForm
          title={t('billing.refund')}
          amount={toDecimalString(refunding.unused)}
          onClose={() => setRefunding(undefined)}
          send={(body, key) =>
            unwrap(
              api.POST('/payments/{id}/refunds', {
                params: {
                  header: { ...header, 'Idempotency-Key': key },
                  path: { id: refunding.id },
                },
                body,
              }),
            )
          }
        />
      )}
      {reversing && (
        <Modal open title={t('billing.reverse')} onClose={() => setReversing(undefined)}>
          <ApiForm
            fields={[
              { name: 'date', label: t('billing.date'), type: 'date' },
              { name: 'reason', label: t('billing.reason') },
            ]}
            initial={{ date: today(), reason: '' }}
            schema={z.object({ date: required, reason: required })}
            submitLabel={t('billing.reverse')}
            onSubmit={async (values) => {
              await unwrap(
                api.POST('/payments/{id}/reverse', {
                  params: { header, path: { id: reversing } },
                  body: values as { date: string; reason: string },
                }),
              );
              await refresh();
              setReversing(undefined);
            }}
          />
        </Modal>
      )}
    </>
  );
}
