import { screen } from '@testing-library/react';
import { afterEach, expect, it, vi } from 'vitest';
import { api } from '../../lib/api';
import { renderInCompany } from '../../test-company';
import { LedgerSummary } from './LedgerSummary';

afterEach(() => vi.restoreAllMocks());

it('shows a liability as a positive figure read from the ledger', async () => {
  vi.spyOn(api, 'GET').mockImplementation((async (path: string) => ({
    data: {
      data:
        path === '/books'
          ? [{ legal_entity_id: 'e1', name: 'Ada Ltd', books: { id: 'b1' } }]
          : {
              mappings: [{ role: 'deposits_held', account_id: 'a1' }],
              accounts: [
                {
                  id: 'a1',
                  name: 'Tenant deposits held',
                  balance: { amount: -500000, currency: 'NGN' },
                },
              ],
            },
    },
    response: new Response(),
  })) as never);

  renderInCompany(<LedgerSummary />, ['ledger.view']);

  const figure = await screen.findByText(/5,000\.00/);
  expect(figure.textContent).not.toContain('-');
});
