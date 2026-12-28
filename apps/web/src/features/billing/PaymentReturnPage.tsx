import { t } from '../../lib/i18n';

/**
 * Where the provider sends the payer afterwards. It claims nothing about the payment: only the
 * provider's confirmation to the server does that.
 */
export function PaymentReturnPage() {
  return (
    <main className="mx-auto max-w-md space-y-3 p-6">
      <h1 className="text-2xl font-semibold">{t('gateway.returnTitle')}</h1>
      <p>{t('gateway.returnBody')}</p>
    </main>
  );
}
