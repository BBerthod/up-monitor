import axios from 'axios'
import Conf from 'conf'
import chalk from 'chalk'
import { connectionSettings } from './configuration.js'

const config = new Conf({ projectName: 'up-cli' })

export function getClient() {
    const { token, baseUrl } = connectionSettings(config)

    if (!token) {
        console.error(chalk.red('Not authenticated. Run: up login <token>'))
        process.exit(1)
    }

    return axios.create({
        baseURL: `${baseUrl}/api`,
        headers: {
            Authorization: `Bearer ${token}`,
            Accept: 'application/json',
        },
    })
}

export function setToken(token) {
    config.set('token', token)
}

export function setBaseUrl(url) {
    config.set('baseUrl', url)
}
