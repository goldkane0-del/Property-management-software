import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useParams } from 'react-router';
import { z } from 'zod';
import { ApiForm } from '../../components/ui/ApiForm';
import { Button } from '../../components/ui/Button';
import { ErrorState, LoadingState } from '../../components/ui/states';
import { useToast } from '../../components/ui/Toast';
import { api, inCompany, unwrap } from '../../lib/api';
import { t } from '../../lib/i18n';
import { required } from '../auth/schemas';
import { can, useCompany } from '../company/session';
import { Documents } from '../document/Documents';
import { LeaseList } from '../lease/LeaseList';
import { ApplicationList } from './ApplicationList';
import { PortalAccess } from './PortalAccess';
import { personBody, personFields, personSchema, personValues, type Role } from './forms';

export const OwnerPage = () => <PersonPage role="owners" />;
export const TenantPage = () => <PersonPage role="tenants" />;

function PersonPage({ role }: { role: Role }) {
  const { id = '' } = useParams();
  const { company } = useCompany();
  const header = inCompany(company.id);
  const queryClient = useQueryClient();
  const toast = useToast();
  const params = { header, path: { id } };
  const manage = can(company, `${role}.manage`);
  const person = useQuery({
    queryKey: [company.id, role, id],
    queryFn: async () =>
      (await unwrap(api.GET(`/${role}/{id}` as '/owners/{id}', { params }))).data,
  });
  const reload = () => queryClient.invalidateQueries({ queryKey: [company.id] });

  if (person.isPending) return <LoadingState />;
  if (person.isError) {
    return <ErrorState message={t('person.unavailable')} onRetry={() => void person.refetch()} />;
  }

  return (
    <section className="max-w-3xl space-y-6">
      <div>
        <h1 className="text-2xl font-semibold">{person.data.name}</h1>
        <p className="text-muted">
          {[
            t(`person.kind.${person.data.kind}`),
            person.data.email,
            person.data.phone,
            person.data.address,
          ]
            .filter(Boolean)
            .join(' · ')}
        </p>
      </div>
      {manage && (
        <details>
          <summary className="cursor-pointer font-medium">{t('person.edit')}</summary>
          <div className="mt-3 max-w-md">
            <ApiForm
              fields={personFields()}
              initial={personValues(person.data)}
              schema={personSchema}
              submitLabel={t('company.save')}
              onSubmit={async (values) => {
                await unwrap(
                  api.PATCH(`/${role}/{id}` as '/owners/{id}', {
                    params,
                    body: personBody(values),
                  }),
                );
                await reload();
              }}
            />
          </div>
        </details>
      )}
      {manage && <PortalAccess role={role} id={id} email={person.data.email} />}
      {role === 'tenants' && (
        <>
          <div>
            <h2 className="mb-2 text-lg font-semibold">{t('contact.title')}</h2>
            <ul className="divide-y divide-line">
              {person.data.emergency_contacts?.map((contact) => (
                <li key={contact.id} className="flex items-center justify-between gap-2 py-2">
                  <span>
                    {contact.name}
                    <span className="block text-sm text-muted">
                      {contact.relationship} · {contact.phone}
                    </span>
                  </span>
                  {manage && (
                    <Button
                      variant="secondary"
                      onClick={() =>
                        void unwrap(
                          api.DELETE('/tenants/{id}/contacts/{contactId}', {
                            params: { header, path: { id, contactId: contact.id } },
                          }),
                        )
                          .then(reload)
                          .catch(() => toast(t('error.unexpected')))
                      }
                    >
                      {t('roles.delete')}
                    </Button>
                  )}
                </li>
              ))}
            </ul>
            {manage && (
              <div className="max-w-md">
                <ApiForm
                  fields={[
                    { name: 'name', label: t('contact.name') },
                    { name: 'relationship', label: t('contact.relationship') },
                    { name: 'phone', label: t('contact.phone'), type: 'tel' },
                  ]}
                  schema={z.object({ name: required, relationship: required, phone: required })}
                  submitLabel={t('contact.add')}
                  onSubmit={async (values) => {
                    await unwrap(
                      api.POST('/tenants/{id}/contacts', {
                        params,
                        body: {
                          name: values.name ?? '',
                          relationship: values.relationship ?? '',
                          phone: values.phone ?? '',
                        },
                      }),
                    );
                    await reload();
                  }}
                />
              </div>
            )}
          </div>
          {can(company, 'applications.view') && (
            <div>
              <h2 className="mb-2 text-lg font-semibold">{t('nav.applications')}</h2>
              <ApplicationList tenantId={id} />
            </div>
          )}
          {can(company, 'leases.view') && (
            <div>
              <h2 className="mb-2 text-lg font-semibold">{t('nav.leases')}</h2>
              <LeaseList tenantId={id} />
            </div>
          )}
        </>
      )}
      {can(company, 'documents.view') &&
        (role === 'owners' || can(company, 'applications.view')) && (
          <div>
            <h2 className="mb-2 text-lg font-semibold">{t('nav.documents')}</h2>
            <Documents {...(role === 'owners' ? { ownerId: id } : { tenantId: id })} />
          </div>
        )}
    </section>
  );
}
