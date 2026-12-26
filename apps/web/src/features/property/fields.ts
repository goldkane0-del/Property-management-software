import { z } from 'zod';
import type { Field } from '../../components/ui/ApiForm';
import { t } from '../../lib/i18n';
import { code, required } from '../auth/schemas';

export const PROPERTY_TYPES = [
  'residential',
  'commercial',
  'industrial',
  'mixed_use',
  'multifamily',
  'single_family',
  'apartment',
  'condominium',
  'office',
  'retail',
] as const;

/** The API sends the category as text; unknown ones show as themselves. */
export const typeLabel = (type: string) =>
  t(`property.type.${type}` as Parameters<typeof t>[0]) ?? type;

export const PROPERTY_STATUSES = ['active', 'under_renovation', 'inactive'] as const;

export const UNIT_STATUSES = ['vacant', 'occupied', 'unavailable'] as const;

type Option = { id: string; name: string };

export const options = (rows: Option[], empty?: string) => [
  ...(empty === undefined ? [] : [{ value: '', label: empty }]),
  ...rows.map((row) => ({ value: row.id, label: row.name })),
];

export const orNull = (value: string | undefined) => value?.trim() || null;

export const propertyFields = (branches: Option[]): Field[] => [
  { name: 'name', label: t('property.name') },
  {
    name: 'type',
    label: t('property.type'),
    options: PROPERTY_TYPES.map((type) => ({ value: type, label: typeLabel(type) })),
  },
  {
    name: 'status',
    label: t('team.status'),
    options: PROPERTY_STATUSES.map((s) => ({ value: s, label: t(`property.status.${s}`) })),
  },
  { name: 'branch_id', label: t('field.branch'), options: options(branches, t('team.noBranch')) },
  { name: 'address_line', label: t('property.address') },
  { name: 'city', label: t('property.city') },
  { name: 'region', label: t('property.region') },
  { name: 'country', label: t('field.country') },
  { name: 'postal_code', label: t('property.postalCode') },
  { name: 'description', label: t('property.description') },
];

export const propertyShape = {
  name: required,
  type: required,
  status: required,
  branch_id: z.string(),
  address_line: required,
  city: required,
  region: z.string(),
  country: code(2, t('validation.country')),
  postal_code: z.string(),
  description: z.string(),
};

export const propertyBody = (values: Record<string, string>) => ({
  name: values.name ?? '',
  type: values.type ?? '',
  status: (values.status || 'active') as (typeof PROPERTY_STATUSES)[number],
  branch_id: orNull(values.branch_id),
  address_line: values.address_line ?? '',
  city: values.city ?? '',
  region: orNull(values.region),
  country: (values.country ?? '').trim().toUpperCase(),
  postal_code: orNull(values.postal_code),
  description: orNull(values.description),
});
