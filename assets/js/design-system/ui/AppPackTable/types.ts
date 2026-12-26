/** One pack of the page "Stav vest" (/settings/packs): the server computes the state and its reasons. */
export interface PackRow {
    id: number;
    num: number;
    type: 'vest' | 'gun';
    /** `playable`: the staff's word on a pack with nothing else to say. */
    severity: 'ok' | 'check' | 'bad' | 'out' | 'playable';
    severityLabel: string;
    reasons: { text: string; hint: string }[];
    /** The staff's note of the vest's manual state. */
    info: string;
    status: 'ok' | 'playable' | 'broken';
    level: number | null;
    empty: boolean;
    history: number[];
    lost: number;
    dropouts: number;
    lastContact: string | null;
    /** The last repair the staff recorded. */
    repair: { date: string; parts: string; note: string } | null;
    /** Service dates the staff last reset in the console, already named. */
    service: string[];
    /** A battery reason: the staff can say it is charged. */
    chargeable: boolean;
}
