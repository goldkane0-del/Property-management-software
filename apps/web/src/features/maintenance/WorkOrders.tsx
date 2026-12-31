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
import { toDecimalString } from '../../lib/money';
import { today, useRefresh } from '../accounting/shared';
import { card, money, useAttempt } from '../banking/shared';
import { can, useCompany } from '../company/session';
import {
  categoryOptions,
  choose,
  Files,
  PlacePicker,
  priorityOptions,
  required,
  useAssignees,
} from './shared';

type Order = Schemas['WorkOrder'];

export function WorkOrders() {
  const { company } = useCompany();
  const header = inCompany(company.id);
  const [page, setPage] = useState(1);
  const [mine, setMine] = useState(false);
  const [adding, setAdding] = useState(false);
  const [open, setOpen] = useState<string>();
  const list = useQuery({
    queryKey: [company.id, 'work-orders', page, mine],
    queryFn: () =>
      unwrap(
        api.GET('/work-orders', {
          params: { header, query: { page, ...(mine ? { mine: 1 } : {}) } },
        }),
      ),
  });

  if (list.isPending) return <LoadingState />;
  if (list.isError) {
    return <ErrorState message={t('error.unexpected')} onRetry={() => void list.refetch()} />;
  }

  return (
    <div className="space-y-3">
      <div className="flex flex-wrap items-center gap-3">
        {can(company, 'maintenance.manage') && (
          <Button onClick={() => setAdding(true)}>{t('maint.newOrder')}</Button>
        )}
        <label className="flex items-center gap-2">
          <input
            type="checkbox"
            checked={mine}
            onChange={(event) => {
              setMine(event.target.checked);
              setPage(1);
            }}
          />
          {t('maint.onlyMine')}
        </label>
      </div>
      {list.data.total === 0 && <EmptyState message={t('maint.noOrders')} />}
      <ul className="space-y-2">
        {list.data.data.map((order) => (
          <li key={order.id} className={card}>
            <button
              type="button"
              className="font-medium underline"
              onClick={() => setOpen(order.id)}
            >
              {order.title}
            </button>
            <p className="text-sm text-muted">
              {order.property} · {t(`maint.status.${order.status}`)} ·{' '}
              {t(`maint.priority.${order.priority}`)}
              {order.scheduled_on && ` · ${order.scheduled_on}`}
              {order.estimate && ` · ${money(order.estimate)}`}
            </p>
          </li>
        ))}
      </ul>
      <Pager page={page} lastPage={list.data.last_page} onPage={setPage} />
      {adding && <NewWorkOrder onClose={() => setAdding(false)} />}
      {open && <OrderDetail id={open} onClose={() => setOpen(undefined)} />}
    </div>
  );
}

export function NewWorkOrder(props: { from?: Schemas['MaintenanceRequest']; onClose: () => void }) {
  const { company } = useCompany();
  const refresh = useRefresh();
  const { from } = props;
  const [place, setPlace] = useState({
    propertyId: from?.property_id ?? '',
    unitId: from?.unit_id ?? '',
  });

  return (
    <Modal open title={t('maint.newOrder')} onClose={props.onClose}>
      {!from && <PlacePicker value={place} onChange={setPlace} />}
      <ApiForm
        fields={[
          { name: 'title', label: t('maint.title') },
          { name: 'instructions', label: t('maint.instructions') },
          { name: 'category', label: t('maint.category'), options: categoryOptions() },
          { name: 'priority', label: t('maint.priorityLabel'), options: priorityOptions() },
        ]}
        initial={{
          title: from?.title ?? '',
          instructions: from?.description ?? '',
          category: from?.category ?? 'general',
          priority: from?.priority ?? 'normal',
        }}
        schema={z.object({
          title: required,
          instructions: z.string(),
          category: required,
          priority: required,
        })}
        submitLabel={t('maint.newOrder')}
        onSubmit={async (values) => {
          await unwrap(
            api.POST('/work-orders', {
              params: { header: inCompany(company.id) },
              body: {
                title: values.title!,
                instructions: values.instructions || null,
                category: values.category as Order['category'],
                priority: values.priority as Order['priority'],
                property_id: place.propertyId,
                unit_id: place.unitId || null,
                request_id: from?.id ?? null,
              },
            }),
          );
          await refresh();
          props.onClose();
        }}
      />
    </Modal>
  );
}

