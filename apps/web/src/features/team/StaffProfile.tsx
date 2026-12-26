import { useState } from 'react';
import { Button } from '../../components/ui/Button';
import { TextField } from '../../components/ui/TextField';
import type { Schemas } from '../../lib/api';
import { t } from '../../lib/i18n';

type Profile = { job_title: string | null; phone: string | null; branch_id: string | null };

type Props = {
  member: Schemas['Member'];
  branches: { id: string; name: string }[];
  onSave: (profile: Profile) => void;
};

export function StaffProfile({ member, branches, onSave }: Props) {
  const [title, setTitle] = useState(member.job_title ?? '');
  const [phone, setPhone] = useState(member.phone ?? '');
  const [branch, setBranch] = useState(member.branch_id ?? '');

  return (
    <form
      className="space-y-3"
      onSubmit={(event) => {
        event.preventDefault();
        onSave({
          job_title: title.trim() || null,
          phone: phone.trim() || null,
          branch_id: branch || null,
        });
      }}
    >
      <TextField
        label={t('field.jobTitle')}
        maxLength={100}
        value={title}
        onChange={(event) => setTitle(event.target.value)}
      />
      <TextField
        label={t('field.phone')}
        type="tel"
        maxLength={32}
        value={phone}
        onChange={(event) => setPhone(event.target.value)}
      />
      <label className="block font-medium">
        {t('field.branch')}
        <select
          className="mt-1 block w-full rounded border border-line bg-surface p-2 font-normal"
          value={branch}
          onChange={(event) => setBranch(event.target.value)}
        >
          <option value="">{t('team.noBranch')}</option>
          {branches.map((b) => (
            <option key={b.id} value={b.id}>
              {b.name}
            </option>
          ))}
        </select>
      </label>
      <Button type="submit">{t('team.save')}</Button>
    </form>
  );
}
