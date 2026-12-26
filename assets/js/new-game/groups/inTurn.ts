/** Tasks run one after another, in the order they were asked for; a failed one does not stop the next. */
export function inTurn() {
    let last: Promise<unknown> = Promise.resolve();
    return function queued<T>(task: () => Promise<T>): Promise<T> {
        const next = last.then(task);
        last = next.catch(() => undefined);
        return next;
    };
}
