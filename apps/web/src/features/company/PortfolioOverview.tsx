import { useQuery } from '@tanstack/react-query';
import { Link } from 'react-router';
import { api, inCompany, unwrap } from '../../lib/api';
import { t } from '../../lib/i18n';
import { can, useCompany } from './session';

type Vacant = { id: string; number: string; property_id: string; property_name: string };

const list = 'divide-y divide-line rounded border border-line bg-surface';

/** Vacancies, portfolio occupancy and expiring documents, limited to what the member sees. */
export function PortfolioOverview({ vacant }: { vacant: Vacant[] }) {
  const { company } = useCompany();
  const header = inCompany(company.id);
  const portfolios = useQuery({
    queryKey: [company.id, 'portfolios'],
    queryFn: async () => (await unwrap(api.GET('/portfolios', { params: { header } }))).data,
    enabled: can(company, 'portfolios.view'),
  });
  const expiring = useQuery({
    queryKey: [company.id, 'documents', 'expiring'],
    queryFn: () => unwrap(api.GET('/documents', { params: { header, query: { expiring: 1 } } })),
    enabled: can(company, 'documents.view'),
  });

  const applications = useQuery({
    queryKey: [company.id, 'applications', '', 'open', 1],
    queryFn: () =>
      unwrap(api.GET('/applications', { params: { header, query: { status: 'open' } } })),
    enabled: can(company, 'applications.view'),
  });
  const ending = useQuery({
    queryKey: [company.id, 'leases', 'expiring', '', 1],
    queryFn: () =>
      unwrap(api.GET('/leases', { params: { header, query: { state: 'expiring' } } })),
    enabled: can(company, 'leases.view'),
  });

  return (
    <>
      {ending.data && ending.data.total > 0 && (
        <p>
          <Link className="text-brand underline" to="/leases">
            {t('overview.expiringLeases')}: {ending.data.total}
          </Link>
        </p>
      )}
      {applications.data && applications.data.total > 0 && (
        <p>
          <Link className="text-brand underline" to="/applications">
            {t('overview.applications')}: {applications.data.total}
          </Link>
        </p>
      )}
      {expiring.data && expiring.data.total > 0 && (
        <p>
          <Link className="text-brand underline" to="/documents">
            {t('overview.expiring')}: {expiring.data.total}
          </Link>
        </p>
      )}
      {portfolios.data && portfolios.data.length > 0 && (
        <div>
          <h2 className="mb-2 text-lg font-semibold">{t('overview.occupancy')}</h2>
          <ul className={list}>
            {portfolios.data.map((p) => (
              <li key={p.id} className="flex justify-between gap-3 px-4 py-2">
                <span>{p.name}</span>
                <span className="text-muted">
                  {p.units_occupied} / {p.units_total} {t('unit.status.occupied')}
                </span>
              </li>
            ))}
          </ul>
        </div>
      )}
      {vacant.length > 0 && (
        <div>
          <h2 className="mb-2 text-lg font-semibold">{t('unit.vacantUnits')}</h2>
          <ul className={list}>
            {vacant.map((unit) => (
              <li key={unit.id} className="px-4 py-2">
                <Link className="underline" to={`/properties/${unit.property_id}`}>
                  {unit.property_name}, {t('unit.number')} {unit.number}
                </Link>
              </li>
            ))}
          </ul>
        </div>
      )}
    </>
  );
}
