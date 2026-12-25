<script setup lang="ts">
import { langText } from '../../../copy';
import AppDrawer from '../AppDrawer/AppDrawer.vue';
import './AppHelpDrawer.css';

/** The help on the left: the keyboard shortcuts of the page. The page opens it (the round "?" button, key H). */
const open = defineModel<boolean>('open', { default: false });

type Shortcut = { keys: readonly (readonly string[])[]; text: string; note?: string };
/** Read while rendering, in the page's language. `keys` are alternatives, each a chord. */
function sections(): { title: string; note?: string; shortcuts: Shortcut[] }[] {
    const space = langText('drawers.help.space');
    return [
        {
            title: langText('drawers.help.global'),
            shortcuts: [
                { keys: [['Enter'], [space]], text: langText('drawers.help.send'), note: langText('drawers.help.sendNote') },
                { keys: [['Ctrl', 'Backspace']], text: langText('drawers.help.clearForm') },
                { keys: [['V']], text: langText('drawers.help.variations') },
                { keys: [['H']], text: langText('drawers.help.help') },
            ],
        },
        {
            title: langText('drawers.help.player'),
            note: langText('drawers.help.playerNote'),
            shortcuts: [
                { keys: [['Ctrl', '1–6']], text: langText('drawers.help.team') },
                { keys: [['Ctrl', 'S']], text: langText('drawers.help.vip') },
                { keys: [['Ctrl', 'Backspace']], text: langText('drawers.help.clearPlayer') },
                { keys: [['↑']], text: langText('drawers.help.skillUp') },
                { keys: [['↓']], text: langText('drawers.help.skillDown') },
                { keys: [['Tab']], text: langText('drawers.help.next') },
                { keys: [['Shift', 'Tab']], text: langText('drawers.help.previous') },
            ],
        },
    ];
}
</script>

<template>
    <AppDrawer v-model:open="open" side="start" :title="langText('drawers.help.title')">
        <!-- Focusable, so that the keyboard scrolls the help. -->
        <div class="app-help-drawer__content" tabindex="0" role="group" :aria-label="langText('drawers.help.shortcuts')">
            <h3 class="app-help-drawer__heading">{{ langText('drawers.help.shortcuts') }}</h3>
            <section v-for="section in sections()" :key="section.title">
                <table class="app-help-drawer__table">
                    <caption>
                        <span class="app-help-drawer__section">{{ section.title }}</span>
                        <span v-if="section.note" class="app-help-drawer__note">{{ section.note }}</span>
                    </caption>
                    <thead class="visually-hidden">
                        <tr>
                            <th scope="col">{{ langText('drawers.help.keys') }}</th>
                            <th scope="col">{{ langText('drawers.help.action') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="shortcut in section.shortcuts" :key="shortcut.text">
                            <th scope="row">
                                <template v-for="(chord, at) in shortcut.keys" :key="at">
                                    <span v-if="at" class="app-help-drawer__or">|</span>
                                    <span class="app-help-drawer__chord">
                                        <template v-for="(key, k) in chord" :key="key">
                                            <span v-if="k">+</span>
                                            <kbd>{{ key }}</kbd>
                                        </template>
                                    </span>
                                </template>
                            </th>
                            <td>
                                {{ shortcut.text }}
                                <span v-if="shortcut.note" class="app-help-drawer__note">{{ shortcut.note }}</span>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </section>
        </div>
    </AppDrawer>
</template>
