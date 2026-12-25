// @vitest-environment happy-dom
/**
 * The page the parity tests run today's code on is written by hand (rendering the Latte template needs the
 * application and its database). Its form fields must be the template's: a field renamed there would else go unnoticed.
 */
import { describe, expect, it, vi } from 'vitest';
import { catalog } from './testing/catalog';
import { openToday } from './testing/todayPage';

const templates = import.meta.glob<string>(
    [
        '../../../templates/pages/new-game/index.latte',
        '../../../templates/components/new-game/vestRow.latte',
        '../../../templates/arena/tables/newGame.latte',
    ],
    { query: '?raw', import: 'default', eager: true },
);

/** A form field as `tag name type value`: numbers of vests and teams, and values the server fills in, left open. */
function field(tag: string, name: string, type: string, value: string | null): string {
    const open = name.replace(/\[(\d+|\{[^\]]*\})\]/g, '[#]');
    // The values of `player[#][team]` are the team keys, a select's are ids.
    const fixed = tag === 'input' && value !== null && !value.includes('{') && !name.endsWith('[team]') ? value : '';
    return [tag, open, type, type === 'text' ? '' : fixed].join(' ');
}

/** `<input …>`, `<select …>`: attributes may hold Latte with `->` in it. */
const TAG = /<(input|select|textarea)\b((?:"[^"]*"|'[^']*'|\{[^}]*\}|[^>"'{])*)>/g;

const attribute = (attributes: string, name: string) => new RegExp(`(?:^|\\s)${name}="([^"]*)"`).exec(attributes)?.[1] ?? null;

function templateFields(): Set<string> {
    const fields = new Set<string>();
    for (const template of Object.values(templates)) {
        for (const [, tag, attributes] of template.matchAll(TAG)) {
            const name = attribute(attributes!, 'name');
            if (name === null) continue;
            fields.add(field(tag!, name, tag === 'input' ? (attribute(attributes!, 'type') ?? 'text') : '', attribute(attributes!, 'value')));
        }
    }
    return fields;
}

describe('the hand-written page of the parity tests', () => {
    it('has the form fields of the Latte template, no other ones', () => {
        vi.spyOn(console, 'log').mockImplementation(() => {});
        openToday(catalog());
        const fields = new Set<string>();
        for (const element of document.querySelectorAll('#new-game-content [name]')) {
            const tag = element.tagName.toLowerCase();
            const type = tag === 'input' ? (element.getAttribute('type') ?? 'text') : '';
            fields.add(field(tag, element.getAttribute('name')!, type, element.getAttribute('value')));
        }
        // The variations are built by the old page's script, not by the template.
        const scripted = (name: string) => / variation\[/.test(name);
        expect([...fields].filter((name) => !scripted(name)).sort()).toEqual([...templateFields()].sort());
    });
});
