import { chromium } from '@playwright/test';
import assert from 'node:assert/strict';
import { readFileSync, writeFileSync, utimesSync } from 'node:fs';
import { execFileSync } from 'node:child_process';

const {
  FONT_PROBE_BASE: base,
  FONT_PROBE_TOKEN: token,
  FONT_PROBE_EP: episode,
  FONT_PROBE_FILE: video,
  FONT_PROBE_FONT: font,
  FONT_PROBE_FFMPEG: ffmpeg,
  FONT_PROBE_OUT: outFile
} = process.env;

const browser = await chromium.launch();
try {
  const context = await browser.newContext();
  const page = await context.newPage();
  await page.goto(base + '/offline.html');

  const read = () => page.evaluate(async ({ token, episode }) => {
    const headers = { Authorization: `Bearer ${token}` };
    const info = await fetch(`/api/episodes/${episode}/fonts`, { headers }).then(r => r.json());
    const url = info.fonts[0].url;
    // Standard browser fetch: no cache reload
    const bytes = new Uint8Array(await fetch(url, { headers }).then(r => r.arrayBuffer()));
    return { url, length: bytes.length, firstByte: bytes[0] };
  }, { token, episode });

  // 1. Initial fetch before replacement
  const first = await read();

  // 2. Replace video at same path with 8192 'B' bytes (ASCII 66)
  writeFileSync(font, Buffer.alloc(8192, 66));
  execFileSync(ffmpeg, [
    '-nostdin', '-y', '-v', 'error',
    '-f', 'lavfi', '-i', 'color=size=32x32:duration=0.2',
    '-c:v', 'libx264',
    '-attach', font,
    '-metadata:s:t', 'mimetype=application/x-truetype-font',
    video
  ]);
  const changed = new Date(Date.now() + 3000);
  utimesSync(video, changed, changed);

  // 3. Second fetch WITHOUT cache: 'reload' (default browser HTTP cache)
  const second = await read();

  // Expose the real private fetcher without adding a production testing API.
  await page.route('**/player.js?font-race', route => route.fulfill({
    contentType: 'text/javascript',
    body: readFileSync(new URL('../frontend/player.js', import.meta.url), 'utf8') + '\nexport { fetchFonts };\n'
  }));
  let requests = 0;
  let firstRoute;
  let firstSeen;
  let firstTimer;
  const seen = new Promise((resolve, reject) => {
    firstSeen = resolve;
    firstTimer = setTimeout(() => reject(new Error('Font metadata request did not start')), 5000);
  });
  await page.route('**/api/episodes/font-race/fonts', route => {
    requests++;
    if (requests === 1) {
      firstRoute = route;
      firstSeen();
      return;
    }
    return route.fulfill({ json: { fonts: [{ url: '/api/episodes/font-race/fonts/Font.ttf?v=new' }] } });
  });
  await page.evaluate(async () => { window.fontProbe = await import('/player.js?font-race'); });
  await page.evaluate(() => { window.oldFonts = window.fontProbe.fetchFonts('font-race'); });
  await seen;
  clearTimeout(firstTimer);
  await page.evaluate(() => window.fontProbe.initPlayer('font-race'));
  await firstRoute.fulfill({ json: { fonts: [{ url: '/api/episodes/font-race/fonts/Font.ttf?v=old' }] } });
  await page.evaluate(() => window.oldFonts);
  const afterRestart = await page.evaluate(() => window.fontProbe.fetchFonts('font-race'));
  assert.equal(requests, 2, 'A late response from old playback must not suppress a fresh metadata request');
  assert.deepEqual(afterRestart, ['/api/episodes/font-race/fonts/Font.ttf?v=new']);

  const results = {
    first,
    second,
    urlChanged: first.url !== second.url,
    cacheInvalidatedAutomatically: second.length === 8192 && second.firstByte === 66,
    playbackMetadataRequests: requests,
    afterRestart
  };

  if (outFile) {
    writeFileSync(outFile, JSON.stringify(results, null, 2));
  }
  console.log(JSON.stringify(results, null, 2));

  if (!results.cacheInvalidatedAutomatically) {
    throw new Error(`Browser returned stale cache: expected 8192 bytes B, got ${second.length} bytes firstByte ${second.firstByte}`);
  }
} finally {
  await browser.close();
}
