import { useQuery } from '@tanstack/react-query';
import { useState } from 'react';
import { z } from 'zod';
import { ApiForm } from '../../components/ui/ApiForm';
import { EmptyState, ErrorState, LoadingState } from '../../components/ui/states';
import { api, inCompany, unwrap } from '../../lib/api';
import { t } from '../../lib/i18n';
import { select, today, useRefresh } from '../accounting/shared';
import { useCompany } from '../company/session';
import { card, money, type ViewProps } from './shared';

export function Trust({ books }: ViewProps) {
  const { company } = useCompany();
  const list = useQuery({
    queryKey: [company.id, 'trust', books.id],
    queryFn: async () =>
      (
        await unwrap(
          api.GET('/trust-reconciliation', {
            params: { header: inCompany(company.id), query: { books_id: books.id } },
          }),
        )
      ).data,
  });

  if (list.isPending) return <LoadingState />;
  if (list.isError) {
    return <ErrorState message={t('error.unexpected')} onRetry={() => void list.refetch()} />;
  }
  if (list.data.length === 0) return <EmptyState message={t('banking.noMoney')} />;

  return (
    <div className="space-y-3">
      {list.data.map((position) => (
        <section key={position.currency} className={card}>
          <h3 className="font-semibold">
            {position.currency}: {t('banking.difference')} {money(position.difference)}
          </h3>
          {(['money', 'owed'] as const).map((side) => (
            <div key={side} className="mt-2">
              <p className="font-medium">{t(`banking.trust.${side}`)}</p>
              <ul className="text-sm">
                {position[side].map((row) => (
                  <li key={row.name} className="flex justify-between gap-3">
                    <span>{t(`banking.trustLine.${row.name}` as Parameters<typeof t>[0])}</span>
                    <span>{money(row.amount)}</span>
                  </li>
                ))}
              </ul>
            </div>
          ))}
        </section>
      ))}
    </div>
  );
}

export function OwnerStatement({ books }: ViewProps) {
  const { company } = useCompany();
  const header = inCompany(company.id);
  const [asked, setAsked] = useState({
    owner_id: '',
    from: `${today().slice(0, 7)}-01`,
    to: today(),
  });
  const owners = useQuery({
    queryKey: [company.id, 'owners', 'all'],
    queryFn: async () => (await unwrap(api.GET('/owners', { params: { header } }))).data,
  });
  const statement = useQuery({
    queryKey: [company.id, 'owner-statement', books.id, asked],
    enabled: asked.owner_id !== '',
    queryFn: async () =>
      (
        await unwrap(
          api.GET('/owner-statement', {
            params: { header, query: { books_id: books.id, ...asked } },
          }),
        )
      ).data,
  });

  if (owners.isPending) return <LoadingState />;
  if (owners.isError) {
    return <ErrorState message={t('error.unexpected')} onRetry={() => void owners.refetch()} />;
  }
  const field = (name: 'from' | 'to') => (
    <label className="block font-medium">
      {t(`billing.${name === 'from' ? 'from' : 'through'}`)}
      <input
        className={select}
        type="date"
        value={asked[name]}
        onChange={(event) => setAsked({ ...asked, [name]: event.target.value })}
      />
    </label>
  );

  return (
    <div className="space-y-3">
      <div className="max-w-sm space-y-2">
        <label className="block font-medium">
          {t('banking.owner')}
          <select
            className={select}
            value={asked.owner_id}
            onChange={(event) => setAsked({ ...asked, owner_id: event.target.value })}
          >
            <option value="">{t('billing.choose')}</option>
            {owners.data.map((owner) => (
              <option key={owner.id} value={owner.id}>
                {owner.name}
              </option>
            ))}
          </select>
        </label>
        {field('from')}
        {field('to')}
      </div>
      {statement.isError && (
        <ErrorState message={t('error.unexpected')} onRetry={() => void statement.refetch()} />
      )}
      {statement.data?.length === 0 && <EmptyState message={t('banking.noActivity')} />}
      {statement.data?.map((section) => (
        <section key={`${section.property}-${section.opening.currency}`} className={card}>
          <h3 className="font-semibold">
            {section.property} ({section.share_percent}%)
          </h3>
          <p>
            {t('banking.opening')} {money(section.opening)}
          </p>
          <ul className="text-sm">
            {section.entries.map((entry, index) => (
              <li key={index} className="flex justify-between gap-3">
                <span>
                  {entry.date} · {entry.description}
                </span>
                <span>{money(entry.amount)}</span>
              </li>
            ))}
          </ul>
          <p>
            {t('banking.closing')} {money(section.closing)}
          </p>
          <p className="font-medium">
            {t('banking.paidToOwner')} {money(section.paid_to_owner)}
          </p>
        </section>
      ))}
    </div>
  );
}

export function Revaluation({ books, manage }: ViewProps) {
  const { company } = useCompany();
  const refresh = useRefresh();
  const [lines, setLines] = useState<number>();
  const yesterday = new Date(Date.now() - 86_400_000).toISOString().slice(0, 10);

  return (
    <div className="max-w-sm space-y-3">
      <p className="text-sm text-muted">{t('banking.revaluationNote')}</p>
      {manage && (
        <ApiForm
          fields={[{ name: 'as_of', label: t('banking.asOf'), type: 'date' }]}
          initial={{ as_of: yesterday }}
          schema={z.object({ as_of: z.string().min(1, t('billing.required')) })}
          submitLabel={t('banking.revalue')}
          onSubmit={async (values) => {
            const result = await unwrap(
              api.POST('/revaluations', {
                params: { header: inCompany(company.id) },
                body: { books_id: books.id, as_of: values.as_of! },
              }),
            );
            setLines(result.data.lines);
            await refresh();
          }}
        />
      )}
      {lines !== undefined && (
        <p role="status">{t(lines === 0 ? 'banking.noChange' : 'banking.revalued')}</p>
      )}
    </div>
  );
}
