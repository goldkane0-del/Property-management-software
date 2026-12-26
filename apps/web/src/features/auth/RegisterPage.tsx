import { useQueryClient } from '@tanstack/react-query';
import { Link, useNavigate } from 'react-router';
import { z } from 'zod';
import { ApiForm } from '../../components/ui/ApiForm';
import { api, unwrap, type paths } from '../../lib/api';
import { t } from '../../lib/i18n';
import { AuthPage } from './AuthPage';
import { email, matching, password, required } from './schemas';

type Body = paths['/auth/register']['post']['requestBody']['content']['application/json'];

export function RegisterPage() {
  const navigate = useNavigate();
  const queryClient = useQueryClient();

  return (
    <AuthPage title={t('auth.register')}>
      <ApiForm
        fields={[
          { name: 'organisation_name', label: t('field.companyName') },
          { name: 'name', label: t('field.name'), autoComplete: 'name' },
          { name: 'email', label: t('field.email'), type: 'email', autoComplete: 'email' },
          {
            name: 'password',
            label: t('field.password'),
            type: 'password',
            autoComplete: 'new-password',
          },
          {
            name: 'password_confirmation',
            label: t('field.confirm'),
            type: 'password',
            autoComplete: 'new-password',
          },
        ]}
        schema={matching(
          z.object({
            organisation_name: required,
            name: required,
            email,
            password,
            password_confirmation: required,
          }),
        )}
        submitLabel={t('auth.createAccount')}
        onSubmit={async (values) => {
          await unwrap(api.POST('/auth/register', { body: values as Body }));
          queryClient.clear();
          await navigate('/onboarding');
        }}
      />
      <p>
        <Link className="text-brand underline" to="/login">
          {t('auth.haveAccount')}
        </Link>
      </p>
    </AuthPage>
  );
}
