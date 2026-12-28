import { useQuery } from '@tanstack/react-query';
import { useState } from 'react';
import { z } from 'zod';
import { ApiForm } from '../../components/ui/ApiForm';
import { Button } from '../../components/ui/Button';
import { EmptyState, ErrorState, LoadingState } from '../../components/ui/states';
import { api, ApiError, inCompany, unwrap } from '../../lib/api';
import { t } from '../../lib/i18n';
import { can, useCompany } from '../company/session';
import { useRefresh, type ViewProps } from './shared';

/** The Stripe and Paystack accounts that a legal entity takes payments into. */
export function Gateways({ books }: ViewProps) {
  const { company } = useCompany();
  const header = inCompany(company.id);
  const refresh = useRefresh();
  const [provider, setProvider] = useState<'paystack' | 'stripe'>('paystack');
  const [failure, setFailure] = useState<string>();
  const connect = can(company, 'organisation.update');
  const list = useQuery({
    queryKey: [company.id, 'gateway-accounts'],
    queryFn: async () => (await unwrap(api.GET('/gateway-accounts', { params: { header } }))).data,
  });

  const attempt = async (work: () => Promise<unknown>) => {
    setFailure(undefined);
    try {
      await work();
      await refresh();
    } catch (error) {
      setFailure(error instanceof ApiError ? error.message : t('error.unexpected'));
    }
  };
  const stripe = async () => {
    const { data } = await unwrap(
      api.POST('/gateway-accounts', {
        params: { header },
        body: { books_id: books.id, provider: 'stripe' },
      }),
    );
    if (data.onboarding_url) window.location.assign(data.onboarding_url);
  };

  if (list.isPending) return <LoadingState />;
  if (list.isError) {
    return <ErrorState message={t('error.unexpected')} onRetry={() => void list.refetch()} />;
  }
  const mine = list.data.filter((account) => account.books_id === books.id);

  return (
    <div className="space-y-3">
      <p className="text-sm text-muted">{t('gateway.untested')}</p>
      {mine.length === 0 && <EmptyState message={t('gateway.none')} />}
      <ul className="space-y-2">
        {mine.map((account) => (
          <li key={account.id} className="rounded border border-line bg-surface p-3">
            <p className="font-medium">
              {t(`billing.method.${account.provider}`)} · {t(`gateway.mode.${account.mode}`)} ·{' '}
              {t(account.ready ? 'gateway.ready' : 'gateway.notReady')}
            </p>
            {account.webhook_url && (
              <p className="text-sm break-all">
                {t('gateway.webhook')} <span className="select-all">{account.webhook_url}</span>
              </p>
            )}
            {connect && account.provider === 'stripe' && !account.ready && (
              <div className="mt-2 flex flex-wrap gap-2">
                <Button variant="secondary" onClick={() => void attempt(stripe)}>
                  {t('gateway.continueStripe')}
                </Button>
                <Button
                  variant="secondary"
                  onClick={() =>
                    void attempt(() =>
                      unwrap(
                        api.POST('/gateway-accounts/{id}/check', {
                          params: { header, path: { id: account.id } },
                        }),
                      ),
                    )
                  }
                >
                  {t('gateway.check')}
                </Button>
              </div>
            )}
          </li>
        ))}
      </ul>
      {connect && (
        <div className="max-w-sm space-y-3">
          <div className="flex gap-2">
            {(['paystack', 'stripe'] as const).map((name) => (
              <Button
                key={name}
                variant={provider === name ? 'primary' : 'secondary'}
                aria-pressed={provider === name}
                onClick={() => setProvider(name)}
              >
                {t(`billing.method.${name}`)}
              </Button>
            ))}
          </div>
          {provider === 'stripe' ? (
            <Button onClick={() => void attempt(stripe)}>{t('gateway.connectStripe')}</Button>
          ) : (
            <ApiForm
              fields={[
                { name: 'secret_key', label: t('gateway.secretKey'), type: 'password' },
                { name: 'signing_secret', label: t('gateway.signingSecret'), type: 'password' },
              ]}
              initial={{ secret_key: '', signing_secret: '' }}
              schema={z.object({
                secret_key: z.string().min(1, t('billing.required')),
                signing_secret: z.string(),
              })}
              submitLabel={t('gateway.connectPaystack')}
              onSubmit={async (values) => {
                await unwrap(
                  api.POST('/gateway-accounts', {
                    params: { header },
                    body: {
                      books_id: books.id,
                      provider: 'paystack',
                      secret_key: values.secret_key,
                      signing_secret: values.signing_secret || null,
                    },
                  }),
                );
                await refresh();
              }}
            />
          )}
        </div>
      )}
      {failure && (
        <p role="alert" className="text-danger">
          {failure}
        </p>
      )}
    </div>
  );
}
