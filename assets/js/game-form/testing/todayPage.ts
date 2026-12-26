/**
 * The old Latte new game page for the parity tests: its DOM (written from its templates, removed with the Vue page) for
 * a catalog, run by the old page's own classes (`game/game.ts`, `pages/newGame/validate.ts`, still `/public`'s).
 *
 * They are loaded with `import.meta.glob`, so the strict type check of the Vue code does not follow them.
 */
import type { TeamKey } from '@/design-system';
import type { FormCatalog, GameMode, MusicModeOption } from '../types';

export interface TodayPlayer {
    name: string;
    skill: number;
    realSkill: number;
    team: string | null;
    birthday: boolean;
    vip: boolean;
    userCode: string;
    $name: HTMLInputElement;
    update(): void;
    setTeam(team: string): void;
    setUserCode(code: string): void;
    setBirthday(birthday: boolean): void;
}

export interface TodayGame {
    players: Map<string, TodayPlayer>;
    export(): unknown;
    import(data: unknown): void;
    clearAll(): void;
    shuffleTeams(): void;
    shuffleFairTeams(): void;
    reassignPlayerSkills(): void;
    getModeType(): string;
}

// `loaders.ts`, which the player rows use, opens a Bootstrap modal of the layout as soon as it is imported.
document.body.innerHTML = '<div id="loader-modal" class="modal"><div class="modal-dialog"></div></div><div id="smallLoader"></div>';
const load = async <T>(modules: Record<string, () => Promise<unknown>>) => (await Object.values(modules)[0]!()) as T;
// Every `Game` mounts its drag plugin, which SortableJS allows once; the tests drag nothing.
// @ts-expect-error the modular build ships no types
(await import('sortablejs/modular/sortable.core.esm.js')).default.mount = () => {};
// Today's validation bubbles are Bootstrap tooltips; their fade ends with an event happy-dom cannot dispatch.
(await import('bootstrap')).Tooltip.Default.animation = false;
const Game = (await load<{ default: new () => TodayGame }>(import.meta.glob('../../game/game.ts'))).default;
interface SwapPlugin {
    drop(event: { dragEl: HTMLElement; putSortable: null }): void;
}
const swapPlugin = (await load<{ default: () => { prototype: SwapPlugin } }>(import.meta.glob('../../game/customSwapPlugin.ts'))).default();
const validate = (await load<{ validateForm(data: FormData, game: TodayGame): boolean }>(import.meta.glob('../../pages/newGame/validate.ts')))
    .validateForm;

const attribute = (value: unknown) => String(value).replaceAll('&', '&amp;').replaceAll('"', '&quot;').replaceAll('<', '&lt;');

function row(catalog: FormCatalog, vest: number): string {
    const radios = (name: string, values: number[], className: string, extra: (value: number) => string = () => '') =>
        values
            .map(
                (value, i) =>
                    `<input type="radio" name="player[${vest}][${name}]" value="${value}" class="${className}"` +
                    ` id="${className}-${vest}-${value}"${i === 0 ? ' checked' : ''}${extra(value)}>`,
            )
            .join('');
    return `<div class="vest-row input-group" data-vest="${vest}" data-vest-id="${vest}">
        <div class="vest-num" data-status="ok" data-info="" data-hide-status="1"></div>
        <input type="text" class="player-name" name="player[${vest}][name]" maxlength="12">
        <button type="button" class="search-user"></button>
        <input type="hidden" name="player[${vest}][code]" value="" class="user-code">
        <div class="team-select">${catalog.teams
            .map(
                (team) =>
                    `<input class="team-color-input" type="radio" name="player[${vest}][team]" value="${team.key}"` +
                    ` id="team-color-${vest}-${team.key}" data-color="${team.color}" data-text="${team.textColor}">`,
            )
            .join('')}</div>
        ${radios('birthday', [0, 1], 'player-birthday-input')}
        ${radios('vip', [0, 1], 'player-vip-input')}
        ${radios('skill', [1, 2, 3, 4, 5, 6], 'player-skill-input')}
        <label class="maxSkillSwitch"></label>
        <button type="button" class="clear"></button>
    </div>`;
}

function modeOption(mode: GameMode): string {
    const variations = Object.fromEntries(
        mode.variations.map((variation) => [
            variation.id,
            variation.values.map((value, order) => ({
                variation: { id: variation.id, name: variation.name },
                value: value.label,
                suffix: value.suffix,
                order,
            })),
        ]),
    );
    return (
        `<option value="${mode.id}" data-type="${mode.type}" data-name="${attribute(mode.name)}"` +
        ` data-teams="${attribute(JSON.stringify(mode.teams.map(String)))}"` +
        ` data-variations="${attribute(mode.variations.length > 0 ? JSON.stringify(variations) : '[]')}">${mode.label}</option>`
    );
}

