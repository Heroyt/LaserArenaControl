/** The new game form: what the page gives it, what it holds and what it sends to LAC. */
import type { SkillLevel, TeamDef, TeamKey, Vest } from '@/design-system';

export interface ModeVariation {
    id: number;
    name: string;
    /** In the order of the choice; the first one is the default. */
    values: { suffix: string; label: string }[];
}

export interface GameMode {
    id: number;
    /** The stored name: a prepared game that names its mode without an id is matched by it. */
    name: string;
    /** The translated name, as the page shows it and the export carries it. */
    label: string;
    description: string;
    type: 'TEAM' | 'SOLO';
    /** The team colours the mode allows. */
    teams: TeamKey[];
    variations: ModeVariation[];
    /** The mode's own rules of the form: `CustomLoadMode::getNewGameScriptToRun()`. */
    script: '' | 'barvicky' | 'gladiator';
}

export interface MusicModeOption {
    id: number;
    name: string;
    group: string | null;
}

export interface PlaylistOption {
    id: number;
    name: string;
    musicIds: number[];
}

export interface GroupOption {
    id: number;
    name: string;
}

export interface TableOption {
    id: number;
    name: string;
    /** The group sitting at the table. */
    groupId: number | null;
}

export interface FormCatalog {
    /** The vests of the system, by vest number. */
    vests: readonly Pick<Vest, 'num'>[];
    teams: readonly TeamDef[];
    /** The first mode is the default. */
    modes: readonly GameMode[];
    music: readonly MusicModeOption[];
    playlists: readonly PlaylistOption[];
    /** Null without the feature `groups`. */
    groups: readonly GroupOption[] | null;
    /** Null without the feature `tables`. */
    tables: readonly TableOption[] | null;
}

/** One vest's row. */
export interface FormPlayer {
    name: string;
    /** The code of a registered player, else empty. */
    code: string;
    team: TeamKey | null;
    /** Stars. */
    skill: SkillLevel;
    /** What the stars are scaled from: a registered player's rating, or the stars themselves. */
    realSkill: number;
    vip: boolean;
    birthday: boolean;
    /**
     * The stars were set for this row by hand (or came as stars): picking a registered player into another row leaves
     * them. Picked into this row, the player brings their own.
     */
    handSkill: boolean;
    /** The birthday mark came with the player in the row, so another name takes it away. */
    birthdayOfRecord: boolean;
}

export type MaxSkill = 3 | 6;

/** No group, a new one made at the result's import, a new one with a name (made at load), or a group. */
export type GroupChoice = number | 'new' | 'new-custom' | null;

/** A registered player as `/players/find` and `/players/public/find` answer. */
export interface PlayerRecord {
    nickname: string;
    code: string;
    rank: number;
    birthday?: string | null;
}

/** What validation says about the form. */
export interface FormProblems {
    /** On the first row. */
    rows: 'no-players' | 'two-teams' | null;
    /** Rows of named players without a team: why the load is refused, or, when it goes on, who is left out. */
    missingTeam: number[];
    /** On the colours of the random teams: fewer than two are picked. */
    colours: boolean;
    /** The table of an imported game was not taken: other people sit at it. */
    table: 'occupied' | null;
}

export type TeamNameProblem = 'empty' | 'long';

/** A player of a game put into the form: a saved form, a prepared game, a finished game. */
export interface ImportedPlayer {
    name: string;
    vest?: number | string | null;
    color?: number | null;
    /** Stars in a saved or prepared game, the rating in a finished one. */
    skill?: number;
    avgSkill?: number;
    vip?: boolean;
    birthday?: boolean;
    code?: string | null;
    /** What the stars are scaled from, where the export saved it. */
    rating?: number | null;
}

export interface GameImport {
    playerCount?: number;
    mode?: { id?: number | null; name?: string | null; variations?: Record<string, string> | unknown[] } | null;
    players?: Record<string, ImportedPlayer> | ImportedPlayer[];
    teams?: Record<string, { name: string; color?: number | null }> | { name: string; color?: number | null }[];
    music?: { id?: number | null } | null;
    playlist?: number | null;
    hideResults?: boolean | null;
    hiddenTeams?: boolean | null;
    group?: { id?: number | null; name: string; active?: boolean } | null;
    table?: { id: number; name?: string } | null;
}

/** The export: the saved form and prepared games (`POST /prepared`, read back as `GameLoadData`). */
export interface GameExport {
    playerCount: number;
    mode: { id: number; name: string; type: 'TEAM' | 'SOLO'; variations?: Record<string, string> };
    music: { id: number | null };
    players: Record<number, ExportedPlayer>;
    teams: Record<number, { name: string; color: TeamKey; playerCount: number }>;
    hideResults: boolean;
    /** "Hidden random teams" of the mode "Barvičky", when it is on. */
    hiddenTeams?: true;
    playlist?: number;
    group?: { id: number; name: string; active: true };
    table?: { id: number; name: string };
}

export interface ExportedPlayer {
    name: string;
    vest: number;
    vip: boolean;
    birthday: boolean;
    teamNum: TeamKey | null;
    color: TeamKey | null;
    skill: SkillLevel;
    code: string;
    linkHash?: number;
    /** What the stars are scaled from, when that is not the stars themselves. */
    rating?: number;
}

/**
 * The body of `POST /api/game/load/{system}`: the fields of the Latte page's form, so that PHP reads the same arrays
 * from JSON as it read from the multipart form (`LasermaxxGameLoader::loadLasermaxxGame()`).
 */
export type LoadBody = {
    action: 'load' | 'start';
    player: Record<number, { name: string; code: string; birthday: '0' | '1'; vip: '0' | '1'; skill: string; team?: string }>;
    team: Record<number, { name: string }>;
    'game-mode': string;
    variation?: Record<string, string>;
    hiddenTeams?: '0' | '1';
    'use-playlist'?: '1';
    playlist?: string;
    music?: string;
    hideResults?: '1';
    groupSelect?: string;
    groupName?: string;
    tableSelect?: string;
    maxSkill: string;
};
