import { useQuery } from '@tanstack/react-query';
import { Link } from 'react-router';
import { ErrorState, LoadingState } from '../../components/ui/states';
import { api, inCompany, unwrap } from '../../lib/api';
import { t } from '../../lib/i18n';
import { useCompany } from '../company/session';

const FIGURES = [
  { key: 'open_requests', to: '/maintenance' },
  { key: 'open_work_orders', to: '/maintenance' },
  { key: 'urgent', to: '/maintenance' },
  { key: 'awaiting_approval', to: '/maintenance' },
  { key: 'assigned_to_me', to: '/maintenance' },
  { key: 'my_inspections', to: '/inspections' },
] as const;

export function MaintenanceSummary() {
  const { company } = useCompany();
  const summary = useQuery({
    queryKey: [company.id, 'maintenance-summary'],
    queryFn: async () =>
      (
        await unwrap(
          api.GET('/maintenance-summary', { params: { header: inCompany(company.id) } }),
        )
      ).data,
  });

  if (summary.isPending) return <LoadingState />;
  if (summary.isError) {
    return <ErrorState message={t('error.unexpected')} onRetry={() => void summary.refetch()} />;
  }

  return (
    <section>
      <h2 className="mb-2 text-lg font-semibold">{t('nav.maintenance')}</h2>
      <div className="grid gap-2 sm:grid-cols-3">
        {FIGURES.map(({ key, to }) => (
          <Link key={key} to={to} className="rounded border border-line bg-surface p-3">
            <span className="block text-sm text-muted">{t(`maint.summary.${key}`)}</span>
            <span className="block text-lg font-semibold">{summary.data[key]}</span>
          </Link>
        ))}
      </div>
    </section>
  );
}
