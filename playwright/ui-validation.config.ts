import { defineConfig, devices } from '@playwright/test';
import path from 'node:path';

import sharedConfig from './playwright.config';

const scratch = process.env.UI_VALIDATION_SCRATCH;
if (!scratch || process.env.CI || process.env.GITHUB_ACTIONS) {
  throw new Error('Run UI validation with npm run ui:validate on the designated review machine.');
}

export default defineConfig({
  ...sharedConfig,
  testMatch: /ui-validation\.spec\.ts$/,
  outputDir: path.join(scratch, 'captures'),
  reporter: 'list',
  projects: undefined,
  use: {
    ...devices['Desktop Chrome'],
    ...sharedConfig.use,
    channel: process.env.BROWSER_CHANNEL || undefined,
    screenshot: 'off',
    trace: 'off',
  },
});
