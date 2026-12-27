import { useQuery } from '@tanstack/react-query';
import { useState } from 'react';
import { Link } from 'react-router';
import { Button } from '../../components/ui/Button';
import { Pager } from '../../components/ui/Pager';
import { EmptyState, ErrorState, LoadingState } from '../../components/ui/states';
import { api, inCompany, unwrap, type Schemas } from '../../lib/api';
import { t } from '../../lib/i18n';
import { formatMoney, toDecimalString } from '../../lib/money';
import { can, useCompany } from '../company/session';
import { AmountForm } from './forms';

export function InvoiceList({ leaseId }: { leaseId?: string }) {
  const { company } = useCompany();
  const header = inCompany(company.id);
  const [page, setPage] = useState(1);
  const [crediting, setCrediting] = useState<Schemas['Invoice']>();
  const list = useQuery({
    queryKey: [company.id, 'invoices', leaseId ?? '', page],
    queryFn: () =>
      unwrap(api.GET('/invoices', { params: { header, query: { lease_id: leaseId, page } } })),
  });

  if (list.isPending) return <LoadingState />;
  if (list.isError) {
    return <ErrorState message={t('error.unexpected')} onRetry={() => void list.refetch()} />;
  }
  if (list.data.total === 0) return <EmptyState message={t('billing.noInvoices')} />;
  const money = (value: { amount: number; currency: string }) =>
    formatMoney(value, navigator.language);

  return (
    <>
      <ul className="space-y-2">
        {list.data.data.map((invoice) => (
          <li key={invoice.id} className="rounded border border-line bg-surface p-3">
            <p className="flex flex-wrap justify-between gap-x-3 font-medium">
              <span>
                {invoice.number} · {t(`billing.kind.${invoice.kind}`)}
              </span>
              <span>{money(invoice.amount)}</span>
            </p>
            <p className="text-sm">
              {t('billing.dueOn')} {invoice.due_on} · {t(`billing.status.${invoice.status}`)}
              {invoice.status !== 'settled' &&
                ` · ${t('billing.owed')} ${money(invoice.outstanding)}`}
            </p>
            <ul className="text-sm text-muted">
              {invoice.lines.map((line, index) => (
                <li key={index}>
                  {line.description}: {money(line.net)}
                  {line.tax.amount > 0 && ` + ${t('billing.tax')} ${money(line.tax)}`}
                </li>
              ))}
            </ul>
            <div className="mt-2 flex flex-wrap gap-2">
              {!leaseId && (
                <Link className="underline" to={`/leases/${invoice.lease_id}`}>
                  {t('billing.viewLease')}
                </Link>
              )}
              {can(company, 'invoices.manage') && invoice.status !== 'settled' && (
                <Button variant="secondary" onClick={() => setCrediting(invoice)}>
                  {t('billing.creditNote')}
                </Button>
              )}
            </div>
          </li>
        ))}
      </ul>
      <Pager page={page} lastPage={list.data.last_page} onPage={setPage} />
      {crediting && (
        <AmountForm
          title={t('billing.creditNote')}
          amount={toDecimalString(crediting.outstanding)}
          onClose={() => setCrediting(undefined)}
          send={(body) =>
            unwrap(
              api.POST('/invoices/{id}/credit-notes', {
                params: { header, path: { id: crediting.id } },
                body,
              }),
            )
          }
        />
      )}
    </>
  );
}
