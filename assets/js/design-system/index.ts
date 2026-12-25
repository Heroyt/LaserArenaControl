// The entry point of the design system: pages, layouts and application components import UI from '@/design-system' only.
// It re-exports each component from its own file (a component brings only its own CSS) and the project's own components. A page loads only the components it
// imports: vite.config.ts marks the files under design-system/ui as side-effect free (the plugin design-system:side-effects), so the build drops the rest of the barrel.
export { default as AppAlert } from './ui/AppAlert/AppAlert.vue';
export { default as AppButton } from './ui/AppButton/AppButton.vue';
export { default as AppCard } from './ui/AppCard/AppCard.vue';
export { default as AppCheckbox } from './ui/AppCheckbox/AppCheckbox.vue';
export { default as AppDialog } from './ui/AppDialog/AppDialog.vue';
export { default as AppLink } from './ui/AppLink/AppLink.vue';
export { default as AppMenu } from './ui/AppMenu/AppMenu.vue';
export type { AppMenuItem } from './ui/AppMenu/types';
export { default as AppSkipLink } from './ui/AppSkipLink/AppSkipLink.vue';
export { default as AppTextField } from './ui/AppTextField/AppTextField.vue';
