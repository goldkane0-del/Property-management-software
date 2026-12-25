import { useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import { Link, useLocation } from 'react-router';
import { Button } from '../../components/ui/Button';
import { api, unwrap } from '../../lib/api';
import { t } from '../../lib/i18n';
import { AuthPage } from './AuthPage';

/** A button rather than automatic confirmation, so email scanners cannot confirm for someone. */
export function VerifyEmailPage() {
  const link = new URLSearchParams(useLocation().hash.slice(1));
  const queryClient = useQueryClient();
  const [state, setState] = useState<'ready' | 'done' | 'failed'>('ready');

  const confirm = async () => {
    try {
      await unwrap(
        api.POST('/auth/email/verify', {
          body: {
            id: link.get('id') ?? '',
            expires: Number(link.get('expires')),
            signature: link.get('signature') ?? '',
          },
        }),
      );
      await queryClient.invalidateQueries({ queryKey: ['me'] });
      setState('done');
    } catch {
      setState('failed');
    }
  };

  return (
    <AuthPage title={t('auth.confirmEmail')}>
      {state === 'ready' && (
        <Button onClick={() => void confirm()}>{t('auth.confirmEmail')}</Button>
      )}
      {state === 'done' && <p role="status">{t('auth.emailConfirmed')}</p>}
      {state === 'failed' && <p role="alert">{t('auth.badLink')}</p>}
      <p>
        <Link className="text-brand underline" to="/">
          {t('auth.continue')}
        </Link>
      </p>
    </AuthPage>
  );
}
