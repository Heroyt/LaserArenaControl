import {fetchPost, FormSaveResponse} from '../../includes/apiClient';
import {GameData} from '../../interfaces/gameInterfaces';

/** A game a tablet on `/public` sends to the staff's prepared games. */
export async function sendPreparedGamePublic(data: GameData): Promise<FormSaveResponse> {
	return fetchPost('/prepared/user-local', data);
}
