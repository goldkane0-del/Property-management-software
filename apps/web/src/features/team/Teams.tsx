import { useQuery } from '@tanstack/react-query';
import { useState } from 'react';
import { Button } from '../../components/ui/Button';
import { DataTable } from '../../components/ui/DataTable';
import { Modal } from '../../components/ui/Modal';
import { EmptyState, ErrorState, LoadingState } from '../../components/ui/states';
import { TextField } from '../../components/ui/TextField';
import { api, inCompany, unwrap } from '../../lib/api';
import { t } from '../../lib/i18n';
import { can, useCompany } from '../company/session';

type Draft = { id?: string; name: string; member_ids: string[] };

type Props = {
  members: { id: string; name: string }[];
  change: (action: () => Promise<unknown>) => Promise<void>;
};

export function Teams({ members, change }: Props) {
  const { company } = useCompany();
  const header = inCompany(company.id);
  const manage = can(company, 'team.manage');
  const [draft, setDraft] = useState<Draft>();
  const teams = useQuery({
    queryKey: [company.id, 'teams'],
    queryFn: async () => (await unwrap(api.GET('/teams', { params: { header } }))).data,
  });
  const memberName = (id: string) => members.find((m) => m.id === id)?.name ?? '';

  const save = ({ id, name, member_ids }: Draft) => {
    setDraft(undefined);
    const body = { name, member_ids };
    void change(() =>
      unwrap(
        id
          ? api.PATCH('/teams/{id}', { params: { header, path: { id } }, body })
          : api.POST('/teams', { params: { header }, body }),
      ),
    );
  };

  return (
    <div>
      <h2 className="mb-2 text-lg font-semibold">{t('teams.title')}</h2>
      {teams.isPending && <LoadingState />}
      {teams.isError && (
        <ErrorState message={t('error.unexpected')} onRetry={() => void teams.refetch()} />
      )}
      {teams.data?.length === 0 && <EmptyState message={t('teams.none')} />}
      {teams.data && teams.data.length > 0 && (
        <DataTable
          caption={t('teams.title')}
          rows={teams.data}
          rowKey={(team) => team.id}
          columns={[
            { key: 'name', header: t('teams.name'), cell: (team) => team.name },
            {
              key: 'members',
              header: t('team.members'),
              cell: (team) => team.member_ids.map(memberName).join(', ') || '–',
            },
            {
              key: 'actions',
              header: t('team.actions'),
              cell: (team) =>
                manage && (
                  <div className="flex flex-wrap gap-2">
                    <Button variant="secondary" onClick={() => setDraft(team)}>
                      {t('company.edit')}
                    </Button>
                    <Button
                      variant="secondary"
                      onClick={() =>
                        void change(() =>
                          unwrap(
                            api.DELETE('/teams/{id}', {
                              params: { header, path: { id: team.id } },
                            }),
                          ),
                        )
                      }
                    >
                      {t('roles.delete')}
                    </Button>
                  </div>
                ),
            },
          ]}
        />
      )}
      {manage && (
        <Button className="mt-3" onClick={() => setDraft({ name: '', member_ids: [] })}>
          {t('teams.add')}
        </Button>
      )}
      <Modal
        open={draft !== undefined}
        title={t(draft?.id ? 'teams.edit' : 'teams.add')}
        onClose={() => setDraft(undefined)}
      >
        {draft && (
          <form
            className="space-y-3"
            onSubmit={(event) => {
              event.preventDefault();
              save(draft);
            }}
          >
            <TextField
              label={t('teams.name')}
              required
              maxLength={100}
              value={draft.name}
              onChange={(event) => setDraft({ ...draft, name: event.target.value })}
            />
            <fieldset>
              <legend className="font-medium">{t('team.members')}</legend>
              {members.map((member) => (
                <label key={member.id} className="flex items-center gap-2 py-1">
                  <input
                    type="checkbox"
                    checked={draft.member_ids.includes(member.id)}
                    onChange={(event) =>
                      setDraft({
                        ...draft,
                        member_ids: event.target.checked
                          ? [...draft.member_ids, member.id]
                          : draft.member_ids.filter((id) => id !== member.id),
                      })
                    }
                  />
                  {member.name}
                </label>
              ))}
            </fieldset>
            <Button type="submit" disabled={draft.name.trim() === ''}>
              {t('team.save')}
            </Button>
          </form>
        )}
      </Modal>
    </div>
  );
}
