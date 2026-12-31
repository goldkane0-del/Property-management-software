import { useQuery } from '@tanstack/react-query';
import { useState } from 'react';
import { z } from 'zod';
import { Button } from '../../components/ui/Button';
import { api, ApiError, inCompany, unwrap } from '../../lib/api';
import { t } from '../../lib/i18n';
import { select } from '../accounting/shared';
import { can, useCompany } from '../company/session';

export const CATEGORIES = [
  'plumbing',
  'electrical',
  'hvac',
  'appliance',
  'structural',
  'cleaning',
  'pest',
  'security',
  'grounds',
  'general',
] as const;
export const PRIORITIES = ['low', 'normal', 'high', 'urgent'] as const;
export const required = z.string().min(1, t('billing.required'));

export const categoryOptions = () =>
  CATEGORIES.map((value) => ({ value, label: t(`maint.cat.${value}`) }));
export const priorityOptions = () =>
  PRIORITIES.map((value) => ({ value, label: t(`maint.priority.${value}`) }));
export const choose = (items: { value: string; label: string }[]) => [
  { value: '', label: t('billing.choose') },
  ...items,
];

export type Place = { propertyId: string; unitId: string };

/** Chooses a property and, optionally, one of its units. */
export function PlacePicker({ value, onChange }: { value: Place; onChange: (p: Place) => void }) {
  const { company } = useCompany();
  const header = inCompany(company.id);
  const properties = useQuery({
    queryKey: [company.id, 'properties', 'all'],
    queryFn: async () => (await unwrap(api.GET('/properties', { params: { header } }))).data,
  });
  const detail = useQuery({
    queryKey: [company.id, 'property', value.propertyId],
    queryFn: async () =>
      (
        await unwrap(
          api.GET('/properties/{id}', { params: { header, path: { id: value.propertyId } } }),
        )
      ).data,
    enabled: value.propertyId !== '',
  });

  return (
    <div className="mb-3 space-y-3">
      <label className="block font-medium">
        {t('banking.property')}
        <select
          className={select}
          value={value.propertyId}
          onChange={(event) => onChange({ propertyId: event.target.value, unitId: '' })}
        >
          <option value="">{t('billing.choose')}</option>
          {properties.data?.map((item) => (
            <option key={item.id} value={item.id}>
              {item.name}
            </option>
          ))}
        </select>
      </label>
      {(detail.data?.units.length ?? 0) > 0 && (
        <label className="block font-medium">
          {t('unit.number')}
          <select
            className={select}
            value={value.unitId}
            onChange={(event) => onChange({ ...value, unitId: event.target.value })}
          >
            <option value="">{t('maint.wholeProperty')}</option>
            {detail.data?.units.map((unit) => (
              <option key={unit.id} value={unit.id}>
                {unit.number}
              </option>
            ))}
          </select>
        </label>
      )}
    </div>
  );
}

export function useAssignees(enabled: boolean) {
  const { company } = useCompany();
  return useQuery({
    queryKey: [company.id, 'assignees'],
    queryFn: async () =>
      (
        await unwrap(
          api.GET('/maintenance-assignees', { params: { header: inCompany(company.id) } }),
        )
      ).data,
    enabled: enabled && can(company, 'maintenance.manage'),
  });
}

const KINDS = ['before', 'after', 'photo', 'document'] as const;

/** Photographs and documents attached to a vendor, work order or inspection. */
export function Files(props: {
  subject: 'vendors' | 'work-orders' | 'inspections';
  id: string;
  writable: boolean;
}) {
  const { company } = useCompany();
  const header = inCompany(company.id);
  const [kind, setKind] = useState<(typeof KINDS)[number]>('photo');
  const [failure, setFailure] = useState<string>();
  const [busy, setBusy] = useState(false);
  const path = { subject: props.subject, id: props.id };
  const list = useQuery({
    queryKey: [company.id, 'maintenance-files', props.subject, props.id],
    queryFn: async () =>
      (await unwrap(api.GET('/{subject}/{id}/files', { params: { header, path } }))).data,
  });

  const run = async (work: () => Promise<unknown>) => {
    setFailure(undefined);
    setBusy(true);
    try {
      await work();
    } catch (error) {
      if (error instanceof ApiError) {
        setFailure(Object.values(error.fields)[0]?.[0] ?? error.message);
      } else setFailure(t('error.unexpected'));
    } finally {
      setBusy(false);
    }
  };

  const upload = (file: File) =>
    run(async () => {
      const form = new FormData();
      form.set('file', file);
      form.set('kind', kind);
      await unwrap(
        api.POST('/{subject}/{id}/files', {
          params: { header, path },
          body: {} as never,
          bodySerializer: () => form,
        }),
      );
      await list.refetch();
    });

  const download = (id: string, name: string) =>
    run(async () => {
      const file = await unwrap(
        api.GET('/maintenance-files/{id}', {
          params: { header, path: { id } },
          parseAs: 'blob',
        }),
      );
      const url = URL.createObjectURL(
        new Blob([file as unknown as Blob], { type: 'application/octet-stream' }),
      );
      const link = window.document.createElement('a');
      link.href = url;
      link.download = name;
      link.click();
      URL.revokeObjectURL(url);
    });

  return (
    <div className="space-y-2">
      <h3 className="font-medium">{t('maint.files')}</h3>
      <ul className="space-y-1">
        {list.data?.map((file) => (
          <li key={file.id}>
            <button
              type="button"
              className="underline"
              onClick={() => void download(file.id, file.name)}
            >
              {t(`maint.file.${file.kind}`)}: {file.name}
            </button>
          </li>
        ))}
      </ul>
      {props.writable && (
        <div className="space-y-2 print:hidden">
          <label className="block">
            {t('maint.fileKind')}
            <select
              className={select}
              value={kind}
              onChange={(event) => setKind(event.target.value as (typeof KINDS)[number])}
            >
              {KINDS.map((value) => (
                <option key={value} value={value}>
                  {t(`maint.file.${value}`)}
                </option>
              ))}
            </select>
          </label>
          <label className="block">
            {t('maint.addFile')}
            <input
              type="file"
              className="mt-1 block w-full"
              accept=".jpg,.jpeg,.png,.webp,.pdf"
              disabled={busy}
              onChange={(event) => {
                const file = event.target.files?.[0];
                event.target.value = '';
                if (file) void upload(file);
              }}
            />
          </label>
        </div>
      )}
      {failure && (
        <p role="alert" className="text-danger">
          {failure}
        </p>
      )}
      {list.isError && <Button onClick={() => void list.refetch()}>{t('common.retry')}</Button>}
    </div>
  );
}
