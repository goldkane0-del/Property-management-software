import { useState } from 'react';
import { z } from 'zod';
import { ApiForm } from '../../components/ui/ApiForm';
import { Button } from '../../components/ui/Button';
import { api, unwrap } from '../../lib/api';
import { t } from '../../lib/i18n';
import { AuthPage } from './AuthPage';
import { required } from './schemas';

export function SecondStep({ onDone }: { onDone: () => Promise<void> }) {
  const [recovery, setRecovery] = useState(false);
  const name = recovery ? 'recovery_code' : 'code';

  return (
    <AuthPage title={t('mfa.title')}>
      <ApiForm
        key={name}
        fields={[
          {
            name,
            label: t(recovery ? 'mfa.recoveryCode' : 'mfa.code'),
            autoComplete: recovery ? 'off' : 'one-time-code',
          },
        ]}
        schema={z.object({ [name]: required })}
        submitLabel={t('mfa.verify')}
        onSubmit={async (values) => {
          await unwrap(api.POST('/auth/mfa/challenge', { body: values }));
          await onDone();
        }}
      />
      <Button variant="secondary" onClick={() => setRecovery((value) => !value)}>
        {t(recovery ? 'mfa.useApp' : 'mfa.useRecovery')}
      </Button>
    </AuthPage>
  );
}