/** The `<optgroup>`s of the template: each run of modes of one group. */
function musicOptions(music: readonly MusicModeOption[]): string {
    let html = '';
    let open = '';
    for (const mode of music) {
        const group = mode.group ?? '';
        if (group !== open) {
            if (open !== '') html += '</optgroup>';
            if (group !== '') html += `<optgroup label="${group}">`;
            open = group;
        }
        html += `<option value="${mode.id}">${mode.name}</option>`;
    }
    return open !== '' ? `${html}</optgroup>` : html;
}

function page(catalog: FormCatalog): string {
    const options = (list: readonly { id: number; name: string }[]) =>
        list.map((item) => `<option value="${item.id}">${item.name}</option>`).join('');
    return `<form id="new-game-content">
        <input type="checkbox" id="hide-results" name="hideResults" value="1">
        ${
            catalog.groups
                ? `<input type="hidden" name="groupName" id="new-group-name" value="">
        <select name="groupSelect" id="group-select"><option value="">Bez skupiny</option><option value="new">Nová skupina</option>${options(catalog.groups)}</select>`
                : ''
        }
        ${catalog.tables ? `<select name="tableSelect" id="table-select"><option value="">Bez stolu</option>${options(catalog.tables)}</select>` : ''}
        <input type="radio" name="maxSkill" value="3" checked class="player-skill-input maxSkill">
        <input type="radio" name="maxSkill" value="6" class="player-skill-input maxSkill">
        <button type="button" id="clear-all"></button>
        <div id="vestsWrapper">${catalog.vests.map((vest) => row(catalog, vest.num)).join('')}</div>
        <select name="game-mode" id="game-mode-select">${catalog.modes.map(modeOption).join('')}</select>
        <button type="button" id="hide-variations"><i class="fa-eye-slash"></i><i class="fa-eye d-none"></i></button>
        <div><div id="game-mode-variations-wrapper"></div></div>
        <input type="checkbox" id="playlists" name="use-playlist" value="1"><label for="playlists"></label>
        <select name="playlist" id="playlist-select" class="d-none">${catalog.playlists
            .map((list) => `<option value="${list.id}" data-music="${JSON.stringify(list.musicIds)}">${list.name}</option>`)
            .join('')}</select>
        <select name="music" id="music-select">${musicOptions(catalog.music)}</select>
        <input type="checkbox" id="music-mode-grouped" value="1"><label for="music-mode-grouped"></label>
        <div id="team-random-select"></div>
        <div id="teams-random">${catalog.teams
            .map(
                (team) =>
                    `<input type="checkbox" class="team-color-input" value="${team.key}" id="random-${team.key}"><label for="random-${team.key}"></label>`,
            )
            .join('')}</div>
        <button type="button" id="random-teams"></button><button type="button" id="random-fair-teams"></button>
        ${catalog.teams
            .map(
                (team) => `<div class="team-row" data-key="${team.key}"><div class="player-count">0</div>
            <input type="text" name="team[${team.key}][name]" minlength="1" maxlength="99" class="team-name" value="${attribute(team.defaultName)}" data-default="${attribute(team.defaultName)}"></div>`,
            )
            .join('')}
    </form>`;
}

/** PHP's reading of the form's field names: `a[b][c]` into nested arrays. */
export function phpArrays(data: FormData): Record<string, unknown> {
    const result: Record<string, unknown> = {};
    for (const [field, value] of data) {
        const path = field.replaceAll(']', '').split('[');
        let target = result;
        for (const key of path.slice(0, -1)) target = (target[key] ??= {}) as Record<string, unknown>;
        target[path.at(-1)!] = value;
    }
    return result;
}

