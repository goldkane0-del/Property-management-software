import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useRef, useState } from 'react';
import { z } from 'zod';
import { ApiForm } from '../../components/ui/ApiForm';
import { Button } from '../../components/ui/Button';
import { Modal } from '../../components/ui/Modal';
import { EmptyState, ErrorState, LoadingState } from '../../components/ui/states';
import { api, inCompany, unwrap, type Schemas } from '../../lib/api';
import { t } from '../../lib/i18n';
import { toDecimalString } from '../../lib/money';
import { card, money, useAttempt } from '../banking/shared';
import { categoryOptions, priorityOptions, required } from '../maintenance/shared';
import { PortalDocuments } from './PortalDocuments';

type Lease = Schemas['TenantOverview']['leases'][number];

export function TenantPortal({ organisation }: { organisation: string }) {
  const header = inCompany(organisation);
  const overview = useQuery({
    queryKey: ['portal', organisation, 'tenant'],
    queryFn: async () =>
      (await unwrap(api.GET('/portal/tenant/overview', { params: { header } }))).data,
  });

  if (overview.isPending) return <LoadingState />;
  if (overview.isError) {
    return <ErrorState message={t('error.unexpected')} onRetry={() => void overview.refetch()} />;
  }
  const { profile, leases } = overview.data;

  return (
    <div className="space-y-6">
      {profile.map((person) => (
        <p key={person.name} className="text-muted print:hidden">
          {[person.name, person.email, person.phone, person.address].filter(Boolean).join(' · ')}
        </p>
      ))}
      {leases.length === 0 && <EmptyState message={t('portal.noLeases')} />}
      {leases.map((lease) => (
        <LeaseCard key={lease.id} organisation={organisation} lease={lease} />
      ))}
      <Requests organisation={organisation} leases={leases} />
      <div className="print:hidden">
        <PortalDocuments kind="tenant" organisation={organisation} />
      </div>
    </div>
  );
}

function LeaseCard({ organisation, lease }: { organisation: string; lease: Lease }) {
  const header = inCompany(organisation);
  const client = useQueryClient();
  const refresh = () => client.invalidateQueries({ queryKey: ['portal', organisation] });
  const { attempt, alert } = useAttempt(refresh);
  const [paying, setPaying] = useState(false);
  const [receipt, setReceipt] = useState<Schemas['TenantAccount']['payments'][number]>();
  const account = useQuery({
    queryKey: ['portal', organisation, 'lease', lease.id],
    queryFn: async () =>
      (
        await unwrap(
          api.GET('/portal/tenant/leases/{id}', { params: { header, path: { id: lease.id } } }),
        )
      ).data,
  });

  return (
    <section className={`${card} space-y-3`}>
      <div className="print:hidden">
        <h2 className="text-lg font-semibold">
          {lease.property} · {t('unit.number')} {lease.unit}
        </h2>
        <p className="text-sm text-muted">
          {lease.starts_on} – {lease.ends_on ?? t('portal.openEnded')} · {money(lease.rent)}
        </p>
        <p>
          {t('portal.outstanding')}: <strong>{money(lease.outstanding)}</strong> ·{' '}
          {t('portal.depositHeld')}: {money(lease.deposit_held)}
        </p>
        {lease.can_pay_online ? (
          <Button onClick={() => setPaying(true)}>{t('portal.pay')}</Button>
        ) : (
          <p className="text-sm text-muted">{t('portal.payOffline')}</p>
        )}
      </div>
      {account.isPending && <LoadingState />}
      {account.isError && (
        <ErrorState message={t('error.unexpected')} onRetry={() => void account.refetch()} />
      )}
      {account.data && (
        <div className="space-y-2 print:hidden">
          {account.data.checkouts
            .filter((checkout) => checkout.url)
            .map((checkout) => (
              <p key={checkout.id} className="flex flex-wrap gap-2">
                <a className="underline" href={checkout.url!} rel="noreferrer">
                  {t('portal.finishPayment')} {money(checkout.amount)}
                </a>
                <Button
                  variant="secondary"
                  onClick={() =>
                    void attempt(() =>
                      unwrap(
                        api.POST('/portal/tenant/checkouts/{id}/check', {
                          params: { header, path: { id: checkout.id } },
                        }),
                      ),
                    )
                  }
                >
                  {t('portal.checkPayment')}
                </Button>
              </p>
            ))}
          {alert}
          <h3 className="font-medium">{t('portal.invoices')}</h3>
          <ul className="text-sm">
            {account.data.invoices.map((invoice) => (
              <li key={invoice.id}>
                {invoice.number} · {invoice.due_on} · {invoice.description} ·{' '}
                {money(invoice.amount)} · {t(`portal.invoice.${invoice.status}`)}
              </li>
            ))}
          </ul>
          <h3 className="font-medium">{t('portal.payments')}</h3>
          <ul className="text-sm">
            {account.data.payments.map((payment) => (
              <li key={payment.id}>
                <button type="button" className="underline" onClick={() => setReceipt(payment)}>
                  {payment.number}
                </button>{' '}
                · {payment.received_on} · {money(payment.amount)}
              </li>
            ))}
          </ul>
        </div>
      )}
      {receipt && (
        <Modal
          open
          title={`${t('portal.receipt')} ${receipt.number}`}
          onClose={() => setReceipt(undefined)}
        >
          <p>
            {lease.property} · {t('unit.number')} {lease.unit}
          </p>
          <p>
            {receipt.received_on} · {money(receipt.amount)} · {receipt.method}
            {receipt.reference && ` · ${receipt.reference}`}
          </p>
          <Button className="mt-3 print:hidden" onClick={() => window.print()}>
            {t('inspect.print')}
          </Button>
        </Modal>
      )}
      {paying && <Pay organisation={organisation} lease={lease} onClose={() => setPaying(false)} />}
    </section>
  );
}

