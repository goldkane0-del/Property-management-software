import { useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import { z } from 'zod';
import { ApiForm } from '../../components/ui/ApiForm';
import { Button } from '../../components/ui/Button';
import { useToast } from '../../components/ui/Toast';
import { api, unwrap } from '../../lib/api';
import { t } from '../../lib/i18n';
import { useCompany } from '../company/session';
import { required } from './schemas';

const passwordField = [
  {
    name: 'password',
    label: t('field.password'),
    type: 'password',
    autoComplete: 'current-password',
  },
];

export function SecurityPage() {
  const { me, company } = useCompany();
  const toast = useToast();
  const queryClient = useQueryClient();
  const [key, setKey] = useState<{ secret: string; uri: string }>();
  const [codes, setCodes] = useState<string[]>();
  // Turning two-step sign-in on or off changes what the company allows.
  const reload = () =>
    Promise.all([
      queryClient.invalidateQueries({ queryKey: ['me'] }),
      queryClient.invalidateQueries({ queryKey: ['company'] }),
    ]);

  return (
    <section className="max-w-md space-y-4">
      <h1 className="text-2xl font-semibold">{t('mfa.title')}</h1>
      {company.mfa_required && <p role="alert">{t('mfa.required')}</p>}
      {codes ? (
        <>
          <p>{t('mfa.saveCodes')}</p>
          <ul className="rounded border border-line bg-surface p-4 font-mono">
            {codes.map((code) => (
              <li key={code} data-testid="recovery-code">
                {code}
              </li>
            ))}
          </ul>
          <Button onClick={() => setCodes(undefined)}>{t('mfa.done')}</Button>
        </>
      ) : me.mfa_enabled ? (
        <>
          <p>{t('mfa.on')}</p>
          <ApiForm
            fields={passwordField}
            schema={z.object({ password: required })}
            submitLabel={t('mfa.disable')}
            onSubmit={async (values) => {
              await unwrap(api.DELETE('/auth/mfa', { body: { password: values.password ?? '' } }));
              setKey(undefined);
              await reload();
            }}
          />
        </>
      ) : key ? (
        <>
          <p>{t('mfa.addKey')}</p>
          <p data-testid="mfa-secret" className="font-mono break-all">
            {key.secret}
          </p>
          <p>
            <a className="text-brand underline" href={key.uri}>
              {t('mfa.openApp')}
            </a>
          </p>
          <ApiForm
            key="confirm"
            fields={[{ name: 'code', label: t('mfa.code'), autoComplete: 'one-time-code' }]}
            schema={z.object({
              code: z
                .string()
                .trim()
                .regex(/^\d{6}$/, t('validation.code')),
            })}
            submitLabel={t('mfa.verify')}
            onSubmit={async (values) => {
              const result = await unwrap(
                api.POST('/auth/mfa/confirm', { body: { code: values.code ?? '' } }),
              );
              setCodes(result.data.recovery_codes);
              await reload();
            }}
          />
        </>
      ) : (
        <>
          <p>{t('mfa.off')}</p>
          <ApiForm
            key="setup"
            fields={passwordField}
            schema={z.object({ password: required })}
            submitLabel={t('mfa.enable')}
            onSubmit={async (values) => {
              const result = await unwrap(
                api.POST('/auth/mfa/setup', { body: { password: values.password ?? '' } }),
              );
              setKey(result.data);
            }}
          />
        </>
      )}
      <Button
        variant="secondary"
        onClick={() =>
          void unwrap(api.POST('/auth/sessions/revoke'))
            .then(() => toast(t('mfa.signedOutOthers')))
            .catch(() => toast(t('error.unexpected')))
        }
      >
        {t('mfa.signOutOthers')}
      </Button>
    </section>
  );
}
