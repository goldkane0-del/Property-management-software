import { t } from '../../lib/i18n';

export const CATEGORIES = [
  'property',
  'lease',
  'owner',
  'tenant',
  'invoice',
  'receipt',
  'inspection',
  'maintenance',
  'company',
  'other',
] as const;

export const categoryLabel = (category: string) =>
  t(`document.category.${category}` as Parameters<typeof t>[0]) ?? category;

/** Compares calendar dates; a document is good through its expiry date. */
export function expiryState(expiresOn: string | null, now: Date): 'none' | 'current' | 'expired' {
  if (!expiresOn) return 'none';
  const today = [now.getFullYear(), now.getMonth() + 1, now.getDate()]
    .map((part) => String(part).padStart(2, '0'))
    .join('-');
  return expiresOn < today ? 'expired' : 'current';
}
