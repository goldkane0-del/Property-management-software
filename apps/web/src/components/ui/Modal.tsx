import { useEffect, useId, useRef, type ReactNode } from 'react';
import { t } from '../../lib/i18n';
import { Button } from './Button';

type Props = { open: boolean; title: string; onClose: () => void; children: ReactNode };

/** Uses the native dialog element, which provides focus trapping and Escape to close. */
export function Modal({ open, title, onClose, children }: Props) {
  const ref = useRef<HTMLDialogElement>(null);
  const titleId = useId();

  useEffect(() => {
    const dialog = ref.current;
    if (!dialog) return;
    if (open && !dialog.open) dialog.showModal();
    if (!open && dialog.open) dialog.close();
  }, [open]);

  return (
    <dialog
      ref={ref}
      aria-labelledby={titleId}
      onClose={onClose}
      className="m-auto w-[min(32rem,calc(100%-2rem))] rounded-lg bg-surface p-6 text-ink backdrop:bg-black/40"
    >
      <h2 id={titleId} className="text-lg font-semibold">
        {title}
      </h2>
      <div className="mt-3">{children}</div>
      <Button variant="secondary" className="mt-4" onClick={onClose}>
        {t('common.close')}
      </Button>
    </dialog>
  );
}
