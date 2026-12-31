import { useState } from 'react';
import { Button } from '../../components/ui/Button';
import { t } from '../../lib/i18n';
import { can, useCompany } from '../company/session';
import { Requests } from './Requests';
import { Schedules } from './Schedules';
import { Vendors } from './Vendors';
import { WorkOrders } from './WorkOrders';

const TABS = ['work', 'requests', 'vendors', 'schedules'] as const;

export function MaintenancePage() {
  const { company } = useCompany();
  const [tab, setTab] = useState<(typeof TABS)[number]>('work');
  if (!can(company, 'maintenance.view')) return <p>{t('maint.noAccess')}</p>;

  return (
    <section className="max-w-3xl space-y-4">
      <h1 className="text-2xl font-semibold">{t('nav.maintenance')}</h1>
      <div className="flex flex-wrap gap-2">
        {TABS.map((name) => (
          <Button
            key={name}
            variant={tab === name ? 'primary' : 'secondary'}
            aria-pressed={tab === name}
            onClick={() => setTab(name)}
          >
            {t(`maint.tab.${name}`)}
          </Button>
        ))}
      </div>
      {tab === 'work' && <WorkOrders />}
      {tab === 'requests' && <Requests />}
      {tab === 'vendors' && <Vendors />}
      {tab === 'schedules' && <Schedules />}
    </section>
  );
}
