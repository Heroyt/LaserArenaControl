import EventServerInstance from '../../EventServer';
import {controlRetryDownload} from '../../api/endpoints/control';
import {triggerNotificationError} from '../../includes/notifications';
import {fetchGet, fetchPost} from '../../includes/apiClient';

interface PackSign {
	severity: 'check' | 'bad';
	label: string;
	battery: boolean;
	reasons: { text: string; hint: string }[];
}

interface PackSigns {
	vests: Record<string, PackSign>;
	notice: { id: string; items: { kind: string; severity: string; text: string; hint: string }[] } | null;
}

/** Events that arrive after the import rebuild a game's timeline, and its drop-outs, without an event of their own. */
const REFRESH_MS = 30_000;
const DISMISSED = 'pack-notice-dismissed';

/**
 * The signs of the packs on the new game page: on the vest rows, and a notice about the last game. The element with
 * `data-pack-system` is there only when the system's agent reports its packs.
 */
export default function initPackSigns(): void {
	const root = document.querySelector<HTMLElement>('[data-pack-system]');
	if (!root) {
		return;
	}
	const texts = root.dataset;
	let last = '';

	const load = async () => {
		const signs = await fetchGet(`/api/packs/${texts.packSystem}`) as PackSigns;
		const json = JSON.stringify(signs);
		if (json !== last) {
			last = json;
			renderRows(signs.vests);
			renderNotice(signs.notice);
		}
	};
	const refresh = () => {
		load().catch(error => console.warn('Failed to load the state of the packs', error));
	};

	const button = (text: string, classes: string): HTMLButtonElement => {
		const element = document.createElement('button');
		element.type = 'button';
		element.className = classes;
		element.textContent = text;
		return element;
	};

	const line = (tag: string, classes: string, text: string): HTMLElement => {
		const element = document.createElement(tag);
		element.className = classes;
		element.textContent = text;
		return element;
	};

	const charged = (vestId: string) => {
		fetchPost(`/settings/packs/${vestId}/charged`)
			.then(refresh)
			.catch(error => console.warn('Failed to mark the pack as charged', error));
	};

	const renderRows = (vests: Record<string, PackSign>) => {
		document.querySelectorAll('.pack-sign-button, .pack-why, .pack-popover').forEach(element => element.remove());
		for (const row of document.querySelectorAll<HTMLElement>('.vest-row[data-vest]')) {
			row.classList.remove('pack-sign', 'pack-check', 'pack-bad');
			const sign = vests[row.dataset.vest ?? ''];
			if (!sign) {
				continue;
			}
			row.classList.add('pack-sign', `pack-${sign.severity}`);

			const popover = document.createElement('div');
			popover.className = 'pack-popover';
			popover.id = `pack-popover-${row.dataset.vest}`;
			popover.popover = 'auto';
			popover.append(line('div', 'fw-bold fs-5', sign.label));
			for (const reason of sign.reasons) {
				popover.append(line('div', 'mt-2', reason.text), line('div', 'small text-muted', reason.hint));
			}
			const actions = line('div', 'd-flex gap-2 mt-3 align-items-center', '');
			if (sign.battery) {
				const charge = button(texts.chargedLabel ?? '', 'btn btn-sm btn-outline-success');
				charge.addEventListener('click', () => {
					popover.hidePopover();
					charged(row.dataset.vestId ?? '');
				});
				actions.append(charge);
			}
			const link = document.createElement('a');
			link.href = texts.overviewUrl ?? '';
			link.textContent = texts.overviewLabel ?? '';
			actions.append(link);
			popover.append(actions);
			document.body.append(popover);

			const open = button('', 'pack-sign-button');
			open.setAttribute('popovertarget', popover.id);
			// The vest number under the sign opens the vest's manual status on a tap: not from the sign.
			open.addEventListener('click', event => event.stopPropagation());
			open.setAttribute('aria-label', `${sign.label}: ${sign.reasons.map(reason => reason.text).join(' ')}`);
			const icon = document.createElement('i');
			icon.className = sign.battery ? 'fa-solid fa-battery-quarter' : 'fa-solid fa-triangle-exclamation';
			open.append(icon);
			row.querySelector('.vest-num')?.append(open);

			// What must not be overlooked says its reason without a tap.
			if (sign.severity === 'bad') {
				const why = line('div', 'pack-why w-100', '');
				why.append(line('b', 'me-2', sign.reasons[0].text), sign.reasons[0].hint);
				row.append(why);
			}
		}
	};

	const renderNotice = (notice: PackSigns['notice']) => {
		root.replaceChildren();
		if (!notice || localStorage.getItem(DISMISSED) === notice.id) {
			return;
		}
		for (const item of notice.items) {
			const box = line('div', `pack-notice pack-${item.severity}`, '');
			box.setAttribute('role', 'status');
			const text = line('div', 'pack-notice-text', item.text);
			text.append(line('div', 'small fw-normal', item.hint));
			box.append(text);
			if (item.kind === 'lost') {
				// The command of the download dialog: only while the console waits for that decision.
				const retry = button(texts.retryLabel ?? '', 'btn btn-sm btn-primary pack-retry');
				retry.hidden = document.body.dataset.consoleStatus !== 'DOWNLOAD';
				retry.addEventListener('click', () => {
					controlRetryDownload(Number(texts.packSystem))
						.catch(error => triggerNotificationError(error));
				});
				box.append(retry);
			}
			const overview = document.createElement('a');
			overview.className = 'btn btn-sm btn-outline-secondary';
			overview.href = texts.overviewUrl ?? '';
			overview.textContent = texts.statusLabel ?? '';
			box.append(overview);
			const hide = button(texts.hideLabel ?? '', 'btn btn-sm btn-outline-secondary');
			hide.addEventListener('click', () => {
				localStorage.setItem(DISMISSED, notice.id);
				root.replaceChildren();
			});
			box.append(hide);
			root.append(box);
		}
	};

	document.addEventListener('console-status', () => {
		const waiting = document.body.dataset.consoleStatus === 'DOWNLOAD';
		root.querySelectorAll<HTMLButtonElement>('.pack-retry').forEach(retry => retry.hidden = !waiting);
	});

	EventServerInstance.addEventListener(['game-imported', 'game-loaded', 'game-started'], refresh);
	setInterval(refresh, REFRESH_MS);
	refresh();
}
