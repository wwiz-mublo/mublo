const path = require('path');
const { test, expect } = require('@playwright/test');

// MubloRequest(로딩·알럿·확인 창)와 MubloModal 이 공용 window.MubloScrollLock 하나를 쓰는지,
// 잠금과 해제 순서가 엇갈려도 끝나면 body 인라인 overflow/padding-right 가 처음 값으로
// 돌아오는지 확인한다.

const root = path.resolve(__dirname, '../..');
const requestJs = path.join(root, 'public/assets/js/MubloRequest.js');
const modalJs = path.join(root, 'public/assets/js/MubloModal.js');
const pageUrl = 'http://mublo.test/scroll-lock';

async function setup(page, { bodyStyle = '', modalFirst = false } = {}) {
  await page.route(pageUrl, route => route.fulfill({
    contentType: 'text/html',
    body: `<!doctype html><html><body style="${bodyStyle}"><div style="height:3000px">tall</div></body></html>`,
  }));
  await page.route('**/api/v1/csrf/token', route => route.fulfill({
    contentType: 'application/json',
    body: JSON.stringify({ result: 'success', data: { token: 'csrf-test-token' } }),
  }));
  await page.route('**/fail', route => route.fulfill({
    status: 500,
    contentType: 'application/json',
    body: JSON.stringify({ result: 'error', message: 'server error' }),
  }));
  await page.goto(pageUrl);
  for (const file of modalFirst ? [modalJs, requestJs] : [requestJs, modalJs]) {
    await page.addScriptTag({ path: file });
  }
  return bodyState(page);
}

function bodyState(page) {
  return page.evaluate(() => ({
    overflow: document.body.style.overflow,
    paddingRight: document.body.style.paddingRight,
  }));
}

function lockCount(page) {
  return page.evaluate(() => window.MubloScrollLock.count());
}

// 모든 창의 닫힘 애니메이션(200ms)이 끝나 잠금이 0 이 될 때까지 기다린 뒤 처음 값과 비교한다.
async function expectRestored(page, initial) {
  await expect.poll(() => lockCount(page)).toBe(0);
  expect(await bodyState(page)).toEqual(initial);
}

async function expectLocked(page) {
  expect(await lockCount(page)).toBeGreaterThan(0);
  expect((await bodyState(page)).overflow).toBe('hidden');
}

function openModal(page, id) {
  return page.evaluate(modalId => {
    window.__modals = window.__modals || {};
    window.__modals[modalId] = new MubloModal({ id: modalId, title: modalId, content: 'body' });
    window.__modals[modalId].open();
  }, id);
}

function closeModal(page, id) {
  return page.evaluate(modalId => window.__modals[modalId].close(), id);
}

test('both scripts share one MubloScrollLock regardless of load order', async ({ page }) => {
  await setup(page, { modalFirst: true });
  await openModal(page, 'm1');
  await page.evaluate(() => MubloRequest.showAlert('hi', 'info'));
  expect(await lockCount(page)).toBe(2);
});

test('modal close followed by a failing loading request restores scroll (reported case)', async ({ page }) => {
  const initial = await setup(page);
  await openModal(page, 'm1');
  await page.evaluate(() => {
    window.__modals.m1.close();
    MubloRequest.requestJson('/fail', {}, { loading: true }).catch(() => {});
  });
  await page.locator('.mublo-alert__btn').click();
  await expectRestored(page, initial);
});

test('alert over modal: alert closed first, then modal', async ({ page }) => {
  const initial = await setup(page);
  await openModal(page, 'm1');
  await page.evaluate(() => MubloRequest.showAlert('hi', 'info'));
  await page.locator('.mublo-alert__btn').click();
  await expect(page.locator('#mublo-alert-overlay')).toHaveCount(0);
  await expectLocked(page);
  await closeModal(page, 'm1');
  await expectRestored(page, initial);
});

test('alert over modal: modal closed first, then alert', async ({ page }) => {
  const initial = await setup(page);
  await openModal(page, 'm1');
  await page.evaluate(() => MubloRequest.showAlert('hi', 'info'));
  await closeModal(page, 'm1');
  await expect(page.locator('#m1')).toHaveCount(0);
  await expectLocked(page);
  await page.locator('.mublo-alert__btn').click();
  await expectRestored(page, initial);
});

