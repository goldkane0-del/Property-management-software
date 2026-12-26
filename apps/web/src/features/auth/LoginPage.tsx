import { useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import { Link, useLocation, useNavigate } from 'react-router';
import { z } from 'zod';
import { ApiForm } from '../../components/ui/ApiForm';
import { api, unwrap } from '../../lib/api';
import { t } from '../../lib/i18n';
import { AuthPage } from './AuthPage';
import { SecondStep } from './SecondStep';
import { email, required } from './schemas';

export function LoginPage() {
  const navigate = useNavigate();
  const location = useLocation();
  const queryClient = useQueryClient();
  const from = (location.state as { from?: string } | null)?.from ?? '/';
  const [secondStep, setSecondStep] = useState(false);

  const signedIn = async () => {
    queryClient.clear();
    await navigate(from);
  };

  if (secondStep) return <SecondStep onDone={signedIn} />;

  return (
    <AuthPage title={t('auth.signIn')}>
      <ApiForm
        fields={[
          { name: 'email', label: t('field.email'), type: 'email', autoComplete: 'email' },
          {
            name: 'password',
            label: t('field.password'),
            type: 'password',
            autoComplete: 'current-password',
          },
        ]}
        schema={z.object({ email, password: required })}
        submitLabel={t('auth.signIn')}
        onSubmit={async (values) => {
          const result = (await unwrap(
            api.POST('/auth/login', {
              body: values as { email: string; password: string },
            }),
          )) as { data?: { mfa_required: boolean } } | undefined;
          if (result?.data?.mfa_required) return setSecondStep(true);
          await signedIn();
        }}
      />
      <p>
        <Link className="text-brand underline" to="/forgot-password">
          {t('auth.forgot')}
        </Link>
      </p>
      <p>
        <Link className="text-brand underline" to="/register">
          {t('auth.noAccount')}
        </Link>
      </p>
    </AuthPage>
  );
}
