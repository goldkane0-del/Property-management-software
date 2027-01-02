import { useQuery } from '@tanstack/react-query';
import { useState } from 'react';
import { EmptyState, ErrorState, LoadingState } from '../../components/ui/states';
import { api, inCompany, unwrap } from '../../lib/api';
import { t } from '../../lib/i18n';
import { card } from '../banking/shared';

export function PortalDocuments({
  kind,
  organisation,
}: {
  kind: 'tenant' | 'owner';
  organisation: string;
}) {
  const header = inCompany(organisation);
  const [failed, setFailed] = useState(false);
  const list = useQuery({
    queryKey: ['portal', organisation, kind, 'documents'],
    queryFn: async () =>
      (
        await unwrap(
          api.GET(`/portal/${kind}/documents` as '/portal/tenant/documents', {
            params: { header },
          }),
        )
      ).data,
  });

  const download = async (id: string, name: string) => {
    setFailed(false);
    try {
      const file = await unwrap(
        api.GET(
          `/portal/${kind}/documents/{id}/download` as '/portal/tenant/documents/{id}/download',
          {
            params: { header, path: { id } },
            parseAs: 'blob',
          },
        ),
      );
      const url = URL.createObjectURL(file as unknown as Blob);
      const link = window.document.createElement('a');
      link.href = url;
      link.download = name;
      link.click();
      URL.revokeObjectURL(url);
    } catch {
      setFailed(true);
    }
  };

  if (list.isPending) return <LoadingState />;
  if (list.isError) {
    return <ErrorState message={t('error.unexpected')} onRetry={() => void list.refetch()} />;
  }

  return (
    <section className="space-y-2">
      <h2 className="text-lg font-semibold">{t('nav.documents')}</h2>
      {list.data.length === 0 && <EmptyState message={t('portal.noDocuments')} />}
      <ul className="space-y-2">
        {list.data.map((document) => (
          <li key={document.id} className={card}>
            <button
              type="button"
              className="underline"
              onClick={() => void download(document.id, document.title)}
            >
              {document.title}
            </button>
          </li>
        ))}
      </ul>
      {failed && (
        <p role="alert" className="text-danger">
          {t('error.unexpected')}
        </p>
      )}
    </section>
  );
}
