import { useQuery } from '@tanstack/react-query';
import { useRef } from 'react';
import { Button } from '../../components/ui/Button';
import { EmptyState, ErrorState, LoadingState } from '../../components/ui/states';
import { api, inCompany, unwrap } from '../../lib/api';
import { t } from '../../lib/i18n';
import { toDecimalString } from '../../lib/money';
import { today, useRefresh } from '../accounting/shared';
import { can, useCompany } from '../company/session';
import { card, money, useAttempt, type ViewProps } from './shared';

export function Distributions({ books, manage }: ViewProps) {
  const { company } = useCompany();
  const header = inCompany(company.id);
  const refresh = useRefresh();
  const { attempt, alert } = useAttempt(refresh);
  const key = useRef(crypto.randomUUID());
  const list = useQuery({
    queryKey: [company.id, 'distributions', books.id],
    queryFn: async () =>
      (
        await unwrap(
          api.GET('/distributions', { params: { header, query: { books_id: books.id } } }),
        )
      ).data,
  });

  if (list.isPending) return <LoadingState />;
  if (list.isError) {
    return <ErrorState message={t('error.unexpected')} onRetry={() => void list.refetch()} />;
  }
  const twoPerson = list.data.two_person;
  const decide = (id: string, action: 'approve' | 'cancel') =>
    attempt(() =>
      unwrap(api.POST(`/distributions/{id}/${action}`, { params: { header, path: { id } } })),
    );

  return (
    <div className="space-y-3">
      <p className="text-sm text-muted">{t('banking.paidAtBank')}</p>
      {can(company, 'ledger.manage') && (
        <label className="flex items-center gap-2">
          <input
            type="checkbox"
            checked={twoPerson}
            onChange={(event) =>
              void attempt(() =>
                unwrap(
                  api.PATCH('/books/{id}', {
                    params: { header, path: { id: books.id } },
                    body: {
                      fiscal_year_start_month: books.fiscal_year_start_month,
                      rounding: books.rounding as 'half_up' | 'half_even',
                      journal_prefix: books.journal_prefix,
                      two_person_distributions: event.target.checked,
                    },
                  }),
                ),
              )
            }
          />
          {t('banking.twoPerson')}
        </label>
      )}
      {alert}
      {list.data.available.map((item) => (
        <div key={`${item.property_id}-${item.amount.currency}`} className={card}>
          <p className="font-medium">
            {item.property}: {t('banking.available')} {money(item.amount)}
          </p>
          {manage && (
            <Button
              variant="secondary"
              onClick={() =>
                void attempt(async () => {
                  await unwrap(
                    api.POST('/distributions', {
                      params: { header: { ...header, 'Idempotency-Key': key.current } },
                      body: {
                        books_id: books.id,
                        property_id: item.property_id,
                        currency: item.amount.currency,
                        amount: toDecimalString(item.amount),
                        date: today(),
                      },
                    }),
                  );
                  key.current = crypto.randomUUID();
                })
              }
            >
              {t('banking.prepare')}
            </Button>
          )}
        </div>
      ))}
      {list.data.distributions.length === 0 && (
        <EmptyState message={t('banking.noDistributions')} />
      )}
      <ul className="space-y-2">
        {list.data.distributions.map((row) => (
          <li key={row.id} className={card}>
            <p className="flex flex-wrap justify-between gap-x-3 font-medium">
              <span>
                {row.property} · {row.date}
              </span>
              <span>{money(row.amount)}</span>
            </p>
            <p className="text-sm">{t(`banking.distribution.${row.status}`)}</p>
            <ul className="text-sm text-muted">
              {row.owners.map((owner) => (
                <li key={owner.name}>
                  {owner.name}: {money(owner.amount)}
                </li>
              ))}
            </ul>
            {manage && row.status === 'prepared' && (
              <div className="mt-2 flex flex-wrap gap-2">
                <Button
                  disabled={twoPerson && row.mine}
                  onClick={() => void decide(row.id, 'approve')}
                >
                  {t('banking.approve')}
                </Button>
                <Button variant="secondary" onClick={() => void decide(row.id, 'cancel')}>
                  {t('banking.cancel')}
                </Button>
              </div>
            )}
          </li>
        ))}
      </ul>
    </div>
  );
}
