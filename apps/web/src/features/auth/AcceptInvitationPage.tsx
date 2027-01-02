import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import { Link, useLocation, useNavigate } from 'react-router';
import { z } from 'zod';
import { ApiForm } from '../../components/ui/ApiForm';
import { Button } from '../../components/ui/Button';
import { LoadingState } from '../../components/ui/states';
import { api, ApiError, unwrap } from '../../lib/api';
import { t } from '../../lib/i18n';
import { useMe } from '../company/session';
import { AuthPage } from './AuthPage';
import { matching, password, required } from './schemas';

export const AcceptPortalInvitationPage = () => <Accept portal />;
export const AcceptInvitationPage = () => <Accept />;

/** Staff and portal invitations are accepted the same way. */
function Accept({ portal = false }) {
  const base = (portal ? '/portal-invitations' : '/invitations') as '/invitations';
  const location = useLocation();
  const navigate = useNavigate();
  const queryClient = useQueryClient();
  const token = location.hash.slice(1);
  const me = useMe();
  const [failure, setFailure] = useState<string>();
  const preview = useQuery({
    queryKey: ['invitation', portal, token],
    queryFn: () =>
      unwrap(api.POST(`${base}/preview` as '/invitations/preview', { body: { token } })),
    enabled: token !== '',
    retry: false,
  });

  const accept = async (extra: Record<string, string> = {}) => {
    await unwrap(
      api.POST(`${base}/accept` as '/invitations/accept', { body: { token, ...extra } }),
    );
    queryClient.clear();
    await navigate(portal ? '/portal' : '/');
  };

  if (token === '' || preview.isError) {
    return (
      <AuthPage title={t('invite.title')}>
        <p role="alert">{t('auth.badLink')}</p>
      </AuthPage>
    );
  }
  if (preview.isPending || me.isPending) {
    return (
      <AuthPage title={t('invite.title')}>
        <LoadingState />
      </AuthPage>
    );
  }

  const invitation = preview.data.data;

  return (
    <AuthPage title={t('invite.title')}>
      <p>
        {t('invite.joining')} <strong>{invitation.organisation}</strong> ({invitation.email}).
      </p>
      {me.data ? (
        <>
          <Button
            onClick={() =>
              void accept().catch((error: unknown) =>
                setFailure(error instanceof ApiError ? error.message : t('error.unexpected')),
              )
            }
          >
            {t('invite.accept')}
          </Button>
          {failure && (
            <p role="alert" className="text-danger">
              {failure}
            </p>
          )}
        </>
      ) : invitation.has_account ? (
        <p>
          <Link
            className="text-brand underline"
            to="/login"
            state={{ from: `${location.pathname}${location.hash}` }}
          >
            {t('invite.signInFirst')}
          </Link>
        </p>
      ) : (
        <ApiForm
          fields={[
            { name: 'name', label: t('field.name'), autoComplete: 'name' },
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
          schema={matching(z.object({ name: required, password, password_confirmation: required }))}
          submitLabel={t('invite.accept')}
          onSubmit={accept}
        />
      )}
    </AuthPage>
  );
}
