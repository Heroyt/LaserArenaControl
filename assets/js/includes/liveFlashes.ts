/** Nothing on the live screen flashes more often than this in one second */
export const FLASHES_PER_SECOND = 3;

/**
 * Takes `count` flashes of one part of the screen, when that keeps it within {@see FLASHES_PER_SECOND} in the last
 * second; `recent` are the times of its flashes, kept for the next call.
 */
export function takeFlashes(recent: number[], count: number, now: number): boolean {
	while (recent.length > 0 && now - recent[0] >= 1000) {
		recent.shift();
	}
	if (recent.length + count > FLASHES_PER_SECOND) {
		return false;
	}
	for (let i = 0; i < count; i++) {
		recent.push(now);
	}
	return true;
}
