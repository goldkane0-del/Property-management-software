import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import { z } from 'zod';
import { ApiForm } from '../../components/ui/ApiForm';
import { Button } from '../../components/ui/Button';
import { Modal } from '../../components/ui/Modal';
import { api, inCompany, unwrap } from '../../lib/api';
import { t } from '../../lib/i18n';
import { required } from '../auth/schemas';
import { can, useCompany } from '../company/session';
import { ApplicationList } from './ApplicationList';
import { blank } from './forms';

const STATUSES = ['open', 'approved', 'declined', 'withdrawn'] as const;
const select = 'mt-1 block w-full rounded border border-line bg-surface p-2 font-normal';

export function ApplicationsPage() {
  const { company } = useCompany();
  const [status, setStatus] = useState<(typeof STATUSES)[number]>('open');
  const [adding, setAdding] = useState(false);

  return (
    <section className="max-w-3xl space-y-4">
      <h1 className="text-2xl font-semibold">{t('nav.applications')}</h1>
      {can(company, 'tenants.manage') && (
        <Button onClick={() => setAdding(true)}>{t('application.add')}</Button>
      )}
      <label className="block max-w-xs font-medium">
        {t('team.status')}
        <select
          className={select}
          value={status}
          onChange={(event) => setStatus(event.target.value as typeof status)}
        >
          {STATUSES.map((value) => (
            <option key={value} value={value}>
              {t(`application.filter.${value}`)}
            </option>
          ))}
        </select>
      </label>
      <ApplicationList key={status} status={status} />
      <Modal open={adding} title={t('application.add')} onClose={() => setAdding(false)}>
        {adding && <NewApplication done={() => setAdding(false)} />}
      </Modal>
    </section>
  );
}

/** Pick the property first, then one of its units, then the applicant. */
function NewApplication({ done }: { done: () => void }) {
  const { company } = useCompany();
  const header = inCompany(company.id);
  const queryClient = useQueryClient();
  const [property, setProperty] = useState('');
  const properties = useQuery({
    queryKey: [company.id, 'properties', 1, '', false],
    queryFn: () => unwrap(api.GET('/properties', { params: { header } })),
  });
  const detail = useQuery({
    queryKey: [company.id, 'property', property],
    queryFn: async () =>
      (await unwrap(api.GET('/properties/{id}', { params: { header, path: { id: property } } })))
        .data,
    enabled: property !== '',
  });
  const [search, setSearch] = useState('');
  const tenants = useQuery({
    queryKey: [company.id, 'tenants', 1, search],
    queryFn: () => unwrap(api.GET('/tenants', { params: { header, query: { search } } })),
  });

  return (
    <div className="space-y-3">
      <label className="block font-medium">
        {t('document.property')}
        <select className={select} value={property} onChange={(e) => setProperty(e.target.value)}>
          <option value="">{t('document.pickProperty')}</option>
          {properties.data?.data.map((p) => (
            <option key={p.id} value={p.id}>
              {p.name}
            </option>
          ))}
        </select>
      </label>
      <label className="block font-medium">
        {t('application.findTenant')}
        <input
          className={select}
          type="search"
          value={search}
          onChange={(event) => setSearch(event.target.value)}
        />
      </label>
      {detail.data && tenants.data && (
        <ApiForm
          key={property}
          fields={[
            {
              name: 'unit_id',
              label: t('unit.number'),
              options: detail.data.units.map((u) => ({ value: u.id, label: u.number })),
            },
            {
              name: 'tenant_id',
              label: t('application.applicant'),
              options: [
                { value: '', label: '–' },
                ...tenants.data.data.map((p) => ({ value: p.id, label: p.name })),
              ],
            },
            { name: 'desired_start', label: t('application.start'), type: 'date' },
            {
              name: 'monthly_income',
              label: `${t('application.income')} (${detail.data.currency})`,
            },
            { name: 'employer', label: t('application.employer') },
            { name: 'message', label: t('application.message') },
          ]}
          initial={{
            unit_id: detail.data.units[0]?.id ?? '',
            tenant_id: '',
            desired_start: '',
            monthly_income: '',
            employer: '',
            message: '',
          }}
          schema={z.object({
            unit_id: required,
            tenant_id: required,
            desired_start: z.string(),
            monthly_income: z.string(),
            employer: z.string(),
            message: z.string(),
          })}
          submitLabel={t('company.save')}
          onSubmit={async (values) => {
            await unwrap(
              api.POST('/applications', {
                params: { header },
                body: {
                  unit_id: values.unit_id ?? '',
                  tenant_id: values.tenant_id ?? '',
                  desired_start: blank(values.desired_start),
                  monthly_income: blank(values.monthly_income?.replaceAll(',', '')),
                  employer: blank(values.employer),
                  message: blank(values.message),
                },
              }),
            );
            done();
            await queryClient.invalidateQueries({ queryKey: [company.id] });
          }}
        />
      )}
    </div>
  );
}
