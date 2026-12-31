import { useQuery } from '@tanstack/react-query';
import { useState } from 'react';
import { z } from 'zod';
import { ApiForm } from '../../components/ui/ApiForm';
import { Button } from '../../components/ui/Button';
import { Modal } from '../../components/ui/Modal';
import { Pager } from '../../components/ui/Pager';
import { EmptyState, ErrorState, LoadingState } from '../../components/ui/states';
import { api, inCompany, unwrap, type Schemas } from '../../lib/api';
import { t } from '../../lib/i18n';
import { useRefresh } from '../accounting/shared';
import { card, useAttempt } from '../banking/shared';
import { can, useCompany } from '../company/session';
import { categoryOptions, PlacePicker, priorityOptions, required } from './shared';
import { NewWorkOrder } from './WorkOrders';

export function Requests() {
  const { company } = useCompany();
  const header = inCompany(company.id);
  const refresh = useRefresh();
  const { attempt, alert } = useAttempt(refresh);
  const manage = can(company, 'maintenance.manage');
  const [page, setPage] = useState(1);
  const [adding, setAdding] = useState(false);
  const [ordering, setOrdering] = useState<Schemas['MaintenanceRequest']>();
  const list = useQuery({
    queryKey: [company.id, 'maintenance-requests', page],
    queryFn: () =>
      unwrap(api.GET('/maintenance-requests', { params: { header, query: { page } } })),
  });

  if (list.isPending) return <LoadingState />;
  if (list.isError) {
    return <ErrorState message={t('error.unexpected')} onRetry={() => void list.refetch()} />;
  }

  const set = (id: string, status: 'open' | 'resolved' | 'cancelled') =>
    attempt(() =>
      unwrap(
        api.PATCH('/maintenance-requests/{id}', {
          params: { header, path: { id } },
          body: { status },
        }),
      ),
    );

  return (
    <div className="space-y-3">
      {can(company, 'maintenance.work') && can(company, 'properties.view') && (
        <Button onClick={() => setAdding(true)}>{t('maint.report')}</Button>
      )}
      {alert}
      {list.data.total === 0 && <EmptyState message={t('maint.noRequests')} />}
      <ul className="space-y-2">
        {list.data.data.map((item) => (
          <li key={item.id} className={card}>
            <p className="font-medium">{item.title}</p>
            <p className="text-sm text-muted">
              {item.property} · {t(`maint.cat.${item.category}`)} ·{' '}
              {t(`maint.priority.${item.priority}`)} · {t(`maint.request.${item.status}`)}
            </p>
            <p className="text-sm">{item.description}</p>
            {manage && (item.status === 'open' || item.status === 'in_progress') && (
              <div className="mt-2 flex flex-wrap gap-2">
                <Button onClick={() => setOrdering(item)}>{t('maint.raiseOrder')}</Button>
                <Button variant="secondary" onClick={() => void set(item.id, 'resolved')}>
                  {t('maint.resolve')}
                </Button>
                <Button variant="secondary" onClick={() => void set(item.id, 'cancelled')}>
                  {t('maint.cancel')}
                </Button>
              </div>
            )}
          </li>
        ))}
      </ul>
      <Pager page={page} lastPage={list.data.last_page} onPage={setPage} />
      {adding && <Report onClose={() => setAdding(false)} />}
      {ordering && <NewWorkOrder from={ordering} onClose={() => setOrdering(undefined)} />}
    </div>
  );
}

function Report({ onClose }: { onClose: () => void }) {
  const { company } = useCompany();
  const refresh = useRefresh();
  const [place, setPlace] = useState({ propertyId: '', unitId: '' });

  return (
    <Modal open title={t('maint.report')} onClose={onClose}>
      <PlacePicker value={place} onChange={setPlace} />
      <ApiForm
        fields={[
          { name: 'title', label: t('maint.title') },
          { name: 'description', label: t('billing.description') },
          { name: 'category', label: t('maint.category'), options: categoryOptions() },
          { name: 'priority', label: t('maint.priorityLabel'), options: priorityOptions() },
        ]}
        initial={{ title: '', description: '', category: 'general', priority: 'normal' }}
        schema={z.object({
          title: required,
          description: required,
          category: required,
          priority: required,
        })}
        submitLabel={t('maint.report')}
        onSubmit={async (values) => {
          await unwrap(
            api.POST('/maintenance-requests', {
              params: { header: inCompany(company.id) },
              body: {
                ...(values as { title: string; description: string }),
                category: values.category as Schemas['MaintenanceRequest']['category'],
                priority: values.priority as Schemas['MaintenanceRequest']['priority'],
                property_id: place.propertyId,
                unit_id: place.unitId || null,
              },
            }),
          );
          await refresh();
          onClose();
        }}
      />
    </Modal>
  );
}
