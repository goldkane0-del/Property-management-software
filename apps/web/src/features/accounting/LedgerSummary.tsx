import { useQuery } from '@tanstack/react-query';
import { Link } from 'react-router';
import { ErrorState, LoadingState } from '../../components/ui/states';
import { api, inCompany, unwrap } from '../../lib/api';
import { t } from '../../lib/i18n';
import { formatMoney } from '../../lib/money';
import { useCompany } from '../company/session';

// What an accountant looks at first. Liabilities are credit balances, so their sign is turned.
const FIGURES = [
  { role: 'trust_bank', sign: 1 },
  { role: 'operating_bank', sign: 1 },
  { role: 'tenant_receivable', sign: 1 },
  { role: 'owner_funds', sign: -1 },
  { role: 'deposits_held', sign: -1 },
  { role: 'accounts_payable', sign: -1 },
] as const;

/** Balances read from the ledger for every set of books. */
export function LedgerSummary() {
  const { company } = useCompany();
  const header = inCompany(company.id);
  const list = useQuery({
    queryKey: [company.id, 'books'],
    queryFn: async () => (await unwrap(api.GET('/books', { params: { header } }))).data,
  });

  if (list.isPending) return <LoadingState />;
  if (list.isError) {
    return <ErrorState message={t('error.unexpected')} onRetry={() => void list.refetch()} />;
  }

  return (
    <section className="space-y-3">
      <h2 className="text-lg font-semibold">{t('accounting.summary')}</h2>
      {list.data.every((entity) => !entity.books) && (
        <p>
          <Link className="underline" to="/accounting">
            {t('accounting.setUpPrompt')}
          </Link>
        </p>
      )}
      {list.data.map(
        (entity) =>
          entity.books && (
            <EntityFigures key={entity.books.id} id={entity.books.id} name={entity.name} />
          ),
      )}
    </section>
  );
}

function EntityFigures({ id, name }: { id: string; name: string }) {
  const { company } = useCompany();
  const books = useQuery({
    queryKey: [company.id, 'books', id],
    queryFn: async () =>
      (
        await unwrap(
          api.GET('/books/{id}', { params: { header: inCompany(company.id), path: { id } } }),
        )
      ).data,
  });

  if (books.isPending) return <LoadingState />;
  if (books.isError) {
    return <ErrorState message={t('error.unexpected')} onRetry={() => void books.refetch()} />;
  }

  return (
    <div>
      <h3 className="font-medium">{name}</h3>
      <dl className="mt-1 grid gap-2 sm:grid-cols-3">
        {FIGURES.map(({ role, sign }) => {
          const mapped = books.data.mappings.find((mapping) => mapping.role === role)?.account_id;
          const account = books.data.accounts.find((candidate) => candidate.id === mapped);
          if (!account) return null;
          return (
            <div key={role} className="rounded border border-line bg-surface p-3">
              <dt className="text-sm text-muted">{account.name}</dt>
              <dd className="text-lg font-semibold">
                {formatMoney(
                  { ...account.balance, amount: sign * account.balance.amount || 0 },
                  navigator.language,
                )}
              </dd>
            </div>
          );
        })}
      </dl>
      <TrustStatus id={id} />
    </div>
  );
}

/** Whether money held for others matches what is owed to them. */
function TrustStatus({ id }: { id: string }) {
  const { company } = useCompany();
  const trust = useQuery({
    queryKey: [company.id, 'trust', id],
    queryFn: async () =>
      (
        await unwrap(
          api.GET('/trust-reconciliation', {
            params: { header: inCompany(company.id), query: { books_id: id } },
          }),
        )
      ).data,
  });
  if (!Array.isArray(trust.data) || trust.data.length === 0) return null;
  const out = trust.data.filter((position) => position.difference.amount !== 0);

  return (
    <p className="mt-2">
      <Link className="underline" to="/banking">
        {out.length === 0
          ? t('accounting.trustAgrees')
          : `${t('accounting.trustDiffers')} ${out
              .map((position) => formatMoney(position.difference, navigator.language))
              .join(', ')}`}
      </Link>
    </p>
  );
}
