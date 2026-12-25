import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import { subscribeHub } from './hub';

class FakeEventSource {
    static readonly CLOSED = 2;
    static made: FakeEventSource[] = [];
    closed = false;
    readyState = 1;
    onopen: (() => void) | null = null;
    onmessage: ((event: MessageEvent<string>) => void) | null = null;
    onerror: (() => void) | null = null;
    constructor(readonly url: string) {
        FakeEventSource.made.push(this);
    }
    close() {
        this.closed = true;
    }
}

const pageEvent = (type: string, persisted: boolean) => Object.assign(new Event(type), { persisted });
const open = () => FakeEventSource.made.filter((source) => !source.closed).length;

beforeEach(() => {
    FakeEventSource.made = [];
    vi.stubGlobal('window', Object.assign(new EventTarget(), { setTimeout, clearTimeout }));
    vi.stubGlobal('EventSource', FakeEventSource);
});
afterEach(() => vi.unstubAllGlobals());

describe('subscribeHub', () => {
    // A page kept for "back" would hold its connection: six such pages and the browser opens no further one to LAC.
    it('gives its connection up while the page is put away, and takes a new one when it comes back', () => {
        const reconnected = vi.fn();
        const stop = subscribeHub('/hub', { message: vi.fn(), reconnected });

        window.dispatchEvent(pageEvent('pagehide', true));
        expect(open()).toBe(0);
        window.dispatchEvent(pageEvent('pageshow', true));
        expect(open()).toBe(1);
        // Events sent meanwhile are lost: the page reloads its state.
        expect(reconnected).toHaveBeenCalledOnce();

        stop();
        window.dispatchEvent(pageEvent('pageshow', true));
        expect(open()).toBe(0);
    });

    it('keeps one connection on the first showing of a page', () => {
        const stop = subscribeHub('/hub', { message: vi.fn() });
        window.dispatchEvent(pageEvent('pageshow', false));
        expect(FakeEventSource.made).toHaveLength(1);
        stop();
    });
});
