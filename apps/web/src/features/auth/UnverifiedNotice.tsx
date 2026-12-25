import { Button } from '../../components/ui/Button';
import { useToast } from '../../components/ui/Toast';
import { api, unwrap } from '../../lib/api';
import { t } from '../../lib/i18n';

export function UnverifiedNotice() {
  const toast = useToast();

  return (
    <div className="mb-4 max-w-2xl rounded border border-line bg-surface p-4">
      <p>{t('auth.unverified')}</p>
      <Button
        variant="secondary"
        className="mt-2"
        onClick={() =>
          void unwrap(api.POST('/auth/email/resend'))
            .then(() => toast(t('auth.resent')))
            .catch(() => toast(t('error.unexpected')))
        }
      >
        {t('auth.resend')}
      </Button>
    </div>
  );
}
