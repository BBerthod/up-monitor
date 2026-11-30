// Minimal typings for the two Node built-ins used by the *.test.ts files, so the
// project type-check passes without adding @types/node.
declare module 'node:test' {
    export function describe(name: string, fn: () => void): void
    export function test(name: string, fn: () => void | Promise<void>): void
}

declare module 'node:assert/strict' {
    interface Assert {
        equal(actual: unknown, expected: unknown, message?: string): void
        notEqual(actual: unknown, expected: unknown, message?: string): void
        deepEqual(actual: unknown, expected: unknown, message?: string): void
        ok(value: unknown, message?: string): void
        match(actual: string, pattern: RegExp, message?: string): void
    }
    const assert: Assert
    export default assert
}
