import { Link } from 'react-router';
import { t } from '../lib/i18n';

export function NotFoundPage() {
  return (
    <section className="p-6">
      <h1 className="text-2xl font-semibold">{t('notFound.title')}</h1>
      <p className="mt-2 text-muted">{t('notFound.body')}</p>
      <Link className="mt-4 inline-block text-brand underline" to="/">
        {t('notFound.home')}
      </Link>
    </section>
  );
}
