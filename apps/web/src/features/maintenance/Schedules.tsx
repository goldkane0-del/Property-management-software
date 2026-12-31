import { useQuery } from '@tanstack/react-query';
import { useState } from 'react';
import { z } from 'zod';
import { ApiForm } from '../../components/ui/ApiForm';
import { Button } from '../../components/ui/Button';
import { Modal } from '../../components/ui/Modal';
import { EmptyState, ErrorState, LoadingState } from '../../components/ui/states';
import { api, inCompany, unwrap, type Schemas } from '../../lib/api';
import { t } from '../../lib/i18n';
import { today, useRefresh } from '../accounting/shared';
import { card, useAttempt } from '../banking/shared';
import { can, useCompany } from '../company/session';
import { categoryOptions, PlacePicker, priorityOptions, required } from './shared';

export function Schedules() {
  const { company } = useCompany();
  const header = inCompany(company.id);
  const refresh = useRefresh();
  const { attempt, alert } = useAttempt(refresh);
  const manage = can(company, 'maintenance.manage');
  const [adding, setAdding] = useState(false);
  const [created, setCreated] = useState<number>();
  const list = useQuery({
    queryKey: [company.id, 'maintenance-schedules'],
    queryFn: async () =>
      (await unwrap(api.GET('/maintenance-schedules', { params: { header } }))).data,
  });

  if (list.isPending) return <LoadingState />;
  if (list.isError) {
    return <ErrorState message={t('error.unexpected')} onRetry={() => void list.refetch()} />;
  }

  return (
    <div className="space-y-3">
      <p className="text-sm text-muted">{t('maint.scheduleHelp')}</p>
      {manage && (
        <div className="flex flex-wrap gap-2">
          <Button onClick={() => setAdding(true)}>{t('maint.newSchedule')}</Button>
          <Button
            variant="secondary"
            onClick={() =>
              void attempt(async () => {
                const result = await unwrap(
                  api.POST('/maintenance-schedule-runs', { params: { header } }),
                );
                setCreated(result.data.created);
              })
            }
          >
            {t('maint.runSchedules')}
          </Button>
        </div>
      )}
      {created !== undefined && (
        <p role="status">
          {t('maint.ordersRaised')}: {created}
        </p>
      )}
      {alert}
      {list.data.length === 0 && <EmptyState message={t('maint.noSchedules')} />}
      <ul className="space-y-2">
        {list.data.map((item) => (
          <li key={item.id} className={card}>
            <p className="font-medium">{item.title}</p>
            <p className="text-sm text-muted">
              {item.property} · {t('maint.everyMonths')} {item.every_months} · {t('maint.nextOn')}{' '}
              {item.next_on}
              {!item.active && ` · ${t('maint.paused')}`}
            </p>
            {manage && (
              <Button
                variant="secondary"
                className="mt-2"
                onClick={() =>
                  void attempt(() =>
                    unwrap(
                      api.PATCH('/maintenance-schedules/{id}', {
                        params: { header, path: { id: item.id } },
                        body: { active: !item.active },
                      }),
                    ),
                  )
                }
              >
                {t(item.active ? 'maint.pause' : 'maint.resume')}
              </Button>
            )}
          </li>
        ))}
      </ul>
      {adding && <NewSchedule onClose={() => setAdding(false)} />}
    </div>
  );
}

function NewSchedule({ onClose }: { onClose: () => void }) {
  const { company } = useCompany();
  const refresh = useRefresh();
  const [place, setPlace] = useState({ propertyId: '', unitId: '' });

  return (
    <Modal open title={t('maint.newSchedule')} onClose={onClose}>
      <PlacePicker value={place} onChange={setPlace} />
      <ApiForm
        fields={[
          { name: 'title', label: t('maint.title') },
          { name: 'category', label: t('maint.category'), options: categoryOptions() },
          { name: 'priority', label: t('maint.priorityLabel'), options: priorityOptions() },
          { name: 'every_months', label: t('maint.everyMonths'), type: 'number' },
          { name: 'next_on', label: t('maint.nextOn'), type: 'date' },
        ]}
        initial={{
          title: '',
          category: 'general',
          priority: 'normal',
          every_months: '3',
          next_on: today(),
        }}
        schema={z.object({
          title: required,
          category: required,
          priority: required,
          every_months: required,
          next_on: required,
        })}
        submitLabel={t('maint.newSchedule')}
        onSubmit={async (values) => {
          await unwrap(
            api.POST('/maintenance-schedules', {
              params: { header: inCompany(company.id) },
              body: {
                property_id: place.propertyId,
                title: values.title!,
                category: values.category as Schemas['WorkOrder']['category'],
                priority: values.priority as Schemas['WorkOrder']['priority'],
                every_months: Number(values.every_months),
                next_on: values.next_on!,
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
