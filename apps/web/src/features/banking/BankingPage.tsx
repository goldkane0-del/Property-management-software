import { useQuery } from '@tanstack/react-query';
import { useState } from 'react';
import { Button } from '../../components/ui/Button';
import { EmptyState, ErrorState, LoadingState } from '../../components/ui/states';
import { api, inCompany, unwrap } from '../../lib/api';
import { t } from '../../lib/i18n';
import { select } from '../accounting/shared';
import { can, useCompany } from '../company/session';
import { Bills } from './Bills';
import { Distributions } from './Distributions';
import { Fees } from './Fees';
import { Payouts } from './Payouts';
import { OwnerStatement, Revaluation, Trust } from './Reports';
import { Statements } from './Statements';

const VIEWS = {
  trust: Trust,
  bills: Bills,
  fees: Fees,
  distributions: Distributions,
  payouts: Payouts,
  statements: Statements,
  owner: OwnerStatement,
  revaluation: Revaluation,
} as const;

export function BankingPage() {
  const { company } = useCompany();
  const header = inCompany(company.id);
  const [chosen, setChosen] = useState<string>();
  const [view, setView] = useState<keyof typeof VIEWS>('trust');
  const list = useQuery({
    queryKey: [company.id, 'books'],
    queryFn: async () => (await unwrap(api.GET('/books', { params: { header } }))).data,
  });
  const set = list.data?.filter((entity) => entity.books) ?? [];
  const entity = set.find((item) => item.legal_entity_id === chosen) ?? set[0];
  const id = entity?.books?.id;
  const books = useQuery({
    queryKey: [company.id, 'books', id],
    queryFn: async () =>
      (await unwrap(api.GET('/books/{id}', { params: { header, path: { id: id! } } }))).data,
    enabled: id !== undefined,
  });

  if (list.isPending) return <LoadingState />;
  if (list.isError) {
    return <ErrorState message={t('error.unexpected')} onRetry={() => void list.refetch()} />;
  }
  if (!entity) return <EmptyState message={t('accounting.notSetUp')} />;
  const View = VIEWS[view];

  return (
    <div className="space-y-4">
      <h1 className="text-2xl font-semibold">{t('nav.banking')}</h1>
      <p className="rounded border border-line bg-surface p-3 text-sm">{t('accounting.review')}</p>
      <label className="block max-w-sm font-medium">
        {t('accounting.entity')}
        <select
          className={select}
          value={entity.legal_entity_id}
          onChange={(event) => setChosen(event.target.value)}
        >
          {set.map((item) => (
            <option key={item.legal_entity_id} value={item.legal_entity_id}>
              {item.name}
            </option>
          ))}
        </select>
      </label>
      <div className="flex flex-wrap gap-2">
        {(Object.keys(VIEWS) as (keyof typeof VIEWS)[]).map((name) => (
          <Button
            key={name}
            variant={view === name ? 'primary' : 'secondary'}
            aria-pressed={view === name}
            onClick={() => setView(name)}
          >
            {t(`banking.view.${name}`)}
          </Button>
        ))}
      </div>
      {books.isPending && <LoadingState />}
      {books.isError && (
        <ErrorState message={t('error.unexpected')} onRetry={() => void books.refetch()} />
      )}
      {books.data && (
        <View
          key={`${books.data.id}-${view}`}
          books={books.data}
          manage={can(company, 'ledger.manage')}
        />
      )}
    </div>
  );
}
