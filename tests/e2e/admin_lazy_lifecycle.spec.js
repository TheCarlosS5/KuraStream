import { test, expect } from '@playwright/test';

test.describe('Admin lazy loading and navigation lifecycle', () => {
  test('early clicks while admin module is downloading switch tabs without dropping actions', async ({ page }) => {
    await page.route('**/api/shows**', route => route.fulfill({ json: [] }));
    await page.route('**/api/notifications**', route => route.fulfill({ json: [] }));
    await page.route('**/api/login', route => route.fulfill({
      json: {
        success: true,
        token: 'mock_admin_token',
        role: 'admin',
        user: { username: 'admin', role: 'admin' },
      },
    }));
    await page.route('**/api/admin/**', route => route.fulfill({ json: {} }));

    // Inject an artificial delay on the dynamic chunk
    await page.route('**/js/modules/admin_sidebar.js', async route => {
      await new Promise(resolve => setTimeout(resolve, 800));
      await route.continue();
    });

    await page.goto('/');
    await page.click('#btn-login-trigger');
    await page.fill('#login-username-input', 'admin');
    await page.fill('#login-password-input', 'mock_password');
    await page.click('#login-modal-submit');
    await expect(page.locator('#user-profile-menu')).toBeVisible();

    await page.goto('/#/admin');
    const importBtn = page.locator('.admin-nav-item[data-target="admin-sub-import"]');
    await expect(importBtn).toBeVisible();

    // Verify handler is bound upon visibility and click switches subview
    const boundAtClick = await importBtn.evaluate(el => typeof el.onclick === 'function');
    expect(boundAtClick).toBe(true);

    await importBtn.click();
    await expect(page.locator('#admin-sub-import')).toHaveClass(/active/);
    await expect(page.locator('#admin-sub-overview')).not.toHaveClass(/active/);

    // Switch to another tab to ensure ongoing navigation responsiveness
    const usersBtn = page.locator('.admin-nav-item[data-target="admin-sub-users"]');
    await usersBtn.click();
    await expect(page.locator('#admin-sub-users')).toHaveClass(/active/);
    await expect(page.locator('#admin-sub-import')).not.toHaveClass(/active/);
  });

  test('leaving admin route while module download is pending cancels late initialization and prevents polling', async ({ page }) => {
    let statsPollCount = 0;
    await page.route('**/api/shows**', route => route.fulfill({ json: [] }));
    await page.route('**/api/notifications**', route => route.fulfill({ json: [] }));
    await page.route('**/api/login', route => route.fulfill({
      json: {
        success: true,
        token: 'mock_admin_token',
        role: 'admin',
        user: { username: 'admin', role: 'admin' },
      },
    }));

    // Register generic admin route with fallback so /api/admin/stats is not shadowed
    await page.route('**/api/admin/**', route => {
      if (route.request().url().includes('/api/admin/stats')) {
        return route.fallback();
      }
      return route.fulfill({ json: {} });
    });
    await page.route('**/api/admin/stats', route => {
      statsPollCount++;
      return route.fulfill({ json: { cpu: 10, memory: 20 } });
    });

    // Controlled request gate for module download
    let startLoad;
    const started = new Promise(resolve => { startLoad = resolve; });
    let releaseLoad;
    const gate = new Promise(resolve => { releaseLoad = resolve; });

    await page.route('**/js/modules/admin_sidebar.js', async route => {
      startLoad();
      await gate;
      await route.continue();
    });

    await page.goto('/');
    await page.click('#btn-login-trigger');
    await page.fill('#login-username-input', 'admin');
    await page.fill('#login-password-input', 'mock_password');
    await page.click('#login-modal-submit');
    await expect(page.locator('#user-profile-menu')).toBeVisible();

    // Navigate to admin and wait until module request is confirmed in-flight
    await page.goto('/#/admin');
    await started;

    // Leave immediately to home before opening the gate
    await page.goto('/#/');
    await expect(page.locator('#dashboard-view')).toBeVisible();

    // Now let the pending chunk resolve
    releaseLoad();
    await page.waitForTimeout(400);

    // Confirm admin view remains hidden and stats polling did NOT start
    await expect(page.locator('#admin-view')).toBeHidden();
    expect(statsPollCount).toBe(0);

    // Calibrate: entering and staying on admin actually produces counted stats polling
    await page.goto('/#/admin');
    await expect(page.locator('#admin-view')).toBeVisible();
    await expect.poll(() => statsPollCount).toBeGreaterThan(0);
  });

  test('late admin module failure after leaving preserves the selected route and avoids stale error UI', async ({ page }) => {
    await page.route('**/api/shows**', route => route.fulfill({ json: [] }));
    await page.route('**/api/calendar**', route => route.fulfill({ json: {} }));
    await page.route('**/api/notifications**', route => route.fulfill({ json: [] }));
    await page.route('**/api/login', route => route.fulfill({
      json: {
        success: true,
        token: 'mock_admin_token',
        role: 'admin',
        user: { username: 'admin', role: 'admin' },
      },
    }));

    let startLoad;
    const started = new Promise(resolve => { startLoad = resolve; });
    let failLoad;
    const failed = new Promise(resolve => { failLoad = resolve; });

    await page.route('**/js/modules/admin_sidebar.js', async route => {
      startLoad();
      await failed;
      await route.abort('failed');
    });

    await page.goto('/');
    await page.click('#btn-login-trigger');
    await page.fill('#login-username-input', 'admin');
    await page.fill('#login-password-input', 'mock_password');
    await page.click('#login-modal-submit');
    await expect(page.locator('#user-profile-menu')).toBeVisible();

    // Navigate to admin until module fetch starts
    await page.goto('/#/admin');
    await started;

    // Navigate to calendar
    await page.goto('/#/calendar');
    await expect(page.locator('#calendar-view')).toBeVisible();

    // Trigger chunk failure in the background
    failLoad();
    await page.waitForTimeout(400);

    // The route must remain on calendar, calendar view remains visible, and no stale error toast
    await expect(page).toHaveURL(/#\/calendar$/);
    await expect(page.locator('#calendar-view')).toBeVisible();
    await expect(page.locator('#kura-toast')).toBeHidden();
  });

  test('re-entering admin after canceled pending load re-initializes cleanly', async ({ page }) => {
    await page.route('**/api/shows**', route => route.fulfill({ json: [] }));
    await page.route('**/api/notifications**', route => route.fulfill({ json: [] }));
    await page.route('**/api/login', route => route.fulfill({
      json: {
        success: true,
        token: 'mock_admin_token',
        role: 'admin',
        user: { username: 'admin', role: 'admin' },
      },
    }));
    await page.route('**/api/admin/**', route => route.fulfill({ json: {} }));

    let startFirstLoad;
    const firstStarted = new Promise(resolve => { startFirstLoad = resolve; });
    let releaseFirstLoad;
    const firstGate = new Promise(resolve => { releaseFirstLoad = resolve; });
    let loadCount = 0;

    await page.route('**/js/modules/admin_sidebar.js', async route => {
      loadCount++;
      if (loadCount === 1) {
        startFirstLoad();
        await firstGate;
      }
      await route.continue();
    });

    await page.goto('/');
    await page.click('#btn-login-trigger');
    await page.fill('#login-username-input', 'admin');
    await page.fill('#login-password-input', 'mock_password');
    await page.click('#login-modal-submit');
    await expect(page.locator('#user-profile-menu')).toBeVisible();

    // First attempt: enter admin and wait until module request is initiated
    await page.goto('/#/admin');
    await firstStarted;

    // Leave quickly to home
    await page.goto('/#/');
    await expect(page.locator('#admin-view')).toBeHidden();

    // Open first gate to let background promise settle
    releaseFirstLoad();
    await page.waitForTimeout(300);

    // Second attempt: stay on admin
    await page.goto('/#/admin');
    await expect(page.locator('#admin-view')).toBeVisible();
    await expect(page.locator('#admin-sub-overview')).toHaveClass(/active/);

    // Verify subview switching works properly
    await page.click('.admin-nav-item[data-target="admin-sub-import"]');
    await expect(page.locator('#admin-sub-import')).toHaveClass(/active/);
  });

  test('failed chunk loading while on admin shows error toast, hides admin view, and redirects to home', async ({ page }) => {
    await page.route('**/api/shows**', route => route.fulfill({ json: [] }));
    await page.route('**/api/notifications**', route => route.fulfill({ json: [] }));
    await page.route('**/api/login', route => route.fulfill({
      json: {
        success: true,
        token: 'mock_admin_token',
        role: 'admin',
        user: { username: 'admin', role: 'admin' },
      },
    }));
    await page.route('**/api/admin/**', route => route.fulfill({ json: {} }));

    // Abort chunk request to simulate network/bundle failure
    await page.route('**/js/modules/admin_sidebar.js', route => route.abort('failed'));

    await page.goto('/');
    await page.click('#btn-login-trigger');
    await page.fill('#login-username-input', 'admin');
    await page.fill('#login-password-input', 'mock_password');
    await page.click('#login-modal-submit');
    await expect(page.locator('#user-profile-menu')).toBeVisible();

    await page.goto('/#/admin');

    // Admin view must not stay visible as dead UI
    await expect(page.locator('#admin-view')).toBeHidden();

    // User redirected back to home (anchored to prevent false match with #/admin)
    await expect(page).toHaveURL(/#\/?$/);

    // Error toast must be visible
    const toast = page.locator('#kura-toast');
    await expect(toast).toBeVisible();
    await expect(toast).toContainText('No se pudo cargar el panel de administración');
  });
});
