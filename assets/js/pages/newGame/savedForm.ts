import type {GameData} from '../../interfaces/gameInterfaces';

/**
 * Put a game into the new game form when the page opens: the one the server sent, else the one the browser
 * saved. It never throws: the rest of the page, its buttons included, is set up after it. A saved game that
 * cannot be restored (damaged, or of another version of the form) is forgotten.
 */
export function restoreForm(
	serverData: GameData | undefined | null,
	storage: Pick<Storage, 'getItem' | 'removeItem'>,
	key: string,
	restore: (data: GameData) => void,
): void {
	const saved = serverData ? null : storage.getItem(key);
	if (!serverData && !saved) {
		return;
	}
	try {
		restore(serverData || JSON.parse(saved));
	} catch (error) {
		console.error('The game cannot be put into the form', error);
		if (!serverData) {
			storage.removeItem(key);
		}
	}
}
