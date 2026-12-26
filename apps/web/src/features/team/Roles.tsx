import { useState } from 'react';
import { Button } from '../../components/ui/Button';
import { DataTable } from '../../components/ui/DataTable';
import { Modal } from '../../components/ui/Modal';
import { TextField } from '../../components/ui/TextField';
import { api, inCompany, unwrap, type Schemas } from '../../lib/api';
import { permissionLabel, t } from '../../lib/i18n';
import { can, useCompany } from '../company/session';

type Draft = { id?: string; name: string; permissions: string[] };

type Props = {
  roles: Schemas['Role'][];
  change: (action: () => Promise<unknown>) => Promise<void>;
};

export function Roles({ roles, change }: Props) {
  const { company } = useCompany();
  const header = inCompany(company.id);
  const manage = can(company, 'roles.manage');
  const [draft, setDraft] = useState<Draft>();

  const save = ({ id, name, permissions }: Draft) => {
    setDraft(undefined);
    const body = { name, permissions };
    void change(() =>
      unwrap(
        id
          ? api.PATCH('/roles/{id}', { params: { header, path: { id } }, body })
          : api.POST('/roles', { params: { header }, body }),
      ),
    );
  };

  return (
    <div>
      <h2 className="mb-2 text-lg font-semibold">{t('roles.title')}</h2>
      <DataTable
        caption={t('roles.title')}
        rows={roles}
        rowKey={(role) => role.id}
        columns={[
          { key: 'name', header: t('roles.name'), cell: (r) => r.name },
          {
            key: 'permissions',
            header: t('roles.permissions'),
            cell: (r) => r.permissions.map(permissionLabel).join(', ') || '–',
          },
          {
            key: 'actions',
            header: t('team.actions'),
            cell: (r) =>
              r.custom && manage ? (
                <div className="flex flex-wrap gap-2">
                  <Button variant="secondary" onClick={() => setDraft(r)}>
                    {t('roles.edit')}
                  </Button>
                  <Button
                    variant="secondary"
                    onClick={() =>
                      void change(() =>
                        unwrap(
                          api.DELETE('/roles/{id}', {
                            params: { header, path: { id: r.id } },
                          }),
                        ),
                      )
                    }
                  >
                    {t('roles.delete')}
                  </Button>
                </div>
              ) : (
                t(r.custom ? 'roles.custom' : 'roles.default')
              ),
          },
        ]}
      />
      {manage && (
        <Button className="mt-3" onClick={() => setDraft({ name: '', permissions: [] })}>
          {t('roles.add')}
        </Button>
      )}
      <Modal
        open={draft !== undefined}
        title={t(draft?.id ? 'roles.edit' : 'roles.add')}
        onClose={() => setDraft(undefined)}
      >
        {draft && (
          <form
            className="space-y-3"
            onSubmit={(event) => {
              event.preventDefault();
              save(draft);
            }}
          >
            <TextField
              label={t('roles.name')}
              required
              maxLength={100}
              value={draft.name}
              onChange={(event) => setDraft({ ...draft, name: event.target.value })}
            />
            <fieldset>
              <legend className="font-medium">{t('roles.permissions')}</legend>
              {/* Only what the signed-in person holds can be granted. */}
              {company.permissions.map((permission) => (
                <label key={permission} className="flex items-center gap-2 py-1">
                  <input
                    type="checkbox"
                    checked={draft.permissions.includes(permission)}
                    onChange={(event) =>
                      setDraft({
                        ...draft,
                        permissions: event.target.checked
                          ? [...draft.permissions, permission]
                          : draft.permissions.filter((p) => p !== permission),
                      })
                    }
                  />
                  {permissionLabel(permission)}
                </label>
              ))}
            </fieldset>
            <Button type="submit" disabled={draft.name.trim() === ''}>
              {t('team.save')}
            </Button>
          </form>
        )}
      </Modal>
    </div>
  );
}
