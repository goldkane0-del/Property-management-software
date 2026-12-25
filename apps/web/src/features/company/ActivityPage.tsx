import { useQuery } from '@tanstack/react-query';
import { useState } from 'react';
import { DataTable } from '../../components/ui/DataTable';
import { Pager } from '../../components/ui/Pager';
import { EmptyState, ErrorState, LoadingState } from '../../components/ui/states';
import { api, inCompany, unwrap } from '../../lib/api';
import { formatInstant } from '../../lib/dates';
import { actionLabel, t } from '../../lib/i18n';
import { useCompany } from './session';

export function ActivityPage() {
  const { company } = useCompany();
  const [page, setPage] = useState(1);
  const list = useQuery({
    queryKey: [company.id, 'activity', page],
    queryFn: () =>
      unwrap(
        api.GET('/activity-logs', {
          params: { header: inCompany(company.id), query: { page } },
        }),
      ),
  });
  const zone = Intl.DateTimeFormat().resolvedOptions().timeZone;

  return (
    <section className="max-w-3xl">
      <h1 className="mb-4 text-2xl font-semibold">{t('nav.activity')}</h1>
      {list.isPending && <LoadingState />}
      {list.isError && (
        <ErrorState message={t('error.unexpected')} onRetry={() => void list.refetch()} />
      )}
      {list.data?.total === 0 && <EmptyState message={t('activity.empty')} />}
      {list.data && list.data.total > 0 && (
        <DataTable
          caption={t('nav.activity')}
          rows={list.data.data}
          rowKey={(entry) => entry.id}
          columns={[
            {
              key: 'when',
              header: t('activity.when'),
              cell: (e) => formatInstant(e.created_at, navigator.language, zone),
            },
            { key: 'who', header: t('activity.who'), cell: (e) => e.user_name },
            { key: 'action', header: t('activity.action'), cell: (e) => actionLabel(e.action) },
          ]}
        />
      )}
      <Pager page={page} lastPage={list.data?.last_page ?? 1} onPage={setPage} />
    </section>
  );
}
