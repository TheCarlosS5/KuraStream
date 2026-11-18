import { test, expect } from '@playwright/test';

test.describe('Profile PIN 4-6 Digit Flows (Selection, Creation, Edit, Delete, Current PIN)', () => {
  const mockProfiles = [
    { id: 'p_unprotected', name: 'Principal', color: '#818CF8', is_kids: false, has_pin: false },
    { id: 'p_pin4', name: 'Perfil Cuatro', color: '#4DD4A7', is_kids: false, has_pin: true },
    { id: 'p_pin6', name: 'Perfil Seis', color: '#FF6B81', is_kids: false, has_pin: true }
  ];

  test.beforeEach(async ({ page }) => {
    await page.route('**/api/**', route => route.fulfill({ json: [] }));
    await page.route('**/api/shows**', route => route.fulfill({ json: [] }));
    await page.route('**/api/notifications**', route => route.fulfill({ json: [] }));
    await page.addInitScript(() => {
      const b64 = x => btoa(JSON.stringify(x)).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
      const payload = { username: 'pin_tester', role: 'user', profile_id: 'p_unprotected', profile_name: 'Principal', exp: Math.floor(Date.now() / 1000) + 3600 };
      localStorage.setItem('kurastream_jwt', `${b64({ alg: 'HS256' })}.${b64(payload)}.sig`);
      localStorage.setItem('kurastream_user', JSON.stringify({ username: 'pin_tester', role: 'user' }));
      localStorage.setItem('kurastream_active_profile', JSON.stringify({ id: 'p_unprotected', name: 'Principal' }));
    });
  });

  test('Selection modal accepts 4, 5, and 6 digit PINs via explicit submit; maintains leading zeros and blocks invalid inputs', async ({ page }) => {
    let selectPayload = null;
    await page.route('**/api/profiles/select', async route => {
      selectPayload = JSON.parse(route.request().postData() || '{}');
      await route.fulfill({
        status: 200,
        json: {
          success: true,
          token: 'mock_profile_token',
          profile: { id: selectPayload.profile_id, name: 'Perfil Con PIN' }
        }
      });
    });

    await page.route('**/api/profiles', route => route.fulfill({ json: mockProfiles }));

    await page.goto('/#/profiles');
    await expect(page.locator('#profile-switcher-view')).toBeVisible();

    const pinModal = page.locator('#pin-entry-modal');
    const pinInput = page.locator('#pin-entry-input');
    const submitBtn = page.locator('#btn-submit-pin');
    const errorEl = page.locator('#pin-entry-error');
    const cancelBtn = page.locator('#btn-cancel-pin');

    // Test 1: Open selection modal for PIN-protected profile (4 digits)
    await page.click('.profile-card[data-profile-id="p_pin4"]');
    await expect(pinModal).toBeVisible();
    await expect(pinInput).toBeVisible();
    await expect(pinInput).toHaveAttribute('type', 'password');
    await expect(pinInput).toHaveAttribute('inputmode', 'numeric');
    await expect(page.locator('#pin-format-hint')).toHaveText('Introduce de 4 a 6 dígitos');

    // Test 2: Invalid short PIN (< 4 digits) blocks submit with error and NO API call
    selectPayload = null;
    await pinInput.fill('12');
    await submitBtn.click();
    await expect(errorEl).toBeVisible();
    await expect(errorEl).toHaveText('El PIN debe contener entre 4 y 6 dígitos numéricos');
    expect(selectPayload).toBeNull();

    // Test 3: Non-numeric input does NOT get silently stripped into another valid PIN
    await pinInput.fill('123a');
    await submitBtn.click();
    await expect(errorEl).toBeVisible();
    await expect(errorEl).toHaveText('El PIN debe contener entre 4 y 6 dígitos numéricos');
    expect(selectPayload).toBeNull();

    // Typing clears error
    await pinInput.fill('012');
    await expect(errorEl).toBeHidden();

    // Test 4: Cancel button closes modal without submitting
    await cancelBtn.click();
    await expect(pinModal).toBeHidden();
    expect(selectPayload).toBeNull();

    // Test 5: Valid 4-digit PIN with leading zero ("0123") is preserved as a string
    await page.click('.profile-card[data-profile-id="p_pin4"]');
    await expect(pinModal).toBeVisible();
    await pinInput.fill('0123');
    await submitBtn.click();
    await expect(pinModal).toBeHidden();
    expect(selectPayload).toEqual({ profile_id: 'p_pin4', pin: '0123' });

    // Test 6: Valid 5-digit PIN ("54321") on another card selection
    await page.goto('/#/profiles');
    await expect(page.locator('#profile-switcher-view')).toBeVisible();
    selectPayload = null;
    await page.click('.profile-card[data-profile-id="p_pin4"]');
    await expect(pinModal).toBeVisible();
    await pinInput.fill('54321');
    await submitBtn.click();
    await expect(pinModal).toBeHidden();
    expect(selectPayload).toEqual({ profile_id: 'p_pin4', pin: '54321' });

    // Test 7: Valid 6-digit PIN ("123456") on 6-digit profile
    await page.goto('/#/profiles');
    await expect(page.locator('#profile-switcher-view')).toBeVisible();
    selectPayload = null;
    await page.click('.profile-card[data-profile-id="p_pin6"]');
    await expect(pinModal).toBeVisible();
    await pinInput.fill('123456');
    await submitBtn.click();
    await expect(pinModal).toBeHidden();
    expect(selectPayload).toEqual({ profile_id: 'p_pin6', pin: '123456' });
  });

  test('Profile editor and creation accepts 4-6 digit PINs, rejects short/non-numeric, and protects edits/deletes via current PIN modal', async ({ page }) => {
    let savePayload = null;
    let deletePayload = null;

    await page.route('**/api/profiles/delete', async route => {
      deletePayload = JSON.parse(route.request().postData() || '{}');
      await route.fulfill({ json: { success: true } });
    });

    await page.route('**/api/profiles', async route => {
      if (route.request().method() === 'POST') {
        savePayload = JSON.parse(route.request().postData() || '{}');
        await route.fulfill({
          json: {
            success: true,
            profile: { id: savePayload.id || 'p_new', name: savePayload.name, has_pin: Boolean(savePayload.pin) }
          }
        });
      } else {
        await route.fulfill({ json: mockProfiles });
      }
    });

    await page.goto('/#/profiles');
    await expect(page.locator('#profile-switcher-view')).toBeVisible();
    await page.waitForFunction(() => typeof window.openProfileEditModal === 'function');

    // 1. Create a profile with a 6-digit PIN
    await page.evaluate(() => window.openProfileEditModal('create'));
    const editModal = page.locator('#profile-edit-modal');
    await expect(editModal).toBeVisible();

    const nameInput = page.locator('#profile-name-input');
    const pinInput = page.locator('#profile-pin-input');
    const saveBtn = page.locator('#btn-save-profile');
    const errorDiv = page.locator('#profile-edit-error');

    await nameInput.fill('Nuevo Seis');

    // Enter short PIN (3 digits)
    await pinInput.fill('123');
    await saveBtn.click();
    await expect(errorDiv).toBeVisible();
    await expect(errorDiv).toHaveText('El PIN debe contener entre 4 y 6 dígitos numéricos');
    expect(savePayload).toBeNull();

    // Enter non-numeric PIN
    await pinInput.fill('1234a');
    await saveBtn.click();
    await expect(errorDiv).toBeVisible();
    await expect(errorDiv).toHaveText('El PIN debe contener entre 4 y 6 dígitos numéricos');
    expect(savePayload).toBeNull();

    // Enter valid 6-digit PIN with leading zero ("012345")
    await pinInput.fill('012345');
    await saveBtn.click();
    await expect(editModal).toBeHidden();
    expect(savePayload.name).toBe('Nuevo Seis');
    expect(savePayload.pin).toBe('012345');

    // 2. Edit a PIN-protected profile: requires current PIN (4-6 digits)
    savePayload = null;
    const protectedProfile = { id: 'p_pin6', name: 'Perfil Seis', has_pin: true, color: '#FF6B81', is_kids: false };
    await page.evaluate(p => window.openProfileEditModal('edit', p), protectedProfile);
    await expect(editModal).toBeVisible();

    // Change name and save -> triggers current PIN prompt
    await nameInput.fill('Perfil Seis Modificado');
    await saveBtn.click();

    const currentPinModal = page.locator('form.pin-modal-compact:has-text("PIN actual")');
    await expect(currentPinModal).toBeVisible();
    const currentPinInput = currentPinModal.locator('input[type="password"]');
    const currentPinSubmit = currentPinModal.locator('button[type="submit"]');
    const currentPinError = currentPinModal.locator('.login-error-msg');

    // Try short PIN
    await currentPinInput.fill('99');
    await currentPinSubmit.click();
    await expect(currentPinError).toBeVisible();
    expect(savePayload).toBeNull();

    // Enter valid 6-digit current PIN
    await currentPinInput.fill('654321');
    await currentPinSubmit.click();
    await expect(currentPinModal).toBeHidden();

    // Verify save payload received current_pin
    expect(savePayload.current_pin).toBe('654321');
    expect(savePayload.name).toBe('Perfil Seis Modificado');

    // 3. Delete protected profile: prompts for current PIN
    await page.evaluate(p => window.openProfileEditModal('edit', p), protectedProfile);
    await expect(editModal).toBeVisible();

    page.on('dialog', dialog => dialog.accept());
    await page.click('#btn-delete-profile');

    const deletePinModal = page.locator('form.pin-modal-compact:has-text("PIN actual")');
    await expect(deletePinModal).toBeVisible();
    const deletePinInput = deletePinModal.locator('input[type="password"]');
    await deletePinInput.fill('654321');
    await deletePinModal.locator('button[type="submit"]').click();

    expect(deletePayload).toEqual({ id: 'p_pin6', pin: '654321' });
  });
});