test('modal opened from the alert onClose callback', async ({ page }) => {
  const initial = await setup(page);
  await page.evaluate(() => {
    MubloRequest.showAlert('hi', 'info', {
      onClose: () => {
        window.__modals = { m1: new MubloModal({ id: 'm1', title: 'm1', content: 'body' }) };
        window.__modals.m1.open();
      },
    });
  });
  await page.locator('.mublo-alert__btn').click();
  await expect(page.locator('#mublo-alert-overlay')).toHaveCount(0);
  await expectLocked(page);
  await closeModal(page, 'm1');
  await expectRestored(page, initial);
});

test('two stacked modals closed in opening order', async ({ page }) => {
  const initial = await setup(page);
  await openModal(page, 'm1');
  await openModal(page, 'm2');
  await closeModal(page, 'm1');
  await expect(page.locator('#m1')).toHaveCount(0);
  await expectLocked(page);
  await closeModal(page, 'm2');
  await expectRestored(page, initial);
});

test('modal closed while a loading request is still pending', async ({ page }) => {
  const initial = await setup(page);
  let release;
  const gate = new Promise(resolve => { release = resolve; });
  await page.route('**/slow', async route => {
    await gate;
    await route.fulfill({ contentType: 'application/json', body: JSON.stringify({ result: 'success', data: {} }) });
  });
  await openModal(page, 'm1');
  await page.evaluate(() => {
    window.__slow = MubloRequest.requestJson('/slow', {}, { loading: true });
  });
  await closeModal(page, 'm1');
  await expect(page.locator('#m1')).toHaveCount(0);
  await expectLocked(page);
  release();
  await page.evaluate(() => window.__slow);
  await expectRestored(page, initial);
});

test('inline body overflow/padding present before any lock is preserved', async ({ page }) => {
  const initial = await setup(page, { bodyStyle: 'overflow: auto; padding-right: 7px' });
  expect(initial).toEqual({ overflow: 'auto', paddingRight: '7px' });
  await openModal(page, 'm1');
  await page.evaluate(() => {
    window.__modals.m1.close();
    MubloRequest.requestJson('/fail', {}, { loading: true }).catch(() => {});
  });
  await page.locator('.mublo-alert__btn').click();
  await expectRestored(page, initial);
});

test('MubloRequest.destroy releases only its own locks', async ({ page }) => {
  const initial = await setup(page);
  await openModal(page, 'm1');
  await page.evaluate(() => {
    MubloRequest.showAlert('hi', 'info');
    MubloRequest.destroy();
  });
  expect(await lockCount(page)).toBe(1);
  await expectLocked(page);
  await closeModal(page, 'm1');
  await expectRestored(page, initial);
});

test('reopening the same id with a new instance does not leak the old lock', async ({ page }) => {
  const initial = await setup(page);
  await page.evaluate(() => {
    window.__a = new MubloModal({ id: 'same', title: 'a', content: 'a' });
    window.__b = new MubloModal({ id: 'same', title: 'b', content: 'b' });
    window.__a.open();
    window.__b.open();
  });
  expect(await lockCount(page)).toBe(1);
  await expect(page.locator('#same')).toHaveCount(1);
  await page.evaluate(() => window.__b.close());
  await expectRestored(page, initial);
});

test('a new instance opened while the old one with the same id is still closing stays open', async ({ page }) => {
  const initial = await setup(page);
  await page.evaluate(() => {
    window.__a = new MubloModal({ id: 'same', title: 'a', content: 'a' });
    window.__a.open();
    window.__a.close();
    window.__b = new MubloModal({ id: 'same', title: 'b', content: 'b' });
    window.__b.open();
  });
  await page.waitForTimeout(400);
  await expect(page.locator('#same')).toHaveCount(1);
  await expectLocked(page);
  expect(await page.evaluate(() => MubloModal._instances.get('same') === window.__b)).toBe(true);
  await page.evaluate(() => window.__b.close());
  await expectRestored(page, initial);
});

test('the same instance reopened while closing stays open', async ({ page }) => {
  const initial = await setup(page);
  await openModal(page, 'm1');
  await page.evaluate(() => {
    window.__modals.m1.close();
    window.__modals.m1.open();
  });
  await page.waitForTimeout(400);
  await expect(page.locator('#m1')).toHaveCount(1);
  expect(await lockCount(page)).toBe(1);
  await closeModal(page, 'm1');
  await expectRestored(page, initial);
});
