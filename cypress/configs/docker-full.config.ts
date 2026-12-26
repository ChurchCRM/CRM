import { defineConfig } from 'cypress'

import docker from './docker.config'

// Specs that call live external services on purpose, such as the geocoders. They run
// on the full CI tier only (scripts/ci/test-tiers.js).
export default defineConfig({
  ...docker,
  e2e: {
    ...docker.e2e,
    specPattern: ['cypress/e2e/full/**/*.spec.js'],
  },
})
