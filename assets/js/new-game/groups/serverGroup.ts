/** A group as `/gameGroups` answers it, and what the drawer and the detail take from it. */
import type { GroupMember, GroupSummary, StoredPayment, TeamKey } from '@/design-system';

/** `App\Models\Group\Player`: everything a player did in the group's games, by `asciiName`. */
export interface ServerPlayer {
    asciiName: string;
    name: string;
    skill: number;
    /** The favourite vest. */
    vest: number | string | null;
    gameCodes: string[];
}

export interface ServerGroup {
    id: number;
    name: string;
    /** An empty PHP array is sent as a list. */
    players?: Record<string, ServerPlayer> | ServerPlayer[];
    /** Only the list sends them. */
    teams?: Record<string, { name: string; color: number; players: Record<string, ServerPlayer> }> | [];
    meta?: { payment?: Record<string, StoredPayment> } | [];
}

const member = ({ asciiName, name, skill, vest }: ServerPlayer): GroupMember => ({ key: asciiName, name, skill, vest });

export function groupSummary({ id, name, players = [], teams = [] }: ServerGroup): GroupSummary {
    return {
        id,
        name,
        players: Object.values(players).map(member),
        teams: Object.entries(teams).map(([key, team]) => ({
            key,
            name: team.name,
            color: team.color as TeamKey,
            players: Object.values(team.players).map(member),
        })),
    };
}

/** The stored payments of a group, by `asciiName`. */
export const storedOf = ({ meta }: ServerGroup): Record<string, StoredPayment> => (meta && !Array.isArray(meta) && meta.payment) || {};
