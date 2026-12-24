import { ErrorState } from '../components/ui/states';
import { t } from '../lib/i18n';

export function RouteError() {
  return (
    <main className="p-6">
      <ErrorState message={t('error.unexpected')} onRetry={() => window.location.reload()} />
    </main>
  );
}
