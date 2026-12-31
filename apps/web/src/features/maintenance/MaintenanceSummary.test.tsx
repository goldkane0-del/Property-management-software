import { screen } from '@testing-library/react';
import { afterEach, expect, it, vi } from 'vitest';
import { api } from '../../lib/api';
import { renderInCompany } from '../../test-company';
import { MaintenanceSummary } from './MaintenanceSummary';

afterEach(() => vi.restoreAllMocks());

it('shows the counts the server returned', async () => {
  vi.spyOn(api, 'GET').mockImplementation((async () => ({
    data: {
      data: {
        open_requests: 4,
        open_work_orders: 7,
        urgent: 1,
        awaiting_approval: 2,
        assigned_to_me: 3,
        my_inspections: 5,
      },
    },
    response: new Response(),
  })) as never);

  renderInCompany(<MaintenanceSummary />, ['maintenance.view']);

  expect(await screen.findByText('7')).toBeTruthy();
});
