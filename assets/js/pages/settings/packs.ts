import {fetchPost} from '../../includes/apiClient';

/** The pack overview: the manual status as on the vest settings, and the dialog of a repair. */
export default function initPacks(): void {
	const dialog = document.getElementById('pack-repair-dialog') as HTMLDialogElement | null;
	const form = dialog?.querySelector('form');
	const name = dialog?.querySelector('.pack-dialog-name');

	document.querySelectorAll<HTMLButtonElement>('.pack-repair').forEach(button => {
		button.addEventListener('click', () => {
			if (!dialog || !form || !name) {
				return;
			}
			form.reset();
			form.action = button.dataset.action ?? '';
			name.textContent = button.dataset.title ?? '';
			dialog.showModal();
		});
	});
	dialog?.querySelector('.pack-dialog-close')?.addEventListener('click', () => dialog.close());

	document.querySelectorAll<HTMLSelectElement>('.pack-manual').forEach(select => {
		select.addEventListener('change', () => {
			// Only the status: the vest's note stays as it is.
			fetchPost('/settings/vests', {vest: {[select.dataset.vestId ?? '']: {status: select.value}}})
				// The row's state, its place and the counts follow the status.
				.then(() => window.location.reload())
				.catch(error => console.warn('Failed to save the status of the pack', error));
		});
	});
}
