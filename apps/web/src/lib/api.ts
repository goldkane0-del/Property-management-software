import type { components, paths } from '@pms/api-types';
import createClient from 'openapi-fetch';

export type { paths };
export type Health = components['schemas']['Health'];

export const api = createClient<paths>({
  baseUrl: `${globalThis.location?.origin ?? ''}/api/v1`,
});

/** A 503 still carries the per-service results, so it is an answer rather than a failure. */
export async function fetchHealth(): Promise<Health> {
  const { data, error, response } = await api.GET('/health');
  const body = data ?? error;
  if ((response.status === 200 || response.status === 503) && body && 'checks' in body) {
    return body;
  }
  throw new Error(`Health request failed with status ${response.status}`);
}

export type Schemas = components['schemas'];

export class ApiError extends Error {
  constructor(
    readonly status: number,
    message: string,
    readonly fields: Record<string, string[]> = {},
  ) {
    super(message);
  }
}

// Laravel Sanctum: changes must echo the CSRF cookie back in a header.
api.use({
  async onRequest({ request }) {
    request.headers.set('Accept', 'application/json');
    if (request.method !== 'GET') {
      await fetch('/sanctum/csrf-cookie');
      const token = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]+)/)?.[1];
      if (token) request.headers.set('X-XSRF-TOKEN', decodeURIComponent(token));
    }
    return request;
  },
});

export async function unwrap<T>(
  call: Promise<{ data?: T; error?: unknown; response: Response }>,
): Promise<NonNullable<T>> {
  const { data, error, response } = await call;
  if (!response.ok) {
    const problem = (error ?? {}) as { title?: string; errors?: Record<string, string[]> };
    throw new ApiError(response.status, problem.title ?? response.statusText, problem.errors);
  }
  return data as NonNullable<T>;
}

export const inCompany = (id: string) => ({ 'X-Organisation-Id': id });
