import {customFetch, ErrorResponse} from "../../includes/apiClient";


export async function deleteTable(id: number): Promise<'' | ErrorResponse> {
    return customFetch(`/settings/tables/${id}`, 'DELETE');
}