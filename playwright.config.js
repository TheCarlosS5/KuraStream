import { defineConfig, devices } from '@playwright/test';
import { getE2eWebServerEnv, REUSE_EXISTING_SERVER } from './scripts/e2e-test-env.mjs';

export default defineConfig({
  testDir: './tests/e2e',
  timeout: 30000,
  expect: {
    timeout: 5000,
  },
  fullyParallel: false,
  workers: 1,
  use: {
    baseURL: 'http://127.0.0.1:3000',
    trace: 'on-first-retry',
    serviceWorkers: 'block',
  },
  projects: [
    {
      name: 'chromium',
      use: { ...devices['Desktop Chrome'] },
    },
    {
      name: 'mobile',
      use: { ...devices['Pixel 5'] },
    },
  ],
  webServer: {
    command: 'node scripts/run-php.mjs -d upload_max_filesize=4096M -d post_max_size=4096M -d memory_limit=512M -d max_execution_time=600 -d max_input_time=600 -c php.ini -S 127.0.0.1:3000 php_backend/router.php',
    url: 'http://127.0.0.1:3000',
    reuseExistingServer: REUSE_EXISTING_SERVER,
    timeout: 30000,
    stdout: 'pipe',
    stderr: 'pipe',
    env: getE2eWebServerEnv({
      KURA_USE_DIST: '0',
    }),
  },
});
