import { defineConfig } from 'cypress'
import { verifyDownloadTasks } from 'cy-verify-downloads';
import { registerRowCountGuard } from './row-count-guard';
import { dbTasks, mailTasks, shellTasks, pluginFixtureTasks, exposeMailpitUrl, trackCurrentSpec, recordFlakyTests } from './_shared'

import base from './base.config'

/**
 * Cypress config for the admin UI test suite (cypress/e2e/ui-admin/).
 *
 * Admin specs are the heaviest in the project (system-upgrade, church-info,
 * user-editor, etc.) and are split from the main UI suite so CI can run them
 * in a dedicated parallel matrix leg, shortening the wall-clock time of the
 * main UI leg.
 *
 * npm run test:ui-admin
 * CI job: test-type.name == "admin-ui" in test-root / test-subdir matrices
 */
export default defineConfig({
  chromeWebSecurity: false,
  video: false,
  videosFolder: 'cypress/videos',
  screenshotOnRunFailure: true,
  screenshotsFolder: 'cypress/screenshots',
  pageLoadTimeout: 30000,
  defaultCommandTimeout: 5000,
  requestTimeout: 15000,
  viewportHeight: 1080,
  viewportWidth: 1920,
  projectId: 'n4qnyb',
  allowCypressEnv: false,
  env: {
    'admin.api.key': 'ajGwpy8Pdai22XDUpqjC5Ob04v0eG7EGgb4vz2bD2juT8YDmfM',
    'user.api.key': 'JZJApQ9XOnF7nvupWZlTWBRrqMtHE9eNcWBTUzEWGqL4Sdqp6C',
    'nofinance.api.key': 'judithMatthewsEditRecordsNoNotesApiKey1234',
    'finance.only.api.key': 'financeOnlyApiKeyForTesting12345678901234',
    'finance.only.username': 'grace.financeonly@example.com',
    'finance.only.password': 'changeme',
    'coreadmin.api.key': 'coreAdministratorApiKeyForTesting12345678',
    'coreadmin.username': 'cory.coreadmin@example.com',
    'coreadmin.password': 'changeme',
    'managegroups.only.api.key': 'manageGroupsOnlyApiKeyForTesting12345678901',
    'managegroups.only.username': 'kyle.kioskonly@example.com',
    'managegroups.only.password': 'changeme',
    'nofundraiser.api.key': 'financeNoFundraiserApiKeyForTesting12345',
    'nofundraiser.username': 'finance.nofundraiser',
    'nofundraiser.password': 'changeme',
    'noperm.api.key': 'noPermUserApiKeyForTesting123456789012345678',
    'plainauth.api.key': 'plainAuthReadOnlyApiKeyForTesting12345678901',
    'editrecords.api.key': 'judithMatthewsEditRecordsNoNotesApiKey1234',
    'teamleader.api.key': 'teamLeaderApiKeyForTesting1234567890123456',
    'deceased.api.key': 'deceasedUserApiKeyForTesting1234567890123',
    'inactive.api.key': 'inactiveUserApiKeyForTesting1234567890123',
    'admin.username': 'admin',
    'admin.password': 'changeme',
    'locale.admin.id': 906,
    'locale.admin.username': 'locale-admin@churchcrm.test',
    'locale.admin.password': 'changeme',
    'locale.admin.api.key': 'localeAdminApiKeyForTesting1234567890',
    'standard.username': 'tony.wade@example.com',
    'standard.password': 'basicjoe',
    'nofinance.username': 'judith.matthews@example.com',
    'nofinance.password': 'noMoney$',
    'adminnofinance.api.key': 'adminNoFinanceApiKeyForTesting12345678901',
    'adminnofinance.username': 'ada.admin.nofinance@example.com',
    'adminnofinance.password': 'changeme',
    'allbutfinance.api.key': 'allButFinanceApiKeyForTesting123456789012',
    'allbutfinance.username': 'owen.allbutfinance@example.com',
    'allbutfinance.password': 'changeme',
  },
  retries: { runMode: 1, openMode: 0 },
  numTestsKeptInMemory: 0,
  // before:spec fires in `cypress open` too, so the database tasks know their caller.
  experimentalInteractiveRunEvents: true,
  e2e: {
    ...base.e2e,
    // Admin UI specs live here; the main UI suite (docker.config.ts) excludes
    // this directory so both suites can run as parallel CI matrix legs.
    specPattern: ['cypress/e2e/ui-admin/**/*.spec.js'],
    setupNodeEvents(on, config) {
      // Narrows specPattern to this shard when CI sets SPLIT / SPLIT_INDEX (scripts/ci/shard-specs.js).
      require('../../scripts/ci/shard-specs').applyShard(config);
      const installLogsPrinter = require('cypress-terminal-report/src/installLogsPrinter');
      installLogsPrinter(on, {
        outputRoot: 'cypress/logs',
        outputTarget: {
          'cypress-terminal-report.txt': 'txt',
          'cypress-terminal-report.json': 'json'
        },
        printLogsToConsole: 'onFail',
        printLogsToFile: 'always'
      });
      // dbTasks adds db:query, the direct-MySQL task specs use to assert what has
      // no HTTP surface (#9705); mailTasks adds the Mailpit reads (#9710).
      on('task', { ...verifyDownloadTasks, ...dbTasks, ...mailTasks, ...shellTasks, ...pluginFixtureTasks });
      exposeMailpitUrl(config);
      // Test-database drift guard (#9769) — read-only row counts, plus the
      // env flag cypress/support/e2e.js checks before arming the guard.
      registerRowCountGuard(on, config);
      // db:query and db:upgradeBlock answer only the files cypress/db-access.json lists (#10377).
      trackCurrentSpec(on);
      recordFlakyTests(on);
      on('before:browser:launch', (browser, launchOptions) => {
        if (browser.name === 'chrome') {
          launchOptions.args.push('--disable-dev-shm-usage');
        }
        return launchOptions;
      });
      return config;
    },
    baseUrl: process.env.CYPRESS_BASE_URL || 'http://localhost/',
  },
})
