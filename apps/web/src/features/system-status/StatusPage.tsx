import { useQuery } from '@tanstack/react-query';
import { DataTable } from '../../components/ui/DataTable';
import { ErrorState, LoadingState } from '../../components/ui/states';
import { fetchHealth, type Health } from '../../lib/api';
import { formatInstant } from '../../lib/dates';
import { t } from '../../lib/i18n';

type Service = keyof Health['checks'];
const services: Service[] = ['database', 'redis', 'queue', 'scheduler', 'storage'];

export function StatusPage() {
  const health = useQuery({ queryKey: ['health'], queryFn: fetchHealth, refetchInterval: 10_000 });

  return (
    <section className="max-w-2xl">
      <h1 className="mb-4 text-2xl font-semibold">{t('status.title')}</h1>
      {health.isPending && <LoadingState />}
      {health.isError && (
        <ErrorState message={t('status.unreachable')} onRetry={() => void health.refetch()} />
      )}
      {health.data && !health.isError && (
        <>
          <DataTable
            caption={t('status.title')}
            rows={services}
            rowKey={(service) => service}
            columns={[
              {
                key: 'service',
                header: t('status.service'),
                cell: (service) => t(`status.${service}`),
              },
              {
                key: 'result',
                header: t('status.result'),
                cell: (service) => {
                  const result = health.data.checks[service];
                  return (
                    <span
                      data-testid={`check-${service}`}
                      className={result === 'ok' ? 'text-success' : 'font-semibold text-danger'}
                    >
                      {t(`status.${result}`)}
                    </span>
                  );
                },
              },
            ]}
          />
          <p className="mt-3 text-sm text-muted">
            {t('status.checkedAt')}{' '}
            {formatInstant(
              health.data.checked_at,
              navigator.language,
              Intl.DateTimeFormat().resolvedOptions().timeZone,
            )}
          </p>
        </>
      )}
    </section>
  );
}
