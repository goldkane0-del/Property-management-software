import { useState } from 'react';
import { z } from 'zod';
import { ApiForm } from '../../components/ui/ApiForm';
import { Button } from '../../components/ui/Button';
import { api, inCompany, unwrap, type Schemas } from '../../lib/api';
import { t } from '../../lib/i18n';
import { can, useCompany } from '../company/session';
import { NewCharge, RecordPayment, today, useRefresh } from './forms';
import { InvoiceList } from './InvoiceList';
import { PaymentList } from './PaymentList';

export function BillingPage() {
  const { company } = useCompany();
  const refresh = useRefresh();
  const [view, setView] = useState<'invoices' | 'payments'>('invoices');
  const [open, setOpen] = useState<'payment' | 'charge'>();
  const [result, setResult] = useState<Schemas['BillingRunResult']>();
  const manage = can(company, 'invoices.manage');
  const required = z.string().min(1, t('billing.required'));

  return (
    <div className="max-w-3xl space-y-4">
      <h1 className="text-2xl font-semibold">{t('nav.billing')}</h1>
      {manage && (
        <>
          <section className="max-w-sm space-y-2">
            <h2 className="font-semibold">{t('billing.run')}</h2>
            <p className="text-sm text-muted">{t('billing.runNote')}</p>
            <ApiForm
              fields={[
                { name: 'from', label: t('billing.from'), type: 'date' },
                { name: 'through', label: t('billing.through'), type: 'date' },
              ]}
              initial={{ from: `${today().slice(0, 8)}01`, through: today() }}
              schema={z.object({ from: required, through: required })}
              submitLabel={t('billing.run')}
              onSubmit={async (values) => {
                const sent = await unwrap(
                  api.POST('/billing-runs', {
                    params: { header: inCompany(company.id) },
                    body: values as { from: string; through: string },
                  }),
                );
                setResult(sent.data);
                await refresh();
              }}
            />
            {result && (
              <div role="status">
                <p>
                  {t('billing.created')}: {result.created}
                </p>
                <ul className="text-sm text-danger">
                  {[...new Set(result.skipped.map((item) => item.reason))].map((reason) => (
                    <li key={reason}>{reason}</li>
                  ))}
                </ul>
              </div>
            )}
          </section>
          <div className="flex flex-wrap gap-2">
            <Button onClick={() => setOpen('payment')}>{t('billing.recordPayment')}</Button>
            <Button variant="secondary" onClick={() => setOpen('charge')}>
              {t('billing.newCharge')}
            </Button>
          </div>
        </>
      )}
      <div className="flex gap-2">
        {(['invoices', 'payments'] as const).map((name) => (
          <Button
            key={name}
            variant={view === name ? 'primary' : 'secondary'}
            aria-pressed={view === name}
            onClick={() => setView(name)}
          >
            {t(`billing.view.${name}`)}
          </Button>
        ))}
      </div>
      {view === 'invoices' ? <InvoiceList /> : <PaymentList />}
      {open === 'payment' && <RecordPayment onClose={() => setOpen(undefined)} />}
      {open === 'charge' && <NewCharge onClose={() => setOpen(undefined)} />}
    </div>
  );
}
