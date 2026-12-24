import en from '../locales/en.json';

export type MessageKey = keyof typeof en;

/** English only for now. Every visible string goes through here so languages can be added. */
export const t = (key: MessageKey): string => en[key];
