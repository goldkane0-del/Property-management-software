import { z } from 'zod';
import { t } from '../../lib/i18n';

export const required = z.string().trim().min(1, t('validation.required'));
export const email = z
  .string()
  .trim()
  .pipe(z.email(t('validation.email')));
export const password = z.string().min(12, t('validation.password'));

export function matching<T extends z.ZodType<Record<string, string>, Record<string, string>>>(
  schema: T,
) {
  return schema.refine((values) => values.password === values.password_confirmation, {
    path: ['password_confirmation'],
    message: t('validation.match'),
  });
}

/** A fixed-length letter code, such as a country or currency. */
export const code = (length: number, message: string) =>
  z
    .string()
    .trim()
    .regex(new RegExp(`^[A-Za-z]{${length}}$`), message);
