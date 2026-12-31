import { useQuery } from '@tanstack/react-query';
import { useState } from 'react';
import { Link } from 'react-router';
import { z } from 'zod';
import { ApiForm } from '../../components/ui/ApiForm';
import { Button } from '../../components/ui/Button';
import { Modal } from '../../components/ui/Modal';
import { Pager } from '../../components/ui/Pager';
import { EmptyState, ErrorState, LoadingState } from '../../components/ui/states';
import { api, inCompany, unwrap, type Schemas } from '../../lib/api';
import { t } from '../../lib/i18n';
import { today, useRefresh } from '../accounting/shared';
import { card } from '../banking/shared';
import { can, useCompany } from '../company/session';
import { choose, PlacePicker, required, useAssignees } from './shared';

const KINDS = ['move_in', 'move_out', 'routine', 'other'] as const;

export function InspectionsPage() {
  const { company } = useCompany();
  const header = inCompany(company.id);
  const [page, setPage] = useState(1);
  const [adding, setAdding] = useState<'inspection' | 'template'>();
  const list = useQuery({
    queryKey: [company.id, 'inspections', page],
    queryFn: () => unwrap(api.GET('/inspections', { params: { header, query: { page } } })),
    enabled: can(company, 'inspections.view'),
  });

  if (!can(company, 'inspections.view')) return <p>{t('maint.noAccess')}</p>;
  if (list.isPending) return <LoadingState />;
  if (list.isError) {
    return <ErrorState message={t('error.unexpected')} onRetry={() => void list.refetch()} />;
  }

  return (
    <section className="max-w-3xl space-y-4">
      <h1 className="text-2xl font-semibold">{t('nav.inspections')}</h1>
      {can(company, 'inspections.manage') && (
        <div className="flex flex-wrap gap-2">
          <Button onClick={() => setAdding('inspection')}>{t('inspect.schedule')}</Button>
          <Button variant="secondary" onClick={() => setAdding('template')}>
            {t('inspect.newChecklist')}
          </Button>
        </div>
      )}
      {list.data.total === 0 && <EmptyState message={t('inspect.none')} />}
      <ul className="space-y-2">
        {list.data.data.map((item) => (
          <li key={item.id} className={card}>
            <Link className="font-medium underline" to={`/inspections/${item.id}`}>
              {item.property} · {t(`inspect.kind.${item.kind}`)}
            </Link>
            <p className="text-sm text-muted">
              {item.scheduled_on} · {t(`inspect.status.${item.status}`)}
            </p>
          </li>
        ))}
      </ul>
      <Pager page={page} lastPage={list.data.last_page} onPage={setPage} />
      {adding === 'inspection' && <Schedule onClose={() => setAdding(undefined)} />}
      {adding === 'template' && <Template onClose={() => setAdding(undefined)} />}
    </section>
  );
}

function Schedule({ onClose }: { onClose: () => void }) {
  const { company } = useCompany();
  const header = inCompany(company.id);
  const refresh = useRefresh();
  const staff = useAssignees(true);
  const [place, setPlace] = useState({ propertyId: '', unitId: '' });
  const templates = useQuery({
    queryKey: [company.id, 'inspection-templates'],
    queryFn: async () =>
      (await unwrap(api.GET('/inspection-templates', { params: { header } }))).data,
  });

  return (
    <Modal open title={t('inspect.schedule')} onClose={onClose}>
      {templates.isPending && <LoadingState />}
      {templates.data?.length === 0 && <p>{t('inspect.checklistFirst')}</p>}
      {templates.data && templates.data.length > 0 && (
        <>
          <PlacePicker value={place} onChange={setPlace} />
          <ApiForm
            fields={[
              {
                name: 'template_id',
                label: t('inspect.checklist'),
                options: choose(
                  templates.data.map((item) => ({ value: item.id, label: item.name })),
                ),
              },
              {
                name: 'kind',
                label: t('inspect.type'),
                options: KINDS.map((value) => ({ value, label: t(`inspect.kind.${value}`) })),
              },
              { name: 'scheduled_on', label: t('maint.scheduledOn'), type: 'date' },
              {
                name: 'assignee_id',
                label: t('maint.assignee'),
                options: choose(
                  (staff.data ?? []).map((item) => ({ value: item.id, label: item.name })),
                ),
              },
            ]}
            initial={{ template_id: '', kind: 'routine', scheduled_on: today(), assignee_id: '' }}
            schema={z.object({
              template_id: required,
              kind: required,
              scheduled_on: required,
              assignee_id: z.string(),
            })}
            submitLabel={t('inspect.schedule')}
            onSubmit={async (values) => {
              await unwrap(
                api.POST('/inspections', {
                  params: { header },
                  body: {
                    template_id: values.template_id!,
                    kind: values.kind as Schemas['Inspection']['kind'],
                    scheduled_on: values.scheduled_on!,
                    assignee_id: values.assignee_id || null,
                    property_id: place.propertyId,
                    unit_id: place.unitId || null,
                  },
                }),
              );
              await refresh();
              onClose();
            }}
          />
        </>
      )}
    </Modal>
  );
}

function Template({ onClose }: { onClose: () => void }) {
  const { company } = useCompany();
  const refresh = useRefresh();
  const [name, setName] = useState('');
  const [items, setItems] = useState('');

  return (
    <Modal open title={t('inspect.newChecklist')} onClose={onClose}>
      <label className="mb-3 block font-medium">
        {t('inspect.items')}
        <textarea
          className="mt-1 w-full rounded border border-line bg-surface p-2 font-normal"
          rows={6}
          value={items}
          onChange={(event) => setItems(event.target.value)}
        />
      </label>
      <ApiForm
        fields={[{ name: 'name', label: t('inspect.checklistName') }]}
        initial={{ name }}
        schema={z.object({ name: required })}
        submitLabel={t('inspect.saveChecklist')}
        onSubmit={async (values) => {
          setName(values.name!);
          await unwrap(
            api.POST('/inspection-templates', {
              params: { header: inCompany(company.id) },
              body: { name: values.name!, items },
            }),
          );
          await refresh();
          onClose();
        }}
      />
    </Modal>
  );
}
