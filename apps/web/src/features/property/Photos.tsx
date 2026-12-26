import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useEffect, useState } from 'react';
import { Button } from '../../components/ui/Button';
import { EmptyState, ErrorState, LoadingState } from '../../components/ui/states';
import { useToast } from '../../components/ui/Toast';
import { api, ApiError, inCompany, unwrap, type Schemas } from '../../lib/api';
import { t } from '../../lib/i18n';
import { can, useCompany } from '../company/session';

type Unit = { id: string; number: string };

/** The image is fetched with the company header, so a plain address would not do. */
function Picture({ photo, alt }: { photo: Schemas['Photo']; alt: string }) {
  const { company } = useCompany();
  const [url, setUrl] = useState<string>();
  const file = useQuery({
    queryKey: [company.id, 'photo', photo.id],
    queryFn: () =>
      unwrap(
        api.GET('/photos/{id}', {
          params: { header: inCompany(company.id), path: { id: photo.id } },
          parseAs: 'blob',
        }),
      ) as unknown as Promise<Blob>,
  });

  useEffect(() => {
    if (!file.data) return;
    const next = URL.createObjectURL(file.data);
    setUrl(next);
    return () => URL.revokeObjectURL(next);
  }, [file.data]);

  if (file.isError) return <p className="text-danger">{t('error.unexpected')}</p>;
  if (!url) return <LoadingState />;
  return <img className="aspect-video w-full rounded object-cover" src={url} alt={alt} />;
}

export function Photos({
  propertyId,
  units,
  editable,
}: {
  propertyId: string;
  units: Unit[];
  editable: boolean;
}) {
  const { company } = useCompany();
  const header = inCompany(company.id);
  const queryClient = useQueryClient();
  const toast = useToast();
  const [file, setFile] = useState<File>();
  const [caption, setCaption] = useState('');
  const [unit, setUnit] = useState('');
  const [busy, setBusy] = useState(false);
  const manage = editable && can(company, 'properties.manage');
  const photos = useQuery({
    queryKey: [company.id, 'photos', propertyId],
    queryFn: async () =>
      (
        await unwrap(
          api.GET('/properties/{propertyId}/photos', {
            params: { header, path: { propertyId } },
          }),
        )
      ).data,
  });

  const change = async (action: () => Promise<unknown>) => {
    setBusy(true);
    try {
      await action();
      await queryClient.invalidateQueries({ queryKey: [company.id, 'photos', propertyId] });
    } catch (error) {
      toast(
        error instanceof ApiError
          ? (Object.values(error.fields)[0]?.[0] ?? error.message)
          : t('error.unexpected'),
      );
    }
    setBusy(false);
  };

  const upload = () => {
    const form = new FormData();
    form.set('file', file!);
    form.set('caption', caption);
    form.set('unit_id', unit);
    return unwrap(
      api.POST('/properties/{propertyId}/photos', {
        params: { header, path: { propertyId } },
        body: {} as never,
        bodySerializer: () => form,
      }),
    );
  };

  const unitNumber = (id: string | null) => units.find((u) => u.id === id)?.number;

  return (
    <div className="space-y-3">
      {photos.isPending && <LoadingState />}
      {photos.isError && (
        <ErrorState message={t('error.unexpected')} onRetry={() => void photos.refetch()} />
      )}
      {photos.data?.length === 0 && <EmptyState message={t('photo.none')} />}
      <ul className="grid gap-3 sm:grid-cols-2">
        {photos.data?.map((photo) => {
          const label = [
            photo.caption,
            unitNumber(photo.unit_id) && `${t('unit.number')} ${unitNumber(photo.unit_id)}`,
          ]
            .filter(Boolean)
            .join(' · ');
          return (
            <li key={photo.id} className="space-y-1">
              <Picture photo={photo} alt={label || t('photo.title')} />
              <p className="text-sm">{label}</p>
              {manage && (
                <Button
                  variant="secondary"
                  onClick={() =>
                    void change(() =>
                      unwrap(
                        api.DELETE('/photos/{id}', { params: { header, path: { id: photo.id } } }),
                      ),
                    )
                  }
                >
                  {t('roles.delete')}
                </Button>
              )}
            </li>
          );
        })}
      </ul>
      {manage && (
        <form
          className="max-w-md space-y-2"
          onSubmit={(event) => {
            event.preventDefault();
            void change(upload);
          }}
        >
          <label className="block font-medium">
            {t('photo.add')}
            <input
              className="mt-1 block w-full font-normal"
              type="file"
              accept=".jpg,.jpeg,.png,.webp"
              onChange={(event) => setFile(event.target.files?.[0])}
            />
          </label>
          <label className="block font-medium">
            {t('photo.caption')}
            <input
              className="mt-1 w-full rounded border border-line bg-surface px-3 py-2 font-normal"
              maxLength={255}
              value={caption}
              onChange={(event) => setCaption(event.target.value)}
            />
          </label>
          <label className="block font-medium">
            {t('photo.of')}
            <select
              className="mt-1 block w-full rounded border border-line bg-surface p-2 font-normal"
              value={unit}
              onChange={(event) => setUnit(event.target.value)}
            >
              <option value="">{t('photo.wholeProperty')}</option>
              {units.map((u) => (
                <option key={u.id} value={u.id}>
                  {t('unit.number')} {u.number}
                </option>
              ))}
            </select>
          </label>
          <Button type="submit" disabled={!file || busy}>
            {t('photo.upload')}
          </Button>
        </form>
      )}
    </div>
  );
}
