import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render } from '@testing-library/react';
import type { ReactElement } from 'react';
import { MemoryRouter, Outlet, Route, Routes } from 'react-router';
import type { CompanyContext } from './features/company/session';

/** Renders a company screen the way the application shell does. */
export function renderInCompany(element: ReactElement, permissions: string[]) {
  const context: CompanyContext = {
    me: {
      id: 'u1',
      name: 'Ada',
      email: 'ada@example.test',
      email_verified: true,
      mfa_enabled: false,
      organisations: [{ id: 'c1', name: 'Ada Homes' }],
      portals: [],
    },
    company: {
      id: 'c1',
      name: 'Ada Homes',
      onboarded: false,
      mfa_required: false,
      roles: [],
      permissions,
    },
  };
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });

  return render(
    <QueryClientProvider client={client}>
      <MemoryRouter>
        <Routes>
          <Route element={<Outlet context={context} />}>
            <Route path="/" element={element} />
          </Route>
        </Routes>
      </MemoryRouter>
    </QueryClientProvider>,
  );
}
