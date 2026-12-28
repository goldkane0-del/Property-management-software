import { useState } from 'react';
import { ApiError } from '../../lib/api';
import { t } from '../../lib/i18n';
import { formatMoney, type Money } from '../../lib/money';
import type { Books } from '../accounting/shared';

export type ViewProps = { books: Books; manage: boolean };

export const money = (value: Money) => formatMoney(value, navigator.language);

export const card = 'rounded border border-line bg-surface p-3';

/** Runs a button's action and shows why it was refused. */
export function useAttempt(refresh: () => Promise<unknown>) {
  const [failure, setFailure] = useState<string>();
  const attempt = async (work: () => Promise<unknown>) => {
    setFailure(undefined);
    try {
      await work();
      await refresh();
    } catch (error) {
      setFailure(error instanceof ApiError ? error.message : t('error.unexpected'));
    }
  };
  const alert = failure && (
    <p role="alert" className="text-danger">
      {failure}
    </p>
  );

  return { attempt, alert };
}
