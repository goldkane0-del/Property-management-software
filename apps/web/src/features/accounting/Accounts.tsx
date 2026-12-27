import { useState } from 'react';
import { z } from 'zod';
import { ApiForm } from '../../components/ui/ApiForm';
import { Button } from '../../components/ui/Button';
import { Modal } from '../../components/ui/Modal';
import { api, inCompany, unwrap, type Schemas } from '../../lib/api';
import { t } from '../../lib/i18n';
import { formatMoney } from '../../lib/money';
import { useCompany } from '../company/session';
import { useRefresh, type ViewProps } from './shared';

const TYPES = ['asset', 'liability', 'equity', 'income', 'expense'] as const;
type Account = Schemas['BooksDetail']['accounts'][number];

export function Accounts({ books, manage }: ViewProps) {
  const { company } = useCompany();
  const header = inCompany(company.id);
  const refresh = useRefresh();
  const [editing, setEditing] = useState<Account | 'new'>();
  const required = z.string().min(1, t('accounting.required'));

  return (
    <div className="space-y-3">
      {manage && <Button onClick={() => setEditing('new')}>{t('accounting.addAccount')}</Button>}
      <p className="text-sm text-muted">{t('accounting.balanceNote')}</p>
      {TYPES.map((type) => (
        <section key={type}>
          <h2 className="font-semibold">{t(`accounting.type.${type}`)}</h2>
          <ul className="divide-y divide-line">
            {books.accounts
              .filter((account) => account.type === type)
              .map((account) => (
                <li key={account.id} className="flex flex-wrap justify-between gap-x-3 py-1">
                  <span>
                    {manage ? (
                      <button
                        type="button"
                        className="text-left underline"
                        onClick={() => setEditing(account)}
                      >
                        {account.code} {account.name}
                      </button>
                    ) : (
                      `${account.code} ${account.name}`
                    )}
                    {account.archived && ` (${t('accounting.archived')})`}
                  </span>
                  <span>{formatMoney(account.balance, navigator.language)}</span>
                </li>
              ))}
          </ul>
        </section>
      ))}

      {editing === 'new' && (
        <Modal open title={t('accounting.addAccount')} onClose={() => setEditing(undefined)}>
          <ApiForm
            fields={[
              { name: 'code', label: t('accounting.code') },
              { name: 'name', label: t('accounting.name') },
              {
                name: 'type',
                label: t('accounting.typeLabel'),
                options: TYPES.map((value) => ({ value, label: t(`accounting.type.${value}`) })),
              },
            ]}
            initial={{ code: '', name: '', type: 'asset' }}
            schema={z.object({ code: required, name: required, type: required })}
            submitLabel={t('company.save')}
            onSubmit={async (body) => {
              await unwrap(
                api.POST('/books/{id}/accounts', {
                  params: { header, path: { id: books.id } },
                  body: body as { code: string; name: string; type: (typeof TYPES)[number] },
                }),
              );
              await refresh();
              setEditing(undefined);
            }}
          />
        </Modal>
      )}
      {editing && editing !== 'new' && (
        <Modal open title={`${editing.code} ${editing.name}`} onClose={() => setEditing(undefined)}>
          <ApiForm
            fields={[
              { name: 'name', label: t('accounting.name') },
              {
                name: 'archived',
                label: t('accounting.status'),
                options: [
                  { value: 'no', label: t('accounting.inUse') },
                  { value: 'yes', label: t('accounting.archived') },
                ],
              },
            ]}
            initial={{ name: editing.name, archived: editing.archived ? 'yes' : 'no' }}
            schema={z.object({ name: required, archived: required })}
            submitLabel={t('company.save')}
            onSubmit={async (values) => {
              await unwrap(
                api.PATCH('/books/{id}/accounts/{accountId}', {
                  params: { header, path: { id: books.id, accountId: editing.id } },
                  body: { name: values.name!, archived: values.archived === 'yes' },
                }),
              );
              await refresh();
              setEditing(undefined);
            }}
          />
        </Modal>
      )}
    </div>
  );
}
