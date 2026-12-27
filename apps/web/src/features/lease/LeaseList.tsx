import { useQuery } from '@tanstack/react-query';
import { useState } from 'react';
import { Link } from 'react-router';
import { Pager } from '../../components/ui/Pager';
import { EmptyState, ErrorState, LoadingState } from '../../components/ui/states';
import { api, inCompany, unwrap } from '../../lib/api';
import { t } from '../../lib/i18n';
import { formatMoney } from '../../lib/money';
import { useCompany } from '../company/session';

export type LeaseFilter = 'draft' | 'current' | 'expiring' | 'past';

export function LeaseList({ state, tenantId }: { state?: LeaseFilter; tenantId?: string }) {
  const { company } = useCompany();
  const header = inCompany(company.id);
  const [page, setPage] = useState(1);
  const list = useQuery({
    queryKey: [company.id, 'leases', state ?? '', tenantId ?? '', page],
    queryFn: () =>
      unwrap(
        api.GET('/leases', { params: { header, query: { state, tenant_id: tenantId, page } } }),
      ),
  });

  if (list.isPending) return <LoadingState />;
  if (list.isError) {
    return <ErrorState message={t('error.unexpected')} onRetry={() => void list.refetch()} />;
  }
  if (list.data.total === 0) return <EmptyState message={t('lease.none')} />;

  return (
    <>
      <ul className="divide-y divide-line">
        {list.data.data.map((lease) => (
          <li key={lease.id} className="py-2">
            <Link className="font-medium underline" to={`/leases/${lease.id}`}>
              {lease.property_name}, {t('unit.number')} {lease.unit_number}
            </Link>
            <span className="block text-sm text-muted">
              {[
                lease.tenants.map((tenant) => tenant.name).join(', '),
                formatMoney(lease.rent, navigator.language),
                `${lease.starts_on} – ${lease.terminated_on ?? lease.ends_on ?? t('ownership.ongoing')}`,
                t(`lease.state.${lease.state}`),
              ].join(' · ')}
            </span>
          </li>
        ))}
      </ul>
      <Pager page={page} lastPage={list.data.last_page} onPage={setPage} />
    </>
  );
}
