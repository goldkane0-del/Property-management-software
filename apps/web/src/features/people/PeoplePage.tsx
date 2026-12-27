import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import { Link } from 'react-router';
import { ApiForm } from '../../components/ui/ApiForm';
import { Button } from '../../components/ui/Button';
import { Modal } from '../../components/ui/Modal';
import { Pager } from '../../components/ui/Pager';
import { EmptyState, ErrorState, LoadingState } from '../../components/ui/states';
import { TextField } from '../../components/ui/TextField';
import { api, inCompany, unwrap } from '../../lib/api';
import { t } from '../../lib/i18n';
import { can, useCompany } from '../company/session';
import { personBody, personFields, personSchema, personValues, type Role } from './forms';

export const OwnersPage = () => <PeoplePage role="owners" />;
export const TenantsPage = () => <PeoplePage role="tenants" />;

function PeoplePage({ role }: { role: Role }) {
  const { company } = useCompany();
  const header = inCompany(company.id);
  const queryClient = useQueryClient();
  const [search, setSearch] = useState('');
  const [page, setPage] = useState(1);
  const [adding, setAdding] = useState(false);
  const path = `/${role}` as '/owners';
  const list = useQuery({
    queryKey: [company.id, role, page, search],
    queryFn: () => unwrap(api.GET(path, { params: { header, query: { page, search } } })),
  });

  return (
    <section className="max-w-3xl space-y-4">
      <h1 className="text-2xl font-semibold">{t(`nav.${role}`)}</h1>
      {can(company, `${role}.manage`) && (
        <Button onClick={() => setAdding(true)}>{t(`person.add.${role}`)}</Button>
      )}
      <TextField
        label={t('person.search')}
        type="search"
        value={search}
        onChange={(event) => {
          setSearch(event.target.value);
          setPage(1);
        }}
      />
      {list.isPending && <LoadingState />}
      {list.isError && (
        <ErrorState message={t('error.unexpected')} onRetry={() => void list.refetch()} />
      )}
      {list.data?.total === 0 && <EmptyState message={t(`person.none.${role}`)} />}
      <ul className="divide-y divide-line">
        {list.data?.data.map((person) => (
          <li key={person.id} className="py-2">
            <Link className="font-medium underline" to={`/${role}/${person.id}`}>
              {person.name}
            </Link>
            <span className="block text-sm text-muted">
              {[person.email, person.phone].filter(Boolean).join(' · ')}
            </span>
          </li>
        ))}
      </ul>
      <Pager page={page} lastPage={list.data?.last_page ?? 1} onPage={setPage} />
      <Modal open={adding} title={t(`person.add.${role}`)} onClose={() => setAdding(false)}>
        {adding && (
          <ApiForm
            fields={personFields()}
            initial={personValues()}
            schema={personSchema}
            submitLabel={t('company.save')}
            onSubmit={async (values) => {
              await unwrap(api.POST(path, { params: { header }, body: personBody(values) }));
              setAdding(false);
              await queryClient.invalidateQueries({ queryKey: [company.id] });
            }}
          />
        )}
      </Modal>
    </section>
  );
}
