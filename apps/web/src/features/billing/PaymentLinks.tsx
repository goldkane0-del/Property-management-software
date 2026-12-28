import { useQuery } from '@tanstack/react-query';
import { useRef, useState } from 'react';
import { z } from 'zod';
import { ApiForm } from '../../components/ui/ApiForm';
import { Button } from '../../components/ui/Button';
import { ErrorState, LoadingState } from '../../components/ui/states';
import { api, ApiError, inCompany, unwrap } from '../../lib/api';
import { t } from '../../lib/i18n';
import { formatMoney, toDecimalString, type Money } from '../../lib/money';
import { useCompany } from '../company/session';
import { useRefresh } from './forms';

/** Online payment links for a lease, for staff to send to the tenant. */
export function PaymentLinks({ leaseId, owed }: { leaseId: string; owed: Money }) {
  const { company } = useCompany();
  const header = inCompany(company.id);
  const refresh = useRefresh();
  const key = useRef(crypto.randomUUID());
  const [failure, setFailure] = useState<string>();
  const accounts = useQuery({
    queryKey: [company.id, 'gateway-accounts'],
    queryFn: async () => (await unwrap(api.GET('/gateway-accounts', { params: { header } }))).data,
  });
  const links = useQuery({
    queryKey: [company.id, 'checkouts', leaseId],
    queryFn: async () =>
      (
        await unwrap(
          api.GET('/checkouts', { params: { header, query: { lease_id: leaseId } } }),
        )
      ).data,
  });

  if (accounts.isPending || links.isPending) return <LoadingState />;
  if (accounts.isError || links.isError) {
    return (
      <ErrorState
        message={t('error.unexpected')}
        onRetry={() => void Promise.all([accounts.refetch(), links.refetch()])}
      />
    );
  }
  const ready = accounts.data.filter((account) => account.ready);
  if (ready.length === 0 && links.data.length === 0) return null;

  const check = async (id: string) => {
    setFailure(undefined);
    try {
      await unwrap(api.POST('/checkouts/{id}/check', { params: { header, path: { id } } }));
      await refresh();
    } catch (error) {
      setFailure(error instanceof ApiError ? error.message : t('error.unexpected'));
    }
  };

  return (
    <div className="space-y-3">
      <h3 className="font-semibold">{t('gateway.links')}</h3>
      <p className="text-sm text-muted">{t('gateway.untested')}</p>
      {ready.length > 0 && (
        <div className="max-w-sm">
          <ApiForm
            fields={[
              {
                name: 'gateway_account_id',
                label: t('gateway.account'),
                options: ready.map((account) => ({
                  value: account.id,
                  label: `${account.entity} · ${t(`billing.method.${account.provider}`)} (${t(`gateway.mode.${account.mode}`)})`,
                })),
              },
              { name: 'amount', label: t('billing.amount') },
              { name: 'email', label: t('gateway.email'), type: 'email' },
            ]}
            initial={{
              gateway_account_id: ready[0]!.id,
              amount: owed.amount > 0 ? toDecimalString(owed) : '',
              email: '',
            }}
            schema={z.object({
              gateway_account_id: z.string().min(1, t('billing.required')),
              amount: z.string().min(1, t('billing.required')),
              email: z.string(),
            })}
            submitLabel={t('gateway.createLink')}
            onSubmit={async (values) => {
              await unwrap(
                api.POST('/checkouts', {
                  params: { header: { ...header, 'Idempotency-Key': key.current } },
                  body: {
                    lease_id: leaseId,
                    gateway_account_id: values.gateway_account_id!,
                    amount: values.amount!,
                    email: values.email || null,
                  },
                }),
              );
              key.current = crypto.randomUUID();
              await refresh();
            }}
          />
        </div>
      )}
      {failure && (
        <p role="alert" className="text-danger">
          {failure}
        </p>
      )}
      <ul className="space-y-2">
        {links.data.map((link) => (
          <li key={link.id} className="rounded border border-line bg-surface p-3">
            <p className="font-medium">
              {formatMoney(link.amount, navigator.language)} · {t(`gateway.status.${link.status}`)}
            </p>
            {link.url && <p className="text-sm break-all select-all">{link.url}</p>}
            {link.problem && <p className="text-sm text-danger">{link.problem}</p>}
            {(link.status === 'open' || link.status === 'review') && (
              <Button variant="secondary" onClick={() => void check(link.id)}>
                {t('gateway.check')}
              </Button>
            )}
          </li>
        ))}
      </ul>
    </div>
  );
}
