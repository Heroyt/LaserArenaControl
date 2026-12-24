import type {LiveHit} from './liveFeed';
import type {LiveNotice} from './liveNotices';

/** New rows of the hit log light up at most this often: nothing on the screen flashes more than three times a second */
export const LOG_FLASH_GAP_MS = 400;

/** Tells the rows of the hit log apart, so that a row drawn once is never drawn as new again. */
export function logKey(entry: LiveHit | LiveNotice): string {
	return 'kind' in entry ? `${entry.kind} ${entry.t} ${entry.seq} ${entry.team} ${entry.text}` : `hit ${entry.seq}`;
}

/**
 * Whether the rows just come to the log light up: there are some, the log has been drawn before, and it has not lit up
 * in the last {@see LOG_FLASH_GAP_MS}.
 */
export function logFlashes(drawn: ReadonlySet<string> | null, keys: string[], now: number, flashedAt: number): boolean {
	return drawn !== null && now - flashedAt >= LOG_FLASH_GAP_MS && keys.some(key => !drawn.has(key));
}
