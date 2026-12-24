#!/usr/bin/env node

import { program } from 'commander'
const login = async (...args) => (await import('../src/commands/login.js')).login(...args)
const add = async (...args) => (await import('../src/commands/add.js')).add(...args)
const list = async (...args) => (await import('../src/commands/list.js')).list(...args)
const status = async (...args) => (await import('../src/commands/status.js')).status(...args)
const rm = async (...args) => (await import('../src/commands/rm.js')).rm(...args)
const pause = async (...args) => (await import('../src/commands/pause.js')).pause(...args)
import { registerSeo } from '../src/commands/seo.js'
const getClient = async () => (await import('../src/api.js')).getClient()

program
    .name('up')
    .description('CLI for Up - uptime monitoring')
    .version('0.1.0')

program
    .command('login <token>')
    .description('Store API token for authentication')
    .option('--url <baseUrl>', 'API base URL (without /api)')
    .action(login)

program
    .command('add <url>')
    .description('Create a new monitor')
    .option('-n, --name <name>', 'Monitor name')
    .option('-i, --interval <minutes>', 'Check interval in minutes', '5')
    .action(add)

program
    .command('list')
    .description('List all monitors')
    .action(list)

program
    .command('status [id]')
    .description('Show monitor status')
    .action(status)

program
    .command('rm <id>')
    .description('Delete a monitor')
    .action(rm)

program
    .command('pause <id>')
    .description('Pause a monitor')
    .action(pause)

program
    .command('resume <id>')
    .description('Resume a paused monitor')
    .action((id) => pause(id, true))

registerSeo(program, {
    getClient,
    stdout: message => console.log(message),
    stderr: message => console.error(message),
    fail: () => { process.exitCode = 1 },
})

await program.parseAsync()
