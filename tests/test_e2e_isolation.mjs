import test from 'node:test';
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import {
  DEFAULT_E2E_DB_NAME,
  REUSE_EXISTING_SERVER,
  resolveE2eDbName,
  getE2eWebServerEnv,
} from '../scripts/e2e-test-env.mjs';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const workspaceRoot = path.resolve(__dirname, '..');

/**
 * Spawns a child Node process that imports a Playwright config file in an isolated environment.
 * Verifies that configs can be loaded and validated without starting servers or hitting databases.
 *
 * @param {string} configFile Relative path to config file (e.g. 'playwright.config.js')
 * @param {Record<string, string | undefined>} [envOverrides={}] Custom environment variables
 * @returns {import('node:child_process').SpawnSyncReturns<string>}
 */
function loadConfigInSubprocess(configFile, envOverrides = {}) {
  const isolatedEnv = {};
  for (const [key, val] of Object.entries(process.env)) {
    const upper = key.toUpperCase();
    if (!upper.startsWith('DB_') && !upper.startsWith('KURA_') && upper !== 'CI') {
      isolatedEnv[key] = val;
    }
  }

  for (const [key, val] of Object.entries(envOverrides)) {
    if (val === undefined) {
      delete isolatedEnv[key];
    } else {
      isolatedEnv[key] = val;
    }
  }

  const script = [
    `import config from './${configFile}';`,
    `console.log(JSON.stringify({`,
    `  dbName: config.webServer?.env?.DB_NAME,`,
    `  reuseExistingServer: config.webServer?.reuseExistingServer,`,
    `  useDist: config.webServer?.env?.KURA_USE_DIST,`,
    `}));`,
  ].join('\n');

  return spawnSync(process.execPath, ['--input-type=module', '-e', script], {
    cwd: workspaceRoot,
    env: isolatedEnv,
    encoding: 'utf8',
  });
}

// -----------------------------------------------------------------------------
// Unit tests for scripts/e2e-test-env.mjs
// -----------------------------------------------------------------------------

test('resolveE2eDbName defaults to kurastream_test when unset or empty', () => {
  assert.equal(REUSE_EXISTING_SERVER, false);
  assert.equal(resolveE2eDbName({}), DEFAULT_E2E_DB_NAME);
  assert.equal(resolveE2eDbName({ DB_NAME: '' }), DEFAULT_E2E_DB_NAME);
  assert.equal(resolveE2eDbName({ DB_NAME: '   ' }), DEFAULT_E2E_DB_NAME);
  assert.equal(DEFAULT_E2E_DB_NAME.endsWith('_test'), true);
});

test('resolveE2eDbName accepts explicit databases ending in _test', () => {
  assert.equal(resolveE2eDbName({ DB_NAME: 'kurastream_test' }), 'kurastream_test');
  assert.equal(resolveE2eDbName({ DB_NAME: 'kura_e2e_ci_test' }), 'kura_e2e_ci_test');
  assert.equal(resolveE2eDbName({ DB_NAME: 'custom_temp_test  ' }), 'custom_temp_test');
});

test('resolveE2eDbName rejects unsafe database names not ending in _test', () => {
  const unsafeNames = ['kurastream', 'production', 'kura_prod', 'test', 'kurastream_testing', 'kurastream_test_backup'];
  for (const name of unsafeNames) {
    assert.throws(
      () => resolveE2eDbName({ DB_NAME: name }),
      (err) => {
        assert.ok(err instanceof Error);
        assert.match(err.message, /must end with "_test"/);
        assert.match(err.message, new RegExp(name));
        return true;
      },
      `Should have rejected unsafe name "${name}"`
    );
  }
});

test('resolveE2eDbName refuses KURA_ALLOW_NON_TEST_DB bypass escape', () => {
  assert.throws(
    () => resolveE2eDbName({ DB_NAME: 'kurastream', KURA_ALLOW_NON_TEST_DB: '1' }),
    /must end with "_test"/
  );
  assert.throws(
    () => resolveE2eDbName({ DB_NAME: 'production', KURA_ALLOW_NON_TEST_DB: 'true' }),
    /must end with "_test"/
  );
});

test('getE2eWebServerEnv builds full environment and validates database name', () => {
  const env = getE2eWebServerEnv({ KURA_USE_DIST: '0' }, { DB_NAME: 'custom_test' });
  assert.equal(env.DB_NAME, 'custom_test');
  assert.equal(env.KURA_USE_DIST, '0');
  assert.equal(env.REGISTER_MAX_PER_HOUR, '1000');
  assert.equal(env.DB_HOST, '127.0.0.1');
  assert.equal(env.DB_PORT, '3306');
  assert.equal(env.DB_USER, 'kurastream');
  assert.equal(env.DB_PASS, 'testpassword');

  // Overriding with an unsafe DB_NAME must throw
  assert.throws(
    () => getE2eWebServerEnv({ DB_NAME: 'unsafe_db' }),
    /must end with "_test"/
  );
});

