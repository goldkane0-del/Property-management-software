import { useState } from 'react';
import { Link, useLocation } from 'react-router';
import { z } from 'zod';
import { ApiForm } from '../../components/ui/ApiForm';
import { api, unwrap } from '../../lib/api';
import { t } from '../../lib/i18n';
import { AuthPage } from './AuthPage';
import { email, matching, password, required } from './schemas';

const signInLink = (
  <p>
    <Link className="text-brand underline" to="/login">
      {t('auth.signIn')}
    </Link>
  </p>
);

export function ForgotPasswordPage() {
  const [sent, setSent] = useState(false);

  return (
    <AuthPage title={t('auth.forgot')}>
      {sent ? (
        <p role="status">{t('auth.linkSent')}</p>
      ) : (
        <ApiForm
          fields={[{ name: 'email', label: t('field.email'), type: 'email' }]}
          schema={z.object({ email })}
          submitLabel={t('auth.sendLink')}
          onSubmit={async (values) => {
            await unwrap(
              api.POST('/auth/password/forgot', { body: values as { email: string } }),
            );
            setSent(true);
          }}
        />
      )}
      {signInLink}
    </AuthPage>
  );
}

export function ResetPasswordPage() {
  const [done, setDone] = useState(false);
  // Read from the fragment, which is never sent to a server.
  const link = new URLSearchParams(useLocation().hash.slice(1));
  const token = link.get('token') ?? '';
  const address = link.get('email') ?? '';

  return (
    <AuthPage title={t('auth.reset')}>
      {done && <p role="status">{t('auth.passwordSaved')}</p>}
      {!done && (!token || !address) && <p role="alert">{t('auth.badLink')}</p>}
      {!done && token && address && (
        <ApiForm
          fields={[
            {
              name: 'password',
              label: t('field.newPassword'),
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
          schema={matching(z.object({ password, password_confirmation: required }))}
          submitLabel={t('auth.savePassword')}
          onSubmit={async (values) => {
            await unwrap(
              api.POST('/auth/password/reset', {
                body: {
                  token,
                  email: address,
                  password: values.password ?? '',
                  password_confirmation: values.password_confirmation ?? '',
                },
              }),
            );
            setDone(true);
          }}
        />
      )}
      {signInLink}
    </AuthPage>
  );
}
