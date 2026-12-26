/** The backend contracts of the Vue pages (src/Http/Templates/Inertia). */
import type { Locale } from '@/copy';

export type ShellProps = {
    appName: string;
    locale: Locale;
    theme: 'light' | 'dark';
    languages: LanguageProps[];
    menu: MenuItemProps[];
    /** Shown once. */
    notices: NoticeProps[];
    /** The Mercure subscribe address of the arena's events. */
    eventsUrl: string;
    timer: TimerProps;
    /** The running version, as the Latte footer shows it. */
    version: string;
};

export type LanguageProps = { id: string; country: string; flag: string; current: boolean };

export type MenuItemProps = {
    name: string;
    url: string;
    /** Font Awesome classes. */
    icon: string;
    active: boolean;
    /** The link restarts a service: POST it and answer in place. */
    restart: boolean;
    children: MenuItemProps[];
};

export type NoticeProps = { type: 'info' | 'success' | 'warning' | 'danger'; content: string; title: string };

export type TimerProps = {
    /** Seconds added to the end of a game. */
    offset: number;
    /** Minutes left from which the idle screen shows the clock. */
    idleShowAfter: number;
};
