/** A screen asks the gate to load again at most once in this time. */
export const RELOAD_REQUEST_PAUSE_MS = 10_000;

/** When a reload was last asked for: one time for the page, a screen the gate has just loaded counts too. */
let asked = -Infinity;

/**
 * Whether the gate may be asked for a reload at `now` (ms); if so, the pause starts. It holds across screens: a new copy of
 * a screen that is out of date from its first state must not ask at once, or the gate loads itself in a loop.
 */
export function takeReloadTurn(now: number): boolean {
	if (now - asked < RELOAD_REQUEST_PAUSE_MS) {
		return false;
	}
	asked = now;
	return true;
}
