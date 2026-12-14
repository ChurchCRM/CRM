import { defineConfig } from 'cypress'
import { createWriteStream } from 'node:fs'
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
    'admin.username': 'admin',
    'admin.password': 'changeme',
    'demo.giving.email': 'nancy.hernandez@demo.churchcrm.io',
    'demo.volunteer.email': 'richard.scott2@demo.churchcrm.io',
    'demo.portal.code': '121040',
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
      return setupCommonNodeEvents(on, config, restoreTasks);
    }
  }
})
