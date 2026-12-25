export const sizes = ['memory', 'cpu', 'disk', 'backups'] as const;
export type Size = (typeof sizes)[number];

const number = (value: number, locale: string) => new Intl.NumberFormat(locale, { maximumFractionDigits: Math.abs(value) < 10 ? 2 : 1 }).format(value);

/** 1536 becomes "1.5 GB". */
export function megabytes(value: number, locale: string): string {
    const size = Math.abs(value);
    return size < 1024 ? `${number(value, locale)} MB` : size < 1024 * 1024 ? `${number(value / 1024, locale)} GB` : `${number(value / 1024 / 1024, locale)} TB`;
}

export const amount = (what: Size, value: number, locale: string): string =>
    what === 'cpu' ? new Intl.NumberFormat(locale, { style: 'percent' }).format(value / 100) : what === 'backups' ? number(value, locale) : megabytes(value, locale);

export const count = (value: number, locale: string): string => new Intl.NumberFormat(locale).format(value);
