import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import { z } from 'zod';
import { ApiForm } from '../../components/ui/ApiForm';
import { Button } from '../../components/ui/Button';
import { DataTable } from '../../components/ui/DataTable';
import { Pager } from '../../components/ui/Pager';
import { EmptyState, ErrorState, LoadingState } from '../../components/ui/states';
import { useToast } from '../../components/ui/Toast';
import { api, inCompany, unwrap } from '../../lib/api';
import { t } from '../../lib/i18n';
import { required } from '../auth/schemas';
import { can, useCompany } from './session';
import { Modal } from '../../components/ui/Modal';

export function SettingsPage() {
  const { company } = useCompany();
  const queryClient = useQueryClient();
  const toast = useToast();

  const saved = async () => {
    await queryClient.invalidateQueries();
    toast(t('company.saved'));
  };

  return (
    <section className="max-w-2xl space-y-8">
      <h1 className="text-2xl font-semibold">{t('nav.settings')}</h1>
      {can(company, 'organisation.update') && (
        <div>
          <h2 className="mb-2 text-lg font-semibold">{t('company.rename')}</h2>
          <ApiForm
            fields={[{ name: 'name', label: t('field.companyName') }]}
            initial={{ name: company.name }}
            schema={z.object({ name: required })}
            submitLabel={t('company.save')}
            onSubmit={async (values) => {
              await unwrap(
                api.PATCH('/organisation', {
                  params: { header: inCompany(company.id) },
                  body: values as { name: string },
                }),
              );
              await saved();
            }}
          />
        </div>
      )}
      <Branches onSaved={saved} />
      {can(company, 'legal_entities.view') && <LegalEntities onSaved={saved} />}
      <div>
        <h2 className="mb-2 text-lg font-semibold">{t('company.yourCompanies')}</h2>
        <ApiForm
          fields={[{ name: 'name', label: t('field.companyName') }]}
          schema={z.object({ name: required })}
          submitLabel={t('company.create')}
          onSubmit={async (values) => {
            await unwrap(api.POST('/organisations', { body: values as { name: string } }));
            await saved();
          }}
        />
      </div>
    </section>
  );
}

function Branches({ onSaved }: { onSaved: () => Promise<void> }) {
  const { company } = useCompany();
  const header = inCompany(company.id);
  const manage = can(company, 'branches.manage');
  const [page, setPage] = useState(1);
  const [renaming, setRenaming] = useState<{ id: string; name: string }>();
  const list = useQuery({
    queryKey: [company.id, 'branches', page],
    queryFn: () => unwrap(api.GET('/branches', { params: { header, query: { page } } })),
  });

  return (
    <div>
      <h2 className="mb-2 text-lg font-semibold">{t('company.branches')}</h2>
      {list.isPending && <LoadingState />}
      {list.isError && (
        <ErrorState message={t('error.unexpected')} onRetry={() => void list.refetch()} />
      )}
      {list.data?.total === 0 && <EmptyState message={t('company.noBranches')} />}
      {list.data && list.data.total > 0 && (
        <ul className="divide-y divide-line rounded border border-line bg-surface">
          {list.data.data.map((branch) => (
            <li key={branch.id} className="flex items-center justify-between gap-3 px-4 py-2">
              {branch.name}
              {manage && (
                <span className="flex gap-2">
                  <Button variant="secondary" onClick={() => setRenaming(branch)}>
                    {t('company.renameBranch')}
                  </Button>
                  <Button
                    variant="secondary"
                    onClick={() =>
                      void unwrap(
                        api.DELETE('/branches/{id}', {
                          params: { header, path: { id: branch.id } },
                        }),
                      )
                        .then(onSaved)
                        .catch(() => list.refetch())
                    }
                  >
                    {t('company.archive')}
                  </Button>
                </span>
              )}
            </li>
          ))}
        </ul>
      )}
      <Pager page={page} lastPage={list.data?.last_page ?? 1} onPage={setPage} />
      <Modal
        open={renaming !== undefined}
        title={t('company.renameBranch')}
        onClose={() => setRenaming(undefined)}
      >
        {renaming && (
          <ApiForm
            key={renaming.id}
            fields={[{ name: 'name', label: t('field.branchName') }]}
            initial={{ name: renaming.name }}
            schema={z.object({ name: required })}
            submitLabel={t('company.save')}
            onSubmit={async (values) => {
              await unwrap(
                api.PATCH('/branches/{id}', {
                  params: { header, path: { id: renaming.id } },
                  body: values as { name: string },
                }),
              );
              setRenaming(undefined);
              await onSaved();
            }}
          />
        )}
      </Modal>
      {manage && (
        <div className="mt-3">
          <ApiForm
            fields={[{ name: 'name', label: t('field.branchName') }]}
            schema={z.object({ name: required })}
            submitLabel={t('company.addBranch')}
            onSubmit={async (values) => {
              await unwrap(
                api.POST('/branches', {
                  params: { header },
                  body: values as { name: string },
                }),
              );
              await onSaved();
            }}
          />
        </div>
      )}
    </div>
  );
}

