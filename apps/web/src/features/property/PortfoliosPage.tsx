import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import { z } from 'zod';
import { ApiForm } from '../../components/ui/ApiForm';
import { Button } from '../../components/ui/Button';
import { DataTable } from '../../components/ui/DataTable';
import { Modal } from '../../components/ui/Modal';
import { EmptyState, ErrorState, LoadingState } from '../../components/ui/states';
import { useToast } from '../../components/ui/Toast';
import { api, ApiError, inCompany, unwrap, type Schemas } from '../../lib/api';
import { t } from '../../lib/i18n';
import { required } from '../auth/schemas';
import { can, useCompany } from '../company/session';
import { Checklist } from './Checklist';

type Open = { kind: 'name' | 'properties'; portfolio?: Schemas['Portfolio'] };

export function PortfoliosPage() {
  const { company } = useCompany();
  const header = inCompany(company.id);
  const queryClient = useQueryClient();
  const toast = useToast();
  const [open, setOpen] = useState<Open>();
  const manage = can(company, 'portfolios.manage');
  const list = useQuery({
    queryKey: [company.id, 'portfolios'],
    queryFn: async () => (await unwrap(api.GET('/portfolios', { params: { header } }))).data,
  });
  const directory = useQuery({
    queryKey: [company.id, 'directory'],
    queryFn: async () => (await unwrap(api.GET('/staff/directory', { params: { header } }))).data,
    enabled: manage && can(company, 'team.view'),
  });

  const change = async (action: () => Promise<unknown>) => {
    setOpen(undefined);
    try {
      await action();
      await queryClient.invalidateQueries({ queryKey: [company.id] });
    } catch (error) {
      toast(error instanceof ApiError ? error.message : t('error.unexpected'));
    }
  };

  return (
    <section className="max-w-4xl space-y-4">
      <h1 className="text-2xl font-semibold">{t('nav.portfolios')}</h1>
      {manage && <Button onClick={() => setOpen({ kind: 'name' })}>{t('portfolio.add')}</Button>}
      {list.isPending && <LoadingState />}
      {list.isError && (
        <ErrorState message={t('error.unexpected')} onRetry={() => void list.refetch()} />
      )}
      {list.data?.length === 0 && <EmptyState message={t('portfolio.none')} />}
      {list.data && list.data.length > 0 && (
        <DataTable
          caption={t('nav.portfolios')}
          rows={list.data}
          rowKey={(portfolio) => portfolio.id}
          columns={[
            { key: 'name', header: t('portfolio.name'), cell: (p) => p.name },
            { key: 'properties', header: t('nav.properties'), cell: (p) => p.property_ids.length },
            {
              key: 'occupancy',
              header: t('portfolio.occupancy'),
              cell: (p) => `${p.units_occupied} / ${p.units_total}`,
            },
            {
              key: 'actions',
              header: t('team.actions'),
              cell: (p) => (
                <div className="flex flex-wrap gap-2">
                  {can(company, 'portfolios.edit') && (
                    <Button
                      variant="secondary"
                      onClick={() => setOpen({ kind: 'name', portfolio: p })}
                    >
                      {t('company.renameBranch')}
                    </Button>
                  )}
                  {manage && (
                    <>
                      <Button
                        variant="secondary"
                        onClick={() => setOpen({ kind: 'properties', portfolio: p })}
                      >
                        {t('portfolio.choose')}
                      </Button>
                      <Button
                        variant="secondary"
                        onClick={() =>
                          void change(() =>
                            unwrap(
                              api.DELETE('/portfolios/{id}', {
                                params: { header, path: { id: p.id } },
                              }),
                            ),
                          )
                        }
                      >
                        {t('roles.delete')}
                      </Button>
                    </>
                  )}
                </div>
              ),
            },
          ]}
        />
      )}
      <Modal
        open={open !== undefined}
        title={t(open?.kind === 'properties' ? 'portfolio.choose' : 'portfolio.details')}
        onClose={() => setOpen(undefined)}
      >
        {open?.kind === 'name' && (
          <ApiForm
            key={open.portfolio?.id ?? 'new'}
            fields={[{ name: 'name', label: t('portfolio.name') }]}
            initial={{ name: open.portfolio?.name ?? '' }}
            schema={z.object({ name: required })}
            submitLabel={t('company.save')}
            onSubmit={async (values) => {
              const body = { name: values.name ?? '' };
              await unwrap(
                open.portfolio
                  ? api.PATCH('/portfolios/{id}', {
                      params: { header, path: { id: open.portfolio.id } },
                      body,
                    })
                  : api.POST('/portfolios', { params: { header }, body }),
              );
              await change(async () => {});
            }}
          />
        )}
        {open?.kind === 'properties' && open.portfolio && directory.data && (
          <Checklist
            key={open.portfolio.id}
            groups={[
              {
                key: 'property_ids',
                label: t('nav.properties'),
                options: directory.data.properties,
                selected: open.portfolio.property_ids,
              },
            ]}
            onSave={(selected) => {
              const id = open.portfolio!.id;
              void change(() =>
                unwrap(
                  api.PUT('/portfolios/{id}/properties', {
                    params: { header, path: { id } },
                    body: { property_ids: selected.property_ids ?? [] },
                  }),
                ),
              );
            }}
          />
        )}
      </Modal>
    </section>
  );
}
