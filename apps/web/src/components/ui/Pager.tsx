import { t } from '../../lib/i18n';
import { Button } from './Button';

type Props = { page: number; lastPage: number; onPage: (page: number) => void };

export function Pager({ page, lastPage, onPage }: Props) {
  if (lastPage <= 1) return null;

  return (
    <div className="mt-3 flex items-center gap-3">
      <Button variant="secondary" disabled={page <= 1} onClick={() => onPage(page - 1)}>
        {t('pager.previous')}
      </Button>
      <span>
        {t('pager.page')} {page} / {lastPage}
      </span>
      <Button variant="secondary" disabled={page >= lastPage} onClick={() => onPage(page + 1)}>
        {t('pager.next')}
      </Button>
    </div>
  );
}