function OrderDetail({ id, onClose }: { id: string; onClose: () => void }) {
  const { company } = useCompany();
  const header = inCompany(company.id);
  const detail = useQuery({
    queryKey: [company.id, 'work-order', id],
    queryFn: async () =>
      (await unwrap(api.GET('/work-orders/{id}', { params: { header, path: { id } } }))).data,
  });

  return (
    <Modal open title={detail.data?.title ?? t('maint.tab.work')} onClose={onClose}>
      {detail.isPending && <LoadingState />}
      {detail.isError && (
        <ErrorState message={t('error.unexpected')} onRetry={() => void detail.refetch()} />
      )}
      {detail.data && <OrderBody order={detail.data} />}
    </Modal>
  );
}

function OrderBody({ order }: { order: Schemas['WorkOrderDetail'] }) {
  const { company } = useCompany();
  const header = inCompany(company.id);
  const refresh = useRefresh();
  const { attempt, alert } = useAttempt(refresh);
  const [note, setNote] = useState('');
  const [form, setForm] = useState<'assign' | 'bill' | 'review'>();
  const manage = can(company, 'maintenance.manage');
  const worker = manage || (order.mine && can(company, 'maintenance.work'));
  const open = order.status !== 'completed' && order.status !== 'cancelled';
  const path = { id: order.id };

  const status = (next: 'in_progress' | 'completed' | 'cancelled') =>
    attempt(() =>
      unwrap(
        api.POST('/work-orders/{id}/status', {
          params: { header, path },
          body: { status: next, note: note || null },
        }),
      ),
    );

  return (
    <div className="space-y-3">
      <p className="text-sm text-muted">
        {order.property} · {t(`maint.status.${order.status}`)}
        {order.estimate && ` · ${t('maint.estimate')} ${money(order.estimate)}`}
      </p>
      {order.instructions && <p>{order.instructions}</p>}
      {order.completion_note && <p>{order.completion_note}</p>}
      {open && worker && (
        <div className="space-y-2">
          <label className="block">
            {t('maint.note')}
            <input
              className="mt-1 w-full rounded border border-line bg-surface px-3 py-2"
              value={note}
              onChange={(event) => setNote(event.target.value)}
            />
          </label>
          <div className="flex flex-wrap gap-2">
            {manage && order.status === 'awaiting_approval' && (
              <Button
                onClick={() =>
                  void attempt(() =>
                    unwrap(
                      api.POST('/work-orders/{id}/approve', {
                        params: { header, path },
                        body: { note: note || null },
                      }),
                    ),
                  )
                }
              >
                {t('maint.approve')}
              </Button>
            )}
            {(order.status === 'open' || order.status === 'assigned') && (
              <Button variant="secondary" onClick={() => void status('in_progress')}>
                {t('maint.start')}
              </Button>
            )}
            {order.status !== 'awaiting_approval' && (
              <Button onClick={() => void status('completed')}>{t('maint.complete')}</Button>
            )}
            {manage && (
              <Button variant="secondary" onClick={() => void status('cancelled')}>
                {t('maint.cancel')}
              </Button>
            )}
          </div>
        </div>
      )}
      {alert}
      <div className="flex flex-wrap gap-2">
        {manage && open && (
          <Button variant="secondary" onClick={() => setForm('assign')}>
            {t('maint.assign')}
          </Button>
        )}
        {can(company, 'ledger.manage') &&
          order.status === 'completed' &&
          order.vendor_id &&
          !order.billed && (
            <Button variant="secondary" onClick={() => setForm('bill')}>
              {t('maint.recordBill')}
            </Button>
          )}
        {manage && order.status === 'completed' && order.vendor_id && (
          <Button variant="secondary" onClick={() => setForm('review')}>
            {t('maint.rate')}
          </Button>
        )}
      </div>
      {form === 'assign' && <Assign order={order} done={() => setForm(undefined)} />}
      {form === 'bill' && <RecordBill order={order} done={() => setForm(undefined)} />}
      {form === 'review' && <Review order={order} done={() => setForm(undefined)} />}
      <Files subject="work-orders" id={order.id} writable={worker} />
      <h3 className="font-medium">{t('maint.history')}</h3>
      <ul className="space-y-1 text-sm">
        {order.history.map((event, index) => (
          <li key={index}>
            {t(`maint.event.${event.action}` as Parameters<typeof t>[0])} · {event.by}
            {event.note && ` — ${event.note}`}
          </li>
        ))}
      </ul>
    </div>
  );
}

