import type { components, paths } from '@pms/api-types';
import createClient from 'openapi-fetch';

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
