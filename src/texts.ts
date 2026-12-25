export type Texts = Record<string, string>;

/** The panel's route for words knows two letters: "zh-Hans" is asked for as "zh". */
export const short = (locale: string): string => locale.toLowerCase().slice(0, 2);

/** The form of a word for a number: "about_few" when the language has one for it, else the word itself. */
const form = (texts: Texts, key: string, count: string | number | undefined, locale: string): string => {
    const other = typeof count === 'number' ? `${key}_${new Intl.PluralRules(locale).select(count)}` : key;
    return other in texts ? other : key;
};

/** One text with its values put in; empty as long as nothing is loaded. */
export const fill = (texts: Texts | undefined, key: string, values: Record<string, string | number> = {}, locale = 'en'): string =>
    texts ? (texts[form(texts, key, values.count, locale)] ?? key).replace(/\{\{([\w.-]+)\}\}/g, (all, name: string) => (name in values ? String(values[name]) : all)) : '';
