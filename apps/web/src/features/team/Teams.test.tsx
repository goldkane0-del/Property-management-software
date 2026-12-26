import { screen } from '@testing-library/react';
import { afterEach, beforeAll, expect, it, vi } from 'vitest';
import { api } from '../../lib/api';
import { renderInCompany } from '../../test-company';
import { Teams } from './Teams';

// jsdom does not implement the native dialog methods.
beforeAll(() => {
  HTMLDialogElement.prototype.showModal = vi.fn();
  HTMLDialogElement.prototype.close = vi.fn();
});
afterEach(() => vi.restoreAllMocks());

const teams = () =>
  vi.spyOn(api, 'GET').mockResolvedValue({
    data: { data: [{ id: 't1', name: 'Finance', member_ids: ['m1'] }] },
    response: new Response(),
  } as never);

const element = <Teams members={[{ id: 'm1', name: 'Bola' }]} change={async () => {}} />;

it('lists teams with member names and offers changes to a manager', async () => {
  teams();
  renderInCompany(element, ['team.view', 'team.manage']);

  expect(await screen.findByRole('cell', { name: 'Bola' })).toBeInTheDocument();
  expect(screen.getByRole('button', { name: 'Add team' })).toBeInTheDocument();
});

it('is read-only without team management', async () => {
  teams();
  renderInCompany(element, ['team.view']);

  expect(await screen.findByRole('cell', { name: 'Finance' })).toBeInTheDocument();
  expect(screen.queryByRole('button')).not.toBeInTheDocument();
});
