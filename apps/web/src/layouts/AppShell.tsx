import { useState } from 'react';
import { NavLink, Outlet } from 'react-router';
import { t } from '../lib/i18n';

const links = [
  { to: '/', label: t('nav.status') },
  ...(import.meta.env.DEV ? [{ to: '/gallery', label: 'Components' }] : []),
];

export function AppShell() {
  const [open, setOpen] = useState(false);

  return (
    <div className="min-h-screen md:flex">
      <header className="border-b border-line bg-surface md:w-60 md:shrink-0 md:border-r md:border-b-0">
        <div className="flex items-center justify-between p-4">
          <span className="font-semibold">{t('app.name')}</span>
          <button
            type="button"
            className="rounded border border-line px-3 py-2 md:hidden"
            aria-expanded={open}
            aria-controls="main-nav"
            onClick={() => setOpen((value) => !value)}
          >
            {t('nav.menu')}
          </button>
        </div>
        <nav id="main-nav" aria-label={t('nav.label')} className={open ? '' : 'hidden md:block'}>
          <ul className="space-y-1 px-2 pb-4">
            {links.map((link) => (
              <li key={link.to}>
                <NavLink
                  to={link.to}
                  end
                  onClick={() => setOpen(false)}
                  className={({ isActive }) =>
                    `block rounded px-3 py-2 ${isActive ? 'bg-brand text-white' : 'text-ink hover:bg-canvas'}`
                  }
                >
                  {link.label}
                </NavLink>
              </li>
            ))}
          </ul>
        </nav>
      </header>
      <main className="min-w-0 flex-1 p-4 md:p-8">
        <Outlet />
      </main>
    </div>
  );
}
