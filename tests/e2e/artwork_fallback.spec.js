import { test, expect } from '@playwright/test';

test('missing and broken anime/movie artwork displays the embedded KS logo', async ({ page }) => {
  await page.route('**/api/**', route => route.fulfill({
    contentType: 'application/json', body: '[]'
  }));
  await page.route('**/missing-artwork/**', route => route.fulfill({ status: 404, body: '' }));
  await page.goto('/');
  await page.evaluate(async () => {
    const entry = Array.from(document.scripts).find(script => script.src.includes('/js/main.js'));
    const { createShowCardHTML, renderContinueWatching } = await import(entry.src);
    const fixture = document.createElement('section');
    fixture.id = 'artwork-fixture';
    fixture.style.cssText = 'position:fixed;inset:0;z-index:99999;overflow:auto;background:#080a10;padding:24px;display:flex;flex-wrap:wrap;gap:16px';
    for (const media_type of ['anime', 'movie']) {
      for (const poster_path of ['', '/missing-artwork/poster.jpg']) {
        const wrapper = document.createElement('div');
        wrapper.style.width = '160px';
        wrapper.innerHTML = createShowCardHTML({ id: `${media_type}-${poster_path}`, title: `KS ${media_type}`, media_type, poster_path });
        fixture.append(wrapper);
      }
    }
    const wide = document.createElement('div');
    wide.style.width = '280px';
    wide.innerHTML = renderContinueWatching([{ episode_id: 'movie', show_title: 'KS película', thumbnail_path: '/missing-artwork/thumb.jpg', duration: 120 }]);
    fixture.append(wide);
    document.body.append(fixture);
  });
  const posters = page.locator('#artwork-fixture .show-card-poster');
  await expect(posters).toHaveCount(4);
  for (const poster of await posters.all()) {
    await expect(poster).toHaveAttribute('src', '/assets/illustrations/poster_placeholder.svg');
    await expect.poll(() => poster.evaluate(img => img.complete && img.naturalWidth > 0)).toBe(true);
  }
  const wide = page.locator('#artwork-fixture .continue-watching-thumb');
  await expect(wide).toHaveAttribute('src', '/assets/illustrations/backdrop_placeholder.svg');
  await expect.poll(() => wide.evaluate(img => img.complete && img.naturalWidth > 0)).toBe(true);
  for (const file of ['poster', 'backdrop']) {
    const response = await page.request.get(`/assets/illustrations/${file}_placeholder.svg`);
    expect(await response.text()).toContain('data:image/png;base64,');
  }
  await page.screenshot({ path: `.artifacts/ks-fallback-${test.info().project.name}.png` });
});
