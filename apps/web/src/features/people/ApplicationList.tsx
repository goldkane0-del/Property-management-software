import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import { Link } from 'react-router';
import { Button } from '../../components/ui/Button';
import { Pager } from '../../components/ui/Pager';
import { EmptyState, ErrorState, LoadingState } from '../../components/ui/states';
import { useToast } from '../../components/ui/Toast';
import { api, ApiError, inCompany, unwrap, type Schemas } from '../../lib/api';
import { t } from '../../lib/i18n';
import { formatMoney } from '../../lib/money';
import { can, useCompany } from '../company/session';

type Status = 'open' | 'approved' | 'declined' | 'withdrawn';

export function ApplicationList({ tenantId, status }: { tenantId?: string; status?: Status }) {
  const { company } = useCompany();
  const header = inCompany(company.id);
  const [page, setPage] = useState(1);
  const list = useQuery({
    queryKey: [company.id, 'applications', tenantId ?? '', status ?? '', page],
    queryFn: () =>
      unwrap(
        api.GET('/applications', {
          params: { header, query: { tenant_id: tenantId, status, page } },
        }),
      ),
  });

  if (list.isPending) return <LoadingState />;
  if (list.isError) {
    return <ErrorState message={t('error.unexpected')} onRetry={() => void list.refetch()} />;
  }
  if (list.data.total === 0) return <EmptyState message={t('application.none')} />;

  return (
    <>
      <ul className="divide-y divide-line">
        {list.data.data.map((application) => (
          <Row key={application.id} application={application} />
        ))}
      </ul>
      <Pager page={page} lastPage={list.data.last_page} onPage={setPage} />
    </>
  );
}

function Row({ application }: { application: Schemas['Application'] }) {
  const { company } = useCompany();
  const header = inCompany(company.id);
  const queryClient = useQueryClient();
  const toast = useToast();
  const [consent, setConsent] = useState(false);
  const [busy, setBusy] = useState(false);
  const open = application.status === 'submitted' || application.status === 'under_review';
  const params = { header, path: { id: application.id } };

  const change = async (action: () => Promise<unknown>) => {
    setBusy(true);
    try {
      await action();
      await queryClient.invalidateQueries({ queryKey: [company.id] });
    } catch (error) {
      toast(error instanceof ApiError ? error.message : t('error.unexpected'));
    }
    setBusy(false);
  };

  const decide = (status: 'under_review' | 'approved' | 'declined' | 'withdrawn') =>
    change(() =>
      unwrap(api.POST('/applications/{id}/decision', { params, body: { status, note: null } })),
    );

  return (
    <li className="space-y-2 py-3">
      <div>
        <span className="font-medium">{application.tenant_name}</span>
        <span className="block text-sm text-muted">
          {[
            `${application.property_name}, ${t('unit.number')} ${application.unit_number}`,
            application.desired_start,
            application.monthly_income &&
              `${t('application.income')}: ${formatMoney(application.monthly_income, navigator.language)}`,
            application.employer,
          ]
            .filter(Boolean)
            .join(' · ')}
        </span>
        <span data-testid="application-status">
          {t(`application.status.${application.status}`)}
        </span>
        {application.message && <p className="text-sm">{application.message}</p>}
      </div>
      {application.screening && (
        <p className="rounded border border-line bg-surface p-2 text-sm">
          {application.screening.is_test && <strong>{t('application.testDriver')} </strong>}
          {application.screening.summary}
        </p>
      )}
      {application.status === 'approved' && can(company, 'leases.manage') && (
        <Link
          className="text-brand underline"
          to={`/leases?application=${application.id}&property=${application.property_id}&unit=${application.unit_id}&tenant=${application.tenant_id}`}
        >
          {t('lease.fromApplication')}
        </Link>
      )}
      {open && can(company, 'applications.decide') && (
        <div className="flex flex-wrap gap-2">
          {application.status === 'submitted' && (
            <Button variant="secondary" disabled={busy} onClick={() => void decide('under_review')}>
              {t('application.review')}
            </Button>
          )}
          <Button disabled={busy} onClick={() => void decide('approved')}>
            {t('application.approve')}
          </Button>
          <Button variant="secondary" disabled={busy} onClick={() => void decide('declined')}>
            {t('application.decline')}
          </Button>
          <Button variant="secondary" disabled={busy} onClick={() => void decide('withdrawn')}>
            {t('application.withdraw')}
          </Button>
        </div>
      )}
      {open && can(company, 'tenants.manage') && (
        <div className="space-y-2">
          <label className="flex items-center gap-2 text-sm">
            <input
              type="checkbox"
              checked={consent}
              onChange={(event) => setConsent(event.target.checked)}
            />
            {t('application.consent')}
          </label>
          <Button
            variant="secondary"
            disabled={!consent || busy}
            onClick={() =>
              void change(() =>
                unwrap(
                  api.POST('/applications/{id}/screening', { params, body: { consent: true } }),
                ),
              )
            }
          >
            {t('application.screen')}
          </Button>
        </div>
      )}
    </li>
  );
}