function Assign({ order, done }: { order: Order; done: () => void }) {
  const { company } = useCompany();
  const header = inCompany(company.id);
  const refresh = useRefresh();
  const staff = useAssignees(true);
  const vendors = useQuery({
    queryKey: [company.id, 'vendors'],
    queryFn: async () => (await unwrap(api.GET('/vendors', { params: { header } }))).data,
  });
  if (!staff.data || !vendors.data) return <LoadingState />;

  return (
    <ApiForm
      fields={[
        {
          name: 'vendor_id',
          label: t('maint.vendor'),
          options: choose(
            vendors.data
              .filter((vendor) => vendor.active)
              .map((vendor) => ({ value: vendor.id, label: vendor.name })),
          ),
        },
        {
          name: 'assignee_id',
          label: t('maint.assignee'),
          options: choose(staff.data.map((item) => ({ value: item.id, label: item.name }))),
        },
        { name: 'scheduled_on', label: t('maint.scheduledOn'), type: 'date' },
        { name: 'estimate', label: t('maint.estimate') },
      ]}
      initial={{
        vendor_id: order.vendor_id ?? '',
        assignee_id: order.assignee_id ?? '',
        scheduled_on: order.scheduled_on ?? '',
        estimate: order.estimate ? toDecimalString(order.estimate) : '',
      }}
      schema={z.object({
        vendor_id: z.string(),
        assignee_id: z.string(),
        scheduled_on: z.string(),
        estimate: z.string(),
      })}
      submitLabel={t('maint.assign')}
      onSubmit={async (values) => {
        await unwrap(
          api.PUT('/work-orders/{id}/assign', {
            params: { header, path: { id: order.id } },
            body: {
              vendor_id: values.vendor_id || null,
              assignee_id: values.assignee_id || null,
              scheduled_on: values.scheduled_on || null,
              estimate: values.estimate || null,
            },
          }),
        );
        await refresh();
        done();
      }}
    />
  );
}

function RecordBill({ order, done }: { order: Order; done: () => void }) {
  const { company } = useCompany();
  const refresh = useRefresh();

  return (
    <ApiForm
      fields={[
        { name: 'amount', label: t('billing.amount') },
        { name: 'reference', label: t('billing.reference') },
        { name: 'issued_on', label: t('banking.issuedOn'), type: 'date' },
        { name: 'due_on', label: t('billing.dueOn'), type: 'date' },
      ]}
      initial={{
        amount: order.estimate ? toDecimalString(order.estimate) : '',
        reference: '',
        issued_on: today(),
        due_on: today(),
      }}
      schema={z.object({
        amount: required,
        reference: required,
        issued_on: required,
        due_on: required,
      })}
      submitLabel={t('maint.recordBill')}
      onSubmit={async (values) => {
        await unwrap(
          api.POST('/work-orders/{id}/bill', {
            params: { header: inCompany(company.id), path: { id: order.id } },
            body: values as {
              amount: string;
              reference: string;
              issued_on: string;
              due_on: string;
            },
          }),
        );
        await refresh();
        done();
      }}
    />
  );
}

function Review({ order, done }: { order: Order; done: () => void }) {
  const { company } = useCompany();
  const refresh = useRefresh();

  return (
    <ApiForm
      fields={[
        {
          name: 'rating',
          label: t('maint.rating'),
          options: ['5', '4', '3', '2', '1'].map((value) => ({ value, label: value })),
        },
        { name: 'review', label: t('maint.review') },
      ]}
      initial={{ rating: String(order.rating ?? 5), review: '' }}
      schema={z.object({ rating: required, review: z.string() })}
      submitLabel={t('maint.rate')}
      onSubmit={async (values) => {
        await unwrap(
          api.POST('/work-orders/{id}/review', {
            params: { header: inCompany(company.id), path: { id: order.id } },
            body: { rating: Number(values.rating), review: values.review || null },
          }),
        );
        await refresh();
        done();
      }}
    />
  );
}
