import { useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import { useNavigate, useSearchParams } from 'react-router';
import { Button } from '../../components/ui/Button';
import { Modal } from '../../components/ui/Modal';
import { t } from '../../lib/i18n';
import { can, useCompany } from '../company/session';
import { LeaseForm } from './LeaseForm';
import { LeaseList, type LeaseFilter } from './LeaseList';

const FILTERS: LeaseFilter[] = ['current', 'draft', 'expiring', 'past'];

export function LeasesPage() {
  const { company } = useCompany();
  const queryClient = useQueryClient();
  const navigate = useNavigate();
  const [params, setParams] = useSearchParams();
  const [filter, setFilter] = useState<LeaseFilter>('current');
  // An approved application links here with its details.
  const applicationId = params.get('application') ?? undefined;
  const [adding, setAdding] = useState(applicationId !== undefined);
  const manage = can(company, 'leases.manage');
  const close = () => {
    setAdding(false);
    setParams({});
  };

  return (
    <section className="max-w-3xl space-y-4">
      <h1 className="text-2xl font-semibold">{t('nav.leases')}</h1>
      {manage && <Button onClick={() => setAdding(true)}>{t('lease.add')}</Button>}
      <label className="block max-w-xs font-medium">
        {t('lease.show')}
        <select
          className="mt-1 block w-full rounded border border-line bg-surface p-2 font-normal"
          value={filter}
          onChange={(event) => setFilter(event.target.value as LeaseFilter)}
        >
          {FILTERS.map((value) => (
            <option key={value} value={value}>
              {t(`lease.filter.${value}`)}
            </option>
          ))}
        </select>
      </label>
      <LeaseList key={filter} state={filter} />
      <Modal open={adding && manage} title={t('lease.add')} onClose={close}>
        {adding && manage && (
          <LeaseForm
            start={{
              applicationId,
              propertyId: params.get('property') ?? undefined,
              unitId: params.get('unit') ?? undefined,
              tenantId: params.get('tenant') ?? undefined,
            }}
            done={async (id) => {
              await queryClient.invalidateQueries({ queryKey: [company.id] });
              await navigate(`/leases/${id}`);
            }}
          />
        )}
      </Modal>
    </section>
  );
}