function LegalEntities({ onSaved }: { onSaved: () => Promise<void> }) {
  const { company } = useCompany();
  const header = inCompany(company.id);
  const [page, setPage] = useState(1);
  const [editing, setEditing] = useState<{ id: string; name: string; country: string }>();
  const list = useQuery({
    queryKey: [company.id, 'legal-entities', page],
    queryFn: () => unwrap(api.GET('/legal-entities', { params: { header, query: { page } } })),
  });
  const code = (length: number, message: string) =>
    z
      .string()
      .trim()
      .regex(new RegExp(`^[A-Za-z]{${length}}$`), message);

  return (
    <div>
      <h2 className="mb-2 text-lg font-semibold">{t('company.entities')}</h2>
      {list.isPending && <LoadingState />}
      {list.isError && (
        <ErrorState message={t('error.unexpected')} onRetry={() => void list.refetch()} />
      )}
      {list.data?.total === 0 && <EmptyState message={t('company.noEntities')} />}
      {list.data && list.data.total > 0 && (
        <DataTable
          caption={t('company.entities')}
          rows={list.data.data}
          rowKey={(entity) => entity.id}
          columns={[
            { key: 'name', header: t('field.entityName'), cell: (e) => e.name },
            { key: 'country', header: t('field.country'), cell: (e) => e.country },
            { key: 'currency', header: t('field.currency'), cell: (e) => e.base_currency },
            {
              key: 'actions',
              header: t('team.actions'),
              cell: (e) =>
                can(company, 'legal_entities.manage') && (
                  <Button variant="secondary" onClick={() => setEditing(e)}>
                    {t('company.edit')}
                  </Button>
                ),
            },
          ]}
        />
      )}
      <Pager page={page} lastPage={list.data?.last_page ?? 1} onPage={setPage} />
      <Modal
        open={editing !== undefined}
        title={t('company.edit')}
        onClose={() => setEditing(undefined)}
      >
        {editing && (
          <ApiForm
            key={editing.id}
            fields={[
              { name: 'name', label: t('field.entityName') },
              { name: 'country', label: t('field.country') },
            ]}
            initial={{ name: editing.name, country: editing.country }}
            schema={z.object({ name: required, country: code(2, t('validation.country')) })}
            submitLabel={t('company.save')}
            onSubmit={async (values) => {
              await unwrap(
                api.PATCH('/legal-entities/{id}', {
                  params: { header, path: { id: editing.id } },
                  body: {
                    name: values.name ?? '',
                    country: (values.country ?? '').trim().toUpperCase(),
                  },
                }),
              );
              setEditing(undefined);
              await onSaved();
            }}
          />
        )}
      </Modal>
      {can(company, 'legal_entities.manage') && (
        <div className="mt-3">
          <ApiForm
            fields={[
              { name: 'name', label: t('field.entityName') },
              { name: 'country', label: t('field.country') },
              { name: 'base_currency', label: t('field.currency') },
            ]}
            schema={z.object({
              name: required,
              country: code(2, t('validation.country')),
              base_currency: code(3, t('validation.currency')),
            })}
            submitLabel={t('company.addEntity')}
            onSubmit={async (values) => {
              await unwrap(
                api.POST('/legal-entities', {
                  params: { header },
                  body: {
                    name: values.name ?? '',
                    country: (values.country ?? '').trim().toUpperCase(),
                    base_currency: (values.base_currency ?? '').trim().toUpperCase(),
                  },
                }),
              );
              await onSaved();
            }}
          />
        </div>
      )}
    </div>
  );
}
