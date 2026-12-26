import type { ReactNode } from 'react';

export function AuthPage({ title, children }: { title: string; children: ReactNode }) {
  return (
    <main className="mx-auto max-w-md p-4 md:py-12">
      <h1 className="mb-4 text-2xl font-semibold">{title}</h1>
      <div className="space-y-4 rounded border border-line bg-surface p-4">{children}</div>
    </main>
  );
}
