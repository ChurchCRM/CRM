import { defineConfig } from 'cypress'
import { setupCommonNodeEvents } from './_shared'

export default defineConfig({
  chromeWebSecurity: false,
  video: false,
  videosFolder: 'cypress/videos',
  screenshotOnRunFailure: true,
  screenshotsFolder: 'cypress/screenshots',
  pageLoadTimeout: 30000,
  defaultCommandTimeout: 30000,
  requestTimeout: 15000,
  viewportHeight: 1080,
  viewportWidth: 1920,
  projectId: 'n4qnyb',
  allowCypressEnv: false,
  env: {},
  retries: 0,
  numTestsKeptInMemory: 0,
  e2e: {
    setupNodeEvents(on, config) {
      return setupCommonNodeEvents(on, config);
    },
    // default baseUrl can be overridden by CYPRESS_BASE_URL env var
    baseUrl: process.env.CYPRESS_BASE_URL || 'http://localhost/',
    // Block third-party hosts so browser requests fail fast instead of waiting on external networks.
    blockHosts: [
      '*.i.posthog.com',
      'gravatar.com',
      '*.gravatar.com',
      'tile.openstreetmap.org',
      '*.tile.openstreetmap.org',
      'fonts.googleapis.com',
      'fonts.gstatic.com',
    ],
    // cypress/e2e/new-system/** is intentionally excluded — those specs
    // cover the first-run setup wizard, demo-data import, backup/restore,
    // and destructive system reset. They are expensive (~3 minutes wall
    // time), mutate global state, and must run against a clean DB. They
    // live in cypress/configs/new-system.config.ts and are run via a
    // dedicated scheduled / manual job, not on every PR.
    specPattern: [
      'cypress/e2e/api/**/*.spec.js',
      'cypress/e2e/ui/**/*.spec.js'
    ]
  }
})
