import { fireEvent, render, screen } from '@testing-library/react';
import { expect, it, vi } from 'vitest';
import { StaffProfile } from './StaffProfile';

it('saves trimmed values and clears empty ones', () => {
  const save = vi.fn();
  render(
    <StaffProfile
      member={{
        id: 'm1',
        name: 'Bola',
        email: 'bola@example.test',
        status: 'active',
        roles: [],
        job_title: 'Agent',
        phone: null,
        branch_id: null,
        branch_name: null,
        property_ids: [],
        portfolio_ids: [],
      }}
      branches={[{ id: 'b1', name: 'Ikeja' }]}
      onSave={save}
    />,
  );
  fireEvent.change(screen.getByLabelText('Job title'), { target: { value: '  ' } });
  fireEvent.change(screen.getByLabelText('Branch'), { target: { value: 'b1' } });
  fireEvent.click(screen.getByRole('button', { name: 'Save' }));

  expect(save).toHaveBeenCalledWith({ job_title: null, phone: null, branch_id: 'b1' });
});
