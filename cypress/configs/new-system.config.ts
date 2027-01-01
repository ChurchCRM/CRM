import { defineConfig } from 'cypress'
import { chmodSync, copyFileSync, cpSync, createWriteStream, existsSync, mkdirSync, readdirSync, readFileSync, renameSync, rmSync, symlinkSync, writeFileSync } from 'node:fs'
import { readFile } from 'node:fs/promises'
import { dirname, join, resolve } from 'node:path'
import { pipeline } from 'node:stream/promises'
import { gunzipSync } from 'node:zlib'
import base from './base.config'
import { setupCommonNodeEvents } from './_shared'

const restoreTasks = {
  async 'backup:withPhotoFixtures'(sqlPath: string) {
    const archiver = require('archiver')
    const projectRoot = resolve(__dirname, '../..')
    const archivePath = join(dirname(sqlPath), 'photo-restore.tar.gz')
    const photo = await readFile(resolve(__dirname, '../data/images/people/2.png'))
    const archive = archiver('tar', { gzip: true })
    const backup = await readFile(resolve(projectRoot, sqlPath))
    archive.append(sqlPath.endsWith('.gz') ? gunzipSync(backup) : backup, { name: 'ChurchCRM-Database.sql' })
    archive.glob('**/*', { cwd: join(projectRoot, 'src/Images'), nodir: true }, { prefix: 'Images' })
    archive.append(photo, { name: 'Images/Person/cypress-restore-photo.PNG' })
    archive.append(photo, { name: 'Images/Person/cypress-restore-photo.bin' })
    await Promise.all([
      pipeline(archive, createWriteStream(resolve(projectRoot, archivePath))),
      archive.finalize()
    ])
    return archivePath
  }
}

// A copy of the setup document root served by the same webserver, so a spec can break
// its locale catalog without touching the files every other spec uses (#13091).
// Directories PHP resolves through __DIR__ (setup, Include) are real copies; the rest
// are relative symlinks, which resolve the same way inside the container.
const ISOLATED_SETUP_DIR = 'cypress-isolated-setup'
const srcRoot = resolve(__dirname, '../../src')
const isolatedRoot = join(srcRoot, ISOLATED_SETUP_DIR)
const isolatedCatalog = join(isolatedRoot, 'locale/locales.json')
const isolatedVendor = join(isolatedRoot, 'vendor')
const demoFinance = join(srcRoot, 'admin/demo/finance.json')
const savedDemoFinance = `${demoFinance}.cypress-backup`

const demoImportTasks = {
  'demoImport:hideFinance'() {
    if (!existsSync(savedDemoFinance)) {
      renameSync(demoFinance, savedDemoFinance)
    }
    return null
  },
  'demoImport:restoreFinance'() {
    if (existsSync(savedDemoFinance)) {
      renameSync(savedDemoFinance, demoFinance)
    }
    return null
  },
}

const isolatedSetupTasks = {
  'isolatedSetup:create'() {
    rmSync(isolatedRoot, { recursive: true, force: true })
    mkdirSync(isolatedRoot)
    for (const entry of readdirSync(srcRoot)) {
      if (entry === ISOLATED_SETUP_DIR || entry.startsWith('.') || ['Include', 'index.php', 'locale', 'setup'].includes(entry)) {
        continue
      }
      symlinkSync(join('..', entry), join(isolatedRoot, entry))
    }
    copyFileSync(join(srcRoot, 'index.php'), join(isolatedRoot, 'index.php'))
    // Setup must stay unlocked here even after the shared install wrote Config.php.
    cpSync(join(srcRoot, 'Include'), join(isolatedRoot, 'Include'), {
      recursive: true,
      filter: (source) => !/[\/]Config.php(..*.bak)?$/.test(source),
    })
    cpSync(join(srcRoot, 'setup'), join(isolatedRoot, 'setup'), { recursive: true })
    // The installer stamps RewriteBase for the shared root; this copy lives one folder deeper.
    const htaccess = join(isolatedRoot, 'setup/.htaccess')
    writeFileSync(htaccess, readFileSync(htaccess, 'utf8').replace(/^[ \t]*RewriteBase\b.*$/gm, ''))
    mkdirSync(join(isolatedRoot, 'locale'))
    for (const entry of readdirSync(join(srcRoot, 'locale'))) {
      if (entry !== 'locales.json') {
        symlinkSync(join('../../locale', entry), join(isolatedRoot, 'locale', entry))
      }
    }
    copyFileSync(join(srcRoot, 'locale/locales.json'), isolatedCatalog)
    return ISOLATED_SETUP_DIR
  },
  'isolatedSetup:catalog'(state: 'missing' | 'unreadable' | 'restored') {
    rmSync(isolatedCatalog, { force: true })
    if (state !== 'missing') {
      copyFileSync(join(srcRoot, 'locale/locales.json'), isolatedCatalog)
      chmodSync(isolatedCatalog, state === 'unreadable' ? 0o000 : 0o644)
    }
    return null
  },
  'isolatedSetup:vendor'(state: 'missing' | 'restored') {
    rmSync(isolatedVendor, { force: true })
    if (state === 'restored') {
      symlinkSync('../vendor', isolatedVendor)
    }
    return null
  },
  'isolatedSetup:configExists'() {
    return existsSync(join(isolatedRoot, 'Include/Config.php'))
  },
  'isolatedSetup:remove'() {
    // The PHP server can still be writing into the tree while the removal
    // walks it; retry the race instead of failing the whole suite on it.
    rmSync(isolatedRoot, { recursive: true, force: true, maxRetries: 10, retryDelay: 100 })
    return null
  },
}