test('calling resolveE2eDbName has no side effects on process.env', () => {
  const originalDb = process.env.DB_NAME;
  const beforeKeys = Object.keys(process.env).sort();
  resolveE2eDbName({ DB_NAME: 'temporary_test' });
  const afterKeys = Object.keys(process.env).sort();
  assert.equal(process.env.DB_NAME, originalDb);
  assert.deepEqual(afterKeys, beforeKeys);
});

// -----------------------------------------------------------------------------
// Subprocess isolation tests for playwright.config.js (source suite)
// -----------------------------------------------------------------------------

test('playwright.config.js: safe default database ending in _test when DB_NAME unset', () => {
  const res = loadConfigInSubprocess('playwright.config.js', {});
  assert.equal(res.status, 0, `Subprocess failed: ${res.stderr}`);
  const config = JSON.parse(res.stdout);
  assert.equal(config.dbName, 'kurastream_test');
  assert.ok(config.dbName.endsWith('_test'), 'Default DB_NAME must end in _test');
  assert.equal(config.reuseExistingServer, false);
  assert.equal(config.useDist, '0');
});

test('playwright.config.js: no server reuse even outside CI', () => {
  const res = loadConfigInSubprocess('playwright.config.js', { CI: undefined });
  assert.equal(res.status, 0, `Subprocess failed: ${res.stderr}`);
  const config = JSON.parse(res.stdout);
  assert.equal(config.reuseExistingServer, false, 'Must never reuse running servers outside CI');
});

test('playwright.config.js: accepts explicitly configured _test database', () => {
  const res = loadConfigInSubprocess('playwright.config.js', { DB_NAME: 'custom_e2e_suite_test' });
  assert.equal(res.status, 0, `Subprocess failed: ${res.stderr}`);
  const config = JSON.parse(res.stdout);
  assert.equal(config.dbName, 'custom_e2e_suite_test');
});

test('playwright.config.js: rejects explicit non-_test DB_NAME before starting server or tests', () => {
  const unsafeNames = ['kurastream', 'production', 'kura_db', 'kurastream_testing'];
  for (const name of unsafeNames) {
    const res = loadConfigInSubprocess('playwright.config.js', { DB_NAME: name });
    assert.notEqual(res.status, 0, `Config load should have failed for DB_NAME=${name}`);
    assert.match(res.stderr, /must end with "_test"/);
    assert.match(res.stderr, new RegExp(name));
  }
});

test('playwright.config.js: rejects KURA_ALLOW_NON_TEST_DB escape', () => {
  const res = loadConfigInSubprocess('playwright.config.js', {
    DB_NAME: 'kurastream',
    KURA_ALLOW_NON_TEST_DB: '1',
  });
  assert.notEqual(res.status, 0, 'Config load must refuse escape with non-_test DB');
  assert.match(res.stderr, /must end with "_test"/);
});

// -----------------------------------------------------------------------------
// Subprocess isolation tests for playwright.dist.config.js (built suite)
// -----------------------------------------------------------------------------

test('playwright.dist.config.js: safe default database ending in _test when DB_NAME unset', () => {
  const res = loadConfigInSubprocess('playwright.dist.config.js', {});
  assert.equal(res.status, 0, `Subprocess failed: ${res.stderr}`);
  const config = JSON.parse(res.stdout);
  assert.equal(config.dbName, 'kurastream_test');
  assert.ok(config.dbName.endsWith('_test'), 'Default DB_NAME must end in _test');
  assert.equal(config.reuseExistingServer, false);
  assert.equal(config.useDist, '1');
});

test('playwright.dist.config.js: no server reuse', () => {
  const res = loadConfigInSubprocess('playwright.dist.config.js', { CI: undefined });
  assert.equal(res.status, 0, `Subprocess failed: ${res.stderr}`);
  const config = JSON.parse(res.stdout);
  assert.equal(config.reuseExistingServer, false);
});

test('playwright.dist.config.js: accepts explicitly configured _test database', () => {
  const res = loadConfigInSubprocess('playwright.dist.config.js', { DB_NAME: 'dist_custom_test' });
  assert.equal(res.status, 0, `Subprocess failed: ${res.stderr}`);
  const config = JSON.parse(res.stdout);
  assert.equal(config.dbName, 'dist_custom_test');
});

test('playwright.dist.config.js: rejects explicit non-_test DB_NAME before starting server or tests', () => {
  const unsafeNames = ['kurastream', 'production', 'kura_db', 'kurastream_testing'];
  for (const name of unsafeNames) {
    const res = loadConfigInSubprocess('playwright.dist.config.js', { DB_NAME: name });
    assert.notEqual(res.status, 0, `Dist config load should have failed for DB_NAME=${name}`);
    assert.match(res.stderr, /must end with "_test"/);
    assert.match(res.stderr, new RegExp(name));
  }
});

test('playwright.dist.config.js: rejects KURA_ALLOW_NON_TEST_DB escape', () => {
  const res = loadConfigInSubprocess('playwright.dist.config.js', {
    DB_NAME: 'kurastream',
    KURA_ALLOW_NON_TEST_DB: '1',
  });
  assert.notEqual(res.status, 0, 'Dist config load must refuse escape with non-_test DB');
  assert.match(res.stderr, /must end with "_test"/);
});