function Pay({
  organisation,
  lease,
  onClose,
}: {
  organisation: string;
  lease: Lease;
  onClose: () => void;
}) {
  const key = useRef(crypto.randomUUID());

  return (
    <Modal open title={t('portal.pay')} onClose={onClose}>
      <ApiForm
        fields={[{ name: 'amount', label: t('billing.amount') }]}
        initial={{ amount: toDecimalString(lease.outstanding) }}
        schema={z.object({ amount: required })}
        submitLabel={t('portal.continueToPay')}
        onSubmit={async (values) => {
          const result = await unwrap(
            api.POST('/portal/tenant/checkouts', {
              params: {
                header: { ...inCompany(organisation), 'Idempotency-Key': key.current },
              },
              body: { lease_id: lease.id, amount: values.amount! },
            }),
          );
          if (result.data.url) window.location.assign(result.data.url);
          else onClose();
        }}
      />
    </Modal>
  );
}

function Requests({ organisation, leases }: { organisation: string; leases: Lease[] }) {
  const header = inCompany(organisation);
  const [adding, setAdding] = useState(false);
  const current = leases.filter((lease) => lease.status === 'active');
  const list = useQuery({
    queryKey: ['portal', organisation, 'requests'],
    queryFn: async () =>
      (await unwrap(api.GET('/portal/tenant/requests', { params: { header } }))).data,
  });

  return (
    <section className="space-y-2 print:hidden">
      <h2 className="text-lg font-semibold">{t('nav.maintenance')}</h2>
      {current.length > 0 && <Button onClick={() => setAdding(true)}>{t('maint.report')}</Button>}
      {list.isPending && <LoadingState />}
      {list.isError && (
        <ErrorState message={t('error.unexpected')} onRetry={() => void list.refetch()} />
      )}
      {list.data?.length === 0 && <EmptyState message={t('maint.noRequests')} />}
      <ul className="space-y-2">
        {list.data?.map((item) => (
          <li key={item.id} className={card}>
            <p className="font-medium">{item.title}</p>
            <p className="text-sm text-muted">
              {t(`maint.request.${item.status}`)}
              {item.visit_on && ` · ${t('portal.visit')} ${item.visit_on}`}
            </p>
          </li>
        ))}
      </ul>
      {adding && (
        <Report organisation={organisation} leases={current} onClose={() => setAdding(false)} />
      )}
    </section>
  );
}

function Report({
  organisation,
  leases,
  onClose,
}: {
  organisation: string;
  leases: Lease[];
  onClose: () => void;
}) {
  const client = useQueryClient();

  return (
    <Modal open title={t('maint.report')} onClose={onClose}>
      <ApiForm
        fields={[
          {
            name: 'lease_id',
            label: t('banking.property'),
            options: leases.map((lease) => ({
              value: lease.id,
              label: `${lease.property} · ${lease.unit}`,
            })),
          },
          { name: 'title', label: t('maint.title') },
          { name: 'description', label: t('billing.description') },
          { name: 'category', label: t('maint.category'), options: categoryOptions() },
          { name: 'priority', label: t('maint.priorityLabel'), options: priorityOptions() },
        ]}
        initial={{
          lease_id: leases[0]!.id,
          title: '',
          description: '',
          category: 'general',
          priority: 'normal',
        }}
        schema={z.object({
          lease_id: required,
          title: required,
          description: required,
          category: required,
          priority: required,
        })}
        submitLabel={t('maint.report')}
        onSubmit={async (values) => {
          await unwrap(
            api.POST('/portal/tenant/requests', {
              params: { header: inCompany(organisation) },
              body: {
                lease_id: values.lease_id!,
                title: values.title!,
                description: values.description!,
                category: values.category as Schemas['TenantRequest']['category'],
                priority: values.priority as Schemas['TenantRequest']['priority'],
              },
            }),
          );
          await client.invalidateQueries({ queryKey: ['portal', organisation] });
          onClose();
        }}
      />
    </Modal>
  );
}
