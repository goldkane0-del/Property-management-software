import { useQuery } from '@tanstack/react-query';
import { Link } from 'react-router';
import { api, inCompany, unwrap } from '../../lib/api';
import { formatInstant } from '../../lib/dates';
import { actionLabel, t } from '../../lib/i18n';
import { LedgerSummary } from '../accounting/LedgerSummary';
import { MaintenanceSummary } from '../maintenance/MaintenanceSummary';
import { PortfolioOverview } from './PortfolioOverview';
import { can, useCompany } from './session';

function Count({ label, to, total }: { label: string; to: string; total?: number }) {
  return (
    <Link to={to} className="block rounded border border-line bg-surface p-4">
      <span className="block text-sm text-muted">{label}</span>
      <span data-testid={`count-${label}`} className="text-2xl font-semibold">
        {total ?? '–'}
      </span>
    </Link>
  );
}

type Step = { key: string; label: string; to: string; done: boolean | undefined };

/**
 * The owner and administrator dashboard: team and setup, from live data. Other roles see
 * their access; their own dashboards arrive with the features they work in.
 */
export function OverviewPage() {
  const { company, me } = useCompany();
  const header = inCompany(company.id);
  // Company-wide setup belongs to whoever can manage the team and the company.
  const administers = can(company, 'team.manage') && can(company, 'organisation.update');
  const team = can(company, 'team.view');
  const entities = can(company, 'legal_entities.view');

  const members = useQuery({
    queryKey: [company.id, 'staff', 1],
    queryFn: () => unwrap(api.GET('/staff', { params: { header } })),
    enabled: team,
  });
  const invitations = useQuery({
    queryKey: [company.id, 'invitations', 1],
    queryFn: () => unwrap(api.GET('/invitations', { params: { header } })),
    enabled: can(company, 'team.manage'),
  });
  const branches = useQuery({
    queryKey: [company.id, 'branches', 1],
    queryFn: () => unwrap(api.GET('/branches', { params: { header } })),
  });
  const legal = useQuery({
    queryKey: [company.id, 'legal-entities', 1],
    queryFn: () => unwrap(api.GET('/legal-entities', { params: { header } })),
    enabled: entities,
  });
  const portfolio = can(company, 'properties.view');
  const properties = useQuery({
    queryKey: [company.id, 'property-summary'],
    queryFn: async () =>
      (await unwrap(api.GET('/properties/summary', { params: { header } }))).data,
    enabled: portfolio,
  });
  const activity = useQuery({
    queryKey: [company.id, 'activity', 1],
    queryFn: () => unwrap(api.GET('/activity-logs', { params: { header } })),
    enabled: administers && can(company, 'audit.view'),
  });

  const some = (total: number | undefined, least = 1) =>
    total === undefined ? undefined : total >= least;
  const invited =
    members.data && invitations.data
      ? members.data.total > 1 || invitations.data.total > 0
      : undefined;
  const steps: Step[] = [
    { key: 'email', label: t('overview.stepEmail'), to: '/security', done: me.email_verified },
    { key: 'mfa', label: t('overview.stepMfa'), to: '/security', done: me.mfa_enabled },
    {
      key: 'branch',
      label: t('overview.stepBranch'),
      to: '/settings',
      done: some(branches.data?.total),
    },
    {
      key: 'entity',
      label: t('overview.stepEntity'),
      to: '/settings',
      done: some(legal.data?.total),
    },
    { key: 'team', label: t('overview.stepTeam'), to: '/team', done: invited },
  ];

  return (
    <section className="max-w-3xl space-y-6">
      <div>
        <h1 className="text-2xl font-semibold">{company.name}</h1>
        <p className="text-muted">
          {t('overview.yourRoles')}: {company.roles.join(', ')}
        </p>
      </div>
      <div className="grid gap-3 sm:grid-cols-2">
        {portfolio && (
          <>
            <Count
              label={t('nav.properties')}
              to="/properties"
              total={properties.data?.properties}
            />
            <Count label={t('property.units')} to="/properties" total={properties.data?.units} />
            <Count label={t('unit.vacantUnits')} to="/properties" total={properties.data?.vacant} />
          </>
        )}
        {team && <Count label={t('company.members')} to="/team" total={members.data?.total} />}
        {can(company, 'team.manage') && (
          <Count label={t('company.invitations')} to="/team" total={invitations.data?.total} />
        )}
        <Count label={t('company.branches')} to="/settings" total={branches.data?.total} />
        {entities && (
          <Count label={t('company.entities')} to="/settings" total={legal.data?.total} />
        )}
      </div>
      {administers ? (
        <>
          {!company.onboarded && (
            <Link className="inline-block text-brand underline" to="/onboarding">
              {t('overview.finishSetup')}
            </Link>
          )}
          <div>
            <h2 className="mb-2 text-lg font-semibold">{t('overview.setup')}</h2>
            <ul className="divide-y divide-line rounded border border-line bg-surface">
              {steps.map((step) => (
                <li
                  key={step.key}
                  data-testid={`step-${step.key}`}
                  className="flex justify-between gap-3 px-4 py-2"
                >
                  <Link className="underline" to={step.to}>
                    {step.label}
                  </Link>
                  <span className={step.done ? 'text-success' : 'text-muted'}>
                    {step.done === undefined
                      ? '–'
                      : t(step.done ? 'overview.done' : 'overview.todo')}
                  </span>
                </li>
              ))}
            </ul>
          </div>
          {activity.data && activity.data.data.length > 0 && (
            <div>
              <h2 className="mb-2 text-lg font-semibold">{t('overview.recent')}</h2>
              <ul className="divide-y divide-line rounded border border-line bg-surface">
                {activity.data.data.slice(0, 5).map((entry) => (
                  <li key={entry.id} className="px-4 py-2">
                    {actionLabel(entry.action)}
                    <span className="block text-sm text-muted">
                      {entry.user_name} ·{' '}
                      {formatInstant(
                        entry.created_at,
                        navigator.language,
                        Intl.DateTimeFormat().resolvedOptions().timeZone,
                      )}
                    </span>
                  </li>
                ))}
              </ul>
            </div>
          )}
        </>
      ) : (
        !can(company, 'properties.manage') &&
        !can(company, 'maintenance.view') && <p className="text-muted">{t('overview.later')}</p>
      )}
      {can(company, 'maintenance.view') && <MaintenanceSummary />}
      {can(company, 'ledger.view') && <LedgerSummary />}
      {properties.data && <PortfolioOverview vacant={properties.data.vacant_units} />}
    </section>
  );
}
