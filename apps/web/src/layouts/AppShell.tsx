import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import { Navigate, NavLink, Outlet, useLocation, useNavigate } from 'react-router';
import { Button } from '../components/ui/Button';
import { ErrorState, LoadingState } from '../components/ui/states';
import { UnverifiedNotice } from '../features/auth/UnverifiedNotice';
import { can, useMe, type CompanyContext } from '../features/company/session';
import { api, ApiError, inCompany, unwrap, type Schemas } from '../lib/api';
import { t } from '../lib/i18n';

const KEY = 'pms.company';

function remembered(): string | null {
  try {
    return localStorage.getItem(KEY);
  } catch {
    return null;
  }
}

function remember(id: string) {
  try {
    localStorage.setItem(KEY, id);
  } catch {
    // The choice simply is not kept between visits.
  }
}

export function AppShell() {
  const me = useMe();
  const location = useLocation();
  const [chosen, setChosen] = useState(remembered);
  const companyId =
    me.data?.organisations.find((o) => o.id === chosen)?.id ?? me.data?.organisations[0]?.id;
  const company = useQuery({
    queryKey: ['company', companyId],
    queryFn: async () =>
      (await unwrap(api.GET('/organisation', { params: { header: inCompany(companyId!) } }))).data,
    enabled: companyId !== undefined,
  });

  if (me.isError) {
    return <ErrorState message={t('status.unreachable')} onRetry={() => void me.refetch()} />;
  }
  if (me.isPending) return <LoadingState />;
  if (!me.data) return <Navigate to="/login" state={{ from: location.pathname }} replace />;
  if (!companyId && me.data.portals.length > 0) return <Navigate to="/portal" replace />;
  if (!companyId) return <NoCompany />;
  // Another session or a manager ended this one.
  if (company.error instanceof ApiError && company.error.status === 401) {
    return <Navigate to="/login" replace />;
  }
  if (company.data?.mfa_required && location.pathname !== '/security') {
    return <Navigate to="/security" replace />;
  }

  return (
    <Frame
      me={me.data}
      company={company.data}
      companyId={companyId}
      failed={company.isError}
      retry={() => void company.refetch()}
      choose={(id) => {
        remember(id);
        setChosen(id);
      }}
    />
  );
}

function useSignOut() {
  const navigate = useNavigate();
  const queryClient = useQueryClient();

  return async () => {
    await unwrap(api.POST('/auth/logout'));
    queryClient.clear();
    await navigate('/login');
  };
}

function NoCompany() {
  const signOut = useSignOut();

  return (
    <main className="space-y-3 p-6">
      <p>{t('company.none')}</p>
      <Button variant="secondary" onClick={() => void signOut()}>
        {t('nav.signOut')}
      </Button>
    </main>
  );
}

type FrameProps = {
  me: Schemas['Me'];
  company?: Schemas['Organisation'];
  companyId: string;
  failed: boolean;
  retry: () => void;
  choose: (id: string) => void;
};

function Frame({ me, company, companyId, failed, retry, choose }: FrameProps) {
  const [open, setOpen] = useState(false);
  const navigate = useNavigate();
  const signOut = useSignOut();
  const links = [
    { to: '/', label: t('nav.overview'), show: true },
    {
      to: '/properties',
      label: t('nav.properties'),
      show: company && can(company, 'properties.view'),
    },
    {
      to: '/portfolios',
      label: t('nav.portfolios'),
      show: company && can(company, 'portfolios.view'),
    },
    { to: '/owners', label: t('nav.owners'), show: company && can(company, 'owners.view') },
    { to: '/tenants', label: t('nav.tenants'), show: company && can(company, 'tenants.view') },
    {
      to: '/applications',
      label: t('nav.applications'),
      show: company && can(company, 'applications.view'),
    },
    { to: '/leases', label: t('nav.leases'), show: company && can(company, 'leases.view') },
    {
      to: '/maintenance',
      label: t('nav.maintenance'),
      show: company && can(company, 'maintenance.view'),
    },
    {
      to: '/inspections',
      label: t('nav.inspections'),
      show: company && can(company, 'inspections.view'),
    },
    { to: '/billing', label: t('nav.billing'), show: company && can(company, 'invoices.view') },
    { to: '/banking', label: t('nav.banking'), show: company && can(company, 'ledger.view') },
    { to: '/accounting', label: t('nav.accounting'), show: company && can(company, 'ledger.view') },
    {
      to: '/documents',
      label: t('nav.documents'),
      show: company && can(company, 'documents.view'),
    },
    { to: '/team', label: t('nav.team'), show: company && can(company, 'team.view') },
    { to: '/portal', label: t('portal.mine'), show: me.portals.length > 0 },
    { to: '/settings', label: t('nav.settings'), show: true },
    { to: '/activity', label: t('nav.activity'), show: company && can(company, 'audit.view') },
    { to: '/security', label: t('nav.security'), show: true },
    { to: '/status', label: t('nav.status'), show: true },
    { to: '/gallery', label: 'Components', show: import.meta.env.DEV },
  ];

  return (
    <div className="min-h-screen md:flex">
      <header className="print:hidden border-b border-line bg-surface md:w-60 md:shrink-0 md:border-r md:border-b-0">
        <div className="flex items-center justify-between p-4">
          <span className="font-semibold">{t('app.name')}</span>
          <button
            type="button"
            className="rounded border border-line px-3 py-2 md:hidden"
            aria-expanded={open}
            aria-controls="main-nav"
            onClick={() => setOpen((value) => !value)}
          >
            {t('nav.menu')}
          </button>
        </div>
        <div id="main-nav" className={open ? '' : 'hidden md:block'}>
          <label className="block px-4 pb-3 text-sm">
            {t('nav.company')}
            <select
              className="mt-1 block w-full rounded border border-line bg-surface p-2"
              value={companyId}
              onChange={(event) => {
                choose(event.target.value);
                setOpen(false);
                void navigate('/');
              }}
            >
              {me.organisations.map((organisation) => (
                <option key={organisation.id} value={organisation.id}>
                  {organisation.name}
                </option>
              ))}
            </select>
          </label>
          <nav aria-label={t('nav.label')}>
            <ul className="space-y-1 px-2 pb-4">
              {links
                .filter((link) => link.show)
                // Until two-step sign-in is on, only these two lead anywhere.
                .filter(
                  (link) => !company?.mfa_required || ['/security', '/status'].includes(link.to),
                )
                .map((link) => (
                  <li key={link.to}>
                    <NavLink
                      to={link.to}
                      end
                      onClick={() => setOpen(false)}
                      className={({ isActive }) =>
                        `block rounded px-3 py-2 ${isActive ? 'bg-brand text-white' : 'text-ink hover:bg-canvas'}`
                      }
                    >
                      {link.label}
                    </NavLink>
                  </li>
                ))}
            </ul>
          </nav>
          <div className="px-4 pb-4">
            <p className="mb-2 text-sm text-muted">{me.email}</p>
            <Button variant="secondary" onClick={() => void signOut()}>
              {t('nav.signOut')}
            </Button>
          </div>
        </div>
      </header>
      <main className="min-w-0 flex-1 p-4 md:p-8">
        {!me.email_verified && <UnverifiedNotice />}
        {failed && <ErrorState message={t('error.unexpected')} onRetry={retry} />}
        {!failed && !company && <LoadingState />}
        {/* The key resets page state when the company changes. */}
        {company && <Outlet key={company.id} context={{ me, company } satisfies CompanyContext} />}
      </main>
    </div>
  );
}
