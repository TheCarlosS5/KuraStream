/**
 * Shared environment and isolation helper for Playwright E2E suites.
 *
 * Ensures test suites never run against non-test databases or reuse
 * arbitrary running servers that could mutate real application data.
 */

export const DEFAULT_E2E_DB_NAME = 'kurastream_test';
export const REUSE_EXISTING_SERVER = false;

/**
 * Resolves the database name for E2E tests.
 *
 * Defaults to 'kurastream_test' if unset or empty.
 * Rejects any explicitly configured DB_NAME that does not end in '_test'.
 * Note: Intentionally ignores any bypasses like KURA_ALLOW_NON_TEST_DB
 * to ensure end-to-end tests remain strictly isolated.
 *
 * @param {Record<string, string | undefined>} [env=process.env]
 * @returns {string} Safe database name ending in '_test'
 */
export function resolveE2eDbName(env = process.env) {
  const raw = env?.DB_NAME;
  if (raw === undefined || raw === null || raw === '') {
    return DEFAULT_E2E_DB_NAME;
  }

  const name = String(raw).trim();
  if (name === '') {
    return DEFAULT_E2E_DB_NAME;
  }

  if (!name.endsWith('_test')) {
    throw new Error(
      `Refusing to run Playwright E2E tests: DB_NAME ("${raw}") must end with "_test" ` +
        `to prevent modifying non-test databases. ` +
        `Point DB_NAME to a throwaway database (default: "${DEFAULT_E2E_DB_NAME}").`
    );
  }

  return name;
}

/**
 * Builds the environment object for the Playwright webServer process.
 *
 * @param {Record<string, string>} [overrides={}]
 * @param {Record<string, string | undefined>} [env=process.env]
 * @returns {Record<string, string>}
 */
export function getE2eWebServerEnv(overrides = {}, env = process.env) {
  const effectiveEnv = { ...env, ...overrides };
  const dbName = resolveE2eDbName(effectiveEnv);

  return {
    KURA_USE_DIST: '0',
    REGISTER_MAX_PER_HOUR: '1000',
    JWT_SECRET: effectiveEnv.JWT_SECRET || 'ephemeral_e2e_jwt_secret_32bytes_min_length!',
    DB_HOST: effectiveEnv.DB_HOST || '127.0.0.1',
    DB_PORT: effectiveEnv.DB_PORT || '3306',
    DB_USER: effectiveEnv.DB_USER || 'kurastream',
    DB_PASS: effectiveEnv.DB_PASS !== undefined ? effectiveEnv.DB_PASS : 'testpassword',
    ...overrides,
    DB_NAME: dbName,
  };
}
