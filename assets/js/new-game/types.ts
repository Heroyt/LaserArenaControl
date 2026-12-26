/** The props of the page `NewGame` (App\Http\Controllers\NewGame) and the shapes of the endpoints it reads. */
import type { PlanTable, PriceGroup, TeamDef, Vest } from '@/design-system';
import type { GameImport, GameMode, GroupOption, ImportedPlayer, MusicModeOption, PlaylistOption } from '@/game-form/types';

/** A vest with its id, which saving its status and marking its pack charged need. */
export type ArenaVest = Vest & { id: number };

/** A card of the music overview: `group` is the group's stored name, `name` what the card shows. */
export interface MusicCardProps {
    name: string;
    group: string;
    icon: string | null;
    background: string | null;
    modes: { id: number; name: string }[];
}

export interface NewGameProps {
    system: number;
    systems: { id: number; name: string }[];
    vests: ArenaVest[];
    teams: TeamDef[];
    modes: GameMode[];
    music: MusicModeOption[];
    musicCards: MusicCardProps[];
    playlists: PlaylistOption[];
    /** Null without the feature `groups`. */
    groups: GroupOption[] | null;
    /** Null without the feature `tables`. */
    tables: PlanTable[] | null;
    /** The arena's price categories for the payments of a group; empty: games are only counted. */
    priceGroups: PriceGroup[];
    /** Deleted ones too: a player may still have one. */
    allPriceGroups: PriceGroup[];
    /** The events the result board's screens wait for. */
    gateActions: string[];
    /** The print view of the last game by the number of copies. */
    printUrls: Record<number, string>;
    features: { control: boolean; preparedGames: boolean; gates: boolean; packs: boolean };
    /** The game asked for by `?game=`; null once it is in the form. */
    game: GameImport | null;
}

/** A finished game of `GET /api/games?expand=true`: what the list shows, and what the form imports. */
export interface FinishedGame extends GameImport {
    code: string;
    fileNumber: number;
    start: string;
    playerCount: number;
    mode: GameImport['mode'] & { id?: number | null; name: string; type: 'TEAM' | 'SOLO' };
    players: Record<string, ImportedPlayer> | ImportedPlayer[];
    teams: NonNullable<GameImport['teams']>;
}
