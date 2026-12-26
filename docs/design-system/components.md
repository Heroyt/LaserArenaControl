# Component map

The map from the design's components to the code: the components the addon shipped, and the project's own. The `esoul-design-system` skill fills it from the design; a person reviews it. The rules are in
the guideline `package/design-system` (`frontend.md`, "Design to component map").

## Component map

Only components are listed: a component has behaviour, CSS of its own, or a structure that pages reuse for different content. The layout classes (`app-stack`, `app-cluster`, `app-grid`, `app-sidebar`, `app-center`) and the utilities of `utilities.css` are not components, and a structure used once stays in the page's HTML.

A component's code is one folder, `ui/<Name>/`: `<Name>.vue` and/or `<Name>.astro` and `<Name>.css` (the component's CSS, scoped by its class `.app-<kebab-name>`, in `@layer components`, as `AppButton.css`; no `<style>` block). The template's components also have `<Name>.astro.stories.ts` and/or `<Name>.vue.stories.ts`; for an own component the stories are optional (see below). An own interactive widget keeps its `<Name>.a11y.spec.ts`; the spec opens stories of the built Storybook, so such a widget has the stories its spec uses.

`Status` is one of `template` (the copy as the addon shipped it), `edited` (the copy changed; the reason is in the Deviations table) or `own` (the project's own component).

| Design component (inventory)                 | Component                                             | Props / variant                                                              | Status   |
| -------------------------------------------- | ----------------------------------------------------- | ---------------------------------------------------------------------------- | -------- |
| Button (kit)                                 | `AppButton`                                           | primary, secondary, ghost, danger                                            | template |
| LacButton › colour, outline, icon            | `AppColorButton`                                      | `color`, `outline`, `size`, `icon`, `label`                                  | own      |
| FloatingSelect, ModeSelect field             | `AppSelect`                                           | `floating`, slots `before`, `after`                                          | own      |
| PackNotice                                   | `AppPackNotice` (a list of `AppNotice`)               | `items`; `AppNotice`: `title`, `tone` check, bad, slot `actions`             | own      |
| LacDialog                                    | `AppModal` (wraps `AppDialog`)                        | `size`, `dismissible`, `keepOnBackdrop`, slot `footer`                       | own      |
| DownloadDialog                               | `AppDownloadDialog`                                   | `open`, `busy`, `lockSeconds`                                                | own      |
| LacToast                                     | `AppToast`                                            | `tone`                                                                       | own      |
| VestNumberButton, PackSignButton             | `AppVestNumber`                                       | `vest`, `team`, `pack`                                                       | own      |
| TeamPicker                                   | `AppTeamPicker`                                       | `teams`, `allowed`, `collapsed`                                              | own      |
| VestRow                                      | `AppPlayerRow`                                        | `vest`, `player`, `solo`, `maxSkill`, `hideVip`, `pack`, `error`             | own      |
| GameControlButtons                           | `AppGameControls`                                     | `status`, `controlEnabled`, `preparedEnabled`, `busy`                        | own      |
| game timer (live panel, header, idle screen) | `AppGameTimer`                                        | `size` bar, panel, screen                                                    | own      |
| pack badge                                   | `AppBadge`                                            | `tone` ok, check, bad, out                                                   | own      |
| battery level                                | `AppBattery`                                          | `level`, `empty`, `history`                                                  | own      |
| pack table of Stav vest                      | `AppPackTable`                                        | `rows`, `levels`, `contacts`                                                 | own      |
| RepairDialog                                 | `AppRepairDialog`                                     | `name`, `today`, `busy`, `errors`                                            | own      |
| RepairForm                                   | `AppRepairForm`                                       | `today`, `busy`, `errors`                                                    | own      |
| battery thresholds form                      | `AppThresholdForm`                                    | `charge`, `empty`, `consoleLevel`, `busy`, `errors`                          | own      |
| AppTextField with `LacField` look            | `AppField`                                            | `label`, `type`, `hint`, `error`                                             | own      |
| checkbox chips of the repair                 | `AppToggleChips`                                      | `label`, `options`, model                                                    | own      |
| header navigation                            | `AppNavBar`                                           | `brand`, `items`, slot `actions`                                             | own      |
| theme switch                                 | `AppThemeSwitch`                                      | `theme`                                                                      | own      |
| language menu                                | `AppLanguageMenu`                                     | `languages`                                                                  | own      |
| side panel                                   | `AppDrawer`                                           | `title`, `side`, `size`, model `open`, slot `edge`                           | own      |
| side tabs                                    | `AppDrawerTab`                                        | `label`, `icon`, `color`                                                     | own      |
| LacPopover                                   | `AppPopover`                                          | `anchor`, `side`, `dim`, `title`                                             | own      |
| LacDropdown                                  | `AppActionMenu`                                       | `label`, `items`, `color`                                                    | own      |
| LacTooltip                                   | `AppTooltip`                                          | `text`, `side`                                                               | own      |
| BusyOverlay, BusySpinner                     | `AppBusy`                                             | `state`, `variant`                                                           | own      |
| validation bubble                            | `AppBubble`                                           | `message`, `tone`                                                            | own      |
| VestStatusPopover                            | `AppVestStatus`                                       | `status`, `info`                                                             | own      |
| PackPopover                                  | `AppPackReasons`                                      | `sign`, `overviewUrl`                                                        | own      |
| PlayerNameInput                              | `AppPlayerName`                                       | `suggestions`, `registered`                                                  | own      |
| VestList (drag swaps two players)            | `AppVestList`                                         | `players`, `links`, `problems`, `warningPlace`                               | own      |
| HideResultsSwitch                            | `AppHideResults`                                      | model                                                                        | own      |
| SystemSelect, TableSelect, GroupSelect       | `AppSystemSelect`, `AppTableSelect`, `AppGroupSelect` | options, model                                                               | own      |
| LastGamesSelect                              | `AppLastGames`                                        | `games`                                                                      | own      |
| PrintButtons, GateActionsMenu                | `AppPrintControls`                                    | `actions`                                                                    | own      |
| MaxSkillToggle, ClearAllButton, HelpButton   | `AppMaxSkill`, `AppClearAll`, `AppHelpButton`         |                                                                              | own      |
| ModeSelect                                   | `AppModeSelect`                                       | `modes`                                                                      | own      |
| Variations                                   | `AppVariations` (content of an `AppCollapse`)         | `variations`, `chosen`                                                       | own      |
| a setting that folds                         | `AppCollapse`                                         | `label`, `color`, `openIcon`, `closedIcon`, `disabled`, `lazy`, model `open` | own      |
| HiddenTeamsToggle, GatesButtons              | `AppHiddenTeams`, `AppGatesButtons`                   |                                                                              | own      |
| MusicSelect                                  | `AppMusicSelect`                                      | `options`, `playlists`                                                       | own      |
| RandomTeamsPicker                            | `AppRandomTeams`                                      | `teams`, `allowed`, `selected`                                               | own      |
| TeamNameList                                 | `AppTeamNames`                                        | `teams`                                                                      | own      |
| NewGameLayout                                | `AppNewGameLayout`                                    | a slot per area                                                              | own      |
| the drawers under the header                 | `AppGameDrawers`                                      | `drawers`, model `open`, a slot per drawer                                   | own      |
| PreparedGames                                | `AppPreparedGames`                                    | `games`                                                                      | own      |
| Groups                                       | `AppGroups`                                           | `groups`, `vests`, `teams`, model `newName`                                  | own      |
| TablePlan                                    | `AppTablePlan`                                        | `tables`, `selected`                                                         | own      |
| HelpDrawer                                   | `AppHelpDrawer`                                       | model `open`                                                                 | own      |
| GroupDetail                                  | `AppGroupDetail`                                      | `name`, `players`, `priceGroups`, `allPriceGroups`, `printing`, model `open` | own      |
| UserSearch                                   | `AppUserSearch`                                       | `results`, `loading`, models `open`, `query`                                 | own      |
| MusicModes                                   | `AppMusicModes`                                       | `cards`, model `open`                                                        | own      |
| LivePanel                                    | `AppLivePanel`                                        | `agentState`, `agentName`, `snapshot`, `teams`, model `folded`               | own      |

Controls with `data-tooltip` get one shared hint in AppTooltip's look (`ui/tooltips.ts`); `AppColorButton` sets it from the label of an icon button.

## Stories of own components

The agent asks the user once whether the project's own components get stories, and records the answer here. The template's components keep their stories either way.

Stories of own components: `yes`, 25 Dec 2026, the owner (components are designed in Storybook and approved before any page).

## Deviations

What differs from the template, and a visual deviation from the design with the client's approval.

| Component | What differs from the template | Reason | Client approval |
| --------- | ------------------------------ | ------ | --------------- |
