import { useQuery } from '@tanstack/react-query';
import { useRef, useState, type FormEvent } from 'react';
import { z } from 'zod';
import { ApiForm } from '../../components/ui/ApiForm';
import { Button } from '../../components/ui/Button';
import { Modal } from '../../components/ui/Modal';
import { Pager } from '../../components/ui/Pager';
import { EmptyState, ErrorState, LoadingState } from '../../components/ui/states';
import { TextField } from '../../components/ui/TextField';
import { api, ApiError, inCompany, unwrap } from '../../lib/api';
import { t } from '../../lib/i18n';
import { formatMoney } from '../../lib/money';
import { useCompany } from '../company/session';
import { select, today, useRefresh, type Books, type ViewProps } from './shared';

export function Journal({ books, manage }: ViewProps) {
  const { company } = useCompany();
  const header = inCompany(company.id);
  const refresh = useRefresh();
  const [page, setPage] = useState(1);
  const [account, setAccount] = useState('');
  const [adding, setAdding] = useState(false);
  const [reversing, setReversing] = useState<string>();
  const entries = useQuery({
    queryKey: [company.id, 'journal', books.id, account, page],
    queryFn: () =>
      unwrap(
        api.GET('/books/{id}/journal-entries', {
          params: {
            header,
            path: { id: books.id },
            query: { account_id: account || undefined, page },
          },
        }),
      ),
  });

  return (
    <div className="space-y-3">
      {manage && <Button onClick={() => setAdding(true)}>{t('accounting.newEntry')}</Button>}
      <label className="block max-w-sm font-medium">
        {t('accounting.filterAccount')}
        <select
          className={select}
          value={account}
          onChange={(event) => {
            setAccount(event.target.value);
            setPage(1);
          }}
        >
          <option value="">{t('accounting.allAccounts')}</option>
          {books.accounts.map((item) => (
            <option key={item.id} value={item.id}>
              {item.code} {item.name}
            </option>
          ))}
        </select>
      </label>

      {entries.isPending && <LoadingState />}
      {entries.isError && (
        <ErrorState message={t('error.unexpected')} onRetry={() => void entries.refetch()} />
      )}
      {entries.data?.total === 0 && <EmptyState message={t('accounting.noEntries')} />}
      <ul className="space-y-2">
        {entries.data?.data.map((entry) => (
          <li key={entry.id} className="rounded border border-line bg-surface p-3">
            <p className="font-medium">
              {entry.number} · {entry.date} · {entry.description}
            </p>
            {entry.reason && <p className="text-sm text-muted">{entry.reason}</p>}
            {entry.reversed && <p className="text-sm text-muted">{t('accounting.reversed')}</p>}
            <ul className="mt-1 text-sm">
              {entry.lines.map((line, index) => (
                <li key={index} className="flex flex-wrap justify-between gap-x-3">
                  <span>
                    {t(`accounting.side.${line.side}`)} · {line.account}
                  </span>
                  <span>
                    {formatMoney(line.amount, navigator.language)}
                    {line.amount.currency !== line.base.currency &&
                      ` (${formatMoney(line.base, navigator.language)})`}
                  </span>
                </li>
              ))}
            </ul>
            {manage && entry.source === 'manual' && !entry.reversed && (
              <Button variant="secondary" className="mt-2" onClick={() => setReversing(entry.id)}>
                {t('accounting.reverse')}
              </Button>
            )}
          </li>
        ))}
      </ul>
      {entries.data && <Pager page={page} lastPage={entries.data.last_page} onPage={setPage} />}

      {adding && (
        <Modal open title={t('accounting.newEntry')} onClose={() => setAdding(false)}>
          <EntryForm
            books={books}
            onPosted={async () => {
              await refresh();
              setAdding(false);
            }}
          />
        </Modal>
      )}
      {reversing && (
        <Modal open title={t('accounting.reverse')} onClose={() => setReversing(undefined)}>
          <ApiForm
            fields={[
              { name: 'date', label: t('accounting.date'), type: 'date' },
              { name: 'reason', label: t('accounting.reason') },
            ]}
            initial={{ date: today(), reason: '' }}
            schema={z.object({
              date: z.string().min(1, t('accounting.required')),
              reason: z.string().min(1, t('accounting.required')),
            })}
            submitLabel={t('accounting.reverse')}
            onSubmit={async (body) => {
              await unwrap(
                api.POST('/books/{id}/journal-entries/{entryId}/reverse', {
                  params: { header, path: { id: books.id, entryId: reversing } },
                  body: body as { date: string; reason: string },
                }),
              );
              await refresh();
              setReversing(undefined);
            }}
          />
        </Modal>
      )}
    </div>
  );
}