/** Opens today's page for the catalog, with what the browser remembers already in `localStorage`. */
export function openToday(catalog: FormCatalog) {
    // The page's translated strings: any non-empty text will do.
    Object.assign(globalThis, { messages: new Proxy({}, { get: (_, key) => String(key) }) });
    document.body.innerHTML = page(catalog);
    const game = new Game();
    const element = <T extends Element>(selector: string) => document.querySelector(selector) as unknown as T;
    const change = (target: EventTarget) => target.dispatchEvent(new Event('change', { bubbles: true }));
    const select = (selector: string, value: string) => {
        const field = element<HTMLSelectElement>(selector);
        field.value = value;
        change(field);
    };
    const player = (vest: number) => game.players.get(String(vest))!;
    const radio = (vest: number, kind: string, value: number) => element<HTMLInputElement>(`#player-${kind}-input-${vest}-${value}`);
    const check = (input: HTMLInputElement) => {
        input.checked = true;
        change(input);
    };
    return {
        game,
        player,
        element,
        type(vest: number, name: string) {
            const input = player(vest).$name;
            input.value = name;
            input.dispatchEvent(new Event('input', { bubbles: true }));
        },
        key(vest: number, code: string, ctrlKey = false) {
            player(vest).$name.dispatchEvent(new KeyboardEvent('keyup', { code, ctrlKey, bubbles: true }));
        },
        team: (vest: number, team: TeamKey) => check(element<HTMLInputElement>(`#team-color-${vest}-${team}`)),
        skill: (vest: number, skill: number) => check(radio(vest, 'skill', skill)),
        vip: (vest: number) => check(radio(vest, 'vip', 1)),
        birthday: (vest: number) => check(radio(vest, 'birthday', 1)),
        clearAll: () => element<HTMLButtonElement>('#clear-all').click(),
        clearRow: (vest: number) => element<HTMLButtonElement>(`.vest-row[data-vest="${vest}"] .clear`).click(),
        /** The colour of the vest's number cell, '' without one. */
        colour: (vest: number) => element<HTMLElement>(`.vest-row[data-vest="${vest}"] .vest-num`).style.backgroundColor,
        /** A row dragged onto another and dropped; the plugin swaps them 50 ms later. */
        swap(from: number, to: number) {
            const rowOf = (vest: number) => element<HTMLElement>(`.vest-row[data-vest="${vest}"]`);
            const sortable = { options: { game, swap: true, swapClass: 'highlight' }, lastSwapEl: rowOf(to), toggleClass: () => {} };
            swapPlugin.prototype.drop.call(sortable as unknown as SwapPlugin, { dragEl: rowOf(from), putSortable: null });
        },
        /** What picking a suggestion does (`userSearch.ts`). */
        pick(vest: number, record: { nickname: string; code: string; rank: number }) {
            const row = player(vest);
            row.name = record.nickname;
            row.$name.value = record.nickname;
            row.realSkill = record.rank;
            row.setUserCode(record.code);
            row.update();
            game.reassignPlayerSkills();
        },
        teamName(team: TeamKey, name: string) {
            const input = element<HTMLInputElement>(`[name="team[${team}][name]"]`);
            input.value = name;
            input.dispatchEvent(new Event('input', { bubbles: true }));
        },
        mode: (id: number) => select('#game-mode-select', String(id)),
        variation(variationId: number, suffix: string) {
            const field = document.querySelector<HTMLSelectElement>(`select[name="variation[${variationId}]"]`);
            if (field) return select(`select[name="variation[${variationId}]"]`, suffix);
            check(element<HTMLInputElement>(`input[name="variation[${variationId}]"][value="${suffix}"]`));
        },
        music: (value: string) => select('#music-select', value),
        toggle(selector: '#music-mode-grouped' | '#playlists' | '#hide-results') {
            const input = element<HTMLInputElement>(selector);
            input.checked = !input.checked;
            change(input);
        },
        group: (value: string) => select('#group-select', value),
        table: (value: string) => select('#table-select', value),
        maxSkill(value: 3 | 6) {
            check(element<HTMLInputElement>(`.maxSkill[value="${value}"]`));
        },
        randomColours(teams: TeamKey[]) {
            for (const input of document.querySelectorAll<HTMLInputElement>('#teams-random input')) {
                input.checked = teams.includes(Number(input.value) as TeamKey);
            }
        },
        /** What the server receives from Load, as PHP reads it. */
        loadBody(action: 'load' | 'start' = 'load') {
            const data = new FormData(element<HTMLFormElement>('#new-game-content'));
            data.set('action', action);
            // A browser leaves out a select with no chosen option; happy-dom sends an empty value.
            for (const field of document.querySelectorAll('select')) {
                if (field.selectedIndex === -1) data.delete(field.name);
            }
            return phpArrays(data);
        },
        validate(action: 'load' | 'start' = 'load') {
            const data = new FormData();
            data.set('action', action);
            return validate(data, game);
        },
        /** The export as it is sent: through JSON. */
        export: () => JSON.parse(JSON.stringify(game.export())),
    };
}

export type TodayPage = ReturnType<typeof openToday>;