// Real server responses for the setup wizard's database diagnostics: an account that may connect to
// any schema (a missing database answers 1049) and one the server refuses outright (an error the
// wizard has no message for). Both are dropped again after the spec.
const SETUP_DB_ACCOUNTS = {
  anyDatabase: { user: 'cypress_setup_any', password: 'changeme' },
  locked: { user: 'cypress_setup_locked', password: 'changeme' },
}

async function openSetupRootConnection() {
  const mysql = require('mysql2/promise')
  return mysql.createConnection({
    host: process.env.DATABASE_HOST || '127.0.0.1',
    port: Number(process.env.DATABASE_PORT || 3308),
    user: 'root',
    password: process.env.MYSQL_ROOT_PASSWORD || 'changeme',
  })
}

const setupDatabaseTasks = {
  async 'setupDb:createAccounts'() {
    const connection = await openSetupRootConnection()
    try {
      for (const { user, password } of Object.values(SETUP_DB_ACCOUNTS)) {
        await connection.query(`DROP USER IF EXISTS '${user}'@'%'`)
        await connection.query(`CREATE USER '${user}'@'%' IDENTIFIED BY '${password}'`)
      }
      const { anyDatabase, locked } = SETUP_DB_ACCOUNTS
      await connection.query(`GRANT ALL PRIVILEGES ON *.* TO '${anyDatabase.user}'@'%'`)
      await connection.query(`ALTER USER '${locked.user}'@'%' ACCOUNT LOCK`)
      return SETUP_DB_ACCOUNTS
    } finally {
      await connection.end()
    }
  },
  async 'setupDb:dropAccounts'() {
    const connection = await openSetupRootConnection()
    try {
      for (const { user } of Object.values(SETUP_DB_ACCOUNTS)) {
        await connection.query(`DROP USER IF EXISTS '${user}'@'%'`)
      }
      return null
    } finally {
      await connection.end()
    }
  },
}

// Breaks the installed app's database the way a host does; each task has a restore pair.
const APP_DB_USER = process.env.MYSQL_USER || 'churchcrm'
const APP_DB_NAME = process.env.MYSQL_DATABASE || 'churchcrm'
let removedVersionRows: Record<string, unknown>[] = []

async function withSetupRoot<T>(run: (connection: any) => Promise<T>) {
  const connection = await openSetupRootConnection()
  try {
    return await run(connection)
  } finally {
    await connection.end()
  }
}

const appDatabaseTasks = {
  'appDb:revokeAccess'() {
    return withSetupRoot(async (connection) => {
      await connection.query(`REVOKE ALL PRIVILEGES ON \`${APP_DB_NAME}\`.* FROM '${APP_DB_USER}'@'%'`)
      await connection.query('FLUSH PRIVILEGES')
      return null
    })
  },
  'appDb:restoreAccess'() {
    return withSetupRoot(async (connection) => {
      await connection.query(`GRANT ALL PRIVILEGES ON \`${APP_DB_NAME}\`.* TO '${APP_DB_USER}'@'%'`)
      await connection.query('FLUSH PRIVILEGES')
      return null
    })
  },
  'appDb:removeVersionRows'() {
    return withSetupRoot(async (connection) => {
      const [rows] = await connection.query(`SELECT * FROM \`${APP_DB_NAME}\`.version_ver`)
      if (rows.length > 0) {
        removedVersionRows = rows
      }
      await connection.query(`DELETE FROM \`${APP_DB_NAME}\`.version_ver`)
      return null
    })
  },
  'appDb:restoreVersionRows'() {
    return withSetupRoot(async (connection) => {
      for (const row of removedVersionRows) {
        await connection.query(`INSERT IGNORE INTO \`${APP_DB_NAME}\`.version_ver SET ?`, row)
      }
      removedVersionRows = []
      return null
    })
  },
}

export default defineConfig({
  ...base,
  allowCypressEnv: false,
  env: {
    ...base.env,
    'db.host': 'database-new-system',
    'db.port': '3306',
    'db.name': 'churchcrm',
    'db.user': 'churchcrm',
    'db.password': 'changeme',
    'admin.api.key': 'ajGwpy8Pdai22XDUpqjC5Ob04v0eG7EGgb4vz2bD2juT8YDmfM',
    'admin.username': 'admin',
    'admin.password': 'changeme',
    'demo.giving.email': 'nancy.hernandez@demo.churchcrm.io',
    'demo.volunteer.email': 'richard.scott2@demo.churchcrm.io',
  },
  // Moving from ChurchInfo refreshes the progress page once per migration file.
  redirectionLimit: 100,
  pageLoadTimeout: 120000,
  defaultCommandTimeout: 60000,
  requestTimeout: 120000,
  responseTimeout: 120000,
  e2e: {
    ...base.e2e,
    baseUrl: process.env.CYPRESS_BASE_URL || 'http://localhost:8081/',
    specPattern: ['cypress/e2e/new-system/**/*.spec.js'],
    setupNodeEvents(on, config) {
      process.env.DATABASE_PORT ||= process.env.DATABASE_NEW_SYSTEM_PORT || '3308';
      if (process.env.SPLIT) {
        const cypressSplit = require('cypress-split');
        cypressSplit(on, config);
      }
      return setupCommonNodeEvents(on, config, { ...restoreTasks, ...isolatedSetupTasks, ...setupDatabaseTasks, ...appDatabaseTasks, ...demoImportTasks });
    }
  }
})
