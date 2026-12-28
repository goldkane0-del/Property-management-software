import { useQuery } from '@tanstack/react-query';
import { useRef } from 'react';
import { z } from 'zod';
import { ApiForm } from '../../components/ui/ApiForm';
import { EmptyState, ErrorState, LoadingState } from '../../components/ui/states';
import { api, inCompany, unwrap } from '../../lib/api';
import { t } from '../../lib/i18n';
import { today, useRefresh } from '../accounting/shared';
import { useCompany } from '../company/session';
import { card, money, type ViewProps } from './shared';

const required = z.string().min(1, t('billing.required'));

export function Payouts({ books, manage }: ViewProps) {
  const { company } = useCompany();
  const header = inCompany(company.id);
  const refresh = useRefresh();
  const key = useRef(crypto.randomUUID());
  const list = useQuery({
    queryKey: [company.id, 'payouts', books.id],
    queryFn: async () =>
      (await unwrap(api.GET('/payouts', { params: { header, query: { books_id: books.id } } })))
        .data,
  });
  const properties = useQuery({
    queryKey: [company.id, 'properties', 'all'],
    queryFn: async () => (await unwrap(api.GET('/properties', { params: { header } }))).data,
  });

  if (list.isPending || properties.isPending) return <LoadingState />;
  if (list.isError || properties.isError) {
    return <ErrorState message={t('error.unexpected')} onRetry={() => void list.refetch()} />;
  }

  return (
    <div className="space-y-3">
      {list.data.waiting.map((item) => (
        <p key={`${item.client_money}-${item.amount.currency}`} className={card}>
          {t(item.client_money ? 'banking.waitingClient' : 'banking.waitingCompany')}{' '}
          {money(item.amount)}
        </p>
      ))}
      {manage && list.data.waiting.length > 0 && (
        <div className="max-w-sm">
          <ApiForm
            fields={[
              {
                name: 'provider',
                label: t('banking.provider'),
                options: (['paystack', 'stripe'] as const).map((value) => ({
                  value,
                  label: t(`billing.method.${value}`),
                })),
              },
              {
                name: 'money',
                label: t('banking.whose'),
                options: [
                  { value: 'client', label: t('banking.clientMoney') },
                  { value: 'company', label: t('banking.companyMoney') },
                ],
              },
              { name: 'currency', label: t('banking.currency') },
              { name: 'amount', label: t('banking.netAmount') },
              { name: 'fee', label: t('banking.fee') },
              {
                name: 'fee_bearer',
                label: t('banking.feeBearer'),
                options: [
                  { value: 'company', label: t('banking.forCompany') },
                  { value: 'owner', label: t('banking.forOwner') },
                ],
              },
              {
                name: 'property_id',
                label: t('banking.property'),
                options: [
                  { value: '', label: t('banking.noProperty') },
                  ...properties.data.map((item) => ({ value: item.id, label: item.name })),
                ],
              },
              { name: 'date', label: t('billing.date'), type: 'date' },
            ]}
            initial={{
              provider: 'paystack',
              money: 'client',
              currency: books.base_currency,
              amount: '',
              fee: '0',
              fee_bearer: 'company',
              property_id: '',
              date: today(),
            }}
            schema={z.object({
              provider: required,
              money: required,
              currency: required,
              amount: required,
              fee: z.string(),
              fee_bearer: required,
              property_id: z.string(),
              date: required,
            })}
            submitLabel={t('banking.recordPayout')}
            onSubmit={async (values) => {
              await unwrap(
                api.POST('/payouts', {
                  params: { header: { ...header, 'Idempotency-Key': key.current } },
                  body: {
                    books_id: books.id,
                    provider: values.provider as 'paystack' | 'stripe',
                    client_money: values.money === 'client',
                    currency: values.currency!,
                    amount: values.amount!,
                    fee: values.fee || null,
                    fee_bearer: values.fee_bearer as 'company' | 'owner',
                    property_id: values.property_id || null,
                    date: values.date!,
                  },
                }),
              );
              key.current = crypto.randomUUID();
              await refresh();
            }}
          />
        </div>
      )}
      {list.data.payouts.length === 0 && <EmptyState message={t('banking.noPayouts')} />}
      <ul className="space-y-2">
        {list.data.payouts.map((row) => (
          <li key={row.id} className={card}>
            {row.date} · {t(`billing.method.${row.provider as 'paystack' | 'stripe'}`)} ·{' '}
            {money(row.amount)} · {t('banking.fee')} {money(row.fee)}
          </li>
        ))}
      </ul>
    </div>
  );
}
