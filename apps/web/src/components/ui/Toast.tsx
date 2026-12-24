import { createContext, useCallback, useContext, useRef, useState, type ReactNode } from 'react';
import { t } from '../../lib/i18n';

type Toast = { id: number; message: string };

const ToastContext = createContext<(message: string) => void>(() => {});

export const useToast = () => useContext(ToastContext);

export function ToastProvider({ children }: { children: ReactNode }) {
  const [toasts, setToasts] = useState<Toast[]>([]);
  const nextId = useRef(0);
  const show = useCallback((message: string) => {
    const id = ++nextId.current;
    setToasts((current) => [...current, { id, message }]);
  }, []);

  return (
    <ToastContext.Provider value={show}>
      {children}
      {/* Toasts stay until dismissed, so nobody has to read against a timer. */}
      <div role="status" className="fixed right-4 bottom-4 left-4 space-y-2 sm:left-auto">
        {toasts.map((toast) => (
          <div key={toast.id} className="flex items-center gap-3 rounded bg-ink p-3 text-white">
            <span>{toast.message}</span>
            <button
              type="button"
              className="ml-auto underline"
              onClick={() => setToasts((all) => all.filter((item) => item.id !== toast.id))}
            >
              {t('common.dismiss')}
            </button>
          </div>
        ))}
      </div>
    </ToastContext.Provider>
  );
}
