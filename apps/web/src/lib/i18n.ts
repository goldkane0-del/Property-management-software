import en from '../locales/en.json';

export type MessageKey = keyof typeof en;

/** English only for now. Every visible string goes through here so languages can be added. */
export const t = (key: MessageKey): string => en[key];

/** A readable name for an activity code, or the code itself if it has none yet. */
export const actionLabel = (code: string): string =>
  (en as Record<string, string>)[`action.${code}`] ?? code;

export const permissionLabel = (permission: string): string =>
  (en as Record<string, string>)[`permission.${permission}`] ?? permission;
