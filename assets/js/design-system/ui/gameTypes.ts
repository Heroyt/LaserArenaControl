/** Shared shapes of the game components. Team colours and names come from the arena's settings, never from CSS. */
/** What the console of a system says; null while it has not answered yet. */
export type ConsoleStatus = 'STANDBY' | 'ARMED' | 'PLAYING' | 'DOWNLOAD' | 'DOWNLOADING' | 'UNKNOWN';
export type TeamKey = 0 | 1 | 2 | 3 | 4 | 5;
export type SkillLevel = 1 | 2 | 3 | 4 | 5 | 6;

export interface TeamDef {
    key: TeamKey;
    color: string;
    textColor: string;
    defaultName: string;
}

export interface Vest {
    num: number;
    type: 'vest' | 'gun';
    status: 'ok' | 'playable' | 'broken';
    info: string;
}

export interface PackSign {
    severity: 'check' | 'bad';
    label: string;
    battery: boolean;
    reasons: { text: string; hint: string }[];
}

export interface PlayerEntry {
    name: string;
    team: TeamKey | null;
    skill: SkillLevel;
    vip: boolean;
    birthday: boolean;
    registered: boolean;
}
/** A registered player as `/players/find` and `/players/public/find` answer. */
export interface PlayerRecord {
    nickname: string;
    code: string;
    rank: number;
    birthday?: string | null;
}

/** A finished game offered under "Last games". */
export interface LastGame {
    code: string;
    fileNumber: number;
    /** ISO date and time. */
    start: string;
    modeName: string;
    teamMode: boolean;
    playerCount: number;
    teamCount: number;
    playerNames: string[];
}

/** A table of the arena. */
export interface TableOption {
    id: number;
    name: string;
    /** The group sitting at the table. */
    groupId: number | null;
}

/** No group, a new one made at the result's import, a new one with a name (made at load), or a group. */
export type GroupChoice = number | 'new' | 'new-custom' | null;

export interface ModeVariation {
    id: number;
    name: string;
    /** In the order of the choice; the first one is the default. */
    values: { suffix: string; label: string }[];
}
