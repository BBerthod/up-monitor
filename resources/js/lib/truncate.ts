const SEPARATORS = '-_./:'

/**
 * Splits a name in two so a narrow box can ellipsise the head and still show the tail: services of
 * one project share their prefix and differ at the end (`app-example-29`, `app-example-x7k2pq`).
 * The tail is the last `tail` characters, widened to start right after a separator when one sits
 * within `maxTail` characters of the end, so a word is not cut in two.
 */
export function splitName(name: string, tail = 6, maxTail = 12): { head: string; tail: string } {
    if (name.length <= tail) return { head: '', tail: name }
    let start = name.length - tail
    const floor = Math.max(1, name.length - maxTail)
    for (let i = start; i >= floor; i -= 1) {
        if (SEPARATORS.includes(name[i - 1])) {
            start = i
            break
        }
    }
    return { head: name.slice(0, start), tail: name.slice(start) }
}
