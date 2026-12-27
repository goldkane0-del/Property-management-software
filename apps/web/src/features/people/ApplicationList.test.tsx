import { screen } from '@testing-library/react';
import { afterEach, expect, it, vi } from 'vitest';
import { api } from '../../lib/api';
import { renderInCompany } from '../../test-company';
import { ApplicationList } from './ApplicationList';

afterEach(() => vi.restoreAllMocks());

it('labels a test screening and offers no decision to a viewer', async () => {
  vi.spyOn(api, 'GET').mockResolvedValue({
    data: {
      total: 1,
      current_page: 1,
      last_page: 1,
      data: [
        {
          id: 'a1',
          property_id: 'p1',
          unit_id: 'u1',
          tenant_id: 't1',
          status: 'submitted',
          employer: null,
          message: null,
          decision_note: null,
          desired_start: null,
          monthly_income: null,
          tenant_name: 'Tola',
          property_name: 'House',
          unit_number: '1',
          screening: { status: 'not_checked', summary: 'No checks were performed.', is_test: true },
        },
      ],
    },
    response: new Response(),
  } as never);

  renderInCompany(<ApplicationList />, ['tenants.view']);

  expect(await screen.findByText('Test only.')).toBeInTheDocument();
  expect(screen.queryByRole('button')).not.toBeInTheDocument();
});
