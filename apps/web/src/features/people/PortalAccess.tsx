import { useQuery } from '@tanstack/react-query';
import { useState } from 'react';
import { z } from 'zod';
import { ApiForm } from '../../components/ui/ApiForm';
import { Button } from '../../components/ui/Button';
import { ErrorState, LoadingState } from '../../components/ui/states';
import { api, inCompany, unwrap } from '../../lib/api';
import { t } from '../../lib/i18n';
import { card, useAttempt } from '../banking/shared';
import { useCompany } from '../company/session';
import type { Role } from './forms';

/** Who can sign in to this person's portal. */
export function PortalAccess({
  role,
  id,
  email,
}: {
  role: Role;
  id: string;
  email: string | null;
}) {
  const { company } = useCompany();
  const header = inCompany(company.id);
  const [rights, setRights] = useState({ sees_tenants: false, can_approve: false });
  const path = `/${role}/{id}` as '/owners/{id}';
  const access = useQuery({
    queryKey: [company.id, 'portal-access', role, id],
    queryFn: async () =>
      (
        await unwrap(
          api.GET(`${path}/portal-access` as '/owners/{id}/portal-access', {
            params: { header, path: { id } },
          }),
        )
      ).data,
  });
  const refresh = () => access.refetch();
  const { attempt, alert } = useAttempt(refresh);

  return (
    <div className="space-y-2">
      <h2 className="text-lg font-semibold">{t('portal.access')}</h2>
      {access.isPending && <LoadingState />}
      {access.isError && (
        <ErrorState message={t('error.unexpected')} onRetry={() => void access.refetch()} />
      )}
      {access.data?.accounts.map((account) => (
        <div key={account.id} className={card}>
          <p>
            {account.email} · {t(`portal.status.${account.status}`)}
            {account.can_approve && ` · ${t('portal.mayApprove')}`}
            {account.sees_tenants && ` · ${t('portal.maySeeTenants')}`}
          </p>
          <Button
            variant="secondary"
            onClick={() =>
              void attempt(() =>
                unwrap(
                  api.PUT(
                    `${path}/portal-access/{accountId}` as '/owners/{id}/portal-access/{accountId}',
                    {
                      params: { header, path: { id, accountId: account.id } },
                      body: { status: account.status === 'active' ? 'suspended' : 'active' },
                    },
                  ),
                ),
              )
            }
          >
            {t(account.status === 'active' ? 'portal.suspend' : 'portal.restore')}
          </Button>
        </div>
      ))}
      {access.data?.invitation && (
        <p className="text-sm text-muted">
          {t('portal.invited')} {access.data.invitation.email}
        </p>
      )}
      {alert}
      {role === 'owners' && (
        <fieldset>
          {(['can_approve', 'sees_tenants'] as const).map((right) => (
            <label key={right} className="flex items-center gap-2">
              <input
                type="checkbox"
                checked={rights[right]}
                onChange={(event) => setRights({ ...rights, [right]: event.target.checked })}
              />
              {t(right === 'can_approve' ? 'portal.mayApprove' : 'portal.maySeeTenants')}
            </label>
          ))}
        </fieldset>
      )}
      <ApiForm
        fields={[{ name: 'email', label: t('maint.email'), type: 'email' }]}
        initial={{ email: email ?? '' }}
        schema={z.object({ email: z.string().min(1, t('billing.required')) })}
        submitLabel={t('portal.invite')}
        onSubmit={async (values) => {
          await unwrap(
            api.POST(`${path}/portal-invitations` as '/owners/{id}/portal-invitations', {
              params: { header, path: { id } },
              body: { email: values.email!, ...(role === 'owners' ? rights : {}) },
            }),
          );
          await refresh();
        }}
      />
    </div>
  );
}
