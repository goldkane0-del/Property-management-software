import { t } from '../../lib/i18n';
import { Documents } from './Documents';

export function DocumentsPage() {
  return (
    <section className="max-w-4xl space-y-4">
      <h1 className="text-2xl font-semibold">{t('nav.documents')}</h1>
      <Documents />
    </section>
  );
}
