import { useQuery } from '@tanstack/react-query';
import { useState } from 'react';
import { z } from 'zod';
import { ApiForm } from '../../components/ui/ApiForm';
import { Button } from '../../components/ui/Button';
import { Modal } from '../../components/ui/Modal';
import { EmptyState, ErrorState, LoadingState } from '../../components/ui/states';
import { api, inCompany, unwrap } from '../../lib/api';
import { t } from '../../lib/i18n';
import { useCompany } from '../company/session';
import { today, useRefresh, type ViewProps } from './shared';

const KINDS = ['standard', 'zero', 'exempt', 'withholding', 'reverse_charge'] as const;

export function RatesAndTax({ books, manage }: ViewProps) {
  const { company } = useCompany();
  const header = inCompany(company.id);
  const refresh = useRefresh();
  const [adding, setAdding] = useState<'rate' | 'code' | { codeId: string }>();
  const rates = useQuery({
    queryKey: [company.id, 'rates'],
    queryFn: async () => (await unwrap(api.GET('/exchange-rates', { params: { header } }))).data,
  });
  const codes = useQuery({
    queryKey: [company.id, 'tax-codes', books.id],
    queryFn: async () =>
      (
        await unwrap(
          api.GET('/books/{id}/tax-codes', { params: { header, path: { id: books.id } } }),
        )
      ).data,
  });
  const required = z.string().min(1, t('accounting.required'));
  const yesNo = [
    { value: 'no', label: t('accounting.no') },
    { value: 'yes', label: t('accounting.yes') },
  ];
  const done = async () => {
    await refresh();
    setAdding(undefined);
  };

  if (rates.isPending || codes.isPending) return <LoadingState />;
  if (rates.isError || codes.isError) {
    return (
      <ErrorState
        message={t('error.unexpected')}
        onRetry={() => void Promise.all([rates.refetch(), codes.refetch()])}
      />
    );
  }

  return (
    <div className="space-y-4">
      <section className="space-y-2">
        <h2 className="font-semibold">{t('accounting.exchangeRates')}</h2>
        {manage && <Button onClick={() => setAdding('rate')}>{t('accounting.addRate')}</Button>}
        {rates.data.length === 0 && <EmptyState message={t('accounting.noRates')} />}
        <ul className="divide-y divide-line">
          {rates.data.map((rate) => (
            <li key={rate.id} className="py-1">
              1 {rate.from_currency} = {Number(rate.rate)} {rate.to_currency} · {rate.rate_date} ·{' '}
              {t(`accounting.rateType.${rate.type}`)} · {rate.source}
            </li>
          ))}
        </ul>
      </section>
      <section className="space-y-2">
        <h2 className="font-semibold">{t('accounting.taxCodes')}</h2>
        {manage && <Button onClick={() => setAdding('code')}>{t('accounting.addTax')}</Button>}
        {codes.data.length === 0 && <EmptyState message={t('accounting.noTax')} />}
        <ul className="divide-y divide-line">
          {codes.data.map((code) => (
            <li key={code.id} className="space-y-1 py-2">
              <p>
                <strong>{code.code}</strong> {code.name} ·{' '}
                {t(`accounting.kind.${code.kind as (typeof KINDS)[number]}`)}
                {code.inclusive && ` · ${t('accounting.inclusive')}`}
                {code.compound && ` · ${t('accounting.compound')}`}
              </p>
              <p className="text-sm text-muted">
                {code.rates
                  .map((rate) => `${rate.rate_bps / 100}% ← ${rate.effective_from}`)
                  .join(', ') || t('accounting.noTaxRate')}
              </p>
              {manage && (
                <Button variant="secondary" onClick={() => setAdding({ codeId: code.id })}>
                  {t('accounting.addTaxRate')}
                </Button>
              )}
            </li>
          ))}
        </ul>
      </section>

      {adding === 'rate' && (
        <Modal open title={t('accounting.addRate')} onClose={() => setAdding(undefined)}>
          <ApiForm
            fields={[
              { name: 'from_currency', label: t('accounting.from') },
              { name: 'to_currency', label: t('accounting.to') },
              { name: 'rate', label: t('accounting.rate') },
              { name: 'rate_date', label: t('accounting.date'), type: 'date' },
              {
                name: 'type',
                label: t('accounting.typeLabel'),
                options: (['spot', 'closing', 'average'] as const).map((value) => ({
                  value,
                  label: t(`accounting.rateType.${value}`),
                })),
              },
              { name: 'source', label: t('accounting.source') },
            ]}
            initial={{
              from_currency: '',
              to_currency: books.base_currency,
              rate: '',
              rate_date: today(),
              type: 'spot',
              source: '',
            }}
            schema={z.object({
              from_currency: required,
              to_currency: required,
              rate: required,
              rate_date: required,
              type: required,
              source: required,
            })}
            submitLabel={t('company.save')}
            onSubmit={async (values) => {
              await unwrap(
                api.POST('/exchange-rates', {
                  params: { header },
                  body: {
                    ...(values as {
                      rate: string;
                      rate_date: string;
                      type: 'spot' | 'closing' | 'average';
                      source: string;
                    }),
                    from_currency: values.from_currency!.toUpperCase(),
                    to_currency: values.to_currency!.toUpperCase(),
                  },
                }),
              );
              await done();
            }}
          />
        </Modal>
      )}
      {adding === 'code' && (
        <Modal open title={t('accounting.addTax')} onClose={() => setAdding(undefined)}>
          <ApiForm
            fields={[
              { name: 'code', label: t('accounting.code') },
              { name: 'name', label: t('accounting.name') },
              {
                name: 'kind',
                label: t('accounting.typeLabel'),
                options: KINDS.map((value) => ({ value, label: t(`accounting.kind.${value}`) })),
              },
              { name: 'inclusive', label: t('accounting.inclusive'), options: yesNo },
              { name: 'compound', label: t('accounting.compound'), options: yesNo },
            ]}
            initial={{ code: '', name: '', kind: 'standard', inclusive: 'no', compound: 'no' }}
            schema={z.object({
              code: required,
              name: required,
              kind: required,
              inclusive: required,
              compound: required,
            })}
            submitLabel={t('company.save')}
            onSubmit={async (values) => {
              await unwrap(
                api.POST('/books/{id}/tax-codes', {
                  params: { header, path: { id: books.id } },
                  body: {
                    code: values.code!,
                    name: values.name!,
                    kind: values.kind as (typeof KINDS)[number],
                    inclusive: values.inclusive === 'yes',
                    compound: values.compound === 'yes',
                  },
                }),
              );
              await done();
            }}
          />
        </Modal>
      )}
      {typeof adding === 'object' && (
        <Modal open title={t('accounting.addTaxRate')} onClose={() => setAdding(undefined)}>
          <ApiForm
            fields={[
              { name: 'rate', label: t('accounting.percent') },
              { name: 'effective_from', label: t('accounting.effectiveFrom'), type: 'date' },
            ]}
            initial={{ rate: '', effective_from: today() }}
            schema={z.object({ rate: required, effective_from: required })}
            submitLabel={t('company.save')}
            onSubmit={async (values) => {
              await unwrap(
                api.POST('/books/{id}/tax-codes/{codeId}/rates', {
                  params: { header, path: { id: books.id, codeId: adding.codeId } },
                  body: values as { rate: string; effective_from: string },
                }),
              );
              await done();
            }}
          />
        </Modal>
      )}
    </div>
  );
}
