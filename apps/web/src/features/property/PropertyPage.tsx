import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import { useNavigate, useParams } from 'react-router';
import { z } from 'zod';
import { ApiForm } from '../../components/ui/ApiForm';
import { Button } from '../../components/ui/Button';
import { DataTable } from '../../components/ui/DataTable';
import { Modal } from '../../components/ui/Modal';
import { EmptyState, ErrorState, LoadingState } from '../../components/ui/states';
import { useToast } from '../../components/ui/Toast';
import { api, ApiError, inCompany, unwrap, type Schemas } from '../../lib/api';
import { formatInstant } from '../../lib/dates';
import { actionLabel, t } from '../../lib/i18n';
import { required } from '../auth/schemas';
import { can, useCompany } from '../company/session';
import { Documents } from '../document/Documents';
import { Amenities } from './Amenities';
import { Ownership } from './Ownership';
import { Photos } from './Photos';
import { Valuations } from './Valuations';
import {
  options,
  orNull,
  propertyBody,
  propertyFields,
  propertyShape,
  typeLabel,
  UNIT_STATUSES,
} from './fields';

type Open =
  | { kind: 'property' | 'building' }
  | { kind: 'unit'; unit?: Schemas['Unit'] }
  | { kind: 'history'; unit: Schemas['Unit'] };

