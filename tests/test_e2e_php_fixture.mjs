import assert from 'node:assert/strict';
import {
  getFixtureEnv,
  buildPhpCliArgs,
  sanitizeSecrets,
  runPhpCode,
  toPhpValueExpression,
  validateDuration,
  runPhpPath,
} from './helpers/e2e_php_fixture.mjs';

console.log('Running focused E2E PHP fixture helper unit tests...');

// 1. Path and CLI argument generation
assert.ok(runPhpPath.endsWith('run-php.mjs'), 'runPhpPath points to run-php.mjs');
const cliArgs = buildPhpCliArgs(['-r', 'echo "hello";']);
assert.deepEqual(cliArgs, [runPhpPath, '-c', 'php.ini', '-r', 'echo "hello";']);

// 2. Default environment with empty base env resolves to safe 'kurastream_test'
const emptyBaseEnv = getFixtureEnv({}, {});
assert.equal(emptyBaseEnv.DB_NAME, 'kurastream_test', 'Default DB_NAME for empty base env must be kurastream_test');

// 3. Environment with caller DB_NAME (e.g. kurastream_audit_test) is preserved if it ends with _test
const callerDb = process.env.DB_NAME;
const liveEnv = getFixtureEnv();
assert.ok(liveEnv.DB_NAME.endsWith('_test'), `DB_NAME must end with _test, got: ${liveEnv.DB_NAME}`);
if (callerDb) {
  assert.equal(liveEnv.DB_NAME, callerDb, 'Caller DB_NAME must be preserved when ending in _test');
}

// 4. Explicit safe DB_NAME override is respected
const customSafeEnv = getFixtureEnv({ DB_NAME: 'custom_e2e_test' }, {});
assert.equal(customSafeEnv.DB_NAME, 'custom_e2e_test');

// 5. Explicit unsafe DB_NAME is strictly rejected
assert.throws(
  () => getFixtureEnv({ DB_NAME: 'kurastream' }, {}),
  /must end with "_test"/,
  'Unsafe DB_NAME "kurastream" must be rejected'
);
assert.throws(
  () => getFixtureEnv({ DB_NAME: 'production_database' }, {}),
  /must end with "_test"/,
  'Unsafe DB_NAME "production_database" must be rejected'
);

// 6. Parent process.env is never mutated
const originalDbName = process.env.DB_NAME;
const originalJwt = process.env.JWT_SECRET;
getFixtureEnv({ DB_NAME: 'temporary_test', JWT_SECRET: 'temp_secret_12345678901234567890' });
assert.equal(process.env.DB_NAME, originalDbName, 'process.env.DB_NAME was mutated');
assert.equal(process.env.JWT_SECRET, originalJwt, 'process.env.JWT_SECRET was mutated');

// 7. Secret sanitization
const secretText = 'Connection failed: password=superSecretPassword123 & jwt=jwtSecretTokenXYZ';
const sanitized = sanitizeSecrets(secretText, ['superSecretPassword123', 'jwtSecretTokenXYZ']);
assert.ok(!sanitized.includes('superSecretPassword123'), 'Raw password leaked');
assert.ok(!sanitized.includes('jwtSecretTokenXYZ'), 'Raw JWT secret leaked');
assert.ok(sanitized.includes('[REDACTED]'), 'Secret not replaced with [REDACTED]');

// 8. Duration validation: allows finite non-negative numbers, rejects malicious code & invalid types
assert.equal(validateDuration(1400.0), 1400.0);
assert.equal(validateDuration(0), 0);
assert.equal(validateDuration(12.34), 12.34);
assert.throws(() => validateDuration('1400; system("id");'), /duration must be a finite non-negative number/);
assert.throws(() => validateDuration('1400'), /duration must be a finite non-negative number/);
assert.throws(() => validateDuration(NaN), /duration must be a finite non-negative number/);
assert.throws(() => validateDuration(Infinity), /duration must be a finite non-negative number/);
assert.throws(() => validateDuration(-1), /duration must be a finite non-negative number/);
assert.throws(() => validateDuration(null), /duration must be a finite non-negative number/);
assert.throws(() => validateDuration(undefined), /duration must be a finite non-negative number/);

// 9. PHP-boundary round-tripping WITHOUT hitting a real DB
// Tests quotes, backslashes, $literal, ${...}, newlines, tabs, Unicode, and nested structures
const trickyData = {
  quotes: `Single ' and double " quotes with 'nested' and "quoted" parts`,
  backslashes: `C:\\Users\\Admin\\Desktop\\KuraStream\\tests\\file.mkv and \\\\\\`,
  phpVar: `$GLOBALS and $secret and $env and $_SERVER['test']`,
  phpExpr: `\${expression} and {$complex['expr']} and "\${danger}"`,
  newlines: "Line 1\r\nLine 2\nLine 3\tTabbed\0NotNulInJson",
  unicode: '日本語テスト / 鬼滅の刃 / Ep 01 #1 / 🎉🚀🔥',
  symbols: '<script>alert("xss")</script> & " \' / \\ %20 # ? =',
  nested: {
    duration: 1400.5,
    flag: true,
    empty: null,
    list: [1, 'two', { three: 3 }],
  },
};

const phpExpr = toPhpValueExpression(trickyData);
const phpCode = `echo json_encode(${phpExpr}, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);`;
const phpStdout = runPhpCode(phpCode);
const decoded = JSON.parse(phpStdout.trim());
assert.deepEqual(decoded, trickyData, 'PHP boundary must round-trip tricky data without alteration');

// 10. Subprocess execution failure sanitizes secrets
try {
  runPhpCode('fwrite(STDERR, "secret password is: " . getenv("DB_PASS") . "\\n"); exit(1);', {
    env: { DB_PASS: 'topSecretDbPass1234' },
  });
  assert.fail('Should have thrown on non-zero exit code');
} catch (err) {
  assert.ok(!err.message.includes('topSecretDbPass1234'), 'Error message must not leak DB_PASS');
  assert.ok(err.message.includes('[REDACTED]'), 'Error message must redact DB_PASS');
}

console.log('✓ All E2E PHP fixture helper unit tests passed successfully!');
