import { zodResolver } from '@hookform/resolvers/zod';
import { useState } from 'react';
import { useForm } from 'react-hook-form';
import { z } from 'zod';
import { Button } from '../../components/ui/Button';
import { DataTable } from '../../components/ui/DataTable';
import { Modal } from '../../components/ui/Modal';
import { EmptyState, ErrorState, LoadingState } from '../../components/ui/states';
import { TextField } from '../../components/ui/TextField';
import { useToast } from '../../components/ui/Toast';
import { formatMoney } from '../../lib/money';

// Development only: sample values here demonstrate components and never ship.
const schema = z.object({ name: z.string().trim().min(1, 'Enter a name.') });

export function GalleryPage() {
  const [open, setOpen] = useState(false);
  const toast = useToast();
  const form = useForm({ resolver: zodResolver(schema), defaultValues: { name: '' } });

  return (
    <section className="max-w-2xl space-y-6">
      <h1 className="text-2xl font-semibold">Component gallery</h1>
      <div className="flex flex-wrap gap-2">
        <Button onClick={() => setOpen(true)}>Open dialog</Button>
        <Button variant="secondary" onClick={() => toast('Example notification')}>
          Show notification
        </Button>
        <Button disabled>Disabled</Button>
      </div>
      <form
        noValidate
        className="space-y-3"
        onSubmit={form.handleSubmit(({ name }) => toast(`Valid: ${name}`))}
      >
        <TextField
          label="Name"
          error={form.formState.errors.name?.message}
          {...form.register('name')}
        />
        <Button type="submit">Check form</Button>
      </form>
      <DataTable
        caption="Currency formats"
        rows={['JPY', 'USD', 'KWD']}
        rowKey={(code) => code}
        columns={[
          { key: 'code', header: 'Currency', cell: (code) => code },
          {
            key: 'value',
            header: '123456 minor units',
            cell: (code) => formatMoney({ amount: 123456, currency: code }, 'en'),
          },
        ]}
      />
      <LoadingState />
      <EmptyState message="Nothing here yet." />
      <ErrorState message="Example error." onRetry={() => toast('Retried')} />
      <Modal open={open} title="Example dialog" onClose={() => setOpen(false)}>
        <p>Press Escape or use the button to close.</p>
      </Modal>
    </section>
  );
}
