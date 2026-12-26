/**
 * The live game of the system for the operator's panel: the agent's connection, read every 5 s, and the feed of the
 * game, read as the hub says it changed (and every few seconds besides).
 */
import { subscribeHub } from '@/includes/hub';
import { PollingLiveSource, type LiveSnapshot } from '@/includes/liveFeed';
import { request } from '@/utils/http';
import { computed, getCurrentScope, onScopeDispose, ref, shallowRef } from 'vue';

const AGENTS_EVERY_MS = 5000;

/** What `GET /api/agents` says of one system. */
interface AgentState {
    system: { id: number };
    state: 'none' | 'offline' | 'online';
    agent: string | null;
}

/** The feed's topic on the same hub as the arena's events (`LiveUpdate::topic()`). */
function liveTopic(eventsUrl: string, systemId: number): string {
    const url = new URL(eventsUrl, window.location.href);
    url.searchParams.set('match', `lac/live/${systemId}`);
    return url.toString();
}

/**
 * @param eventsUrl The `shell.eventsUrl` prop; empty without a hub.
 */
export function useLivePanel(systemId: number, eventsUrl: string) {
    const agent = shallowRef<AgentState | null>(null);
    const snapshot = shallowRef<LiveSnapshot | null>(null);
    const failed = ref(false);
    let source: PollingLiveSource | null = null;
    let unsubscribe: (() => void) | null = null;
    let gone = false;

    /** A system without an agent has no feed: it is read only once an agent is registered for it. */
    function start(): void {
        if (source !== null || gone) return;
        const feed = new PollingLiveSource(systemId, { intervalMs: 2000, withHits: false, pauseWhenHidden: true, full: true });
        source = feed;
        feed.start(
            (next) => {
                snapshot.value = next;
                failed.value = false;
            },
            () => (failed.value = true),
        );
        if (eventsUrl !== '') {
            unsubscribe = subscribeHub(liveTopic(eventsUrl, systemId), {
                message: () => feed.pushed(),
                reconnected: () => feed.refresh(),
            });
        }
    }

    async function loadAgents(): Promise<void> {
        if (document.hidden) return;
        try {
            const { agents } = await request<{ agents: AgentState[] }>('/api/agents');
            agent.value = agents.find((candidate) => candidate.system.id === systemId) ?? null;
            if (agent.value !== null && agent.value.state !== 'none') start();
        } catch {
            // The live read reports a broken connection; the connection state keeps its last value.
        }
    }

    const timer = window.setInterval(() => void loadAgents(), AGENTS_EVERY_MS);
    if (getCurrentScope()) {
        onScopeDispose(() => {
            gone = true;
            window.clearInterval(timer);
            unsubscribe?.();
            source?.stop();
        });
    }
    void loadAgents();

    const agentState = computed(() => (failed.value ? ('failed' as const) : (agent.value?.state ?? 'none')));
    const agentName = computed(() => agent.value?.agent ?? '');

    return { agentState, agentName, snapshot };
}
