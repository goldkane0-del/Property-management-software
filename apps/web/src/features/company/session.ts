import { useQuery } from '@tanstack/react-query';
import { useOutletContext } from 'react-router';
import { api, ApiError, unwrap, type Schemas } from '../../lib/api';

/** The signed-in person, or null when signed out. */
export function useMe() {
  return useQuery({
    queryKey: ['me'],
    retry: false,
    queryFn: async () => {
      try {
        return (await unwrap(api.GET('/me'))).data;
      } catch (error) {
        if (error instanceof ApiError && error.status === 401) return null;
        throw error;
      }
    },
  });
}

export type CompanyContext = { me: Schemas['Me']; company: Schemas['Organisation'] };

export const useCompany = () => useOutletContext<CompanyContext>();

export const can = (company: Schemas['Organisation'], permission: string) =>
  company.permissions.includes(permission);
