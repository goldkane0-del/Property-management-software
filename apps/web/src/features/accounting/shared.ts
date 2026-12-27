import { useQueryClient } from '@tanstack/react-query';
import type { Schemas } from '../../lib/api';
import { useCompany } from '../company/session';

export type Books = Schemas['BooksDetail'];
export type ViewProps = { books: Books; manage: boolean };

/** After a change, everything read from the books is read again. */
export function useRefresh() {
  const { company } = useCompany();
  const client = useQueryClient();
  return () => client.invalidateQueries({ queryKey: [company.id] });
}

export function today(): string {
  return new Date().toISOString().slice(0, 10);
}

export const select = 'mt-1 block w-full rounded border border-line bg-surface p-2 font-normal';
