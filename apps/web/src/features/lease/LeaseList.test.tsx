import { screen } from '@testing-library/react';
import { afterEach, expect, it, vi } from 'vitest';
import { api } from '../../lib/api';
import { renderInCompany } from '../../test-company';
import { LeaseList } from './LeaseList';

afterEach(() => vi.restoreAllMocks());

it('names the unit, the tenants and the state of each lease', async () => {
  vi.spyOn(api, 'GET').mockResolvedValue({
    data: {
      total: 1,
      current_page: 1,
      last_page: 1,
      data: [
        {
          id: 'l1',
          property_name: 'House',
          unit_number: '1',
          state: 'upcoming',
          starts_on: '2030-01-01',
          ends_on: null,
          terminated_on: null,
          rent: { amount: 10000000, currency: 'NGN' },
          tenants: [{ id: 't1', name: 'Tola', is_primary: true }],
        },
      ],
    },
    response: new Response(),
  } as never);

  renderInCompany(<LeaseList />, ['leases.view']);

  expect(await screen.findByRole('link', { name: 'House, Unit number 1' })).toBeInTheDocument();
  expect(screen.getByText(/Tola.*Starts later/)).toBeInTheDocument();
});
