import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import { Link } from 'react-router';
import { z } from 'zod';
import { ApiForm } from '../../components/ui/ApiForm';
import { Button } from '../../components/ui/Button';
import { DataTable } from '../../components/ui/DataTable';
import { Modal } from '../../components/ui/Modal';
import { Pager } from '../../components/ui/Pager';
import { EmptyState, ErrorState, LoadingState } from '../../components/ui/states';
import { TextField } from '../../components/ui/TextField';
import { api, inCompany, unwrap } from '../../lib/api';
import { t } from '../../lib/i18n';
import { required } from '../auth/schemas';
import { can, useCompany } from '../company/session';
import { options, propertyBody, propertyFields, propertyShape, typeLabel } from './fields';

export function PropertiesPage() {
  const { company } = useCompany();
  const header = inCompany(company.id);
  const [page, setPage] = useState(1);
  const [search, setSearch] = useState('');
  const [archived, setArchived] = useState(false);
  const [adding, setAdding] = useState(false);

  const list = useQuery({
    queryKey: [company.id, 'properties', page, search, archived],
    queryFn: () =>
      unwrap(
        api.GET('/properties', {
          params: { header, query: { page, search, archived: archived ? 1 : 0 } },
        }),
      ),
  });

  return (
    <section className="max-w-4xl space-y-4">
      <h1 className="text-2xl font-semibold">{t('nav.properties')}</h1>
      <TextField
        label={t('property.search')}
        type="search"
        value={search}
        onChange={(event) => {
          setSearch(event.target.value);
          setPage(1);
        }}
      />
      <label className="flex items-center gap-2">
        <input
          type="checkbox"
          checked={archived}
          onChange={(event) => {
            setArchived(event.target.checked);
            setPage(1);
          }}
        />
        {t('property.showArchived')}
      </label>
      {can(company, 'properties.create') && (
        <Button onClick={() => setAdding(true)}>{t('property.add')}</Button>
      )}
      {list.isPending && <LoadingState />}
      {list.isError && (
        <ErrorState message={t('error.unexpected')} onRetry={() => void list.refetch()} />
      )}
      {list.data?.total === 0 && <EmptyState message={t('property.none')} />}
      {list.data && list.data.total > 0 && (
        <DataTable
          caption={t('nav.properties')}
          rows={list.data.data}
          rowKey={(property) => property.id}
          columns={[
            {
              key: 'name',
              header: t('property.name'),
              cell: (p) => (
                <Link className="text-brand underline" to={`/properties/${p.id}`}>
                  {p.name}
                </Link>
              ),
            },
            { key: 'city', header: t('property.city'), cell: (p) => p.city },
            { key: 'type', header: t('property.type'), cell: (p) => typeLabel(p.type) },
            {
              key: 'units',
              header: t('property.units'),
              cell: (p) => `${p.units_total} (${p.units_vacant} ${t('unit.status.vacant')})`,
            },
          ]}
        />
      )}
      <Pager page={page} lastPage={list.data?.last_page ?? 1} onPage={setPage} />
      <Modal open={adding} title={t('property.add')} onClose={() => setAdding(false)}>
        {adding && <NewProperty done={() => setAdding(false)} />}
      </Modal>
    </section>
  );
}

function NewProperty({ done }: { done: () => void }) {
  const { company } = useCompany();
  const header = inCompany(company.id);
  const queryClient = useQueryClient();
  const entities = useQuery({
    queryKey: [company.id, 'legal-entities', 1],
    queryFn: () => unwrap(api.GET('/legal-entities', { params: { header } })),
  });
  const branches = useQuery({
    queryKey: [company.id, 'branches', 1],
    queryFn: () => unwrap(api.GET('/branches', { params: { header } })),
  });

  if (!entities.data || !branches.data) return <LoadingState />;
  if (entities.data.total === 0) {
    return (
      <p>
        <Link className="text-brand underline" to="/settings">
          {t('property.needEntity')}
        </Link>
      </p>
    );
  }

  return (
    <ApiForm
      fields={[
        {
          name: 'legal_entity_id',
          label: t('property.entity'),
          options: options(entities.data.data),
        },
        ...propertyFields(branches.data.data),
      ]}
      initial={{
        legal_entity_id: entities.data.data[0]!.id,
        type: 'residential',
        status: 'active',
        branch_id: '',
        country: entities.data.data[0]!.country,
        name: '',
        address_line: '',
        city: '',
        region: '',
        postal_code: '',
        description: '',
      }}
      schema={z.object({ legal_entity_id: required, ...propertyShape })}
      submitLabel={t('company.save')}
      onSubmit={async (values) => {
        await unwrap(
          api.POST('/properties', {
            params: { header },
            body: { ...propertyBody(values), legal_entity_id: values.legal_entity_id ?? '' },
          }),
        );
        await queryClient.invalidateQueries({ queryKey: [company.id] });
        done();
      }}
    />
  );
}
