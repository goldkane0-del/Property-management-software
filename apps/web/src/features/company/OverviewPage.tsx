import { useQuery } from '@tanstack/react-query';
import { Link } from 'react-router';
import { api, inCompany, unwrap } from '../../lib/api';
import { t } from '../../lib/i18n';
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

/** Team and setup figures, each a live total from the API and shown only if permitted. */
export function OverviewPage() {
  const { company } = useCompany();
  const header = inCompany(company.id);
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

  return (
    <section className="max-w-3xl">
      <h1 className="mb-4 text-2xl font-semibold">{company.name}</h1>
      <div className="grid gap-3 sm:grid-cols-2">
        {team && <Count label={t('company.members')} to="/team" total={members.data?.total} />}
        {can(company, 'team.manage') && (
          <Count label={t('company.invitations')} to="/team" total={invitations.data?.total} />
        )}
        <Count label={t('company.branches')} to="/settings" total={branches.data?.total} />
        {entities && (
          <Count label={t('company.entities')} to="/settings" total={legal.data?.total} />
        )}
      </div>
    </section>
  );
}
