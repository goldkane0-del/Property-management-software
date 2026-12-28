import { useQuery } from '@tanstack/react-query';
import { useRef, useState } from 'react';
import { z } from 'zod';
import { ApiForm } from '../../components/ui/ApiForm';
import { Button } from '../../components/ui/Button';
import { Modal } from '../../components/ui/Modal';
import { Pager } from '../../components/ui/Pager';
import { EmptyState, ErrorState, LoadingState } from '../../components/ui/states';
import { api, inCompany, unwrap, type Schemas } from '../../lib/api';
import { t } from '../../lib/i18n';
import { toDecimalString } from '../../lib/money';
import { today, useRefresh } from '../accounting/shared';
import { useCompany } from '../company/session';
import { card, money, useAttempt, type ViewProps } from './shared';

const required = z.string().min(1, t('billing.required'));

export function Bills({ books, manage }: ViewProps) {
  const { company } = useCompany();
  const header = inCompany(company.id);
  const refresh = useRefresh();
  const { attempt, alert } = useAttempt(refresh);
  const [page, setPage] = useState(1);
  const [adding, setAdding] = useState(false);
  const [paying, setPaying] = useState<Schemas['Bill']>();
  const list = useQuery({
    queryKey: [company.id, 'bills', books.id, page],
    queryFn: () =>
      unwrap(api.GET('/bills', { params: { header, query: { books_id: books.id, page } } })),
  });

  if (list.isPending) return <LoadingState />;
  if (list.isError) {
    return <ErrorState message={t('error.unexpected')} onRetry={() => void list.refetch()} />;
  }

  return (
    <div className="space-y-3">
      {manage && <Button onClick={() => setAdding(true)}>{t('banking.newBill')}</Button>}
      {alert}
      {list.data.total === 0 && <EmptyState message={t('banking.noBills')} />}
      <ul className="space-y-2">
        {list.data.data.map((bill) => (
          <li key={bill.id} className={card}>
            <p className="flex flex-wrap justify-between gap-x-3 font-medium">
              <span>
                {bill.payee} · {bill.description}
              </span>
              <span>{money(bill.amount)}</span>
            </p>
            <p className="text-sm">
              {t(`banking.bill.${bill.status}`)} · {t('billing.dueOn')} {bill.due_on} ·{' '}
              {t(bill.managed ? 'banking.forOwner' : 'banking.forCompany')}
            </p>
            {manage && bill.status === 'open' && (
              <div className="mt-2 flex flex-wrap gap-2">
                <Button variant="secondary" onClick={() => setPaying(bill)}>
                  {t('banking.pay')}
                </Button>
                {bill.outstanding.amount === bill.amount.amount && (
                  <Button
                    variant="secondary"
                    onClick={() =>
                      void attempt(() =>
                        unwrap(
                          api.POST('/bills/{id}/void', {
                            params: { header, path: { id: bill.id } },
                            body: { reason: t('banking.enteredByMistake') },
                          }),
                        ),
                      )
                    }
                  >
                    {t('banking.void')}
                  </Button>
                )}
              </div>
            )}
          </li>
        ))}
      </ul>
      <Pager page={page} lastPage={list.data.last_page} onPage={setPage} />
      {adding && <NewBill books={books} onClose={() => setAdding(false)} />}
      {paying && <PayBill bill={paying} onClose={() => setPaying(undefined)} />}
    </div>
  );
}

function NewBill({ books, onClose }: { books: ViewProps['books']; onClose: () => void }) {
  const { company } = useCompany();
  const header = inCompany(company.id);
  const refresh = useRefresh();
  const key = useRef(crypto.randomUUID());
  const properties = useQuery({
    queryKey: [company.id, 'properties', 'all'],
    queryFn: async () => (await unwrap(api.GET('/properties', { params: { header } }))).data,
  });
  const expenses = books.accounts.filter(
    (account) => account.type === 'expense' && !account.archived,
  );

  return (
    <Modal open title={t('banking.newBill')} onClose={onClose}>
      {properties.isPending && <LoadingState />}
      {properties.isError && (
        <ErrorState message={t('error.unexpected')} onRetry={() => void properties.refetch()} />
      )}
      {properties.data && (
        <ApiForm
          fields={[
            { name: 'payee', label: t('banking.payee') },
            { name: 'description', label: t('billing.description') },
            { name: 'amount', label: t('billing.amount') },
            {
              name: 'property_id',
              label: t('banking.property'),
              options: [
                { value: '', label: t('banking.noProperty') },
                ...properties.data.map((item) => ({ value: item.id, label: item.name })),
              ],
            },
            {
              name: 'account_id',
              label: t('banking.expenseAccount'),
              options: [
                { value: '', label: t('billing.choose') },
                ...expenses.map((item) => ({ value: item.id, label: item.name })),
              ],
            },
            { name: 'issued_on', label: t('banking.issuedOn'), type: 'date' },
            { name: 'due_on', label: t('billing.dueOn'), type: 'date' },
            { name: 'reference', label: t('billing.reference') },
          ]}
          initial={{
            payee: '',
            description: '',
            amount: '',
            property_id: '',
            account_id: '',
            issued_on: today(),
            due_on: today(),
            reference: '',
          }}
          schema={z.object({
            payee: required,
            description: required,
            amount: required,
            property_id: z.string(),
            account_id: z.string(),
            issued_on: required,
            due_on: required,
            reference: z.string(),
          })}
          submitLabel={t('banking.saveBill')}
          onSubmit={async (values) => {
            await unwrap(
              api.POST('/bills', {
                params: { header: { ...header, 'Idempotency-Key': key.current } },
                body: {
                  books_id: books.id,
                  payee: values.payee!,
                  description: values.description!,
                  amount: values.amount!,
                  property_id: values.property_id || null,
                  account_id: values.account_id || null,
                  issued_on: values.issued_on!,
                  due_on: values.due_on!,
                  reference: values.reference || null,
                },
              }),
            );
            await refresh();
            onClose();
          }}
        />
      )}
    </Modal>
  );
}

function PayBill({ bill, onClose }: { bill: Schemas['Bill']; onClose: () => void }) {
  const { company } = useCompany();
  const refresh = useRefresh();
  const key = useRef(crypto.randomUUID());

  return (
    <Modal open title={t('banking.pay')} onClose={onClose}>
      <p className="text-sm text-muted">{t('banking.paidAtBank')}</p>
      <ApiForm
        fields={[
          { name: 'amount', label: t('billing.amount') },
          { name: 'date', label: t('billing.date'), type: 'date' },
        ]}
        initial={{ amount: toDecimalString(bill.outstanding), date: today() }}
        schema={z.object({ amount: required, date: required })}
        submitLabel={t('banking.recordPayment')}
        onSubmit={async (values) => {
          await unwrap(
            api.POST('/bills/{id}/payments', {
              params: {
                header: { ...inCompany(company.id), 'Idempotency-Key': key.current },
                path: { id: bill.id },
              },
              body: values as { amount: string; date: string },
            }),
          );
          await refresh();
          onClose();
        }}
      />
    </Modal>
  );
}
