import { useState } from 'react';
import { z } from 'zod';
import { ApiForm } from '../../components/ui/ApiForm';
import { Button } from '../../components/ui/Button';
import { Modal } from '../../components/ui/Modal';
import { api, inCompany, unwrap, type Schemas } from '../../lib/api';
import { t } from '../../lib/i18n';
import { useCompany } from '../company/session';
import { today, useRefresh, type ViewProps } from './shared';

type Rule = Schemas['BooksDetail']['rules'][number];
type Mapping = Schemas['BooksDetail']['mappings'][number];

const readable = (code: string) => code.replaceAll('_', ' ').replaceAll('.', ': ');

/** The accounting profile, which account plays each role, and what each event posts. */
export function Rules({ books, manage }: ViewProps) {
  const { company } = useCompany();
  const header = inCompany(company.id);
  const refresh = useRefresh();
  const [mapping, setMapping] = useState<Mapping>();
  const [rule, setRule] = useState<Rule>();
  const required = z.string().min(1, t('accounting.required'));
  const roles = books.mappings.map(({ role }) => ({ value: role, label: readable(role) }));
  const accountName = (id: string) => {
    const account = books.accounts.find((item) => item.id === id);
    return account ? `${account.code} ${account.name}` : '';
  };

  return (
    <div className="space-y-4">
      {manage && (
        <section className="max-w-sm space-y-2">
          <h2 className="font-semibold">{t('accounting.profile')}</h2>
          <ApiForm
            fields={[
              {
                name: 'fiscal_year_start_month',
                label: t('accounting.yearStart'),
                options: Array.from({ length: 12 }, (_, month) => ({
                  value: String(month + 1),
                  label: new Date(2000, month, 1).toLocaleString(navigator.language, {
                    month: 'long',
                  }),
                })),
              },
              {
                name: 'rounding',
                label: t('accounting.rounding'),
                options: [
                  { value: 'half_up', label: t('accounting.halfUp') },
                  { value: 'half_even', label: t('accounting.halfEven') },
                ],
              },
              { name: 'journal_prefix', label: t('accounting.prefix') },
            ]}
            initial={{
              fiscal_year_start_month: String(books.fiscal_year_start_month),
              rounding: books.rounding,
              journal_prefix: books.journal_prefix,
            }}
            schema={z.object({
              fiscal_year_start_month: required,
              rounding: required,
              journal_prefix: required,
            })}
            submitLabel={t('company.save')}
            onSubmit={async (values) => {
              await unwrap(
                api.PATCH('/books/{id}', {
                  params: { header, path: { id: books.id } },
                  body: {
                    fiscal_year_start_month: Number(values.fiscal_year_start_month),
                    rounding: values.rounding as 'half_up' | 'half_even',
                    journal_prefix: values.journal_prefix!,
                  },
                }),
              );
              await refresh();
            }}
          />
        </section>
      )}
      <section>
        <h2 className="font-semibold">{t('accounting.roles')}</h2>
        <ul className="divide-y divide-line">
          {books.mappings.map((item) => (
            <li key={item.role} className="flex flex-wrap items-center justify-between gap-2 py-1">
              <span>
                {readable(item.role)}: {accountName(item.account_id)}
              </span>
              {manage && (
                <Button variant="secondary" onClick={() => setMapping(item)}>
                  {t('accounting.change')}
                </Button>
              )}
            </li>
          ))}
        </ul>
      </section>
      <section>
        <h2 className="font-semibold">{t('accounting.postingRules')}</h2>
        <p className="text-sm text-muted">{t('accounting.rulesNote')}</p>
        <ul className="divide-y divide-line">
          {books.rules.map((item) => (
            <li key={item.event} className="flex flex-wrap items-center justify-between gap-2 py-1">
              <span>
                <strong>{readable(item.event)}</strong>
                <span className="block text-sm">
                  {t('accounting.side.debit')} {readable(item.debit_role)} ·{' '}
                  {t('accounting.side.credit')} {readable(item.credit_role)}
                </span>
              </span>
              {manage && (
                <Button variant="secondary" onClick={() => setRule(item)}>
                  {t('accounting.change')}
                </Button>
              )}
            </li>
          ))}
        </ul>
      </section>

      {mapping && (
        <Modal open title={readable(mapping.role)} onClose={() => setMapping(undefined)}>
          <ApiForm
            fields={[
              {
                name: 'account_id',
                label: t('accounting.account'),
                options: books.accounts
                  .filter((item) => !item.archived)
                  .map((item) => ({ value: item.id, label: `${item.code} ${item.name}` })),
              },
              { name: 'effective_from', label: t('accounting.effectiveFrom'), type: 'date' },
            ]}
            initial={{ account_id: mapping.account_id, effective_from: today() }}
            schema={z.object({ account_id: required, effective_from: required })}
            submitLabel={t('company.save')}
            onSubmit={async (values) => {
              await unwrap(
                api.PUT('/books/{id}/mappings', {
                  params: { header, path: { id: books.id } },
                  body: {
                    role: mapping.role,
                    account_id: values.account_id!,
                    effective_from: values.effective_from!,
                  },
                }),
              );
              await refresh();
              setMapping(undefined);
            }}
          />
        </Modal>
      )}
      {rule && (
        <Modal open title={readable(rule.event)} onClose={() => setRule(undefined)}>
          <ApiForm
            fields={[
              { name: 'debit_role', label: t('accounting.side.debit'), options: roles },
              { name: 'credit_role', label: t('accounting.side.credit'), options: roles },
              { name: 'effective_from', label: t('accounting.effectiveFrom'), type: 'date' },
            ]}
            initial={{
              debit_role: rule.debit_role,
              credit_role: rule.credit_role,
              effective_from: today(),
            }}
            schema={z.object({
              debit_role: required,
              credit_role: required,
              effective_from: required,
            })}
            submitLabel={t('company.save')}
            onSubmit={async (values) => {
              await unwrap(
                api.PUT('/books/{id}/posting-rules', {
                  params: { header, path: { id: books.id } },
                  body: {
                    event: rule.event,
                    debit_role: values.debit_role!,
                    credit_role: values.credit_role!,
                    effective_from: values.effective_from!,
                  },
                }),
              );
              await refresh();
              setRule(undefined);
            }}
          />
        </Modal>
      )}
    </div>
  );
}
