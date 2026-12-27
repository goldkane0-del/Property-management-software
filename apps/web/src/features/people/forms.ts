import { z } from 'zod';
import type { Field } from '../../components/ui/ApiForm';
import type { Schemas } from '../../lib/api';
import { t } from '../../lib/i18n';
import { required } from '../auth/schemas';

export type Role = 'owners' | 'tenants';

export const KINDS = ['individual', 'company', 'trust', 'partnership', 'association'] as const;

export const personFields = (): Field[] => [
  {
    name: 'kind',
    label: t('person.kind'),
    options: KINDS.map((kind) => ({ value: kind, label: t(`person.kind.${kind}`) })),
  },
  { name: 'name', label: t('person.name') },
  { name: 'email', label: t('person.email'), type: 'email' },
  { name: 'phone', label: t('person.phone'), type: 'tel' },
  { name: 'address', label: t('person.address') },
];

export const personSchema = z.object({
  kind: z.string(),
  name: required,
  email: z.string(),
  phone: z.string(),
  address: z.string(),
});

export const blank = (value: string | undefined) => value?.trim() || null;

export const personBody = (values: Record<string, string>) => ({
  kind: (values.kind || 'individual') as Schemas['Person']['kind'],
  name: values.name ?? '',
  email: blank(values.email),
  phone: blank(values.phone),
  address: blank(values.address),
});

export const personValues = (person?: Schemas['Person']) => ({
  kind: person?.kind ?? 'individual',
  name: person?.name ?? '',
  email: person?.email ?? '',
  phone: person?.phone ?? '',
  address: person?.address ?? '',
});