export function PropertyPage() {
  const { id = '' } = useParams();
  const { company } = useCompany();
  const header = inCompany(company.id);
  const queryClient = useQueryClient();
  const navigate = useNavigate();
  const toast = useToast();
  const [open, setOpen] = useState<Open>();

  const detail = useQuery({
    queryKey: [company.id, 'property', id],
    queryFn: async () =>
      (await unwrap(api.GET('/properties/{id}', { params: { header, path: { id } } }))).data,
  });
  const branches = useQuery({
    queryKey: [company.id, 'branches', 1],
    queryFn: () => unwrap(api.GET('/branches', { params: { header } })),
  });

  if (detail.isPending) return <LoadingState />;
  if (detail.isError) {
    return <ErrorState message={t('property.unavailable')} onRetry={() => void detail.refetch()} />;
  }
  const property = detail.data;
  const manage = can(company, 'properties.manage') && !property.archived;
  const reload = () => queryClient.invalidateQueries({ queryKey: [company.id] });
  const saved = async () => {
    setOpen(undefined);
    await reload();
  };
  const change = async (action: () => Promise<unknown>) => {
    try {
      await action();
      await reload();
    } catch (error) {
      toast(error instanceof ApiError ? error.message : t('error.unexpected'));
    }
  };
  const path = { params: { header, path: { id } } };
  const buildingName = (buildingId: string | null) =>
    property.buildings.find((b) => b.id === buildingId)?.name ?? '–';

  return (
    <section className="max-w-4xl space-y-6">
      <div>
        <h1 className="text-2xl font-semibold">{property.name}</h1>
        <p className="text-muted">
          {[
            typeLabel(property.type),
            t(`property.status.${property.status}`),
            property.address_line,
            property.city,
            property.country,
          ]
            .filter(Boolean)
            .join(' · ')}
          {property.archived && ` · ${t('property.archived')}`}
        </p>
        {property.description && <p className="mt-2">{property.description}</p>}
      </div>
      <div className="flex flex-wrap gap-2">
        {manage && (
          <Button variant="secondary" onClick={() => setOpen({ kind: 'property' })}>
            {t('company.edit')}
          </Button>
        )}
        {can(company, 'properties.create') && (
          <>
            <Button
              variant="secondary"
              onClick={() =>
                void change(() =>
                  unwrap(
                    api.POST(
                      property.archived ? '/properties/{id}/restore' : '/properties/{id}/archive',
                      path,
                    ),
                  ),
                )
              }
            >
              {t(property.archived ? 'property.restore' : 'property.archive')}
            </Button>
            {property.units.length === 0 && property.buildings.length === 0 && (
              <Button
                variant="secondary"
                onClick={() =>
                  void change(async () => {
                    await unwrap(api.DELETE('/properties/{id}', path));
                    await navigate('/properties');
                  })
                }
              >
                {t('roles.delete')}
              </Button>
            )}
          </>
        )}
      </div>

      <div>
        <h2 className="mb-2 text-lg font-semibold">{t('property.buildings')}</h2>
        {property.buildings.length === 0 && <EmptyState message={t('property.noBuildings')} />}
        <ul className="divide-y divide-line">
          {property.buildings.map((building) => (
            <li key={building.id} className="flex items-center justify-between py-2">
              {building.name}
              {manage && (
                <Button
                  variant="secondary"
                  onClick={() =>
                    void change(() =>
                      unwrap(
                        api.DELETE('/buildings/{id}', {
                          params: { header, path: { id: building.id } },
                        }),
                      ),
                    )
                  }
                >
                  {t('roles.delete')}
                </Button>
              )}
            </li>
          ))}
        </ul>
        {manage && (
          <Button className="mt-2" onClick={() => setOpen({ kind: 'building' })}>
            {t('property.addBuilding')}
          </Button>
        )}
      </div>

      <div>
        <h2 className="mb-2 text-lg font-semibold">{t('property.units')}</h2>
        {property.units.length === 0 && <EmptyState message={t('unit.none')} />}
        {property.units.length > 0 && (
          <DataTable
            caption={t('property.units')}
            rows={property.units}
            rowKey={(unit) => unit.id}
            columns={[
              { key: 'number', header: t('unit.number'), cell: (u) => u.number },
              { key: 'type', header: t('unit.type'), cell: (u) => u.type },
              {
                key: 'building',
                header: t('unit.building'),
                cell: (u) => buildingName(u.building_id),
              },
              {
                key: 'size',
                header: t('unit.size'),
                cell: (u) => (u.size ? `${u.size} ${u.size_unit}` : '–'),
              },
              {
                key: 'status',
                header: t('team.status'),
                cell: (u) => t(`unit.status.${u.occupancy}`),
              },
              {
                key: 'actions',
                header: t('team.actions'),
                cell: (u) => (
                  <div className="flex flex-wrap gap-2">
                    <Button
                      variant="secondary"
                      onClick={() => setOpen({ kind: 'history', unit: u })}
                    >
                      {t('unit.history')}
                    </Button>
                    {manage && (
                      <>
                        <Button
                          variant="secondary"
                          onClick={() => setOpen({ kind: 'unit', unit: u })}
                        >
                          {t('company.edit')}
                        </Button>
                        <Button
                          variant="secondary"
                          onClick={() =>
                            void change(() =>
                              unwrap(
                                api.DELETE('/units/{id}', {
                                  params: { header, path: { id: u.id } },
                                }),
                              ),
                            )
                          }
                        >
                          {t('property.archive')}
                        </Button>
                      </>
                    )}
                  </div>
                ),
              },
            ]}
          />
        )}
        {manage && (
          <Button className="mt-3" onClick={() => setOpen({ kind: 'unit' })}>
            {t('unit.add')}
          </Button>
        )}
      </div>

      <div>
        <h2 className="mb-2 text-lg font-semibold">{t('photo.title')}</h2>
        <Photos propertyId={id} units={property.units} editable={!property.archived} />
      </div>
      <div>
        <h2 className="mb-2 text-lg font-semibold">{t('amenity.title')}</h2>
        <Amenities propertyId={id} units={property.units} editable={!property.archived} />
      </div>
      {can(company, 'valuations.view') && (
        <div>
          <h2 className="mb-2 text-lg font-semibold">{t('valuation.title')}</h2>
          <Valuations propertyId={id} currency={property.currency} editable={!property.archived} />
        </div>
      )}
      {can(company, 'owners.view') && (
        <div>
          <h2 className="mb-2 text-lg font-semibold">{t('ownership.title')}</h2>
          <Ownership propertyId={id} editable={!property.archived} />
        </div>
      )}
      {can(company, 'documents.view') && (
        <div>
          <h2 className="mb-2 text-lg font-semibold">{t('nav.documents')}</h2>
          <Documents propertyId={id} units={property.units} />
        </div>
      )}

      <Modal
        open={open !== undefined}
        title={t(`property.dialog.${open?.kind ?? 'property'}`)}
        onClose={() => setOpen(undefined)}
      >
        {open?.kind === 'property' && branches.data && (
          <ApiForm
            fields={propertyFields(branches.data.data)}
            initial={{
              name: property.name,
              type: property.type,
              status: property.status,
              branch_id: property.branch_id ?? '',
              address_line: property.address_line,
              city: property.city,
              region: property.region ?? '',
              country: property.country,
              postal_code: property.postal_code ?? '',
              description: property.description ?? '',
            }}
            schema={z.object(propertyShape)}
            submitLabel={t('company.save')}
            onSubmit={async (values) => {
              await unwrap(api.PATCH('/properties/{id}', { ...path, body: propertyBody(values) }));
              await saved();
            }}
          />
        )}
        {open?.kind === 'building' && (
          <ApiForm
            fields={[{ name: 'name', label: t('property.buildingName') }]}
            schema={z.object({ name: required })}
            submitLabel={t('company.save')}
            onSubmit={async (values) => {
              await unwrap(
                api.POST('/properties/{propertyId}/buildings', {
                  params: { header, path: { propertyId: id } },
                  body: { name: values.name ?? '' },
                }),
              );
              await saved();
            }}
          />
        )}
        {open?.kind === 'unit' && (
          <UnitForm
            key={open.unit?.id ?? 'new'}
            property={property}
            unit={open.unit}
            done={saved}
          />
        )}
        {open?.kind === 'history' && <History unitId={open.unit.id} />}
      </Modal>
    </section>
  );
}

