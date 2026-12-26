import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import { Button } from '../../components/ui/Button';
import { DataTable } from '../../components/ui/DataTable';
import { Modal } from '../../components/ui/Modal';
import { Pager } from '../../components/ui/Pager';
import { EmptyState, ErrorState, LoadingState } from '../../components/ui/states';
import { TextField } from '../../components/ui/TextField';
import { useToast } from '../../components/ui/Toast';
import { api, ApiError, inCompany, unwrap, type Schemas } from '../../lib/api';
import { formatInstant } from '../../lib/dates';
import { t } from '../../lib/i18n';
import { email as emailSchema } from '../auth/schemas';
import { can, useCompany } from '../company/session';
import { Checklist } from '../property/Checklist';
import { Roles } from './Roles';
import { StaffProfile } from './StaffProfile';
import { Teams } from './Teams';

const message = (error: unknown) =>
  error instanceof ApiError
    ? (Object.values(error.fields)[0]?.[0] ?? error.message)
    : t('error.unexpected');

function RoleChoices({
  roles,
  selected,
  onChange,
}: {
  roles: Schemas['Role'][];
  selected: string[];
  onChange: (next: string[]) => void;
}) {
  return (
    <fieldset className="space-y-1">
      <legend className="font-medium">{t('team.roles')}</legend>
      {roles.map((role) => (
        <label key={role.key} className="flex items-center gap-2 py-1">
          <input
            type="checkbox"
            checked={selected.includes(role.key)}
            onChange={(event) =>
              onChange(
                event.target.checked
                  ? [...selected, role.key]
                  : selected.filter((key) => key !== role.key),
              )
            }
          />
          {role.name}
        </label>
      ))}
    </fieldset>
  );
}

