import { defineConfig } from 'cypress'

import docker from './docker.config'

// Full-CI-only specs (cypress/e2e/full/): suites that call live external
// services on purpose, such as the geocoder provider chain (#14031). They run
// only in build-test-full.yml, never in quick CI. docker.config.ts also
// matches api/** and ui/**, so this config narrows specPattern to full/**.
export default defineConfig({
  ...docker,
  e2e: {
    ...docker.e2e,
    specPattern: ['cypress/e2e/full/**/*.spec.js'],
  },
})
