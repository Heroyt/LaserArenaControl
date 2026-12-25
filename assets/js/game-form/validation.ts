import type { TeamKey } from '@/design-system';
import { isActive } from './players';
import type { FormPlayer, FormProblems, TeamNameProblem } from './types';

export function teamNameProblem(name: string): TeamNameProblem | undefined {
    if (name.length < 1) return 'empty';
    return name.length > 99 ? 'long' : undefined;
}

export interface ValidatedForm {
    players: Readonly<Record<number, Readonly<FormPlayer>>>;
    /** The vest numbers in the order of the rows. */
    order: readonly number[];
    /** The players choose teams: a team mode whose teams are not hidden. */
    teams: boolean;
    teamNames: Readonly<Record<number, string>>;
}

/**
 * The checks before a game goes to the vests, for Load and for Start from standby. Passing with `missingTeam` rows
 * means those players are left out (the server drops them).
 */
export function validateForm(form: ValidatedForm): { ok: boolean; problems: FormProblems } {
    const problems: FormProblems = { rows: null, missingTeam: [], colours: false, table: null };
    const active = form.order.filter((vest) => isActive(form.players[vest]!));
    if (active.length < 2) return { ok: false, problems: { ...problems, rows: 'no-players' } };
    if (!form.teams) return { ok: true, problems };

    const teams = new Set<TeamKey>();
    let teamed = 0;
    for (const vest of active) {
        const team = form.players[vest]!.team;
        if (team === null) problems.missingTeam.push(vest);
        else {
            teamed++;
            teams.add(team);
        }
    }
    if (teamed < 2) return { ok: false, problems };
    if (teams.size < 2) return { ok: false, problems: { ...problems, rows: 'two-teams', missingTeam: [] } };
    return { ok: [...teams].every((team) => teamNameProblem(form.teamNames[team]!) === undefined), problems };
}
