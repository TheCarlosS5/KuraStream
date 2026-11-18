import { test, expect } from '@playwright/test';
import fs from 'fs';
import { execSync } from 'child_process';

test.describe('KuraStream Player Seeking Suite (Timeline & Keyboard)', () => {
  // Generate minimal fixture video if needed (60s duration for realistic seek headroom)
  if (!fs.existsSync('tests/fixtures/tiny.mp4') || fs.statSync('tests/fixtures/tiny.mp4').size < 10000) {
    fs.mkdirSync('tests/fixtures', { recursive: true });
    execSync('ffmpeg -y -f lavfi -i testsrc=duration=60:size=64x64:rate=1 -f lavfi -i anullsrc=r=44100:cl=mono -t 60 -c:v libx264 -pix_fmt yuv420p -c:a aac -movflags +faststart tests/fixtures/tiny.mp4', { stdio: 'ignore' });
  }
  const videoBuffer = fs.readFileSync('tests/fixtures/tiny.mp4');

  test('Direct Play (MP4): Clicking progress bar, dragging scrubber, and keyboard hotkeys seek forward/backward', async ({ page }) => {
    page.on('pageerror', err => { throw err; });
    await page.addInitScript(() => {
      // Muted playback is allowed on initial navigation in Chromium.
      localStorage.setItem('kura_player_muted', '1');
      const b64 = obj => btoa(JSON.stringify(obj)).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
      const payload = {
        username: 'admin',
        role: 'admin',
        profile_id: 'prof_admin',
        profile_name: 'Principal',
        exp: Math.floor(Date.now() / 1000) + 86400
      };
      localStorage.setItem('kurastream_jwt', `${b64({ alg: 'HS256', typ: 'JWT' })}.${b64(payload)}.signature`);
      localStorage.setItem('kurastream_user', JSON.stringify({ username: 'admin', role: 'admin' }));
      localStorage.setItem('kurastream_active_profile', JSON.stringify({ id: 'prof_admin', name: 'Principal', is_kids: false }));
    });

    const testShowId = 'show_seek_mp4';
    const testEpId = 'show_seek_mp4_S1_E1';

    const mockShow = {
      id: testShowId,
      title: 'Direct MP4 Anime',
      year: 2024,
      rating: 9.0,
      genres: 'Aventura, Acción',
      synopsis: 'Prueba de seeking directo MP4.',
      poster_path: '/assets/branding/KuraStreamLogoBlack.png',
      backdrop_path: '/assets/branding/KuraStreamLogoBlack.png',
      age_rating: 'TV-14',
      status: 'finished',
      media_type: 'anime',
      episodes: []
    };

    const mockEpisode = {
      id: testEpId,
      show_id: testShowId,
      season_number: 1,
      episode_number: 1,
      title: 'Seek Episode MP4',
      synopsis: 'Episodio para probar scrubber y hotkeys MP4.',
      thumbnail_path: '/assets/branding/KuraStreamLogoBlack.png',
      duration: 60, // 60s
      video_codec: 'h264',
      resolution: '1920x1080',
      fps: 24.0,
      direct_playable: true,
      container: 'mp4',
      audio_tracks: [
        { track_number: 0, language: 'jpn', title: 'Japanese Stereo', channels: 2, codec: 'aac' }
      ],
      subtitle_tracks: [{ track_number: 0, index: 2, language: 'spa', is_default: true }]
    };
    mockShow.episodes = [mockEpisode];

    await page.route('**/api/profiles', async route => {
      await route.fulfill({
        status: 200,
        contentType: 'application/json',
        body: JSON.stringify([
          { id: 'prof_admin', name: 'Principal', is_kids: false, avatar: null, color: '#e50914' }
        ])
      });
    });
    let notifyStreamRequested;
    const streamRequested = new Promise(resolve => { notifyStreamRequested = resolve; });
    await page.route('**/api/history*', async route => {
      // A slow history query must not hold up the video request.
      await streamRequested;
      await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify([]) });
    });
    await page.route('**/api/notifications/unread-count', async route => {
      await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ unread_count: 0 }) });
    });
    await page.route(`**/api/shows/${testShowId}`, async route => {
      await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(mockShow) });
    });
    await page.route(`**/api/episodes/${testEpId}`, async route => {
      await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(mockEpisode) });
    });
    await page.route(`**/api/progress/${testEpId}*`, async route => {
      await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ progress: 0, completed: false }) });
    });
    await page.route(`**/api/subtitles/${testEpId}/0*`, route => route.fulfill({
      contentType: 'text/plain',
      body: `[Script Info]
ScriptType: v4.00+
PlayResX: 320
PlayResY: 180

[V4+ Styles]
Format: Name, Fontname, Fontsize, PrimaryColour, SecondaryColour, OutlineColour, BackColour, Bold, Italic, Underline, StrikeOut, ScaleX, ScaleY, Spacing, Angle, BorderStyle, Outline, Shadow, Alignment, MarginL, MarginR, MarginV, Encoding
Style: Green,Arial,32,&H0000FF00,&H0000FF00,&H00000000,&H00000000,0,0,0,0,100,100,0,0,1,0,0,2,10,10,10,1
Style: Red,Arial,32,&H000000FF,&H000000FF,&H00000000,&H00000000,0,0,0,0,100,100,0,0,1,0,0,2,10,10,10,1
Style: Blue,Arial,32,&H00FF0000,&H00FF0000,&H00000000,&H00000000,0,0,0,0,100,100,0,0,1,0,0,2,10,10,10,1

[Events]
Format: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text
Dialogue: 0,0:00:00.00,0:00:12.00,Green,,0,0,0,,Primero
Dialogue: 0,0:00:16.00,0:00:26.00,Blue,,0,0,0,,Atrás
Dialogue: 0,0:00:27.00,0:00:36.00,Red,,0,0,0,,Adelante`
    }));
    await page.route(`**/api/episodes/${testEpId}/fonts`, route => route.fulfill({ json: { fonts: [] } }));

    await page.route(`**/api/stream/${testEpId}*`, async route => {
      const url = route.request().url();
      if (url.includes(`/api/stream/${testEpId}/availability`)) {
        await route.fulfill({
          status: 200,
          contentType: 'application/json',
          body: JSON.stringify({
            success: true,
            mode: 'direct',
            busy: false,
            active_transcodes: 0,
            max_transcodes: 2
          })
        });
        return;
      }
      notifyStreamRequested();
      await route.fulfill({
        status: 200,
        contentType: 'video/mp4',
        headers: { 'Content-Length': String(videoBuffer.length), 'Accept-Ranges': 'bytes' },
        body: videoBuffer
      });
    });

    await page.goto(`/#/player/${testEpId}`);
    await page.waitForLoadState('domcontentloaded');

    await expect(page.locator('#player-container')).toBeVisible();
    const progressBar = page.locator('#player-progress-bar');
    await expect(progressBar).toBeVisible();
    await expect(page.locator('#video-element')).toHaveAttribute('src', new RegExp(`/api/stream/${testEpId}`));

    const video = page.locator('#video-element');
    await expect.poll(() => video.evaluate(element => element.currentTime)).toBeGreaterThan(0);

    const subtitle = page.locator('#player-container .libassjs-canvas');
    const hasSubtitleColor = channel => subtitle.evaluate((canvas, color) => {
      const pixels = canvas.getContext('2d').getImageData(0, 0, canvas.width, canvas.height).data;
      for (let i = 0; i < pixels.length; i += 4) {
        if (pixels[i + 3] > 100 && pixels[i + color] > 200 &&
            pixels[i + (color + 1) % 3] < 40 && pixels[i + (color + 2) % 3] < 40) return true;
      }
      return false;
    }, channel);
    await expect(subtitle).toBeVisible();
    await expect.poll(() => hasSubtitleColor(1)).toBe(true);

    // 1. Click at 50%
    const box = await progressBar.boundingBox();
    expect(box).not.toBeNull();
    if (box) {
      await page.mouse.click(box.x + (box.width * 0.5), box.y + (box.height * 0.5));
    }
    await expect.poll(() => video.evaluate(element => element.currentTime)).toBeGreaterThan(25);
    await expect.poll(() => hasSubtitleColor(0)).toBe(true);

    // Seek back to a different ASS cue and check actual pixels from the renderer.
    await page.keyboard.press('ArrowLeft');
    await expect.poll(() => hasSubtitleColor(2)).toBe(true);

    // 2. Keyboard seeking: ArrowRight (+10s)
    await page.keyboard.press('ArrowRight');
    const hudPill = page.locator('.player-hud-pill');
    await expect(hudPill).toBeVisible();
    await expect(hudPill).toContainText('+10s');

    // 3. Keyboard seeking: ArrowLeft (-10s)
    await page.keyboard.press('ArrowLeft');
    await expect(hudPill).toBeVisible();
    await expect(hudPill).toContainText('-10s');

    // 4. Hotkeys 'l' (+10s) and 'j' (-10s)
    await page.keyboard.press('l');
    await expect(hudPill).toContainText('+10s');
    await page.keyboard.press('j');
    await expect(hudPill).toContainText('-10s');

    // 5. Number key '5' (50% seek)
    await page.keyboard.press('5');
    await expect(hudPill).toContainText('50%');
  });

  test('Remuxed Anime (MKV): Seeking requests backend stream with &start= parameter and updates timeline offset', async ({ page }) => {
    page.on('pageerror', err => { throw err; });
    await page.addInitScript(() => {
      window.playbackSources = [];
      window.HTMLMediaElement.prototype.play = function() {
        if (this.id === 'video-element') window.playbackSources.push(this.getAttribute('src'));
        this.dispatchEvent(new Event('play'));
        this.dispatchEvent(new Event('playing'));
        return Promise.resolve();
      };
      const b64 = obj => btoa(JSON.stringify(obj)).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
      const payload = {
        username: 'admin',
        role: 'admin',
        profile_id: 'prof_admin',
        profile_name: 'Principal',
        exp: Math.floor(Date.now() / 1000) + 86400
      };
      localStorage.setItem('kurastream_jwt', `${b64({ alg: 'HS256', typ: 'JWT' })}.${b64(payload)}.signature`);
      localStorage.setItem('kurastream_user', JSON.stringify({ username: 'admin', role: 'admin' }));
      localStorage.setItem('kurastream_active_profile', JSON.stringify({ id: 'prof_admin', name: 'Principal', is_kids: false }));
    });

    const testShowId = 'show_seek_mkv';
    const testEpId = 'show_seek_mkv_S1_E1';

    const mockShow = {
      id: testShowId,
      title: 'Mushoku Seek Anime',
      year: 2024,
      rating: 9.5,
      genres: 'Aventura, Fantasía',
      synopsis: 'Prueba de remuxing seek con contenedor MKV.',
      poster_path: '/assets/branding/KuraStreamLogoBlack.png',
      backdrop_path: '/assets/branding/KuraStreamLogoBlack.png',
      age_rating: 'TV-14',
      status: 'finished',
      media_type: 'anime',
      episodes: []
    };

    const mockEpisode = {
      id: testEpId,
      show_id: testShowId,
      season_number: 1,
      episode_number: 1,
      title: 'Capítulo 1 MKV',
      synopsis: 'Episodio MKV remuxed.',
      thumbnail_path: '/assets/branding/KuraStreamLogoBlack.png',
      duration: 1200, // 20:00 (1200s)
      video_codec: 'h264',
      resolution: '1920x1080',
      fps: 24.0,
      direct_playable: false,
      container: 'mkv',
      audio_tracks: [
        { track_number: 0, language: 'jpn', title: 'Japanese Stereo', channels: 2, codec: 'aac' }
      ],
      subtitle_tracks: []
    };
    mockShow.episodes = [mockEpisode];

    const streamRequests = [];
    let releaseProbe;
    const pendingProbe = new Promise(resolve => { releaseProbe = resolve; });

    await page.route('**/api/profiles', async route => {
      await route.fulfill({
        status: 200,
        contentType: 'application/json',
        body: JSON.stringify([
          { id: 'prof_admin', name: 'Principal', is_kids: false, avatar: null, color: '#e50914' }
        ])
      });
    });
    await page.route('**/api/history*', async route => {
      await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify([]) });
    });
    await page.route('**/api/notifications/unread-count', async route => {
      await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ unread_count: 0 }) });
    });
    await page.route(`**/api/shows/${testShowId}`, async route => {
      await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(mockShow) });
    });
    await page.route(`**/api/episodes/${testEpId}`, async route => {
      await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(mockEpisode) });
    });
    await page.route(`**/api/progress/${testEpId}*`, async route => {
      await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ progress: 0, completed: false }) });
    });
    await page.route(url => url.pathname === `/api/stream/${testEpId}` || url.pathname === `/api/stream/${testEpId}/availability`, async route => {
      const url = route.request().url();
      const parsed = new URL(url);
      if (parsed.pathname.endsWith('/availability')) {
        const start = parseFloat(parsed.searchParams.get('start') || '0');
        if (start === 240) {
          // Leave availability unanswered until the player reports that it cannot synchronize.
          await pendingProbe;
          await route.abort().catch(() => {});
          return;
        }
        await route.fulfill({
          status: 200,
          contentType: 'application/json',
          body: JSON.stringify({
            success: true,
            mode: 'transcode',
            start_exact: start === 15,
            start_keyframe: start > 15 ? start : null,
            start_request: start > 15 ? start : null,
            busy: false,
            active_transcodes: 0,
            max_transcodes: 2
          })
        });
        return;
      }
      streamRequests.push(url);
      await route.fulfill({
        status: 200,
        contentType: 'video/mp4',
        body: videoBuffer
      });
    });

    await page.goto(`/#/player/${testEpId}?t=15`);
    await page.waitForLoadState('domcontentloaded');

    await expect(page.locator('#player-container')).toBeVisible();
    const progressBar = page.locator('#player-progress-bar');
    await expect(progressBar).toBeVisible();

    // The development server confirmed an exact start from its own metadata.
    await expect.poll(() => streamRequests.length).toBeGreaterThanOrEqual(1);
    expect(new URL(streamRequests[0]).searchParams.get('start')).toBe('15');
    expect(new URL(streamRequests[0]).searchParams.has('codec')).toBe(false);
    await expect.poll(() => page.evaluate(() => window.playbackSources[0])).toContain(`/api/stream/${testEpId}?`);
    await expect(page.locator('#video-element')).toHaveAttribute('src', new RegExp(`/api/stream/${testEpId}`));

    // 1. Click at 50% (approx 600s)
    const box = await progressBar.boundingBox();
    expect(box).not.toBeNull();
    if (box) {
      await page.mouse.click(box.x + (box.width * 0.5), box.y + (box.height * 0.5));
    }

    // Wait for the debounced / reloaded stream request with &start=
    await expect.poll(() => {
      return streamRequests.slice(1).some(url => url.includes('start='));
    }, { timeout: 3000 }).toBe(true);

    const seekReq = streamRequests.slice(1).find(url => url.includes('start='));
    expect(seekReq).toBeDefined();

    // 2. Keyboard seeking: ArrowRight (+10s)
    await page.keyboard.press('ArrowRight');
    const hudPill = page.locator('.player-hud-pill');
    await expect(hudPill).toBeVisible();
    await expect(hudPill).toContainText('+10s');

    // 3. Keyboard seeking: ArrowLeft (-10s)
    await page.keyboard.press('ArrowLeft');
    await expect(hudPill).toBeVisible();
    await expect(hudPill).toContainText('-10s');

    // 4. Number key '2' (20% seek = 240s)
    await page.keyboard.press('2');
    await expect(hudPill).toContainText('20%');

    try {
      await expect(page.locator('#player-error-title')).toHaveText('No se pudo ajustar la posición', { timeout: 6000 });
      expect(streamRequests.some(url => new URL(url).searchParams.get('start') === '240')).toBe(false);
      expect(streamRequests.some(url => new URL(url).searchParams.has('transcode'))).toBe(false);
    } finally {
      releaseProbe();
    }
  });
});
