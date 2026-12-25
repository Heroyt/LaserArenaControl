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
/** A registered player offered under the name field, as `/players/find` answers (the form's `PlayerRecord`). */
export interface PlayerSuggestion {
    nickname: string;
    code: string;
    rank: number;
    birthday?: string | null;
}