type Line = { account_id: string; side: 'debit' | 'credit'; amount: string };

const blank = (side: Line['side']): Line => ({ account_id: '', side, amount: '' });

function EntryForm({ books, onPosted }: { books: Books; onPosted: () => Promise<void> }) {
  const { company } = useCompany();
  const [date, setDate] = useState(today());
  const [description, setDescription] = useState('');
  const [currency, setCurrency] = useState(books.base_currency);
  const [lines, setLines] = useState<Line[]>([blank('debit'), blank('credit')]);
  const [failure, setFailure] = useState<string>();
  const [busy, setBusy] = useState(false);
  // One key for this form, so pressing twice or retrying posts once.
  const key = useRef(crypto.randomUUID());

  const change = (index: number, part: Partial<Line>) =>
    setLines((all) => all.map((line, i) => (i === index ? { ...line, ...part } : line)));

  const submit = async (event: FormEvent) => {
    event.preventDefault();
    setFailure(undefined);
    setBusy(true);
    try {
      await unwrap(
        api.POST('/books/{id}/journal-entries', {
          params: {
            header: { ...inCompany(company.id), 'Idempotency-Key': key.current },
            path: { id: books.id },
          },
          body: { date, description, currency: currency.toUpperCase(), lines },
        }),
      );
      await onPosted();
    } catch (error) {
      setFailure(
        error instanceof ApiError
          ? (Object.values(error.fields)[0]?.[0] ?? error.message)
          : t('error.unexpected'),
      );
      setBusy(false);
    }
  };

  return (
    <form noValidate onSubmit={submit} className="space-y-3">
      <TextField
        label={t('accounting.date')}
        type="date"
        value={date}
        onChange={(event) => setDate(event.target.value)}
      />
      <TextField
        label={t('accounting.description')}
        value={description}
        onChange={(event) => setDescription(event.target.value)}
      />
      <TextField
        label={t('accounting.currency')}
        value={currency}
        maxLength={3}
        onChange={(event) => setCurrency(event.target.value)}
      />
      {lines.map((line, index) => (
        <fieldset key={index} className="space-y-2 rounded border border-line p-2">
          <legend className="px-1 text-sm">
            {t('accounting.line')} {index + 1}
          </legend>
          <label className="block font-medium">
            {t('accounting.account')}
            <select
              className={select}
              value={line.account_id}
              onChange={(event) => change(index, { account_id: event.target.value })}
            >
              <option value="">{t('accounting.choose')}</option>
              {books.accounts
                .filter((item) => !item.archived)
                .map((item) => (
                  <option key={item.id} value={item.id}>
                    {item.code} {item.name}
                  </option>
                ))}
            </select>
          </label>
          <label className="block font-medium">
            {t('accounting.sideLabel')}
            <select
              className={select}
              value={line.side}
              onChange={(event) => change(index, { side: event.target.value as Line['side'] })}
            >
              <option value="debit">{t('accounting.side.debit')}</option>
              <option value="credit">{t('accounting.side.credit')}</option>
            </select>
          </label>
          <TextField
            label={t('accounting.amount')}
            inputMode="decimal"
            value={line.amount}
            onChange={(event) => change(index, { amount: event.target.value })}
          />
        </fieldset>
      ))}
      <Button
        type="button"
        variant="secondary"
        onClick={() => setLines([...lines, blank('debit')])}
      >
        {t('accounting.addLine')}
      </Button>
      {failure && (
        <p role="alert" className="text-danger">
          {failure}
        </p>
      )}
      <Button type="submit" disabled={busy}>
        {t('accounting.post')}
      </Button>
    </form>
  );
}
