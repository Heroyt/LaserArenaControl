import type { SkillLevel } from '@/design-system';
import type { FormPlayer, MaxSkill } from './types';

export const blankPlayer = (): FormPlayer => ({
    name: '',
    code: '',
    team: null,
    skill: 1,
    realSkill: 1,
    vip: false,
    birthday: false,
    handSkill: false,
    birthdayOfRecord: false,
});

/** A row counts only with a name; everything else in it is ignored. */
export const isActive = (player: Readonly<FormPlayer>): boolean => player.name.trim() !== '';

/** The scale of a game's ratings onto stars: the weakest gets the fewest, the strongest the most. */
export function starScale(ratings: number[], max: MaxSkill): (rating: number) => SkillLevel {
    const top = Math.max(3, ...ratings);
    const bottom = Math.min(...ratings);
    const step = (top - bottom) / max;
    // Equal ratings (a step of 0) and the weakest rating give no number of stars: one star.
    return (rating) => asSkill(Math.ceil((rating - bottom) / step));
}

/** A number of stars, one for anything that is none. */
export const asSkill = (stars: number | undefined): SkillLevel =>
    stars !== undefined && Number.isInteger(stars) && stars >= 1 && stars <= 6 ? (stars as SkillLevel) : 1;

/** Whether a birthday (any year) is the given day. */
export function isBirthday(birthday: string, today = new Date()): boolean {
    const date = new Date(birthday);
    return date.getDate() === today.getDate() && date.getMonth() === today.getMonth();
}

/** Another name, not the same one typed on: the field emptied, or written over so that neither end is left. */
export function isAnotherName(before: string, now: string): boolean {
    const old = before.trim().toLowerCase();
    const next = now.trim().toLowerCase();
    return old !== '' && (next === '' || (old[0] !== next[0] && old.at(-1) !== next.at(-1)));
}
