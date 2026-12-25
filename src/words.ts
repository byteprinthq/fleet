import { http, useExtensionTranslation } from '@pterodactyl/sdk';
import { useQuery } from '@tanstack/react-query';
import { fill, short, type Texts } from './texts';

const NAME = 'ext-fleet::ui';

type Nested = { [key: string]: string | Nested };

/** "state" with "running" in it becomes "state.running". */
const flat = (words: Nested, before = ''): Texts =>
    Object.assign({}, ...Object.entries(words).map(([key, one]) => (typeof one === 'string' ? { [before + key]: one } : flat(one, `${before}${key}.`)))) as Texts;

const load = async (language: string): Promise<Texts> => {
    try {
        const { data } = await http.get<Record<string, Record<string, Nested>>>('/locales/locale.json', { params: { locale: language, namespace: NAME } });
        return flat(data[language]?.[NAME] ?? {});
    } catch {
        return {};
    }
};

type Values = Record<string, string | number>;

/** Names and sizes in Latin letters stay in one piece inside a sentence that runs from right to left, and the sentence keeps its direction anywhere. */
const aside = (say: (key: string, values?: Values) => string, key: string, values?: Values): string => {
    if (!values || !Object.values(values).some((one) => typeof one === 'string')) return say(key, values);
    return `\u2067${say(key, Object.fromEntries(Object.entries(values).map(([name, one]) => [name, typeof one === 'string' && one ? `\u2068${one}\u2069` : one])))}\u2069`;
};

/**
 * The words of resources/lang/<language>/ui.php. Text for people never stands in the code.
 *
 * With any language but English the panel asks for two languages in one request ("de+en"), and its own route refuses that.
 * Nothing is loaded then and people would read the names of the words. In that case they are asked for one language at a time.
 */
export function useWords() {
    const { t, locale, ready } = useExtensionTranslation('ui');
    const missing = t('title') === 'title';
    const language = short(locale);
    const { data } = useQuery({
        queryKey: ['ext', 'fleet', 'words', language],
        queryFn: async () => {
            const all = { ...(await load('en')), ...(language === 'en' ? {} : await load(language)) };
            if (!all.title) throw new Error('No words');
            return all;
        },
        // Not before the panel has tried: until then nothing is said rather than the names of the words.
        enabled: ready && missing,
        // Until they are here the page waits. It never shows the names of the words.
        retry: true,
        retryDelay: 2500,
        staleTime: Infinity,
        gcTime: Infinity,
    });
    const say = missing ? (key: string, values?: Values) => fill(data, key, values, locale) : t;
    const rtl = language === 'ar';
    return { silent: missing && !data, locale, dir: rtl ? ('rtl' as const) : ('ltr' as const), t: rtl ? (key: string, values?: Values) => aside(say, key, values) : say };
}