function UnitForm({
  property,
  unit,
  done,
}: {
  property: Schemas['PropertyDetail'];
  unit?: Schemas['Unit'];
  done: () => Promise<void>;
}) {
  const { company } = useCompany();
  const header = inCompany(company.id);

  return (
    <ApiForm
      fields={[
        { name: 'number', label: t('unit.number') },
        { name: 'type', label: t('unit.type') },
        {
          name: 'building_id',
          label: t('unit.building'),
          options: options(property.buildings, t('unit.noBuilding')),
        },
        { name: 'size', label: t('unit.size') },
        {
          name: 'size_unit',
          label: t('unit.sizeUnit'),
          options: [
            { value: '', label: '–' },
            { value: 'sqm', label: 'sqm' },
            { value: 'sqft', label: 'sqft' },
          ],
        },
        { name: 'bedrooms', label: t('unit.bedrooms') },
        {
          name: 'status',
          label: t('team.status'),
          options: UNIT_STATUSES.map((s) => ({ value: s, label: t(`unit.status.${s}`) })),
        },
      ]}
      initial={{
        number: unit?.number ?? '',
        type: unit?.type ?? '',
        building_id: unit?.building_id ?? '',
        size: unit?.size ?? '',
        size_unit: unit?.size_unit ?? '',
        bedrooms: unit?.bedrooms?.toString() ?? '',
        status: unit?.status ?? 'vacant',
      }}
      schema={z.object({
        number: required,
        type: required,
        building_id: z.string(),
        size: z.string(),
        size_unit: z.string(),
        bedrooms: z.string().regex(/^\d{0,3}$/, t('validation.wholeNumber')),
        status: required,
      })}
      submitLabel={t('company.save')}
      onSubmit={async (values) => {
        const body = {
          number: values.number ?? '',
          type: values.type ?? '',
          building_id: orNull(values.building_id),
          size: orNull(values.size),
          size_unit: orNull(values.size_unit) as Schemas['Unit']['size_unit'],
          bedrooms: values.bedrooms ? Number(values.bedrooms) : null,
          status: values.status as Schemas['Unit']['status'],
        };
        await unwrap(
          unit
            ? api.PATCH('/units/{id}', { params: { header, path: { id: unit.id } }, body })
            : api.POST('/properties/{propertyId}/units', {
                params: { header, path: { propertyId: property.id } },
                body,
              }),
        );
        await done();
      }}
    />
  );
}

function History({ unitId }: { unitId: string }) {
  const { company } = useCompany();
  const history = useQuery({
    queryKey: [company.id, 'unit-history', unitId],
    queryFn: async () =>
      (
        await unwrap(
          api.GET('/units/{id}/history', {
            params: { header: inCompany(company.id), path: { id: unitId } },
          }),
        )
      ).data,
  });

  if (history.isPending) return <LoadingState />;
  if (history.isError) {
    return <ErrorState message={t('error.unexpected')} onRetry={() => void history.refetch()} />;
  }

  return (
    <ul className="divide-y divide-line">
      {history.data.map((entry) => (
        <li key={entry.id} className="py-2">
          {actionLabel(entry.action)}
          <span className="block text-sm text-muted">
            {entry.user_name} ·{' '}
            {formatInstant(
              entry.created_at,
              navigator.language,
              Intl.DateTimeFormat().resolvedOptions().timeZone,
            )}
          </span>
        </li>
      ))}
    </ul>
  );
}
