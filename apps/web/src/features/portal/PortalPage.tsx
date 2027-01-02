import { useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import { Link, Navigate, useNavigate } from 'react-router';
import { Button } from '../../components/ui/Button';
import { ErrorState, LoadingState } from '../../components/ui/states';
import { api, unwrap } from '../../lib/api';
import { t } from '../../lib/i18n';
import { select } from '../accounting/shared';
import { useMe } from '../company/session';
import { OwnerPortal } from './OwnerPortal';
import { TenantPortal } from './TenantPortal';

/** The tenant's or owner's own pages. Separate from the staff application. */
export function PortalPage() {
  const me = useMe();
  const navigate = useNavigate();
  const queryClient = useQueryClient();
  const [chosen, setChosen] = useState(0);

  if (me.isError) {
    return <ErrorState message={t('status.unreachable')} onRetry={() => void me.refetch()} />;
  }
  if (me.isPending) return <LoadingState />;
  if (!me.data) return <Navigate to="/login" state={{ from: '/portal' }} replace />;
  const portal = me.data.portals[chosen] ?? me.data.portals[0];
  if (!portal) return <Navigate to="/" replace />;

  const signOut = async () => {
    await unwrap(api.POST('/auth/logout'));
    queryClient.clear();
    await navigate('/login');
  };

  return (
    <main className="mx-auto max-w-3xl space-y-4 p-4">
      <header className="flex flex-wrap items-center justify-between gap-3 print:hidden">
        <h1 className="text-2xl font-semibold">
          {portal.organisation} · {t(`portal.kind.${portal.kind}`)}
        </h1>
        <div className="flex gap-2">
          {me.data.organisations.length > 0 && (
            <Link className="underline" to="/">
              {t('portal.staffArea')}
            </Link>
          )}
          <Button variant="secondary" onClick={() => void signOut()}>
            {t('nav.signOut')}
          </Button>
        </div>
      </header>
      {me.data.portals.length > 1 && (
        <label className="block print:hidden">
          {t('portal.choose')}
          <select
            className={select}
            value={chosen}
            onChange={(event) => setChosen(Number(event.target.value))}
          >
            {me.data.portals.map((item, index) => (
              <option key={`${item.organisation_id}-${item.kind}`} value={index}>
                {item.organisation} · {t(`portal.kind.${item.kind}`)}
              </option>
            ))}
          </select>
        </label>
      )}
      {portal.kind === 'tenant' ? (
        <TenantPortal key={portal.organisation_id} organisation={portal.organisation_id} />
      ) : (
        <OwnerPortal key={portal.organisation_id} organisation={portal.organisation_id} />
      )}
    </main>
  );
}
