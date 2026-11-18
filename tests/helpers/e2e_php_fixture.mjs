import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { execFileSync } from 'node:child_process';
import { getE2eWebServerEnv, resolveE2eDbName } from '../../scripts/e2e-test-env.mjs';

const __filename = fileURLToPath(import.meta.url);
const __dirname = path.dirname(__filename);
export const repoRoot = path.resolve(__dirname, '../..');
export const runPhpPath = path.join(repoRoot, 'scripts', 'run-php.mjs');

/**
 * Validates that duration is a finite non-negative number.
 *
 * @param {unknown} duration
 * @returns {number}
 */
export function validateDuration(duration) {
  if (typeof duration !== 'number' || !Number.isFinite(duration) || duration < 0) {
    throw new TypeError(`duration must be a finite non-negative number, got: ${duration}`);
  }
  return duration;
}

/**
 * Safely converts any JSON-serializable JS value into a PHP expression that reconstructs the exact value
 * without shell/string interpolation pitfalls ($variables, ${expressions}, backslashes, quotes).
 *
 * @param {unknown} val
 * @returns {string} PHP expression string
 */
export function toPhpValueExpression(val) {
  const jsonStr = JSON.stringify(val);
  if (jsonStr === undefined) {
    throw new Error('toPhpValueExpression: value must be JSON-serializable');
  }
  const b64 = Buffer.from(jsonStr, 'utf8').toString('base64');
  return `json_decode(base64_decode('${b64}'), true, 512, JSON_THROW_ON_ERROR)`;
}

/**
 * Returns a validated environment object for CLI PHP fixture execution.
 * Inherits system environment (PATH, SystemRoot) while enforcing the safe
 * Playwright E2E test database environment. Never mutates process.env.
 *
 * @param {Record<string, string>} [overrides={}]
 * @param {Record<string, string | undefined>} [baseEnv=process.env]
 * @returns {Record<string, string>}
 */
export function getFixtureEnv(overrides = {}, baseEnv = process.env) {
  // Validate DB_NAME safety first (throws if explicit unsafe DB_NAME)
  const safeDbName = resolveE2eDbName({ ...baseEnv, ...overrides });
  const webServerDefaults = getE2eWebServerEnv(overrides, baseEnv);

  const merged = {
    ...baseEnv,
    ...webServerDefaults,
    ...overrides,
    DB_NAME: safeDbName,
  };

  return merged;
}

/**
 * Builds the subprocess arguments for running PHP through run-php.mjs with php.ini.
 *
 * @param {string[]} [phpArgs=[]]
 * @returns {string[]}
 */
export function buildPhpCliArgs(phpArgs = []) {
  return [runPhpPath, '-c', 'php.ini', ...phpArgs];
}

/**
 * Sanitizes sensitive values (like passwords or JWT secrets) from text.
 *
 * @param {string} text
 * @param {string[]} secrets
 * @returns {string}
 */
export function sanitizeSecrets(text, secrets = []) {
  if (!text || typeof text !== 'string') return '';
  let result = text;
  for (const s of secrets) {
    if (typeof s === 'string' && s.length > 0) {
      result = result.split(s).join('[REDACTED]');
    }
  }
  return result;
}

/**
 * Executes arbitrary PHP code in the isolated E2E environment using execFileSync.
 * Only accepts intended env and timeout options.
 *
 * @param {string} phpCode
 * @param {{ env?: Record<string, string>, timeout?: number }} [options={}]
 * @returns {string} stdout from PHP
 */
export function runPhpCode(phpCode, options = {}) {
  const envOverrides = options?.env || {};
  const timeout = typeof options?.timeout === 'number' ? options.timeout : 15000;
  const env = getFixtureEnv(envOverrides);
  const args = buildPhpCliArgs(['-r', phpCode]);

  try {
    return execFileSync(process.execPath, args, {
      cwd: repoRoot,
      env,
      timeout,
      stdio: ['pipe', 'pipe', 'pipe'],
      encoding: 'utf8',
    });
  } catch (err) {
    const secrets = [env.DB_PASS, env.JWT_SECRET].filter(Boolean);
    const rawMsg = err.message || '';
    const rawStderr = err.stderr ? String(err.stderr) : '';
    const rawStdout = err.stdout ? String(err.stdout) : '';

    const sanitizedMsg = sanitizeSecrets(rawMsg, secrets);
    const sanitizedStderr = sanitizeSecrets(rawStderr, secrets);
    const sanitizedStdout = sanitizeSecrets(rawStdout, secrets);

    const error = new Error(
      `PHP fixture execution failed (exit code ${err.status}): ${sanitizedMsg}\n` +
        `Stderr: ${sanitizedStderr.trim()}\n` +
        `Stdout: ${sanitizedStdout.trim()}`
    );
    error.status = err.status;
    error.stderr = sanitizedStderr;
    error.stdout = sanitizedStdout;
    throw error;
  }
}

/**
 * Seeds a show and episode fixture in the test database using safe base64 JSON decoding.
 *
 * @param {{ showId: string, episodeId: string, title?: string, duration?: number, filepath?: string }} fixture
 * @param {{ env?: Record<string, string>, timeout?: number }} [options={}]
 */
export function seedShowAndEpisode({ showId, episodeId, title = 'Test Show', duration = 1400.0, filepath = '/media/test.mp4' }, options = {}) {
  if (typeof showId !== 'string' || !showId) {
    throw new Error('seedShowAndEpisode requires a non-empty string showId');
  }
  if (typeof episodeId !== 'string' || !episodeId) {
    throw new Error('seedShowAndEpisode requires a non-empty string episodeId');
  }
  const validDuration = validateDuration(duration);

  const payload = {
    show: {
      id: showId,
      title: String(title),
      media_type: 'anime',
      type: 'anime',
    },
    episode: {
      id: episodeId,
      show_id: showId,
      season_number: 1,
      episode_number: 1,
      title: String(title),
      filepath: String(filepath),
      duration: validDuration,
    },
  };

  const payloadExpr = toPhpValueExpression(payload);
  const phpCode = `
require_once 'php_backend/db.php';
$fixtureData = ${payloadExpr};
DbHelper::saveShow($fixtureData['show']);
DbHelper::saveEpisode($fixtureData['episode']);
`;
  runPhpCode(phpCode, options);
}

/**
 * Cleans up seeded test show and test user account using safe base64 JSON decoding.
 *
 * @param {{ showId?: string, username?: string }} targets
 * @param {{ env?: Record<string, string>, timeout?: number }} [options={}]
 */
export function cleanupAuthIntegrationFixtures({ showId, username }, options = {}) {
  const payload = {
    showId: showId ? String(showId) : null,
    username: username ? String(username) : null,
  };
  if (!payload.showId && !payload.username) {
    return;
  }
  const payloadExpr = toPhpValueExpression(payload);
  const phpCode = `
require_once 'php_backend/db.php';
$targets = ${payloadExpr};
if (!empty($targets['showId'])) {
    DbHelper::deleteShow($targets['showId']);
}
if (!empty($targets['username'])) {
    DbHelper::deleteUserAccount($targets['username']);
}
`;
  try {
    runPhpCode(phpCode, options);
  } catch (err) {
    console.warn('[E2E Fixture] Warning: cleanup failed:', err.message);
  }
}
