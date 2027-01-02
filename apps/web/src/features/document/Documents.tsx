import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useEffect, useState } from 'react';
import { Button } from '../../components/ui/Button';
import { DataTable } from '../../components/ui/DataTable';
import { Modal } from '../../components/ui/Modal';
import { Pager } from '../../components/ui/Pager';
import { EmptyState, ErrorState, LoadingState } from '../../components/ui/states';
import { TextField } from '../../components/ui/TextField';
import { useToast } from '../../components/ui/Toast';
import { api, ApiError, inCompany, unwrap, type Schemas } from '../../lib/api';
import { t } from '../../lib/i18n';
import { can, useCompany } from '../company/session';
import { DocumentForm, VersionForm } from './DocumentForm';
import { categoryLabel, expiryState } from './labels';

type Open =
  | { kind: 'upload' }
  | { kind: 'edit' | 'versions'; document: Schemas['Document'] }
  | { kind: 'preview'; document: Schemas['Document']; url: string };

const PREVIEWABLE = ['application/pdf', 'image/jpeg', 'image/png', 'image/webp'];

/** All documents, or one property's when propertyId is given. */
export function Documents({
  propertyId,
  ownerId,
  tenantId,
  leaseId,
  units = [],
}: {
  leaseId?: string;
  propertyId?: string;
  ownerId?: string;
  tenantId?: string;
  units?: { id: string; number: string }[];
}) {
  const unitLabel = (id: string | null) => {
    const unit = units.find((u) => u.id === id);
    return unit && `${t('unit.number')} ${unit.number}`;
  };
  const { company } = useCompany();
  const header = inCompany(company.id);
  const queryClient = useQueryClient();
  const toast = useToast();
  const [page, setPage] = useState(1);
  const [search, setSearch] = useState('');
  const [expiring, setExpiring] = useState(false);
  const [open, setOpen] = useState<Open>();
  const manage = can(company, 'documents.manage');

  const list = useQuery({
    queryKey: [
      company.id,
      'documents',
      propertyId ?? ownerId ?? tenantId ?? leaseId ?? '',
      page,
      search,
      expiring,
    ],
    queryFn: () =>
      unwrap(
        api.GET('/documents', {
          params: {
            header,
            query: {
              page,
              search,
              expiring: expiring ? 1 : 0,
              property_id: propertyId,
              owner_id: ownerId,
              tenant_id: tenantId,
              lease_id: leaseId,
            },
          },
        }),
      ),
  });

  // Object URLs hold the file in memory until released.
  const previewUrl = open?.kind === 'preview' ? open.url : undefined;
  useEffect(() => () => void (previewUrl && URL.revokeObjectURL(previewUrl)), [previewUrl]);

  const fail = (error: unknown) =>
    toast(error instanceof ApiError ? error.message : t('error.unexpected'));

  const saved = async () => {
    setOpen(undefined);
    await queryClient.invalidateQueries({ queryKey: [company.id] });
  };

  /** Fetched with the company header, so a plain link would not do. */
  const fetchFile = async (id: string, number: number, type: string) => {
    const file = await unwrap(
      api.GET('/documents/{id}/versions/{number}/download', {
        params: { header, path: { id, number } },
        parseAs: 'blob',
      }),
    );
    return URL.createObjectURL(new Blob([file as unknown as Blob], { type }));
  };

  const download = async (id: string, number: number, name: string) => {
    try {
      const url = await fetchFile(id, number, 'application/octet-stream');
      const link = window.document.createElement('a');
      link.href = url;
      link.download = name;
      link.click();
      URL.revokeObjectURL(url);
    } catch (error) {
      fail(error);
    }
  };

  const preview = async (document: Schemas['Document']) => {
    try {
      const url = await fetchFile(document.id, document.version, document.mime_type);
      setOpen({ kind: 'preview', document, url });
    } catch (error) {
      fail(error);
    }
  };

  const share = async (id: string, shared: boolean) => {
    try {
      await unwrap(
        api.PUT('/documents/{id}/sharing', {
          params: { header, path: { id } },
          body: { shared },
        }),
      );
      await queryClient.invalidateQueries({ queryKey: [company.id] });
    } catch (error) {
      fail(error);
    }
  };

  const archive = async (id: string) => {
    try {
      await unwrap(api.DELETE('/documents/{id}', { params: { header, path: { id } } }));
      await saved();
    } catch (error) {
      fail(error);
    }
  };

  return (
    <div className="space-y-3">
      <TextField
        label={t('document.search')}
        type="search"
        value={search}
        onChange={(event) => {
          setSearch(event.target.value);
          setPage(1);
        }}
      />
      <label className="flex items-center gap-2">
        <input
          type="checkbox"
          checked={expiring}
          onChange={(event) => {
            setExpiring(event.target.checked);
            setPage(1);
          }}
        />
        {t('document.expiring')}
      </label>
      {manage && (
        <Button onClick={() => setOpen({ kind: 'upload' })}>{t('document.upload')}</Button>
      )}
      {list.isPending && <LoadingState />}
      {list.isError && (
        <ErrorState message={t('error.unexpected')} onRetry={() => void list.refetch()} />
      )}
      {list.data?.total === 0 && <EmptyState message={t('document.none')} />}
      {list.data && list.data.total > 0 && (
        <DataTable
          caption={t('nav.documents')}
          rows={list.data.data}
          rowKey={(document) => document.id}
          columns={[
            {
              key: 'title',
              header: t('document.title'),
              cell: (d) => (
                <>
                  {d.title}
                  <span className="block text-sm text-muted">{d.file_name}</span>
                  <span className="block text-sm text-muted">{unitLabel(d.unit_id)}</span>
                </>
              ),
            },
            {
              key: 'category',
              header: t('document.category'),
              cell: (d) => categoryLabel(d.category),
            },
            {
              key: 'expires',
              header: t('team.expires'),
              cell: (d) => {
                const state = expiryState(d.expires_on, new Date());
                return (
                  <span className={state === 'expired' ? 'text-danger' : ''}>
                    {d.expires_on ?? '–'}
                    {state === 'expired' && ` (${t('team.expired')})`}
                  </span>
                );
              },
            },
            {
              key: 'actions',
              header: t('team.actions'),
              cell: (d) => (
                <div className="flex flex-wrap gap-2">
                  {PREVIEWABLE.includes(d.mime_type) && (
                    <Button variant="secondary" onClick={() => void preview(d)}>
                      {t('document.preview')}
                    </Button>
                  )}
                  <Button
                    variant="secondary"
                    onClick={() => void download(d.id, d.version, d.file_name)}
                  >
                    {t('document.download')}
                  </Button>
                  <Button
                    variant="secondary"
                    onClick={() => setOpen({ kind: 'versions', document: d })}
                  >
                    {t('unit.history')}
                  </Button>
                  {manage && (
                    <>
                      <Button
                        variant="secondary"
                        onClick={() => setOpen({ kind: 'edit', document: d })}
                      >
                        {t('company.edit')}
                      </Button>
                      <Button variant="secondary" onClick={() => void share(d.id, !d.shared)}>
                        {t(d.shared ? 'document.unshare' : 'document.share')}
                      </Button>
                      <Button variant="secondary" onClick={() => void archive(d.id)}>
                        {t('property.archive')}
                      </Button>
                    </>
                  )}
                </div>
              ),
            },
          ]}
        />
      )}
      <Pager page={page} lastPage={list.data?.last_page ?? 1} onPage={setPage} />
      <Modal
        open={open !== undefined}
        title={t(`document.dialog.${open?.kind ?? 'upload'}`)}
        onClose={() => setOpen(undefined)}
      >
        {open?.kind === 'upload' && (
          <DocumentForm
            propertyId={propertyId}
            ownerId={ownerId}
            tenantId={tenantId}
            leaseId={leaseId}
            units={units}
            done={saved}
          />
        )}
        {open?.kind === 'edit' && <DocumentForm document={open.document} done={saved} />}
        {open?.kind === 'versions' && (
          <>
            {manage && <VersionForm id={open.document.id} done={saved} />}
            <Versions id={open.document.id} download={download} />
          </>
        )}
        {open?.kind === 'preview' &&
          (open.document.mime_type === 'application/pdf' ? (
            <iframe className="h-[60vh] w-full" src={open.url} title={open.document.title} />
          ) : (
            <img className="max-h-[60vh] max-w-full" src={open.url} alt={open.document.title} />
          ))}
      </Modal>
    </div>
  );
}

function Versions({
  id,
  download,
}: {
  id: string;
  download: (id: string, number: number, name: string) => Promise<void>;
}) {
  const { company } = useCompany();
  const detail = useQuery({
    queryKey: [company.id, 'document', id],
    queryFn: async () =>
      (
        await unwrap(
          api.GET('/documents/{id}', {
            params: { header: inCompany(company.id), path: { id } },
          }),
        )
      ).data,
  });

  if (detail.isPending) return <LoadingState />;
  if (detail.isError) {
    return <ErrorState message={t('error.unexpected')} onRetry={() => void detail.refetch()} />;
  }

  return (
    <ul className="divide-y divide-line">
      {detail.data.versions.map((version) => (
        <li key={version.number} className="flex items-center justify-between gap-2 py-2">
          <span>
            {version.number}. {version.file_name}
            <span className="block text-sm text-muted">{version.uploaded_by}</span>
          </span>
          <Button
            variant="secondary"
            onClick={() => void download(id, version.number, version.file_name)}
          >
            {t('document.download')}
          </Button>
        </li>
      ))}
    </ul>
  );
}
