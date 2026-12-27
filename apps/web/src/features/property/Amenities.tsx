import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import { z } from 'zod';
import { ApiForm } from '../../components/ui/ApiForm';
import { Button } from '../../components/ui/Button';
import { Modal } from '../../components/ui/Modal';
import { ErrorState, LoadingState } from '../../components/ui/states';
import { useToast } from '../../components/ui/Toast';
import { api, inCompany, unwrap } from '../../lib/api';
import { t } from '../../lib/i18n';
import { required } from '../auth/schemas';
import { can, useCompany } from '../company/session';
import { Checklist } from './Checklist';

type Unit = { id: string; number: string };
/** null is the property itself. */
type Target = { unit: string | null };

export function Amenities({
  propertyId,
  units,
  editable,
}: {
  propertyId: string;
  units: Unit[];
  editable: boolean;
}) {
  const { company } = useCompany();
  const header = inCompany(company.id);
  const queryClient = useQueryClient();
  const toast = useToast();
  const [target, setTarget] = useState<Target>();
  const manage = editable && can(company, 'properties.manage');
  const catalogue = useQuery({
    queryKey: [company.id, 'amenities'],
    queryFn: async () => (await unwrap(api.GET('/amenities', { params: { header } }))).data,
  });
  const linked = useQuery({
    queryKey: [company.id, 'property-amenities', propertyId],
    queryFn: async () =>
      (
        await unwrap(
          api.GET('/properties/{propertyId}/amenities', {
            params: { header, path: { propertyId } },
          }),
        )
      ).data,
  });

  if (catalogue.isPending || linked.isPending) return <LoadingState />;
  if (catalogue.isError || linked.isError) {
    return <ErrorState message={t('error.unexpected')} onRetry={() => void linked.refetch()} />;
  }

  const idsOf = (unit: string | null) =>
    unit === null ? linked.data.property : (linked.data.units[unit] ?? []);
  const names = (ids: string[]) =>
    catalogue.data
      .filter((a) => ids.includes(a.id))
      .map((a) => a.name)
      .join(', ') || '–';
  const rows = [
    { unit: null, label: t('photo.wholeProperty') },
    ...units.map((u) => ({ unit: u.id, label: `${t('unit.number')} ${u.number}` })),
  ];
  const reload = () => queryClient.invalidateQueries({ queryKey: [company.id] });

  return (
    <div>
      <ul className="divide-y divide-line">
        {rows.map((row) => (
          <li key={row.unit ?? 'property'} className="flex items-center justify-between gap-2 py-2">
            <span>
              <span className="font-medium">{row.label}:</span> {names(idsOf(row.unit))}
            </span>
            {manage && (
              <Button variant="secondary" onClick={() => setTarget({ unit: row.unit })}>
                {t('amenity.choose')}
              </Button>
            )}
          </li>
        ))}
      </ul>
      <Modal
        open={target !== undefined}
        title={t('amenity.title')}
        onClose={() => setTarget(undefined)}
      >
        {target && (
          <div className="space-y-4">
            <Checklist
              key={`${target.unit}-${catalogue.data.length}`}
              groups={(['amenity', 'facility'] as const).map((kind) => ({
                key: kind,
                label: t(`amenity.kind.${kind}`),
                options: catalogue.data.filter((a) => a.kind === kind),
                selected: idsOf(target.unit),
              }))}
              onSave={(selected) => {
                const unit = target.unit;
                setTarget(undefined);
                const ids = (kind: 'amenity' | 'facility') =>
                  (selected[kind] ?? []).filter((id) =>
                    catalogue.data.some((a) => a.id === id && a.kind === kind),
                  );
                void unwrap(
                  api.PUT('/properties/{propertyId}/amenities', {
                    params: { header, path: { propertyId } },
                    body: { unit_id: unit, amenity_ids: [...ids('amenity'), ...ids('facility')] },
                  }),
                )
                  .then(reload)
                  .catch(() => toast(t('error.unexpected')));
              }}
            />
            <ApiForm
              fields={[
                { name: 'name', label: t('amenity.new') },
                {
                  name: 'kind',
                  label: t('amenity.kind'),
                  options: [
                    { value: 'amenity', label: t('amenity.kind.amenity') },
                    { value: 'facility', label: t('amenity.kind.facility') },
                  ],
                },
              ]}
              schema={z.object({ name: required, kind: required })}
              submitLabel={t('amenity.add')}
              onSubmit={async (values) => {
                await unwrap(
                  api.POST('/amenities', {
                    params: { header },
                    body: {
                      name: values.name ?? '',
                      kind: (values.kind || 'amenity') as 'amenity' | 'facility',
                    },
                  }),
                );
                await reload();
              }}
            />
          </div>
        )}
      </Modal>
    </div>
  );
}
