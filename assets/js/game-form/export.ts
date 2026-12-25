/** The form as LAC reads it: pure builders of the export and of the load request. */
import type { TeamKey } from '@/design-system';
import { isActive } from './players';
import type { FormPlayer, GameExport, GameMode, GroupChoice, LoadBody, MaxSkill, TableOption } from './types';
import type { PlayerLink } from './usePlayerLinks';

export interface FormSnapshot {
    players: Readonly<Record<number, Readonly<FormPlayer>>>;
    /** The vest numbers in the order of the rows. */
    order: readonly number[];
    mode: GameMode;
    teamKeys: readonly TeamKey[];
    teamNames: Readonly<Record<number, string>>;
    /** How many rows chose each team, the rows without a name too. */
    teamCounts: Readonly<Record<number, number>>;
    /** The chosen group; null without one, and without the feature. */
    group: { choice: Exclude<GroupChoice, null>; name: string } | null;
    hideResults: boolean;
    hiddenTeams: boolean;
}

export function buildExport(
    form: FormSnapshot,
    extra: {
        links: Readonly<Record<number, PlayerLink>>;
        variations: Record<string, string> | undefined;
        musicId: number | null;
        playlistId: number | null;
        table: Pick<TableOption, 'id' | 'name'> | null;
    },
): GameExport {
    const { mode, group } = form;
    const data: GameExport = {
        playerCount: 0,
        mode: { id: mode.id, name: mode.label, type: mode.type, variations: extra.variations && { ...extra.variations } },
        music: { id: extra.musicId },
        players: {},
        teams: {},
        hideResults: form.hideResults,
    };
    for (const vest of form.order) {
        const player = form.players[vest]!;
        if (!isActive(player)) continue;
        data.playerCount++;
        data.players[vest] = {
            name: player.name,
            vest,
            vip: player.vip,
            birthday: player.birthday,
            teamNum: player.team,
            color: player.team,
            skill: player.skill,
            code: player.code,
        };
        const link = extra.links[vest];
        if (link) data.players[vest].linkHash = link.hash;
        if (!player.handSkill && player.realSkill !== player.skill) data.players[vest].rating = player.realSkill;
    }
    if (mode.type === 'TEAM') {
        for (const key of form.teamKeys) {
            const playerCount = form.teamCounts[key]!;
            if (playerCount > 0) data.teams[key] = { name: form.teamNames[key]!, color: key, playerCount };
        }
    }
    if (form.hiddenTeams) data.hiddenTeams = true;
    if (extra.playlistId !== null) data.playlist = extra.playlistId;
    if (group && group.choice !== 'new') {
        data.group = { id: group.choice === 'new-custom' ? -1 : group.choice, name: group.name, active: true };
    }
    if (extra.table) data.table = { id: extra.table.id, name: extra.table.name };
    return data;
}

export function buildLoadBody(
    action: LoadBody['action'],
    form: FormSnapshot,
    extra: {
        variations: Record<string, string>;
        hiddenTeams: boolean;
        usePlaylist: boolean;
        playlistId: number | null;
        music: string;
        /** Undefined without the feature. */
        groupSelect: GroupChoice | undefined;
        tableSelect: number | null | undefined;
        maxSkill: MaxSkill;
    },
): LoadBody {
    const { mode } = form;
    const body: LoadBody = { action, player: {}, team: {}, 'game-mode': String(mode.id), maxSkill: String(extra.maxSkill) };
    for (const vest of form.order) {
        const player = form.players[vest]!;
        const row: LoadBody['player'][number] = {
            name: player.name,
            code: player.code,
            birthday: player.birthday ? '1' : '0',
            vip: player.vip ? '1' : '0',
            skill: String(player.skill),
        };
        if (player.team !== null) row.team = String(player.team);
        // The server leaves out a player without a team before it shuffles the hidden teams: any team will do.
        else if (extra.hiddenTeams && mode.type === 'TEAM' && isActive(player)) row.team = String(mode.teams[0]);
        body.player[vest] = row;
    }
    for (const key of form.teamKeys) body.team[key] = { name: form.teamNames[key]! };
    if (mode.variations.length > 0) body.variation = extra.variations;
    if (mode.script === 'barvicky') body.hiddenTeams = extra.hiddenTeams ? '1' : '0';
    if (extra.usePlaylist) body['use-playlist'] = '1';
    if (extra.playlistId !== null) body.playlist = String(extra.playlistId);
    if (extra.music !== '') body.music = extra.music;
    if (form.hideResults) body.hideResults = '1';
    if (extra.groupSelect !== undefined) {
        body.groupSelect = extra.groupSelect === null ? '' : String(extra.groupSelect);
        // Without a group the old page sent the option's text, "No group", as the name.
        body.groupName = form.group && form.group.choice !== 'new' ? form.group.name : '';
    }
    if (extra.tableSelect !== undefined) body.tableSelect = extra.tableSelect === null ? '' : String(extra.tableSelect);
    return body;
}
