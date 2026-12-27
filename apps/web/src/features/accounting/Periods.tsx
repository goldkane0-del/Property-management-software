import { useQuery } from '@tanstack/react-query';
import { useState } from 'react';
import { z } from 'zod';
import { ApiForm } from '../../components/ui/ApiForm';
import { Button } from '../../components/ui/Button';
import { EmptyState, ErrorState, LoadingState } from '../../components/ui/states';
import { api, ApiError, inCompany, unwrap } from '../../lib/api';
import { t } from '../../lib/i18n';
import { useCompany } from '../company/session';
import { useRefresh, type ViewProps } from './shared';

export function Periods({ books, manage }: ViewProps) {
  const { company } = useCompany();
  const header = inCompany(company.id);
  const refresh = useRefresh();
  const [failure, setFailure] = useState<string>();
  const periods = useQuery({
    queryKey: [company.id, 'periods', books.id],
    queryFn: async () =>
      (
        await unwrap(
          api.GET('/books/{id}/periods', { params: { header, path: { id: books.id } } }),
        )
      ).data,
  });

  const set = async (periodId: string, status: 'open' | 'closed') => {
    setFailure(undefined);
    try {
      await unwrap(
        api.PATCH('/books/{id}/periods/{periodId}', {
          params: { header, path: { id: books.id, periodId } },
          body: { status },
        }),
      );
      await refresh();
    } catch (error) {
      setFailure(error instanceof ApiError ? error.message : t('error.unexpected'));
    }
  };

  return (
    <div className="space-y-3">
      {manage && (
        <div className="max-w-sm">
          <ApiForm
            fields={[{ name: 'year', label: t('accounting.year'), type: 'number' }]}
            initial={{ year: String(new Date().getFullYear()) }}
            schema={z.object({ year: z.string().regex(/^\d{4}$/, t('accounting.required')) })}
            submitLabel={t('accounting.addYear')}
            onSubmit={async (values) => {
              await unwrap(
                api.POST('/books/{id}/periods', {
                  params: { header, path: { id: books.id } },
                  body: { year: Number(values.year) },
                }),
              );
              await refresh();
            }}
          />
        </div>
      )}
      {failure && (
        <p role="alert" className="text-danger">
          {failure}
        </p>
      )}
      {periods.isPending && <LoadingState />}
      {periods.isError && (
        <ErrorState message={t('error.unexpected')} onRetry={() => void periods.refetch()} />
      )}
      {periods.data?.length === 0 && <EmptyState message={t('accounting.noPeriods')} />}
      <ul className="divide-y divide-line">
        {periods.data?.map((period) => (
          <li key={period.id} className="flex flex-wrap items-center justify-between gap-2 py-2">
            <span>
              {period.starts_on} – {period.ends_on} · {t(`accounting.period.${period.status}`)}
            </span>
            {manage && (
              <Button
                variant="secondary"
                onClick={() => void set(period.id, period.status === 'open' ? 'closed' : 'open')}
              >
                {t(period.status === 'open' ? 'accounting.close' : 'accounting.reopen')}
              </Button>
            )}
          </li>
        ))}
      </ul>
    </div>
  );
}
