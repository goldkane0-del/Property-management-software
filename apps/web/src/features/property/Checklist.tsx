import { useState } from 'react';
import { Button } from '../../components/ui/Button';
import { t } from '../../lib/i18n';

type Option = { id: string; name: string };
type Group = { key: string; label: string; options: Option[]; selected: string[] };

/** Ticks against one or more lists, saved together. */
export function Checklist({
  groups,
  onSave,
}: {
  groups: Group[];
  onSave: (selected: Record<string, string[]>) => void;
}) {
  const [selected, setSelected] = useState<Record<string, string[]>>(() =>
    Object.fromEntries(groups.map((group) => [group.key, group.selected])),
  );

  return (
    <form
      className="space-y-3"
      onSubmit={(event) => {
        event.preventDefault();
        onSave(selected);
      }}
    >
      {groups.map((group) => (
        <fieldset key={group.key}>
          <legend className="font-medium">{group.label}</legend>
          {group.options.length === 0 && (
            <p className="text-muted">{t('property.nothingToPick')}</p>
          )}
          {group.options.map((option) => (
            <label key={option.id} className="flex items-center gap-2 py-1">
              <input
                type="checkbox"
                checked={selected[group.key]!.includes(option.id)}
                onChange={(event) =>
                  setSelected({
                    ...selected,
                    [group.key]: event.target.checked
                      ? [...selected[group.key]!, option.id]
                      : selected[group.key]!.filter((id) => id !== option.id),
                  })
                }
              />
              {option.name}
            </label>
          ))}
        </fieldset>
      ))}
      <Button type="submit">{t('team.save')}</Button>
    </form>
  );
}
