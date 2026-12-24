import { t } from '../../lib/i18n';
import { Button } from './Button';

export function LoadingState() {
  return (
    <p role="status" className="text-muted">
      {t('common.loading')}
    </p>
  );
}

export function EmptyState({ message }: { message: string }) {
  return <p className="rounded border border-dashed border-line p-6 text-muted">{message}</p>;
}

export function ErrorState({ message, onRetry }: { message: string; onRetry: () => void }) {
  return (
    <div role="alert" className="rounded border border-danger bg-surface p-4">
      <p className="text-danger">{message}</p>
      <Button variant="secondary" className="mt-3" onClick={onRetry}>
        {t('common.retry')}
      </Button>
    </div>
  );
}
