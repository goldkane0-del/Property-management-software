import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import { Button } from '../../components/ui/Button';
import { EmptyState, ErrorState, LoadingState } from '../../components/ui/states';
import { api, ApiError, inCompany, unwrap } from '../../lib/api';
import { t } from '../../lib/i18n';
import { can, useCompany } from '../company/session';
import { Accounts } from './Accounts';
import { Gateways } from './Gateways';
import { Journal } from './Journal';
import { Periods } from './Periods';
import { RatesAndTax } from './RatesAndTax';
import { Rules } from './Rules';

const VIEWS = ['journal', 'accounts', 'periods', 'rates', 'rules', 'gateways'] as const;

export function AccountingPage() {
  const { company } = useCompany();
  const header = inCompany(company.id);
  const client = useQueryClient();
  const [chosen, setChosen] = useState<string>();
  const [view, setView] = useState<(typeof VIEWS)[number]>('journal');
  const [failure, setFailure] = useState<string>();
  const list = useQuery({
    queryKey: [company.id, 'books'],
    queryFn: async () => (await unwrap(api.GET('/books', { params: { header } }))).data,
  });
  const entity = list.data?.find((item) => item.legal_entity_id === chosen) ?? list.data?.[0];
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
  if (!entity) return <EmptyState message={t('accounting.noEntity')} />;
  const manage = can(company, 'ledger.manage');

  const setUp = async () => {
    setFailure(undefined);
    try {
      await unwrap(
        api.POST('/books', {
          params: { header },
          body: { legal_entity_id: entity.legal_entity_id },
        }),
      );
      await client.invalidateQueries({ queryKey: [company.id, 'books'] });
    } catch (error) {
      setFailure(error instanceof ApiError ? error.message : t('error.unexpected'));
    }
  };

  return (
    <div className="space-y-4">
      <h1 className="text-2xl font-semibold">{t('nav.accounting')}</h1>
      <p className="rounded border border-line bg-surface p-3 text-sm">{t('accounting.review')}</p>
      <label className="block max-w-sm font-medium">
        {t('accounting.entity')}
        <select
          className="mt-1 block w-full rounded border border-line bg-surface p-2 font-normal"
          value={entity.legal_entity_id}
          onChange={(event) => setChosen(event.target.value)}
        >
          {list.data.map((item) => (
            <option key={item.legal_entity_id} value={item.legal_entity_id}>
              {item.name}
            </option>
          ))}
        </select>
      </label>

      {!entity.books && (
        <div className="space-y-2">
          <EmptyState message={t('accounting.notSetUp')} />
          {manage && <Button onClick={() => void setUp()}>{t('accounting.setUp')}</Button>}
          {failure && (
            <p role="alert" className="text-danger">
              {failure}
            </p>
          )}
        </div>
      )}

      {entity.books && (
        <>
          <div className="flex flex-wrap gap-2">
            {VIEWS.map((name) => (
              <Button
                key={name}
                variant={view === name ? 'primary' : 'secondary'}
                aria-pressed={view === name}
                onClick={() => setView(name)}
              >
                {t(`accounting.view.${name}`)}
              </Button>
            ))}
          </div>
          {books.isPending && <LoadingState />}
          {books.isError && (
            <ErrorState message={t('error.unexpected')} onRetry={() => void books.refetch()} />
          )}
          {books.data && (
            <div key={books.data.id}>
              {view === 'journal' && <Journal books={books.data} manage={manage} />}
              {view === 'accounts' && <Accounts books={books.data} manage={manage} />}
              {view === 'periods' && <Periods books={books.data} manage={manage} />}
              {view === 'rates' && <RatesAndTax books={books.data} manage={manage} />}
              {view === 'rules' && <Rules books={books.data} manage={manage} />}
              {view === 'gateways' && <Gateways books={books.data} manage={manage} />}
            </div>
          )}
        </>
      )}
    </div>
  );
}
