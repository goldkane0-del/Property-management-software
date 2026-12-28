import { useQuery } from '@tanstack/react-query';
import { useState } from 'react';
import { Button } from '../../components/ui/Button';
import { ErrorState, LoadingState } from '../../components/ui/states';
import { api, inCompany, unwrap } from '../../lib/api';
import { t } from '../../lib/i18n';
import { formatMoney, toDecimalString } from '../../lib/money';
import { can, useCompany } from '../company/session';
import { AmountForm } from './forms';
import { InvoiceList } from './InvoiceList';
import { PaymentLinks } from './PaymentLinks';
import { PaymentList } from './PaymentList';

/** A lease's account: what is owed, in credit and held, then its invoices and receipts. */
export function LeaseBilling({ leaseId }: { leaseId: string }) {
  const { company } = useCompany();
  const header = inCompany(company.id);
  const [returning, setReturning] = useState(false);
  const balance = useQuery({
    queryKey: [company.id, 'lease-balance', leaseId],
    queryFn: async () =>
      (await unwrap(api.GET('/leases/{id}/balance', { params: { header, path: { id: leaseId } } })))
        .data,
  });

  return (
    <section className="space-y-3">
      <h2 className="text-lg font-semibold">{t('billing.account')}</h2>
      {balance.isPending && <LoadingState />}
      {balance.isError && (
        <ErrorState message={t('error.unexpected')} onRetry={() => void balance.refetch()} />
      )}
      {balance.data && (
        <>
          <dl className="grid gap-2 sm:grid-cols-3">
            {(['outstanding', 'credit', 'deposit_held'] as const).map((name) => (
              <div key={name} className="rounded border border-line bg-surface p-3">
                <dt className="text-sm text-muted">{t(`billing.${name}`)}</dt>
                <dd className="text-lg font-semibold">
                  {formatMoney(balance.data[name], navigator.language)}
                </dd>
              </div>
            ))}
          </dl>
          {can(company, 'invoices.manage') && balance.data.deposit_held.amount > 0 && (
            <Button variant="secondary" onClick={() => setReturning(true)}>
              {t('billing.returnDeposit')}
            </Button>
          )}
          {can(company, 'invoices.manage') && (
            <PaymentLinks leaseId={leaseId} owed={balance.data.outstanding} />
          )}
          {returning && (
            <AmountForm
              title={t('billing.returnDeposit')}
              amount={toDecimalString(balance.data.deposit_held)}
              onClose={() => setReturning(false)}
              send={(body, key) =>
                unwrap(
                  api.POST('/leases/{id}/deposit-returns', {
                    params: {
                      header: { ...header, 'Idempotency-Key': key },
                      path: { id: leaseId },
                    },
                    body,
                  }),
                )
              }
            />
          )}
        </>
      )}
      <InvoiceList leaseId={leaseId} />
      <PaymentList leaseId={leaseId} />
    </section>
  );
}
