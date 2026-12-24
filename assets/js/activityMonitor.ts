export default class ActivityMonitor {

    private inactiveTimer: number | NodeJS.Timeout;
    private readonly screen: HTMLDivElement;
    private players: HTMLDivElement;
    private shown: boolean = false;

    constructor() {
        this.screen = document.getElementById('inactiveScreen') as HTMLDivElement;
        if (!this.screen) {
            return;
        }
        this.players = this.screen.querySelector('.game-players');

        document.addEventListener('mousemove', () => {
            this.reset();
        });
        document.addEventListener('touchstart', () => {
            this.reset();
        });
        document.addEventListener('keydown', e => {
            if (e.ctrlKey && e.key === 'x') {
                this.show();
                return;
            }
            this.reset();
        });
        // A dialog that opens, or the console waiting for a decision, takes the idle screen away.
        document.addEventListener('show.bs.modal', () => this.reset());
        document.addEventListener('hidden.bs.modal', () => this.reset());
        document.addEventListener('console-status', () => {
            if (ActivityMonitor.covered()) {
                this.reset();
            } else if (this.shown) {
                this.show();
            }
        });
        document.addEventListener('active-game-data-loaded', () => {
            if (this.shown) {
                if (activeGame) {
                    this.show();
                } else {
                    this.hide();
                    this.shown = true;
                }
            }
            this.setupGame();
        });
    }

    reset() {
        if (this.inactiveTimer) {
            clearTimeout(this.inactiveTimer);
        }
        if (this.shown) {
            this.hide();
        }
        this.inactiveTimer = setTimeout(() => this.show(), 15000);
    }

    show() {
        this.shown = true;
        if (!activeGame || ActivityMonitor.covered()) {
            return;
        }
        this.screen.style.display = 'flex';
        this.screen.classList.remove('hidden');
    }

    hide() {
        this.shown = false;
        this.screen.classList.add('hidden');
        setTimeout(() => {
            this.screen.style.display = 'none';
        }, 300);
    }

    /**
     * Whether the page must stay in sight: a dialog is open, or the console says it plays no game (stopped, or its
     * results wait to be downloaded), while LAC still takes the game for running until its results are in.
     */
    private static covered(): boolean {
        return document.querySelector('.modal.show, dialog[open]') !== null
            || ['STANDBY', 'DOWNLOAD', 'DOWNLOADING'].includes(document.body.dataset.consoleStatus ?? '');
    }

    private setupGame() {
        this.players.innerHTML = '';
        if (!activeGame) {
            return;
        }
        Object.values(activeGame.players).forEach(player => {
            this.players.innerHTML += `<div class="badge text-bg-team-${activeGame.system}-${player.teamNum}">${player.name}</div>`;
        });
    }

}