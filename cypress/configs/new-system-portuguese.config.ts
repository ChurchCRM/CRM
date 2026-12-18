import { defineConfig } from 'cypress'
import base from './new-system.config'

export default defineConfig({
  ...base,
  expose: {
    ...base.expose,
    SETUP_LOCALE: process.env.SETUP_LOCALE || 'pt_BR',
  },
  e2e: {
    ...base.e2e,
    specPattern: ['cypress/e2e/new-system-portuguese/*.spec.js'],
  },
})