export function TeamPage() {
  const { company } = useCompany();
  const header = inCompany(company.id);
  const manage = can(company, 'team.manage');
  const queryClient = useQueryClient();
  const toast = useToast();
  const [page, setPage] = useState(1);
  const [editing, setEditing] = useState<Schemas['Member']>();
  const [selected, setSelected] = useState<string[]>([]);
  const [assigning, setAssigning] = useState<Schemas['Member']>();
  const [profiling, setProfiling] = useState<Schemas['Member']>();

  const members = useQuery({
    queryKey: [company.id, 'staff', page],
    queryFn: () => unwrap(api.GET('/staff', { params: { header, query: { page } } })),
  });
  const roles = useQuery({
    queryKey: [company.id, 'roles'],
    queryFn: async () => (await unwrap(api.GET('/roles', { params: { header } }))).data,
  });
  const directory = useQuery({
    queryKey: [company.id, 'directory'],
    queryFn: async () => (await unwrap(api.GET('/staff/directory', { params: { header } }))).data,
  });
  const roleName = (key: string) => roles.data?.find((role) => role.key === key)?.name ?? key;

  /** Runs a change, then reloads; a refusal from the API is shown to the person. */
  const change = async (action: () => Promise<unknown>) => {
    try {
      await action();
      await queryClient.invalidateQueries({ queryKey: [company.id] });
    } catch (error) {
      toast(message(error));
    }
  };

  return (
    <section className="max-w-4xl space-y-8">
      <h1 className="text-2xl font-semibold">{t('nav.team')}</h1>
      <div>
        <h2 className="mb-2 text-lg font-semibold">{t('team.members')}</h2>
        {members.isPending && <LoadingState />}
        {members.isError && (
          <ErrorState message={t('error.unexpected')} onRetry={() => void members.refetch()} />
        )}
        {members.data && (
          <DataTable
            caption={t('team.members')}
            rows={members.data.data}
            rowKey={(member) => member.id}
            columns={[
              {
                key: 'name',
                header: t('field.name'),
                cell: (m) => (
                  <>
                    {m.name}
                    <span className="block text-sm text-muted">{m.email}</span>
                    <span className="block text-sm text-muted">
                      {[m.job_title, m.branch_name, m.phone].filter(Boolean).join(' · ')}
                    </span>
                  </>
                ),
              },
              {
                key: 'roles',
                header: t('team.roles'),
                cell: (m) => m.roles.map(roleName).join(', '),
              },
              { key: 'status', header: t('team.status'), cell: (m) => t(`team.${m.status}`) },
              {
                key: 'actions',
                header: t('team.actions'),
                cell: (m) =>
                  manage && (
                    <div className="flex flex-wrap gap-2">
                      <Button
                        variant="secondary"
                        onClick={() => {
                          setSelected(m.roles);
                          setEditing(m);
                        }}
                      >
                        {t('team.editRoles')}
                      </Button>
                      <Button variant="secondary" onClick={() => setProfiling(m)}>
                        {t('team.profile')}
                      </Button>
                      {can(company, 'properties.all') && (
                        <Button variant="secondary" onClick={() => setAssigning(m)}>
                          {t('team.assign')}
                        </Button>
                      )}
                      <Button
                        variant="secondary"
                        onClick={() =>
                          void change(() =>
                            unwrap(
                              api.PUT('/staff/{id}/status', {
                                params: { header, path: { id: m.id } },
                                body: {
                                  status: m.status === 'active' ? 'suspended' : 'active',
                                },
                              }),
                            ),
                          )
                        }
                      >
                        {t(m.status === 'active' ? 'team.suspend' : 'team.reactivate')}
                      </Button>
                      <Button
                        variant="secondary"
                        onClick={() =>
                          void change(async () => {
                            await unwrap(
                              api.POST('/staff/{id}/sign-out', {
                                params: { header, path: { id: m.id } },
                              }),
                            );
                            toast(t('team.signedOut'));
                          })
                        }
                      >
                        {t('team.signOut')}
                      </Button>
                    </div>
                  ),
              },
            ]}
          />
        )}
        <Pager page={page} lastPage={members.data?.last_page ?? 1} onPage={setPage} />
      </div>
      {directory.data && <Teams members={directory.data.members} change={change} />}
      {roles.data && <Roles roles={roles.data} change={change} />}
      {manage && roles.data && <Invitations roles={roles.data} change={change} />}
      <Modal
        open={profiling !== undefined}
        title={t('team.profile')}
        onClose={() => setProfiling(undefined)}
      >
        {profiling && (
          <StaffProfile
            key={profiling.id}
            member={profiling}
            branches={directory.data?.branches ?? []}
            onSave={(body) => {
              const id = profiling.id;
              setProfiling(undefined);
              void change(() =>
                unwrap(api.PATCH('/staff/{id}', { params: { header, path: { id } }, body })),
              );
            }}
          />
        )}
      </Modal>
      <Modal
        open={assigning !== undefined}
        title={t('team.assign')}
        onClose={() => setAssigning(undefined)}
      >
        {assigning && directory.data && (
          <Checklist
            key={assigning.id}
            groups={[
              {
                key: 'property_ids',
                label: t('nav.properties'),
                options: directory.data.properties,
                selected: assigning.property_ids,
              },
              {
                key: 'portfolio_ids',
                label: t('nav.portfolios'),
                options: directory.data.portfolios,
                selected: assigning.portfolio_ids,
              },
            ]}
            onSave={(selected) => {
              const id = assigning.id;
              setAssigning(undefined);
              void change(() =>
                unwrap(
                  api.PUT('/staff/{id}/scopes', {
                    params: { header, path: { id } },
                    body: {
                      property_ids: selected.property_ids ?? [],
                      portfolio_ids: selected.portfolio_ids ?? [],
                    },
                  }),
                ),
              );
            }}
          />
        )}
      </Modal>
      <Modal
        open={editing !== undefined}
        title={t('team.editRoles')}
        onClose={() => setEditing(undefined)}
      >
        <RoleChoices roles={roles.data ?? []} selected={selected} onChange={setSelected} />
        <Button
          className="mt-3"
          disabled={selected.length === 0}
          onClick={() => {
            const id = editing!.id;
            setEditing(undefined);
            void change(() =>
              unwrap(
                api.PUT('/staff/{id}/roles', {
                  params: { header, path: { id } },
                  body: { roles: selected },
                }),
              ),
            );
          }}
        >
          {t('team.save')}
        </Button>
      </Modal>
    </section>
  );
}

