import { screen } from '@testing-library/react';
import { afterEach, expect, it, vi } from 'vitest';
import { api } from '../../lib/api';
import { renderInCompany } from '../../test-company';
import { InvoiceList } from './InvoiceList';

afterEach(() => vi.restoreAllMocks());

it('shows what is still owed and offers no credit note to a viewer', async () => {
  vi.spyOn(api, 'GET').mockResolvedValue({
    data: {
      total: 1,
      current_page: 1,
      last_page: 1,
      data: [
        {
          id: 'i1',
          number: 'INV-000001',
          kind: 'rent',
          lease_id: 'l1',
          issued_on: '2027-01-01',
          due_on: '2027-01-01',
          status: 'overdue',
          amount: { amount: 100000, currency: 'NGN' },
          outstanding: { amount: 40000, currency: 'NGN' },
          lines: [],
        },
      ],
    },
    response: new Response(),
  } as never);

  renderInCompany(<InvoiceList />, ['invoices.view']);

  expect(await screen.findByText(/Overdue.*400\.00/)).toBeInTheDocument();
  expect(screen.queryByRole('button', { name: 'Credit note' })).not.toBeInTheDocument();
});
