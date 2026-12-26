import { zodResolver } from '@hookform/resolvers/zod';
import { useState } from 'react';
import { useForm } from 'react-hook-form';
import type { z } from 'zod';
import { ApiError } from '../../lib/api';
import { t } from '../../lib/i18n';
import { Button } from './Button';
import { TextField } from './TextField';

export type Field = {
  name: string;
  label: string;
  type?: string;
  autoComplete?: string;
  /** Renders a choice list instead of a text input. */
  options?: { value: string; label: string }[];
};

type Values = Record<string, string>;

type Props = {
  fields: Field[];
  schema: z.ZodType<Values, Values>;
  submitLabel: string;
  onSubmit: (values: Values) => Promise<unknown>;
  initial?: Values;
};

/** A validated form that shows the server's field errors next to their fields. */
export function ApiForm({ fields, schema, submitLabel, onSubmit, initial }: Props) {
  const [failure, setFailure] = useState<string>();
  const form = useForm<Values>({
    resolver: zodResolver(schema),
    defaultValues: initial ?? Object.fromEntries(fields.map((field) => [field.name, ''])),
  });

  const submit = form.handleSubmit(async (values) => {
    setFailure(undefined);
    try {
      await onSubmit(values);
      form.reset(initial ? values : undefined);
    } catch (error) {
      if (!(error instanceof ApiError)) return setFailure(t('error.unexpected'));
      let shown = false;
      for (const field of fields) {
        const message = error.fields[field.name]?.[0];
        if (message) {
          form.setError(field.name, { message });
          shown = true;
        }
      }
      if (!shown) setFailure(Object.values(error.fields)[0]?.[0] ?? error.message);
    }
  });

  return (
    <form noValidate onSubmit={submit} className="space-y-3">
      {fields.map(({ name, options, ...field }) =>
        options ? (
          <label key={name} className="block font-medium">
            {field.label}
            <select
              className="mt-1 block w-full rounded border border-line bg-surface p-2 font-normal"
              {...form.register(name)}
            >
              {options.map((option) => (
                <option key={option.value} value={option.value}>
                  {option.label}
                </option>
              ))}
            </select>
            {form.formState.errors[name] && (
              <span className="text-sm text-danger">{form.formState.errors[name].message}</span>
            )}
          </label>
        ) : (
          <TextField
            key={name}
            {...field}
            error={form.formState.errors[name]?.message}
            {...form.register(name)}
          />
        ),
      )}
      {failure && (
        <p role="alert" className="text-danger">
          {failure}
        </p>
      )}
      <Button type="submit" disabled={form.formState.isSubmitting}>
        {submitLabel}
      </Button>
    </form>
  );
}
