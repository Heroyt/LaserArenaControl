export interface AppMenuItem {
    /** Handed to the `select` event. */
    id: string;
    label: string;
    disabled?: boolean;
    /** `danger` marks a destructive action. */
    variant?: 'default' | 'danger';
}
