import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen } from '@testing-library/react';
import { afterEach, expect, it, vi } from 'vitest';
import * as apiModule from '../../lib/api';
import { TextField } from '../../components/ui/TextField';
import { StatusPage } from './StatusPage';

afterEach(() => vi.restoreAllMocks());

function renderPage() {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(
    <QueryClientProvider client={client}>
      <StatusPage />
    </QueryClientProvider>,
  );
}

it('shows which service failed', async () => {
  vi.spyOn(apiModule, 'fetchHealth').mockResolvedValue({
    status: 'fail',
    checked_at: '2027-01-01T00:00:00Z',
    checks: { database: 'ok', redis: 'fail', queue: 'ok', scheduler: 'ok', storage: 'ok' },
  });
  renderPage();

  expect(await screen.findByTestId('check-redis')).toHaveTextContent('Failed');
  expect(screen.getByTestId('check-database')).toHaveTextContent('Working');
});

it('offers a retry when the API is unreachable', async () => {
  vi.spyOn(apiModule, 'fetchHealth').mockRejectedValue(new Error('offline'));
  renderPage();

  expect(await screen.findByRole('alert')).toHaveTextContent('could not be reached');
  expect(screen.getByRole('button', { name: 'Try again' })).toBeInTheDocument();
});

it('links a field to its validation message', () => {
  render(<TextField label="Name" error="Enter a name." />);

  expect(screen.getByLabelText('Name')).toHaveAccessibleDescription('Enter a name.');
  expect(screen.getByLabelText('Name')).toBeInvalid();
});