function Invitations({
  roles,
  change,
}: {
  roles: Schemas['Role'][];
  change: (action: () => Promise<unknown>) => Promise<void>;
}) {
  const { company } = useCompany();
  const header = inCompany(company.id);
  const queryClient = useQueryClient();
  const toast = useToast();
  const [page, setPage] = useState(1);
  const [address, setAddress] = useState('');
  const [selected, setSelected] = useState<string[]>([]);
  const [failure, setFailure] = useState<string>();
  const list = useQuery({
    queryKey: [company.id, 'invitations', page],
    queryFn: () => unwrap(api.GET('/invitations', { params: { header, query: { page } } })),
  });

  const send = async () => {
    const parsed = emailSchema.safeParse(address);
    if (!parsed.success) return setFailure(t('validation.email'));
    if (selected.length === 0) return setFailure(t('team.pickRole'));
    setFailure(undefined);
    try {
      await unwrap(
        api.POST('/invitations', {
          params: { header },
          body: { email: parsed.data, roles: selected },
        }),
      );
      setAddress('');
      setSelected([]);
      toast(t('team.sent'));
      await queryClient.invalidateQueries({ queryKey: [company.id] });
    } catch (error) {
      setFailure(message(error));
    }
  };

  return (
    <>
      <form
        noValidate
        className="max-w-md space-y-3"
        onSubmit={(event) => {
          event.preventDefault();
          void send();
        }}
      >
        <h2 className="text-lg font-semibold">{t('team.invite')}</h2>
        <TextField
          label={t('field.email')}
          type="email"
          value={address}
          onChange={(event) => setAddress(event.target.value)}
        />
        <RoleChoices roles={roles} selected={selected} onChange={setSelected} />
        {failure && (
          <p role="alert" className="text-danger">
            {failure}
          </p>
        )}
        <Button type="submit">{t('team.send')}</Button>
      </form>
      <div>
        <h2 className="mb-2 text-lg font-semibold">{t('team.pending')}</h2>
        {list.isPending && <LoadingState />}
        {list.isError && (
          <ErrorState message={t('error.unexpected')} onRetry={() => void list.refetch()} />
        )}
        {list.data?.total === 0 && <EmptyState message={t('team.noPending')} />}
        {list.data && list.data.total > 0 && (
          <DataTable
            caption={t('team.pending')}
            rows={list.data.data}
            rowKey={(invitation) => invitation.id}
            columns={[
              { key: 'email', header: t('field.email'), cell: (i) => i.email },
              {
                key: 'expires',
                header: t('team.expires'),
                cell: (i) =>
                  new Date(i.expires_at) < new Date()
                    ? t('team.expired')
                    : formatInstant(
                        i.expires_at,
                        navigator.language,
                        Intl.DateTimeFormat().resolvedOptions().timeZone,
                      ),
              },
              {
                key: 'actions',
                header: t('team.actions'),
                cell: (i) => (
                  <Button
                    variant="secondary"
                    onClick={() =>
                      void change(() =>
                        unwrap(
                          api.DELETE('/invitations/{id}', {
                            params: { header, path: { id: i.id } },
                          }),
                        ),
                      )
                    }
                  >
                    {t('team.revoke')}
                  </Button>
                ),
              },
            ]}
          />
        )}
        <Pager page={page} lastPage={list.data?.last_page ?? 1} onPage={setPage} />
      </div>
    </>
  );
}
