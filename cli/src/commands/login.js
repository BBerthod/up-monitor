import chalk from 'chalk'
import { setToken, setBaseUrl } from '../api.js'

export function login(token, options = {}) {
    if (options.url) setBaseUrl(options.url)
    setToken(token)
    console.log(chalk.green('Token saved successfully.'))
}
