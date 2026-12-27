import { useQuery, useQueryClient } from '@tanstack/react-query';
import { z } from 'zod';
import { ApiForm } from '../../components/ui/ApiForm';
import { Button } from '../../components/ui/Button';
import { EmptyState, ErrorState, LoadingState } from '../../components/ui/states';
import { useToast } from '../../components/ui/Toast';
import { api, inCompany, unwrap } from '../../lib/api';
import { t } from '../../lib/i18n';
import { formatMoney } from '../../lib/money';
import { required } from '../auth/schemas';
import { can, useCompany } from '../company/session';

export function Valuations({
  propertyId,
  currency,
  editable,
}: {
  propertyId: string;
  currency: string;
  editable: boolean;
}) {
  const { company } = useCompany();
  const header = inCompany(company.id);
  const queryClient = useQueryClient();
  const toast = useToast();
  const manage = editable && can(company, 'properties.manage');
  const list = useQuery({
    queryKey: [company.id, 'valuations', propertyId],
    queryFn: async () =>
      (
        await unwrap(
          api.GET('/properties/{propertyId}/valuations', {
            params: { header, path: { propertyId } },
          }),
        )
      ).data,
  });
  const reload = () => queryClient.invalidateQueries({ queryKey: [company.id] });

  return (
    <div className="space-y-3">
      {list.isPending && <LoadingState />}
      {list.isError && (
        <ErrorState message={t('error.unexpected')} onRetry={() => void list.refetch()} />
      )}
      {list.data?.length === 0 && <EmptyState message={t('valuation.none')} />}
      <ul className="divide-y divide-line">
        {list.data?.map((entry) => (
          <li key={entry.id} className="flex items-center justify-between gap-2 py-2">
            <span>
              {formatMoney(entry.value, navigator.language)}
              <span className="block text-sm text-muted">
                {[entry.valued_on, entry.note].filter(Boolean).join(' · ')}
              </span>
            </span>
            {manage && (
              <Button
                variant="secondary"
                onClick={() =>
                  void unwrap(
                    api.DELETE('/valuations/{id}', { params: { header, path: { id: entry.id } } }),
                  )
                    .then(reload)
                    .catch(() => toast(t('error.unexpected')))
                }
              >
                {t('roles.delete')}
              </Button>
            )}
          </li>
        ))}
      </ul>
      {manage && (
        <div className="max-w-md">
          <ApiForm
            fields={[
              { name: 'amount', label: `${t('valuation.amount')} (${currency})` },
              { name: 'valued_on', label: t('valuation.date'), type: 'date' },
              { name: 'note', label: t('valuation.note') },
            ]}
            schema={z.object({ amount: required, valued_on: required, note: z.string() })}
            submitLabel={t('valuation.add')}
            onSubmit={async (values) => {
              await unwrap(
                api.POST('/properties/{propertyId}/valuations', {
                  params: { header, path: { propertyId } },
                  body: {
                    amount: (values.amount ?? '').replaceAll(',', '').trim(),
                    valued_on: values.valued_on ?? '',
                    note: values.note?.trim() || null,
                  },
                }),
              );
              await reload();
            }}
          />
        </div>
      )}
    </div>
  );
}
