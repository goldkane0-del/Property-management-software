import { fireEvent, screen } from '@testing-library/react';
import { expect, it } from 'vitest';
import { renderInCompany } from '../../test-company';
import { OnboardingPage } from './OnboardingPage';

const type = (label: string, value: string) =>
  fireEvent.change(screen.getByLabelText(label), { target: { value } });

it('does not move on with a half-filled legal entity', () => {
  renderInCompany(<OnboardingPage />, ['organisation.update']);
  type('Legal entity name', 'Ada Ltd');
  fireEvent.click(screen.getByRole('button', { name: 'Next' }));

  expect(screen.getByRole('alert')).toBeInTheDocument();
  expect(screen.queryByLabelText('Branch name')).not.toBeInTheDocument();
});

it('lets the legal entity be left for later', () => {
  renderInCompany(<OnboardingPage />, ['organisation.update']);
  fireEvent.click(screen.getByRole('button', { name: 'Next' }));

  expect(screen.getByLabelText('Branch name')).toBeInTheDocument();
});
