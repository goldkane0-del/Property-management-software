import { useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import { Navigate, useNavigate } from 'react-router';
import { Button } from '../../components/ui/Button';
import { TextField } from '../../components/ui/TextField';
import { api, ApiError, inCompany, unwrap } from '../../lib/api';
import { t } from '../../lib/i18n';
import { can, useCompany } from './session';

/** Two short steps for a new company. Either may be left empty and done later. */
export function OnboardingPage() {
  const { company } = useCompany();
  const navigate = useNavigate();
  const queryClient = useQueryClient();
  const [step, setStep] = useState<1 | 2>(1);
  const [entity, setEntity] = useState({ name: '', country: '', base_currency: '' });
  const [branch, setBranch] = useState('');
  const [failure, setFailure] = useState<string>();
  const [busy, setBusy] = useState(false);

  if (company.onboarded || !can(company, 'organisation.update')) {
    return <Navigate to="/" replace />;
  }

  const started = Object.values(entity).some((value) => value.trim() !== '');

  const next = () => {
    const complete =
      entity.name.trim() !== '' &&
      /^[A-Za-z]{2}$/.test(entity.country.trim()) &&
      /^[A-Za-z]{3}$/.test(entity.base_currency.trim());
    if (started && !complete) return setFailure(t('onboarding.incomplete'));
    setFailure(undefined);
    setStep(2);
  };

  const finish = async () => {
    setBusy(true);
    setFailure(undefined);
    try {
      await unwrap(
        api.POST('/organisation/onboarding', {
          params: { header: inCompany(company.id) },
          body: {
            legal_entity: started
              ? {
                  name: entity.name.trim(),
                  country: entity.country.trim().toUpperCase(),
                  base_currency: entity.base_currency.trim().toUpperCase(),
                }
              : null,
            branch_name: branch.trim() || null,
          },
        }),
      );
      await queryClient.invalidateQueries();
      await navigate('/');
    } catch (error) {
      setBusy(false);
      setFailure(
        error instanceof ApiError
          ? (Object.values(error.fields)[0]?.[0] ?? error.message)
          : t('error.unexpected'),
      );
    }
  };

  return (
    <section className="max-w-md space-y-4">
      <h1 className="text-2xl font-semibold">{t('onboarding.title')}</h1>
      <p className="text-muted">
        {t(step === 1 ? 'onboarding.step1' : 'onboarding.step2')}
      </p>
      <form
        noValidate
        className="space-y-3"
        onSubmit={(event) => {
          event.preventDefault();
          if (step === 1) next();
          else void finish();
        }}
      >
        {step === 1 ? (
          <>
            <TextField
              key="entity"
              label={t('field.entityName')}
              maxLength={255}
              value={entity.name}
              onChange={(event) => setEntity({ ...entity, name: event.target.value })}
            />
            <TextField
              label={t('field.country')}
              maxLength={2}
              value={entity.country}
              onChange={(event) => setEntity({ ...entity, country: event.target.value })}
            />
            <TextField
              label={t('field.currency')}
              maxLength={3}
              value={entity.base_currency}
              onChange={(event) => setEntity({ ...entity, base_currency: event.target.value })}
            />
          </>
        ) : (
          <TextField
            key="branch"
            label={t('field.branchName')}
            maxLength={255}
            value={branch}
            onChange={(event) => setBranch(event.target.value)}
          />
        )}
        {failure && (
          <p role="alert" className="text-danger">
            {failure}
          </p>
        )}
        <div className="flex gap-2">
          {step === 2 && (
            <Button variant="secondary" onClick={() => setStep(1)}>
              {t('onboarding.back')}
            </Button>
          )}
          <Button type="submit" disabled={busy}>
            {t(step === 1 ? 'onboarding.next' : 'onboarding.finish')}
          </Button>
        </div>
      </form>
    </section>
  );
}
