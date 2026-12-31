import { useQuery } from '@tanstack/react-query';
import { useState } from 'react';
import { z } from 'zod';
import { ApiForm } from '../../components/ui/ApiForm';
import { Button } from '../../components/ui/Button';
import { Modal } from '../../components/ui/Modal';
import { EmptyState, ErrorState, LoadingState } from '../../components/ui/states';
import { api, inCompany, unwrap, type Schemas } from '../../lib/api';
import { t } from '../../lib/i18n';
import { useRefresh } from '../accounting/shared';
import { card, money } from '../banking/shared';
import { can, useCompany } from '../company/session';
import { CATEGORIES, Files, required } from './shared';

type Vendor = Schemas['Vendor'];

export function Vendors() {
  const { company } = useCompany();
  const header = inCompany(company.id);
  const [editing, setEditing] = useState<Vendor | 'new'>();
  const [open, setOpen] = useState<Vendor>();
  const list = useQuery({
    queryKey: [company.id, 'vendors'],
    queryFn: async () => (await unwrap(api.GET('/vendors', { params: { header } }))).data,
  });

  if (list.isPending) return <LoadingState />;
  if (list.isError) {
    return <ErrorState message={t('error.unexpected')} onRetry={() => void list.refetch()} />;
  }
  const manage = can(company, 'maintenance.manage');

  return (
    <div className="space-y-3">
      {manage && <Button onClick={() => setEditing('new')}>{t('maint.newVendor')}</Button>}
      {list.data.length === 0 && <EmptyState message={t('maint.noVendors')} />}
      <ul className="space-y-2">
        {list.data.map((vendor) => (
          <li key={vendor.id} className={card}>
            <button type="button" className="font-medium underline" onClick={() => setOpen(vendor)}>
              {vendor.name}
            </button>
            <p className="text-sm text-muted">
              {vendor.categories.map((item) => t(`maint.cat.${item}`)).join(', ')}
              {vendor.rating !== null && ` · ${t('maint.rating')} ${vendor.rating}/5`}
              {` · ${vendor.completed} ${t('maint.jobsDone')}`}
              {!vendor.active && ` · ${t('maint.inactive')}`}
            </p>
            {manage && (
              <Button variant="secondary" className="mt-2" onClick={() => setEditing(vendor)}>
                {t('maint.edit')}
              </Button>
            )}
          </li>
        ))}
      </ul>
      {editing && (
        <VendorForm
          vendor={editing === 'new' ? undefined : editing}
          onClose={() => setEditing(undefined)}
        />
      )}
      {open && <VendorDetail vendor={open} onClose={() => setOpen(undefined)} />}
    </div>
  );
}

function VendorForm({ vendor, onClose }: { vendor?: Vendor; onClose: () => void }) {
  const { company } = useCompany();
  const header = inCompany(company.id);
  const refresh = useRefresh();
  const [categories, setCategories] = useState<Vendor['categories']>(vendor?.categories ?? []);

  return (
    <Modal open title={vendor ? vendor.name : t('maint.newVendor')} onClose={onClose}>
      <fieldset className="mb-3">
        <legend className="font-medium">{t('maint.services')}</legend>
        <div className="grid grid-cols-2 gap-1">
          {CATEGORIES.map((item) => (
            <label key={item} className="flex items-center gap-2">
              <input
                type="checkbox"
                checked={categories.includes(item)}
                onChange={(event) =>
                  setCategories((current) =>
                    event.target.checked
                      ? [...current, item]
                      : current.filter((other) => other !== item),
                  )
                }
              />
              {t(`maint.cat.${item}`)}
            </label>
          ))}
        </div>
      </fieldset>
      <ApiForm
        fields={[
          { name: 'name', label: t('maint.vendorName') },
          { name: 'contact_name', label: t('maint.contact') },
          { name: 'email', label: t('maint.email'), type: 'email' },
          { name: 'phone', label: t('maint.phone') },
          { name: 'notes', label: t('maint.note') },
          {
            name: 'active',
            label: t('maint.state'),
            options: [
              { value: 'yes', label: t('maint.activeVendor') },
              { value: 'no', label: t('maint.inactive') },
            ],
          },
        ]}
        initial={{
          name: vendor?.name ?? '',
          contact_name: vendor?.contact_name ?? '',
          email: vendor?.email ?? '',
          phone: vendor?.phone ?? '',
          notes: vendor?.notes ?? '',
          active: vendor && !vendor.active ? 'no' : 'yes',
        }}
        schema={z.object({
          name: required,
          contact_name: z.string(),
          email: z.string(),
          phone: z.string(),
          notes: z.string(),
          active: z.string(),
        })}
        submitLabel={t('maint.saveVendor')}
        onSubmit={async (values) => {
          const body = {
            name: values.name!,
            contact_name: values.contact_name || null,
            email: values.email || null,
            phone: values.phone || null,
            notes: values.notes || null,
            active: values.active === 'yes',
            categories,
          };
          await unwrap(
            vendor
              ? api.PATCH('/vendors/{id}', { params: { header, path: { id: vendor.id } }, body })
              : api.POST('/vendors', { params: { header }, body }),
          );
          await refresh();
          onClose();
        }}
      />
    </Modal>
  );
}

function VendorDetail({ vendor, onClose }: { vendor: Vendor; onClose: () => void }) {
  const { company } = useCompany();
  const header = inCompany(company.id);
  const detail = useQuery({
    queryKey: [company.id, 'vendor', vendor.id],
    queryFn: async () =>
      (await unwrap(api.GET('/vendors/{id}', { params: { header, path: { id: vendor.id } } })))
        .data,
  });

  return (
    <Modal open title={vendor.name} onClose={onClose}>
      <p className="text-sm">
        {[vendor.contact_name, vendor.phone, vendor.email].filter(Boolean).join(' · ')}
      </p>
      {detail.isPending && <LoadingState />}
      {detail.isError && (
        <ErrorState message={t('error.unexpected')} onRetry={() => void detail.refetch()} />
      )}
      {detail.data && (
        <>
          <h3 className="mt-3 font-medium">{t('maint.workHistory')}</h3>
          <ul className="text-sm">
            {detail.data.work.map((job) => (
              <li key={job.id}>
                {job.title} · {t(`maint.status.${job.status}`)}
                {job.rating !== null && ` · ${job.rating}/5`}
                {job.review && ` — ${job.review}`}
              </li>
            ))}
          </ul>
          {detail.data.bills.length > 0 && (
            <>
              <h3 className="mt-3 font-medium">{t('maint.bills')}</h3>
              <ul className="text-sm">
                {detail.data.bills.map((bill) => (
                  <li key={bill.id}>
                    {bill.date} · {bill.reference} · {money(bill.amount)} · {t('maint.paid')}{' '}
                    {money(bill.paid)}
                  </li>
                ))}
              </ul>
            </>
          )}
        </>
      )}
      <Files subject="vendors" id={vendor.id} writable={can(company, 'maintenance.manage')} />
    </Modal>
  );
}
