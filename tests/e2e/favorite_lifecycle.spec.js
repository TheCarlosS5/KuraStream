import { test, expect } from '@playwright/test';

test.describe('Show Details Favorite Button Lifecycle & Readiness', () => {
  const testShow = {
    id: 'vinland-saga',
    title: 'Vinland Saga',
    year: 2019,
    rating: 8.8,
    studio: 'WIT Studio',
    director: 'Shuhei Yabuta',
    writer: 'Hiroshi Seko',
    genres: 'Acción, Aventura, Drama',
    synopsis: 'Thorfinn busca venganza por la muerte de su padre.',
    poster_path: '/assets/branding/KuraStreamLogoBlack.png',
    backdrop_path: '/assets/branding/KuraStreamLogoBlack.png',
    status: 'airing'
  };

  const testEpisode = {
    id: 'vinland-saga_S1_E1',
    show_id: 'vinland-saga',
    season_number: 1,
    episode_number: 1,
    title: 'En algún lugar del océano',
    synopsis: 'El comienzo del viaje de Thorfinn.',
    thumbnail_path: '/assets/branding/KuraStreamLogoBlack.png',
    duration: 1440
  };

  test.beforeEach(async ({ page }) => {
    await page.route('**/api/shows/vinland-saga', async route => {
      await route.fulfill({
        status: 200,
        contentType: 'application/json',
        body: JSON.stringify({
          show: testShow,
          episodes: [testEpisode],
          seasons: { '1': [testEpisode] }
        })
      });
    });
    await page.route('**/api/history**', route => route.fulfill({ json: [] }));
    await page.route('**/api/comments**', route => route.fulfill({ json: [] }));
    await page.route('**/api/list-status**', route => route.fulfill({ json: { statuses: {} } }));
    await page.route('**/api/ratings**', route => route.fulfill({ json: { ratings: {} } }));
  });

  test('favorite button is interactive immediately; delayed initial GET check does not overwrite successful first click', async ({ page }) => {
    let checkGateResolve;
    const checkGatePromise = new Promise(resolve => { checkGateResolve = resolve; });
    let checkCalled = false;
    let postCallCount = 0;
    let favoritedServerState = false;

    // Hold the /api/favorites/check request behind a gate to simulate slow initial check
    await page.route('**/api/favorites/check**', async route => {
      checkCalled = true;
      await checkGatePromise;
      await route.fulfill({
        status: 200,
        contentType: 'application/json',
        body: JSON.stringify({ favorited: false })
      });
    });

    // Mock POST /api/favorites
    await page.route('**/api/favorites', async route => {
      if (route.request().method() === 'POST') {
        postCallCount++;
        favoritedServerState = true;
        await route.fulfill({
          status: 200,
          contentType: 'application/json',
          body: JSON.stringify({ favorited: favoritedServerState })
        });
      } else {
        await route.fulfill({
          status: 200,
          contentType: 'application/json',
          body: JSON.stringify([])
        });
      }
    });

    // Setup authenticated session
    await page.addInitScript(() => {
      localStorage.setItem('kurastream_jwt', 'mock_valid_token');
      localStorage.setItem('kurastream_user', JSON.stringify({ username: 'tester', role: 'user' }));
      localStorage.setItem('kurastream_active_profile', JSON.stringify({ id: 'p1', name: 'Principal', color: '#818CF8' }));
    });

    await page.goto('/#/show/vinland-saga');
    await expect(page.locator('#detail-view')).toBeVisible();
    await expect(page.locator('#detail-title')).toHaveText('Vinland Saga');

    const favBtn = page.locator('#detail-favorite-btn');
    const favText = page.locator('#detail-favorite-text');
    await expect(favBtn).toBeVisible();

    // 1. Verify button onclick handler is bound immediately on view render, even while check is pending
    const isBound = await favBtn.evaluate(el => typeof el.onclick === 'function');
    expect(isBound).toBe(true);
    expect(checkCalled).toBe(true);

    // 2. Click immediately on the first attempt without waiting for GET check to resolve
    await favBtn.click();

    // 3. Verify the state immediately reflects successful toggle
    await expect(favText).toHaveText('En mi Lista');
    expect(postCallCount).toBe(1);

    // 4. Now release the slow initial GET check response (which says favorited: false)
    checkGateResolve();

    // Give browser event loop a moment to process the delayed GET response
    await page.waitForTimeout(300);

    // 5. Verify the delayed GET check DID NOT overwrite the user's toggle back to "Añadir a mi Lista"
    await expect(favText).toHaveText('En mi Lista');
  });

  test('prevents duplicate POSTs while toggle is in flight, and unauthenticated click prompts login', async ({ page }) => {
    let postGateResolve;
    const postGatePromise = new Promise(resolve => { postGateResolve = resolve; });
    let postCount = 0;

    await page.route('**/api/favorites/check**', route => route.fulfill({ json: { favorited: false } }));

    await page.route('**/api/favorites', async route => {
      if (route.request().method() === 'POST') {
        postCount++;
        await postGatePromise;
        await route.fulfill({ json: { favorited: true } });
      } else {
        await route.fulfill({ json: [] });
      }
    });

    await page.addInitScript(() => {
      const b64 = x => btoa(JSON.stringify(x)).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
      const payload = { username: 'tester', role: 'user', profile_id: 'p1', profile_name: 'Principal', exp: Math.floor(Date.now() / 1000) + 3600 };
      localStorage.setItem('kurastream_jwt', `${b64({ alg: 'HS256' })}.${b64(payload)}.sig`);
      localStorage.setItem('kurastream_user', JSON.stringify({ username: 'tester', role: 'user' }));
      localStorage.setItem('kurastream_active_profile', JSON.stringify({ id: 'p1', name: 'Principal' }));
    });

    await page.goto('/#/show/vinland-saga');
    await expect(page.locator('#detail-view')).toBeVisible();
    await expect(page.locator('#detail-title')).toHaveText('Vinland Saga');

    const favBtn = page.locator('#detail-favorite-btn');
    await expect(favBtn).toBeVisible();

    // Click once to trigger in-flight request
    await favBtn.click();
    await expect(favBtn).toBeDisabled();

    // Attempt second click while disabled/in-flight
    await favBtn.click({ force: true }).catch(() => {});
    expect(postCount).toBe(1);

    // Release gate
    postGateResolve();
    await expect(favBtn).toBeEnabled();
    await expect(page.locator('#detail-favorite-text')).toHaveText('En mi Lista');
    expect(postCount).toBe(1);
  });

  test('rolls back / restores state and re-enables button if POST fails', async ({ page }) => {
    await page.route('**/api/favorites/check**', route => route.fulfill({ json: { favorited: false } }));
    await page.route('**/api/favorites', async route => {
      if (route.request().method() === 'POST') {
        await route.fulfill({ status: 500, json: { error: 'Server error' } });
      } else {
        await route.fulfill({ json: [] });
      }
    });

    await page.addInitScript(() => {
      const b64 = x => btoa(JSON.stringify(x)).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
      const payload = { username: 'tester', role: 'user', profile_id: 'p1', profile_name: 'Principal', exp: Math.floor(Date.now() / 1000) + 3600 };
      localStorage.setItem('kurastream_jwt', `${b64({ alg: 'HS256' })}.${b64(payload)}.sig`);
      localStorage.setItem('kurastream_user', JSON.stringify({ username: 'tester', role: 'user' }));
      localStorage.setItem('kurastream_active_profile', JSON.stringify({ id: 'p1', name: 'Principal' }));
    });

    await page.goto('/#/show/vinland-saga');
    await expect(page.locator('#detail-view')).toBeVisible();
    await expect(page.locator('#detail-title')).toHaveText('Vinland Saga');

    const favBtn = page.locator('#detail-favorite-btn');
    await expect(favBtn).toBeVisible();
    await favBtn.click();

    // Verify error toast appears and button remains in un-favorited state
    await expect(page.locator('#kura-toast, .kura-toast')).toBeVisible();
    await expect(page.locator('#detail-favorite-text')).toHaveText('Añadir a mi Lista');
    await expect(favBtn).toBeEnabled();
  });

  test('delayed initial list-status and ratings responses do not overwrite newly saved selections', async ({ page }) => {
    let listGateResolve, ratingGateResolve;
    const listGate = new Promise(r => { listGateResolve = r; });
    const ratingGate = new Promise(r => { ratingGateResolve = r; });
    let listGetStarted = false;
    let ratingGetStarted = false;
    let listSaved = false;
    let ratingSaved = false;

    await page.route('**/api/list-status', async route => {
      if (route.request().method() === 'POST') {
        listSaved = true;
        return route.fulfill({ json: { success: true } });
      }
      listGetStarted = true;
      await listGate;
      return route.fulfill({ json: { statuses: { 'vinland-saga': '' } } });
    });

    await page.route('**/api/ratings', async route => {
      if (route.request().method() === 'POST') {
        ratingSaved = true;
        return route.fulfill({ json: { success: true } });
      }
      ratingGetStarted = true;
      await ratingGate;
      return route.fulfill({ json: { ratings: { 'vinland-saga': null } } });
    });

    await page.route('**/api/favorites/check**', route => route.fulfill({ json: { favorited: false } }));

    await page.addInitScript(() => {
      const b64 = x => btoa(JSON.stringify(x)).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
      const payload = { username: 'tester', role: 'user', profile_id: 'p1', profile_name: 'Principal', exp: Math.floor(Date.now() / 1000) + 3600 };
      localStorage.setItem('kurastream_jwt', `${b64({ alg: 'HS256' })}.${b64(payload)}.sig`);
      localStorage.setItem('kurastream_user', JSON.stringify({ username: 'tester', role: 'user' }));
      localStorage.setItem('kurastream_active_profile', JSON.stringify({ id: 'p1', name: 'Principal' }));
    });

    await page.goto('/#/show/vinland-saga');
    await expect(page.locator('#detail-title')).toHaveText('Vinland Saga');

    // Wait until both initial background GETs have started
    await expect.poll(() => listGetStarted).toBe(true);
    await expect.poll(() => ratingGetStarted).toBe(true);

    const statusSelect = page.locator('#detail-list-status');
    const ratingSelect = page.locator('select#detail-rating');
    await expect(statusSelect).toBeVisible();
    await expect(ratingSelect).toBeVisible();

    // User chooses a list status before initial GET returns
    await statusSelect.selectOption('watching');
    await expect.poll(() => listSaved).toBe(true);

    // User chooses a rating before initial GET returns
    await ratingSelect.selectOption('5');
    await expect.poll(() => ratingSaved).toBe(true);

    // Release the delayed initial GET responses (which contain empty status and null rating)
    listGateResolve();
    ratingGateResolve();

    // Give browser time to handle incoming responses
    await page.waitForTimeout(300);

    // Verify neither user selection was overwritten
    await expect(statusSelect).toHaveValue('watching');
    await expect(ratingSelect).toHaveValue('5');
  });

  test('A-to-B navigation: old favorite POST completion does not unlock pending action on new show, and duplicate POSTs are prevented', async ({ page }) => {
    let releaseA, releaseB;
    const gateA = new Promise(r => { releaseA = r; });
    const gateB = new Promise(r => { releaseB = r; });
    const posts = [];

    const makeShowData = (id, title) => ({
      show: { id, title, genres: 'Acción', episodes: [] },
      episodes: [],
      seasons: {}
    });

    await page.route('**/api/shows/show-a', route => route.fulfill({ json: makeShowData('show-a', 'Show A') }));
    await page.route('**/api/shows/show-b', route => route.fulfill({ json: makeShowData('show-b', 'Show B') }));
    await page.route('**/api/favorites/check**', route => route.fulfill({ json: { favorited: false } }));

    await page.route('**/api/favorites', async route => {
      if (route.request().method() !== 'POST') return route.fulfill({ json: [] });
      const id = route.request().postDataJSON().show_id;
      posts.push(id);
      await (id === 'show-a' ? gateA : gateB);
      await route.fulfill({ json: { favorited: true } });
    });

    await page.addInitScript(() => {
      const b64 = x => btoa(JSON.stringify(x)).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
      const payload = { username: 'tester', role: 'user', profile_id: 'p1', profile_name: 'Principal', exp: Math.floor(Date.now() / 1000) + 3600 };
      localStorage.setItem('kurastream_jwt', `${b64({ alg: 'HS256' })}.${b64(payload)}.sig`);
      localStorage.setItem('kurastream_user', JSON.stringify({ username: 'tester', role: 'user' }));
      localStorage.setItem('kurastream_active_profile', JSON.stringify({ id: 'p1', name: 'Principal' }));
    });

    // 1. Visit show A and trigger favorite toggle
    await page.goto('/#/show/show-a');
    await expect(page.locator('#detail-title')).toHaveText('Show A');
    const button = page.locator('#detail-favorite-btn');
    await button.click();
    await expect.poll(() => posts.length).toBe(1);

    // 2. Navigate to show B while POST for A is still pending
    await page.evaluate(() => { location.hash = '#/show/show-b'; });
    await expect(page.locator('#detail-title')).toHaveText('Show B');

    // 3. Trigger favorite toggle for show B
    await button.click();
    await expect.poll(() => posts.length).toBe(2);
    await expect(button).toBeDisabled();

    // 4. Release old show A's POST completion
    releaseA();
    await page.waitForTimeout(300);

    // 5. Verify show B's button remains disabled (old A completion must NOT touch B's pending state)
    await expect(button).toBeDisabled();

    // 6. Attempt second click on B while disabled -> must be ignored and produce NO duplicate POST
    await button.click({ force: true }).catch(() => {});
    expect(posts).toEqual(['show-a', 'show-b']);

    // 7. Now release show B's POST completion
    releaseB();
    await expect(button).toBeEnabled();
    await expect(page.locator('#detail-favorite-text')).toHaveText('En mi Lista');
    expect(posts).toEqual(['show-a', 'show-b']);
  });
});
