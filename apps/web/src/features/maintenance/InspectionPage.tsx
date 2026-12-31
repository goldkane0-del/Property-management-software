import { useQuery } from '@tanstack/react-query';
import { useState } from 'react';
import { useParams } from 'react-router';
import { Button } from '../../components/ui/Button';
import { ErrorState, LoadingState } from '../../components/ui/states';
import { api, inCompany, unwrap, type Schemas } from '../../lib/api';
import { t } from '../../lib/i18n';
import { select, useRefresh } from '../accounting/shared';
import { card, useAttempt } from '../banking/shared';
import { can, useCompany } from '../company/session';
import { Files } from './shared';

const CONDITIONS = ['good', 'fair', 'poor', 'na'] as const;
type Item = Schemas['InspectionDetail']['items'][number];

/** The checklist while it is being done, and the printable report once completed. */
export function InspectionPage() {
  const { company } = useCompany();
  const { id = '' } = useParams();
  const header = inCompany(company.id);
  const refresh = useRefresh();
  const { attempt, alert } = useAttempt(refresh);
  const [summary, setSummary] = useState('');
  const detail = useQuery({
    queryKey: [company.id, 'inspection', id],
    queryFn: async () =>
      (await unwrap(api.GET('/inspections/{id}', { params: { header, path: { id } } }))).data,
  });

  if (detail.isPending) return <LoadingState />;
  if (detail.isError) {
    return <ErrorState message={t('error.unexpected')} onRetry={() => void detail.refetch()} />;
  }
  const inspection = detail.data;
  const manage = can(company, 'inspections.manage');
  const writable = inspection.status === 'scheduled' && (manage || inspection.mine);

  return (
    <section className="max-w-3xl space-y-4">
      <div>
        <h1 className="text-2xl font-semibold">
          {inspection.property} · {t(`inspect.kind.${inspection.kind}`)}
        </h1>
        <p className="text-muted">
          {inspection.scheduled_on} · {t(`inspect.status.${inspection.status}`)}
        </p>
      </div>
      {inspection.summary && <p>{inspection.summary}</p>}
      {alert}
      <ul className="space-y-2">
        {inspection.items.map((item) => (
          <li key={item.id} className={card}>
            {writable ? (
              <ItemForm inspectionId={id} item={item} />
            ) : (
              <p>
                <span className="font-medium">{item.name}</span>:{' '}
                {item.condition ? t(`inspect.condition.${item.condition}`) : '–'}
                {item.note && ` — ${item.note}`}
                {item.defect && ` (${t('inspect.defect')})`}
              </p>
            )}
            {manage && item.defect && !item.work_order_id && (
              <Button
                variant="secondary"
                className="mt-2 print:hidden"
                onClick={() =>
                  void attempt(() =>
                    unwrap(
                      api.POST('/inspections/{id}/items/{itemId}/work-order', {
                        params: { header, path: { id, itemId: item.id } },
                      }),
                    ),
                  )
                }
              >
                {t('maint.raiseOrder')}
              </Button>
            )}
            {item.work_order_id && <p className="text-sm text-muted">{t('inspect.ordered')}</p>}
          </li>
        ))}
      </ul>
      {writable && (
        <div className="space-y-2">
          <label className="block font-medium">
            {t('inspect.summary')}
            <textarea
              className="mt-1 w-full rounded border border-line bg-surface p-2 font-normal"
              rows={3}
              value={summary}
              onChange={(event) => setSummary(event.target.value)}
            />
          </label>
          <Button
            disabled={summary.trim() === ''}
            onClick={() =>
              void attempt(() =>
                unwrap(
                  api.POST('/inspections/{id}/complete', {
                    params: { header, path: { id } },
                    body: { summary },
                  }),
                ),
              )
            }
          >
            {t('inspect.complete')}
          </Button>
        </div>
      )}
      <Files subject="inspections" id={id} writable={writable} />
      {inspection.status === 'completed' && (
        <Button variant="secondary" className="print:hidden" onClick={() => window.print()}>
          {t('inspect.print')}
        </Button>
      )}
    </section>
  );
}

/** Saves each item as it is recorded. */
function ItemForm({ inspectionId, item }: { inspectionId: string; item: Item }) {
  const { company } = useCompany();
  const refresh = useRefresh();
  const { attempt, alert } = useAttempt(refresh);
  const [condition, setCondition] = useState<string>(item.condition ?? '');
  const [note, setNote] = useState(item.note ?? '');
  const [defect, setDefect] = useState(item.defect);

  const save = () =>
    attempt(() =>
      unwrap(
        api.PUT('/inspections/{id}/items/{itemId}', {
          params: {
            header: inCompany(company.id),
            path: { id: inspectionId, itemId: item.id },
          },
          body: {
            condition: condition as (typeof CONDITIONS)[number],
            note: note || null,
            defect,
          },
        }),
      ),
    );

  return (
    <fieldset className="space-y-2">
      <legend className="font-medium">{item.name}</legend>
      <label className="block">
        {t('inspect.conditionLabel')}
        <select
          className={select}
          value={condition}
          onChange={(event) => setCondition(event.target.value)}
        >
          <option value="">{t('billing.choose')}</option>
          {CONDITIONS.map((value) => (
            <option key={value} value={value}>
              {t(`inspect.condition.${value}`)}
            </option>
          ))}
        </select>
      </label>
      <label className="block">
        {t('maint.note')}
        <input
          className="mt-1 w-full rounded border border-line bg-surface px-3 py-2"
          value={note}
          onChange={(event) => setNote(event.target.value)}
        />
      </label>
      <label className="flex items-center gap-2">
        <input
          type="checkbox"
          checked={defect}
          onChange={(event) => setDefect(event.target.checked)}
        />
        {t('inspect.defect')}
      </label>
      <Button variant="secondary" disabled={condition === ''} onClick={() => void save()}>
        {t('inspect.saveItem')}
      </Button>
      {alert}
    </fieldset>
  );
}
