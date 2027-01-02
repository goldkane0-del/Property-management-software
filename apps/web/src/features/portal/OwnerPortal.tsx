import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import { Button } from '../../components/ui/Button';
import { EmptyState, ErrorState, LoadingState } from '../../components/ui/states';
import { api, inCompany, unwrap } from '../../lib/api';
import { t } from '../../lib/i18n';
import { today } from '../accounting/shared';
import { card, money, useAttempt } from '../banking/shared';
import { PortalDocuments } from './PortalDocuments';

export function OwnerPortal({ organisation }: { organisation: string }) {
  const header = inCompany(organisation);
  const overview = useQuery({
    queryKey: ['portal', organisation, 'owner'],
    queryFn: async () =>
      (await unwrap(api.GET('/portal/owner/overview', { params: { header } }))).data,
  });

  if (overview.isPending) return <LoadingState />;
  if (overview.isError) {
    return <ErrorState message={t('error.unexpected')} onRetry={() => void overview.refetch()} />;
  }

  return (
    <div className="space-y-6">
      <section className="space-y-2 print:hidden">
        <h2 className="text-lg font-semibold">{t('nav.properties')}</h2>
        {overview.data.properties.length === 0 && <EmptyState message={t('portal.noProperties')} />}
        <ul className="space-y-2">
          {overview.data.properties.map((property) => (
            <li key={property.id} className={card}>
              <p className="font-medium">
                {property.name} · {property.share_percent}%
              </p>
              <p className="text-sm">
                {t('portal.occupied')} {property.occupied}/{property.units}
              </p>
              {property.tenants.length > 0 && (
                <p className="text-sm text-muted">{property.tenants.join(', ')}</p>
              )}
            </li>
          ))}
        </ul>
      </section>
      <Statement organisation={organisation} />
      <Work organisation={organisation} />
      <div className="print:hidden">
        <PortalDocuments kind="owner" organisation={organisation} />
      </div>
    </div>
  );
}

function Statement({ organisation }: { organisation: string }) {
  const header = inCompany(organisation);
  const [from, setFrom] = useState(`${today().slice(0, 4)}-01-01`);
  const [to, setTo] = useState(today());
  const statement = useQuery({
    queryKey: ['portal', organisation, 'statement', from, to],
    queryFn: async () =>
      (
        await unwrap(
          api.GET('/portal/owner/statement', { params: { header, query: { from, to } } }),
        )
      ).data,
    enabled: from !== '' && to !== '' && from <= to,
  });
  const input = 'mt-1 block rounded border border-line bg-surface p-2';

  return (
    <section className="space-y-2">
      <h2 className="text-lg font-semibold">{t('portal.statement')}</h2>
      <div className="flex flex-wrap gap-3 print:hidden">
        <label>
          {t('portal.from')}
          <input
            type="date"
            className={input}
            value={from}
            onChange={(e) => setFrom(e.target.value)}
          />
        </label>
        <label>
          {t('portal.to')}
          <input type="date" className={input} value={to} onChange={(e) => setTo(e.target.value)} />
        </label>
      </div>
      {statement.isError && (
        <ErrorState message={t('error.unexpected')} onRetry={() => void statement.refetch()} />
      )}
      {statement.data?.length === 0 && <EmptyState message={t('portal.noActivity')} />}
      {statement.data?.map((section, index) => (
        <div key={index} className={card}>
          <p className="font-medium">{section.property}</p>
          <p className="text-sm">
            {t('portal.moneyIn')} {money(section.money_in)} · {t('portal.moneyOut')}{' '}
            {money(section.money_out)} · {t('portal.paidToYou')} {money(section.paid_to_owner)}
          </p>
          <ul className="text-sm">
            <li>
              {t('portal.opening')} {money(section.opening)}
            </li>
            {section.entries.map((entry, row) => (
              <li key={row}>
                {entry.date} · {entry.description} · {money(entry.amount)}
              </li>
            ))}
            <li className="font-medium">
              {t('portal.closing')} {money(section.closing)}
            </li>
          </ul>
        </div>
      ))}
      {(statement.data?.length ?? 0) > 0 && (
        <Button variant="secondary" className="print:hidden" onClick={() => window.print()}>
          {t('portal.printStatement')}
        </Button>
      )}
    </section>
  );
}

function Work({ organisation }: { organisation: string }) {
  const header = inCompany(organisation);
  const client = useQueryClient();
  const { attempt, alert } = useAttempt(() =>
    client.invalidateQueries({ queryKey: ['portal', organisation] }),
  );
  const list = useQuery({
    queryKey: ['portal', organisation, 'work'],
    queryFn: async () =>
      (await unwrap(api.GET('/portal/owner/work-orders', { params: { header } }))).data,
  });

  return (
    <section className="space-y-2 print:hidden">
      <h2 className="text-lg font-semibold">{t('nav.maintenance')}</h2>
      {list.isPending && <LoadingState />}
      {list.isError && (
        <ErrorState message={t('error.unexpected')} onRetry={() => void list.refetch()} />
      )}
      {list.data?.length === 0 && <EmptyState message={t('maint.noOrders')} />}
      {alert}
      <ul className="space-y-2">
        {list.data?.map((order) => (
          <li key={order.id} className={card}>
            <p className="font-medium">{order.title}</p>
            <p className="text-sm text-muted">
              {order.property} · {t(`maint.status.${order.status}`)}
              {order.estimate && ` · ${t('maint.estimate')} ${money(order.estimate)}`}
            </p>
            {order.can_approve && (
              <Button
                className="mt-2"
                onClick={() =>
                  void attempt(() =>
                    unwrap(
                      api.POST('/portal/owner/work-orders/{id}/approve', {
                        params: { header, path: { id: order.id } },
                        body: {},
                      }),
                    ),
                  )
                }
              >
                {t('maint.approve')}
              </Button>
            )}
          </li>
        ))}
      </ul>
    </section>
  );
}
