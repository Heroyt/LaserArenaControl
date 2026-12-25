<script setup lang="ts">
import { useLacEvents } from '@/composables/useLacEvents';
import { langText } from '@/copy';
import type { PackRow, Repair } from '@/design-system';
import { AppBadge, AppColorButton, AppPackTable, AppRepairDialog, AppThresholdForm, AppToast } from '@/design-system';
import StaffLayout from '@/layouts/StaffLayout.vue';
import type { ShellProps } from '@/payload/types';
import { request } from '@/utils/http';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import './Packs.css';

/** "Stav vest" (/settings/packs): every pack of a system, what the staff did about one, and the battery levels that warn. */
const props = defineProps<{
    systems: { id: number; name: string }[];
    system: number | null;
    rows: PackRow[];
    /** The console's last contacts are known: show their column. */
    contacts: boolean;
    contactsReadAt: string | null;
    thresholds: { charge: number; empty: number | null; console: number } | null;
    today: string;
}>();

const levels = computed(() => props.rows.some((row) => row.level !== null));
// Worst first, as the rows.
const summary = computed(() =>
    (['bad', 'check', 'out', 'playable', 'ok'] as const).flatMap((severity) => {
        const rows = props.rows.filter((row) => row.severity === severity);
        const label = severity === 'playable' ? langText('packs.manual.playable') : rows[0]?.severityLabel;
        return rows.length ? [{ severity, count: rows.length, label }] : [];
    }),
);
const name = (row: PackRow) => `${row.type === 'gun' ? langText('packs.gun') : langText('packs.vest')} ${row.num}`;

// Once for an own change, which asks for it and also hears of it from the hub a moment apart.
let pending: number | undefined;
const reload = () => {
    window.clearTimeout(pending);
    pending = window.setTimeout(() => router.reload(), 100);
};
onBeforeUnmount(() => window.clearTimeout(pending));
const events = useLacEvents((usePage().props.shell as ShellProps).eventsUrl);
events.on('packs-changed', reload);
events.onReconnect(reload);

const busy = ref(false);
const failure = ref<string | null>(null);
/** The manual state saved last, with the one to return to. */
const saved = ref<{ id: number; name: string; previous: PackRow['status'] } | null>(null);

// The states chosen here that the overview may not show yet, so that a row shows the choice and a second change starts
// from it; and the states the server has taken meanwhile. Both give way to the next overview with nothing left to send.
const chosen = ref(new Map<number, PackRow['status']>());
const taken = new Map<number, PackRow['status']>();
let sending = 0;
// One after another: the server takes them in the order they were made.
let queue: Promise<unknown> = Promise.resolve();
const shown = computed(() => props.rows.map((row) => (chosen.value.has(row.id) ? { ...row, status: chosen.value.get(row.id)! } : row)));
watch(
    () => props.rows,
    () => {
        if (sending) return;
        chosen.value = new Map();
        taken.clear();
    },
);

/** Sends one change and reloads the rows; returns whether it was saved. */
async function send(url: string, body: Record<string, unknown> = {}, failed = langText('shell.error.network')): Promise<boolean> {
    busy.value = true;
    failure.value = null;
    try {
        const answer = await request<{ errors?: string[] } | string>(url, { method: 'POST', body });
        if (typeof answer === 'object' && answer.errors?.length) throw new Error(answer.errors.join(' '));
        reload();
        return true;
    } catch {
        failure.value = failed;
        reload();
        return false;
    } finally {
        busy.value = false;
    }
}

// Only the state: the vest's note stays as it is. `done` gets the state the server had before, once it takes the new one.
function saveStatus(id: number, status: PackRow['status'], done: (previous: PackRow['status']) => void) {
    chosen.value = new Map(chosen.value).set(id, status);
    sending++;
    queue = queue.then(async () => {
        const previous = taken.get(id) ?? props.rows.find((row) => row.id === id)!.status;
        const ok = await send('/settings/vests', { vest: { [id]: { status } } }, langText('packs.manual.failed'));
        sending--;
        if (ok) {
            taken.set(id, status);
            done(previous);
        } else if (chosen.value.get(id) === status) {
            chosen.value = new Map(chosen.value).set(id, previous);
        }
    });
}

// A refused change leaves "Vrátit" of the one before it.
function manual(id: number, status: PackRow['status']) {
    const row = props.rows.find((one) => one.id === id)!;
    saveStatus(id, status, (previous) => (saved.value = { id, name: name(row), previous }));
}
function undo() {
    const change = saved.value!;
    saved.value = null;
    saveStatus(change.id, change.previous, () => {});
    // Refused: it can be tried again, unless another change has taken its place.
    void queue.then(() => {
        if (taken.get(change.id) !== change.previous) saved.value ??= change;
    });
}

const charged = (id: number) => send(`/settings/packs/${id}/charged`);

const repairing = ref<PackRow | null>(null);
const repairOpen = ref(false);
function repair(id: number) {
    repairing.value = props.rows.find((row) => row.id === id) ?? null;
    repairOpen.value = true;
}
async function saveRepair(value: Repair) {
    if (await send(`/settings/packs/${repairing.value!.id}/repaired`, { ...value })) repairOpen.value = false;
}
</script>

<template>
    <Head :title="langText('packs.title')" />
    <StaffLayout>
        <h1 class="packs-page__title">{{ langText('packs.title') }}</h1>
        <p v-if="system === null" class="packs-page__hint">{{ langText('packs.noAgent') }}</p>
        <template v-else>
            <nav v-if="systems.length > 1" class="packs-page__systems" :aria-label="langText('packs.systems')">
                <Link
                    v-for="one in systems"
                    :key="one.id"
                    class="packs-page__system"
                    :href="`/settings/packs?system=${one.id}`"
                    :aria-current="one.id === system ? 'page' : undefined"
                >
                    {{ one.name }}
                </Link>
            </nav>
            <p class="packs-page__hint">
                {{ langText('packs.contacts.hint') }}
                {{ contactsReadAt === null ? langText('packs.contacts.never') : langText('packs.contacts.readAt', { at: contactsReadAt }) }}
            </p>
            <div class="packs-page__summary">
                <AppBadge v-for="one in summary" :key="one.severity" :tone="one.severity">{{ one.count }} × {{ one.label }}</AppBadge>
            </div>
            <AppPackTable :rows="shown" :levels="levels" :contacts="contacts" @manual="manual" @charged="charged" @repair="repair" />
            <AppThresholdForm
                v-if="levels && thresholds"
                :key="system"
                :charge="thresholds.charge"
                :empty="thresholds.empty"
                :console-level="thresholds.console"
                :busy="busy"
                @save="send('/settings/packs/levels', { ...$event })"
            />
            <AppRepairDialog v-model:open="repairOpen" :name="repairing ? name(repairing) : ''" :today="today" :busy="busy" @save="saveRepair" />
        </template>
        <template #toasts>
            <AppToast v-if="failure" tone="error" :title="langText('shell.error.title')" :message="failure" @close="failure = null" />
            <AppToast
                v-if="saved"
                :key="saved.id"
                tone="success"
                :title="langText('packs.saved.title')"
                :message="langText('packs.saved.message', { name: saved.name })"
                @close="saved = null"
            >
                <template #actions>
                    <AppColorButton outline icon="rotate-left" @click="undo">{{ langText('packs.undo') }}</AppColorButton>
                </template>
            </AppToast>
        </template>
    </StaffLayout>
</template>
