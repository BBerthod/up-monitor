// Environment values are read at request time and are never persisted.
export function connectionSettings(config, env = process.env) {
    return {
        token: env.UP_TOKEN ?? config.get('token'),
        baseUrl: (env.UP_URL ?? config.get('baseUrl', 'http://localhost:8000')).replace(/\/+$/, ''),
    }
}
