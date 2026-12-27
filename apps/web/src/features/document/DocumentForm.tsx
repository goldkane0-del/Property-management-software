import { useQuery } from '@tanstack/react-query';
import { useState, type FormEvent } from 'react';
import { Button } from '../../components/ui/Button';
import { TextField } from '../../components/ui/TextField';
import { api, ApiError, inCompany, unwrap, type Schemas } from '../../lib/api';
import { t } from '../../lib/i18n';
import { can, useCompany } from '../company/session';
import { CATEGORIES, categoryLabel } from './labels';

const ACCEPT = '.pdf,.jpg,.jpeg,.png,.webp,.docx,.xlsx,.csv,.txt';
const select = 'mt-1 block w-full rounded border border-line bg-surface p-2 font-normal';

function useSubmit(done: () => Promise<void>) {
  const [failure, setFailure] = useState<string>();
  const [busy, setBusy] = useState(false);
  const submit = (action: () => Promise<unknown>) => async (event: FormEvent) => {
    event.preventDefault();
    setBusy(true);
    setFailure(undefined);
    try {
      await action();
      await done();
    } catch (error) {
      setBusy(false);
      setFailure(
        error instanceof ApiError
          ? (Object.values(error.fields)[0]?.[0] ?? error.message)
          : t('error.unexpected'),
      );
    }
  };
  return { failure, busy, submit };
}

function FileInput({ onPick }: { onPick: (file?: File) => void }) {
  return (
    <label className="block font-medium">
      {t('document.file')}
      <input
        className="mt-1 block w-full font-normal"
        type="file"
        accept={ACCEPT}
        onChange={(event) => onPick(event.target.files?.[0])}
      />
      <span className="text-sm font-normal text-muted">{t('document.limits')}</span>
    </label>
  );
}

/** Uploads a new document, or edits the details of an existing one. */
export function DocumentForm({
  document,
  propertyId,
  ownerId,
  tenantId,
  leaseId,
  units = [],
  done,
}: {
  leaseId?: string;
  ownerId?: string;
  tenantId?: string;
  units?: { id: string; number: string }[];
  document?: Schemas['Document'];
  propertyId?: string;
  done: () => Promise<void>;
}) {
  const { company } = useCompany();
  const header = inCompany(company.id);
  const everything = can(company, 'properties.all');
  const [file, setFile] = useState<File>();
  const [title, setTitle] = useState(document?.title ?? '');
  const [category, setCategory] = useState(
    document?.category ??
      (ownerId ? 'owner' : tenantId ? 'tenant' : leaseId ? 'lease' : 'property'),
  );
  const [expires, setExpires] = useState(document?.expires_on ?? '');
  const [property, setProperty] = useState(propertyId ?? '');
  const [unit, setUnit] = useState('');
  const { failure, busy, submit } = useSubmit(done);
  const person = ownerId ?? tenantId ?? leaseId;
  const choose = !document && !propertyId && !person;
  const properties = useQuery({
    queryKey: [company.id, 'properties', 1, '', false],
    queryFn: () => unwrap(api.GET('/properties', { params: { header } })),
    enabled: choose,
  });

  const save = () => {
    const details = { title: title.trim(), category, expires_on: expires || null };
    if (document) {
      return unwrap(
        api.PATCH('/documents/{id}', {
          params: { header, path: { id: document.id } },
          body: details,
        }),
      );
    }
    const form = new FormData();
    form.set('file', file!);
    form.set('title', details.title);
    form.set('category', category);
    form.set('expires_on', expires);
    form.set('property_id', property);
    form.set('unit_id', unit);
    if (ownerId) form.set('owner_id', ownerId);
    if (tenantId) form.set('tenant_id', tenantId);
    if (leaseId) form.set('lease_id', leaseId);
    return unwrap(
      api.POST('/documents', {
        params: { header },
        body: {} as never,
        bodySerializer: () => form,
      }),
    );
  };

  const ready = title.trim() !== '' && (document || (file && (property || person || everything)));

  return (
    <form className="space-y-3" onSubmit={submit(save)}>
      {!document && <FileInput onPick={setFile} />}
      <TextField
        label={t('document.title')}
        maxLength={255}
        value={title}
        onChange={(event) => setTitle(event.target.value)}
      />
      <label className="block font-medium">
        {t('document.category')}
        <select className={select} value={category} onChange={(e) => setCategory(e.target.value)}>
          {CATEGORIES.map((value) => (
            <option key={value} value={value}>
              {categoryLabel(value)}
            </option>
          ))}
        </select>
      </label>
      <TextField
        label={t('document.expiresOn')}
        type="date"
        value={expires}
        onChange={(event) => setExpires(event.target.value)}
      />
      {!document && units.length > 0 && (
        <label className="block font-medium">
          {t('photo.of')}
          <select className={select} value={unit} onChange={(e) => setUnit(e.target.value)}>
            <option value="">{t('photo.wholeProperty')}</option>
            {units.map((u) => (
              <option key={u.id} value={u.id}>
                {t('unit.number')} {u.number}
              </option>
            ))}
          </select>
        </label>
      )}
      {choose && (
        <label className="block font-medium">
          {t('document.property')}
          <select className={select} value={property} onChange={(e) => setProperty(e.target.value)}>
            <option value="">
              {t(everything ? 'document.companyWide' : 'document.pickProperty')}
            </option>
            {properties.data?.data.map((p) => (
              <option key={p.id} value={p.id}>
                {p.name}
              </option>
            ))}
          </select>
        </label>
      )}
      {failure && (
        <p role="alert" className="text-danger">
          {failure}
        </p>
      )}
      <Button type="submit" disabled={!ready || busy}>
        {t('company.save')}
      </Button>
    </form>
  );
}

export function VersionForm({ id, done }: { id: string; done: () => Promise<void> }) {
  const { company } = useCompany();
  const [file, setFile] = useState<File>();
  const { failure, busy, submit } = useSubmit(done);

  return (
    <form
      className="mb-4 space-y-2"
      onSubmit={submit(() => {
        const form = new FormData();
        form.set('file', file!);
        return unwrap(
          api.POST('/documents/{id}/versions', {
            params: { header: inCompany(company.id), path: { id } },
            body: {} as never,
            bodySerializer: () => form,
          }),
        );
      })}
    >
      <FileInput onPick={setFile} />
      {failure && (
        <p role="alert" className="text-danger">
          {failure}
        </p>
      )}
      <Button type="submit" disabled={!file || busy}>
        {t('document.newVersion')}
      </Button>
    </form>
  );
}
