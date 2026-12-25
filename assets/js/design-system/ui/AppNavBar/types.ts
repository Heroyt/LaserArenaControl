export interface NavItem {
    label: string;
    href?: string;
    /** Font Awesome classes, as the server's menu gives them (`fa-solid fa-list`). */
    icon?: string;
    current?: boolean;
    children?: { label: string; href: string; icon?: string; current?: boolean }[];
}
