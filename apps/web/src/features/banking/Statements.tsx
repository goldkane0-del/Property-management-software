import { useQuery } from '@tanstack/react-query';
import { useState } from 'react';
import { Button } from '../../components/ui/Button';
import { EmptyState, ErrorState, LoadingState } from '../../components/ui/states';
import { api, inCompany, unwrap } from '../../lib/api';
import { t } from '../../lib/i18n';
import { select, today, useRefresh } from '../accounting/shared';
import { useCompany } from '../company/session';
import { card, money, useAttempt, type ViewProps } from './shared';

export function Statements({ books, manage }: ViewProps) {
  const { company } = useCompany();
  const header = inCompany(company.id);
  const [open, setOpen] = useState<string>();
  const list = useQuery({
    queryKey: [company.id, 'statements', books.id],
    queryFn: async () =>
      (
        await unwrap(
          api.GET('/bank-statements', { params: { header, query: { books_id: books.id } } }),
        )
      ).data,
  });

  if (list.isPending) return <LoadingState />;
  if (list.isError) {
    return <ErrorState message={t('error.unexpected')} onRetry={() => void list.refetch()} />;
  }
  if (open) return <Statement id={open} manage={manage} onClose={() => setOpen(undefined)} />;

  return (
    <div className="space-y-3">
      {manage && <NewStatement books={books} onAdded={setOpen} />}
      {list.data.length === 0 && <EmptyState message={t('banking.noStatements')} />}
      <ul className="space-y-2">
        {list.data.map((row) => (
          <li key={row.id} className={card}>
            <p className="font-medium">
              {row.account} · {row.date} · {money(row.closing_balance)}
            </p>
            <p className="text-sm">
              {t(row.reconciled ? 'banking.reconciled' : 'banking.notReconciled')}
            </p>
            <Button variant="secondary" onClick={() => setOpen(row.id)}>
              {t('banking.open')}
            </Button>
          </li>
        ))}
      </ul>
    </div>
  );
}

function NewStatement({
  books,
  onAdded,
}: {
  books: ViewProps['books'];
  onAdded: (id: string) => void;
}) {
  const { company } = useCompany();
  const refresh = useRefresh();
  const { attempt, alert } = useAttempt(refresh);
  const banks = books.accounts.filter((account) => account.type === 'asset' && !account.archived);
  const [form, setForm] = useState({
    account_id: banks[0]?.id ?? '',
    currency: books.base_currency,
    date: today(),
    closing_balance: '',
    lines: '',
  });
  const field = (name: keyof typeof form, label: string, type = 'text') => (
    <label className="block font-medium">
      {label}
      <input
        className={select}
        type={type}
        value={form[name]}
        onChange={(event) => setForm({ ...form, [name]: event.target.value })}
      />
    </label>
  );

  return (
    <form
      className="max-w-sm space-y-2"
      onSubmit={(event) => {
        event.preventDefault();
        void attempt(async () => {
          const result = await unwrap(
            api.POST('/bank-statements', {
              params: { header: inCompany(company.id) },
              body: { books_id: books.id, ...form },
            }),
          );
          onAdded(result.data.id);
        });
      }}
    >
      <label className="block font-medium">
        {t('banking.bankAccount')}
        <select
          className={select}
          value={form.account_id}
          onChange={(event) => setForm({ ...form, account_id: event.target.value })}
        >
          {banks.map((account) => (
            <option key={account.id} value={account.id}>
              {account.name}
            </option>
          ))}
        </select>
      </label>
      {field('currency', t('banking.currency'))}
      {field('date', t('banking.statementDate'), 'date')}
      {field('closing_balance', t('banking.closingBalance'))}
      <label className="block font-medium">
        {t('banking.statementLines')}
        <textarea
          className={select}
          rows={6}
          value={form.lines}
          placeholder="2027-03-05,1500.00,Rent"
          onChange={(event) => setForm({ ...form, lines: event.target.value })}
        />
      </label>
      <Button type="submit">{t('banking.addStatement')}</Button>
      {alert}
    </form>
  );
}

function Statement({ id, manage, onClose }: { id: string; manage: boolean; onClose: () => void }) {
  const { company } = useCompany();
  const header = inCompany(company.id);
  const refresh = useRefresh();
  const { attempt, alert } = useAttempt(refresh);
  const detail = useQuery({
    queryKey: [company.id, 'statement', id],
    queryFn: async () =>
      (await unwrap(api.GET('/bank-statements/{id}', { params: { header, path: { id } } }))).data,
  });

  if (detail.isPending) return <LoadingState />;
  if (detail.isError) {
    return <ErrorState message={t('error.unexpected')} onRetry={() => void detail.refetch()} />;
  }
  const data = detail.data;
  const match = (lineId: string, journalLine: string | null) =>
    attempt(() =>
      unwrap(
        api.PUT('/bank-statements/{id}/lines/{lineId}', {
          params: { header, path: { id, lineId } },
          body: { journal_line_id: journalLine },
        }),
      ),
    );
  const editable = manage && !data.reconciled;

  return (
    <div className="space-y-3">
      <Button variant="secondary" onClick={onClose}>
        {t('banking.back')}
      </Button>
      <p className={card}>
        {t('banking.closingBalance')} {money(data.closing_balance)} · {t('banking.bookBalance')}{' '}
        {money(data.book_balance)} · {t('banking.difference')} {money(data.difference)}
      </p>
      {alert}
      <ul className="space-y-2">
        {data.lines.map((line) => (
          <li key={line.id} className={card}>
            <p>
              {line.date} · {line.description} · {money(line.amount)}
            </p>
            {line.matched ? (
              <p className="text-sm">
                {t('banking.matched')}{' '}
                {editable && (
                  <button
                    type="button"
                    className="underline"
                    onClick={() => void match(line.id, null)}
                  >
                    {t('banking.unmatch')}
                  </button>
                )}
              </p>
            ) : (
              editable && (
                <label className="block text-sm">
                  {t('banking.matchWith')}
                  <select
                    className={select}
                    value=""
                    onChange={(event) => void match(line.id, event.target.value)}
                  >
                    <option value="">{t('billing.choose')}</option>
                    {data.unmatched
                      .filter((item) => item.amount.amount === line.amount.amount)
                      .map((item) => (
                        <option key={item.id} value={item.id}>
                          {item.date} · {item.description}
                        </option>
                      ))}
                  </select>
                </label>
              )
            )}
          </li>
        ))}
      </ul>
      {editable && (
        <Button
          onClick={() =>
            void attempt(() =>
              unwrap(
                api.POST('/bank-statements/{id}/complete', { params: { header, path: { id } } }),
              ),
            )
          }
        >
          {t('banking.complete')}
        </Button>
      )}
      {data.reconciled && <p>{t('banking.reconciled')}</p>}
    </div>
  );
}
