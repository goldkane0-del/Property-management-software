import { useQuery } from '@tanstack/react-query';
import { useRef, useState } from 'react';
import { z } from 'zod';
import { ApiForm } from '../../components/ui/ApiForm';
import { Button } from '../../components/ui/Button';
import { EmptyState, ErrorState, LoadingState } from '../../components/ui/states';
import { api, inCompany, unwrap } from '../../lib/api';
import { t } from '../../lib/i18n';
import { toDecimalString } from '../../lib/money';
import { today, useRefresh } from '../accounting/shared';
import { useCompany } from '../company/session';
import { card, money, useAttempt, type ViewProps } from './shared';

export function Fees({ books, manage }: ViewProps) {
  const { company } = useCompany();
  const header = inCompany(company.id);
  const refresh = useRefresh();
  const { attempt, alert } = useAttempt(refresh);
  const key = useRef(crypto.randomUUID());
  const [created, setCreated] = useState<number>();
  const list = useQuery({
    queryKey: [company.id, 'fees', books.id],
    queryFn: async () =>
      (
        await unwrap(
          api.GET('/management-fees', { params: { header, query: { books_id: books.id } } }),
        )
      ).data,
  });

  if (list.isPending) return <LoadingState />;
  if (list.isError) {
    return <ErrorState message={t('error.unexpected')} onRetry={() => void list.refetch()} />;
  }

  return (
    <div className="space-y-3">
      {manage && (
        <div className="max-w-sm">
          <ApiForm
            fields={[{ name: 'month', label: t('banking.month'), type: 'month' }]}
            initial={{ month: today().slice(0, 7) }}
            schema={z.object({ month: z.string().min(1, t('billing.required')) })}
            submitLabel={t('banking.chargeFees')}
            onSubmit={async (values) => {
              const result = await unwrap(
                api.POST('/management-fees', {
                  params: { header },
                  body: { books_id: books.id, month: values.month! },
                }),
              );
              setCreated(result.data.created);
              await refresh();
            }}
          />
          {created !== undefined && (
            <p role="status">
              {t('banking.charged')} {created}
            </p>
          )}
        </div>
      )}
      {list.data.not_moved.map((amount) => (
        <div key={amount.currency} className={card}>
          <p className="font-medium">
            {t('banking.feesInTrust')} {money(amount)}
          </p>
          {manage && amount.amount > 0 && (
            <Button
              variant="secondary"
              onClick={() =>
                void attempt(async () => {
                  await unwrap(
                    api.POST('/fee-transfers', {
                      params: { header: { ...header, 'Idempotency-Key': key.current } },
                      body: {
                        books_id: books.id,
                        currency: amount.currency,
                        amount: toDecimalString(amount),
                        date: today(),
                      },
                    }),
                  );
                  key.current = crypto.randomUUID();
                })
              }
            >
              {t('banking.moveFees')}
            </Button>
          )}
        </div>
      ))}
      {alert}
      {list.data.fees.length === 0 && <EmptyState message={t('banking.noFees')} />}
      <ul className="space-y-2">
        {list.data.fees.map((fee) => (
          <li key={fee.id} className={card}>
            <p className="flex flex-wrap justify-between gap-x-3 font-medium">
              <span>
                {fee.property} · {fee.month}
              </span>
              <span>{money(fee.fee)}</span>
            </p>
            {fee.tax.amount > 0 && (
              <p className="text-sm">
                {t('billing.tax')} {money(fee.tax)}
              </p>
            )}
            {fee.reversed && <p className="text-sm">{t('billing.reversed')}</p>}
            {manage && !fee.reversed && (
              <Button
                variant="secondary"
                onClick={() =>
                  void attempt(() =>
                    unwrap(
                      api.POST('/management-fees/{id}/reverse', {
                        params: { header, path: { id: fee.id } },
                        body: { reason: t('banking.enteredByMistake') },
                      }),
                    ),
                  )
                }
              >
                {t('billing.reverse')}
              </Button>
            )}
          </li>
        ))}
      </ul>
    </div>
  );
}
