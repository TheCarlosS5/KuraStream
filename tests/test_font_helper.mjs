import assert from 'node:assert/strict';
import {
  buildFontUrl,
  resolveFontEntries
} from '../frontend/js/player/font_helper.js';

console.log('Running Font Helper Unit Tests...');

// 1. buildFontUrl - string filename without ticket
assert.equal(
  buildFontUrl('CustomFont.ttf', { episodeId: 'ep_1' }),
  '/api/episodes/ep_1/fonts/CustomFont.ttf'
);

// 2. buildFontUrl - string filename with ticket
assert.equal(
  buildFontUrl('CustomFont.ttf', { episodeId: 'ep_1', ticket: 'party_tok_1' }),
  '/api/episodes/ep_1/fonts/CustomFont.ttf?ticket=party_tok_1'
);

// 3. buildFontUrl - versioned object url with ticket merging (exactly one '?' and 'v' survives)
assert.equal(
  buildFontUrl({ name: 'CustomFont.ttf', url: '/api/episodes/ep_1/fonts/CustomFont.ttf?v=hash123' }, { episodeId: 'ep_1', ticket: 'party_tok_1' }),
  '/api/episodes/ep_1/fonts/CustomFont.ttf?v=hash123&ticket=party_tok_1'
);

// 4. buildFontUrl - existing ticket is updated, existing params survive
assert.equal(
  buildFontUrl({ name: 'CustomFont.ttf', url: '/api/episodes/ep_1/fonts/CustomFont.ttf?v=hash123&ticket=old_tok' }, { episodeId: 'ep_1', ticket: 'new_tok' }),
  '/api/episodes/ep_1/fonts/CustomFont.ttf?v=hash123&ticket=new_tok'
);

// 5. buildFontUrl - no ticket leaves existing url and params intact
assert.equal(
  buildFontUrl({ name: 'CustomFont.ttf', url: '/api/episodes/ep_1/fonts/CustomFont.ttf?v=hash123' }, { episodeId: 'ep_1' }),
  '/api/episodes/ep_1/fonts/CustomFont.ttf?v=hash123'
);

// 6. buildFontUrl - legacy object without url property
assert.equal(
  buildFontUrl({ name: 'Legacy.ttf' }, { episodeId: 'ep_2', ticket: 'tok' }),
  '/api/episodes/ep_2/fonts/Legacy.ttf?ticket=tok'
);

// 7. buildFontUrl - blob URL is preserved without tickets
assert.equal(
  buildFontUrl('blob:http://localhost:3000/123-456', { episodeId: 'ep_1', ticket: 'party_tok' }),
  'blob:http://localhost:3000/123-456'
);

// 8. buildFontUrl - cross-origin absolute URL does NOT receive capability ticket (no leak)
assert.equal(
  buildFontUrl('https://evil.external.com/font.ttf?foo=bar', { episodeId: 'ep_1', ticket: 'secret_ticket', baseOrigin: 'http://localhost:3000' }),
  'https://evil.external.com/font.ttf?foo=bar'
);

// 9. buildFontUrl - cross-origin protocol-relative URL preserves external origin and does NOT receive capability ticket
assert.equal(
  buildFontUrl('//external.cdn.com/assets/Font.ttf?v=abc', { episodeId: 'ep_1', ticket: 'secret_ticket', baseOrigin: 'http://localhost:3000' }),
  '//external.cdn.com/assets/Font.ttf?v=abc',
  'Protocol-relative external URL must preserve external domain and not leak ticket'
);

// 10. buildFontUrl - same-origin protocol-relative URL receives capability ticket safely
assert.equal(
  buildFontUrl('//localhost:3000/api/episodes/ep_1/fonts/Font.ttf?v=abc', { episodeId: 'ep_1', ticket: 'guest_ticket', baseOrigin: 'http://localhost:3000' }),
  '//localhost:3000/api/episodes/ep_1/fonts/Font.ttf?v=abc&ticket=guest_ticket'
);

// 11. resolveFontEntries - handles arrays, strings, objects, and empty/invalid gracefully
const resolved = resolveFontEntries([
  'Font1.ttf',
  { name: 'Font2.ttf', url: '/api/episodes/ep_1/fonts/Font2.ttf?v=abc' },
  { name: 'Font3.ttf' },
  '//external.cdn.com/Font4.ttf'
], { episodeId: 'ep_1', ticket: 't1', baseOrigin: 'http://localhost:3000' });

assert.deepEqual(resolved, [
  '/api/episodes/ep_1/fonts/Font1.ttf?ticket=t1',
  '/api/episodes/ep_1/fonts/Font2.ttf?v=abc&ticket=t1',
  '/api/episodes/ep_1/fonts/Font3.ttf?ticket=t1',
  '//external.cdn.com/Font4.ttf'
]);

console.log('✓ ALL_FONT_HELPER_TESTS_PASSED');
