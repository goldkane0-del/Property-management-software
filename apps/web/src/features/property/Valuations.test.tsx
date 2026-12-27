import { screen } from '@testing-library/react';
import { afterEach, expect, it, vi } from 'vitest';
import { api } from '../../lib/api';
import { renderInCompany } from '../../test-company';
import { Valuations } from './Valuations';

afterEach(() => vi.restoreAllMocks());

const values = () =>
  vi.spyOn(api, 'GET').mockResolvedValue({
    data: {
      data: [
        {
          id: 'v1',
          valued_on: '2027-01-31',
          value: { amount: 250000050, currency: 'NGN' },
          note: null,
        },
      ],
    },
    response: new Response(),
  } as never);

it('shows the exact value and offers no changes to a viewer', async () => {
  values();
  renderInCompany(<Valuations propertyId="p1" currency="NGN" editable />, ['properties.view']);

  expect(await screen.findByText(/2,500,000\.50/)).toBeInTheDocument();
  expect(screen.queryByRole('button')).not.toBeInTheDocument();
});
