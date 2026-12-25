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

// LAC's own components.
export { default as AppActionMenu } from './ui/AppActionMenu/AppActionMenu.vue';
export { default as AppBadge } from './ui/AppBadge/AppBadge.vue';
export { default as AppBattery } from './ui/AppBattery/AppBattery.vue';
export { default as AppBubble } from './ui/AppBubble/AppBubble.vue';
export { default as AppBusy } from './ui/AppBusy/AppBusy.vue';
export { default as AppColorButton } from './ui/AppColorButton/AppColorButton.vue';
export { default as AppDrawer } from './ui/AppDrawer/AppDrawer.vue';
export { default as AppDrawerTab } from './ui/AppDrawerTab/AppDrawerTab.vue';
export { default as AppField } from './ui/AppField/AppField.vue';
export { default as AppGameControls } from './ui/AppGameControls/AppGameControls.vue';
export { default as AppGameTimer } from './ui/AppGameTimer/AppGameTimer.vue';
export { default as AppLanguageMenu } from './ui/AppLanguageMenu/AppLanguageMenu.vue';
export { default as AppModal } from './ui/AppModal/AppModal.vue';
export { default as AppNavBar } from './ui/AppNavBar/AppNavBar.vue';
export type { NavItem } from './ui/AppNavBar/types';
export { default as AppNotice } from './ui/AppNotice/AppNotice.vue';
export { default as AppPackReasons } from './ui/AppPackReasons/AppPackReasons.vue';
export { default as AppPackTable } from './ui/AppPackTable/AppPackTable.vue';
export type { PackRow } from './ui/AppPackTable/types';
export { default as AppPlayerName } from './ui/AppPlayerName/AppPlayerName.vue';
export { default as AppPlayerRow } from './ui/AppPlayerRow/AppPlayerRow.vue';
export { default as AppPopover } from './ui/AppPopover/AppPopover.vue';
export { default as AppRepairDialog } from './ui/AppRepairDialog/AppRepairDialog.vue';
export { default as AppRepairForm } from './ui/AppRepairForm/AppRepairForm.vue';
export type { Repair } from './ui/AppRepairForm/types';
export { default as AppSelect } from './ui/AppSelect/AppSelect.vue';
export { default as AppTeamPicker } from './ui/AppTeamPicker/AppTeamPicker.vue';
export { default as AppThemeSwitch } from './ui/AppThemeSwitch/AppThemeSwitch.vue';
export { default as AppThresholdForm } from './ui/AppThresholdForm/AppThresholdForm.vue';
export { default as AppToast } from './ui/AppToast/AppToast.vue';
export { default as AppToggleChips } from './ui/AppToggleChips/AppToggleChips.vue';
export { default as AppTooltip } from './ui/AppTooltip/AppTooltip.vue';
export { default as AppVestList } from './ui/AppVestList/AppVestList.vue';
export type { VestRowError } from './ui/AppVestList/AppVestList.vue';
export { default as AppVestNumber } from './ui/AppVestNumber/AppVestNumber.vue';
export { default as AppVestStatus } from './ui/AppVestStatus/AppVestStatus.vue';
export type { ConsoleStatus, PackSign, PlayerEntry, SkillLevel, TeamDef, TeamKey, Vest } from './ui/gameTypes';
