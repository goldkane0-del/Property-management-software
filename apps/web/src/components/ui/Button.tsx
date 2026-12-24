import type { ComponentProps } from 'react';

const variants = {
  primary: 'bg-brand text-white hover:bg-brand-strong',
  secondary: 'border border-line bg-surface text-ink hover:bg-canvas',
};

type Props = ComponentProps<'button'> & { variant?: keyof typeof variants };

export function Button({ variant = 'primary', className = '', type = 'button', ...props }: Props) {
  return (
    <button
      type={type}
      className={`rounded px-4 py-2 font-medium disabled:opacity-50 ${variants[variant]} ${className}`}
      {...props}
    />
  );
}
