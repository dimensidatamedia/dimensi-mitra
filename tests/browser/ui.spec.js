const { test, expect } = require('@playwright/test');

const routes = [
  ['/dashboard', 'Dashboard'],
  ['/accounts', 'Manajemen akun'],
  ['/routers', 'Router MikroTik'],
  ['/packages', 'Paket Hotspot'],
  ['/vouchers', 'Generator Voucher'],
  ['/sales', 'Riwayat Penjualan'],
  ['/sync', 'Sync Center'],
  ['/anomalies', 'Anomaly Center'],
  ['/invoices', 'Invoice & Pembayaran'],
  ['/reports', 'Laporan'],
  ['/print-settings', 'Kontrol Cetak'],
  ['/monitoring', 'Monitoring'],
  ['/audit', 'Audit Log'],
  ['/backups', 'Backup & Restore']
];

async function assertNoPageOverflow(page, label) {
  const dimensions = await page.evaluate(() => ({
    viewport: document.documentElement.clientWidth,
    document: document.documentElement.scrollWidth
  }));
  expect(
    dimensions.document,
    `Unexpected horizontal page overflow on ${label}: ${JSON.stringify(dimensions)}`
  ).toBeLessThanOrEqual(dimensions.viewport + 2);
}

test('login, module navigation and responsive layouts', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 });
  const loginResponse = await page.goto('/login');
  expect(loginResponse.status()).toBe(200);
  await expect(page.getByRole('heading', { name: 'Masuk ke DIMENSI MITRA' })).toBeVisible();
  await expect(page.getByLabel('Email')).toBeVisible();
  await expect(page.getByLabel('Password')).toBeVisible();
  await assertNoPageOverflow(page, 'login / mobile');

  await page.getByLabel('Email').fill('ui-test@dimensi.test');
  await page.getByLabel('Password').fill('Browser-Test-Only-2026!');
  await Promise.all([
    page.waitForURL('**/dashboard'),
    page.getByRole('button', { name: 'Masuk' }).click()
  ]);
  await expect(page.locator('.sidebar')).toBeVisible();
  await expect(page.locator('main.content-area')).toBeVisible();

  for (const [path, heading] of routes) {
    for (const viewport of [
      { width: 1440, height: 900, label: 'desktop' },
      { width: 390, height: 844, label: 'mobile' }
    ]) {
      await page.setViewportSize({ width: viewport.width, height: viewport.height });
      const response = await page.goto(path);
      expect(response.status(), `${path} should render successfully`).toBe(200);
      await expect(page.locator('main.content-area h1').first()).toHaveText(heading);
      await expect(page.locator('.sidebar')).toBeVisible();
      await expect(page.locator('nav[aria-label="Navigasi utama"]')).toBeVisible();
      await expect(page.locator('.app-topbar')).toBeVisible();
      await assertNoPageOverflow(page, `${path} / ${viewport.label}`);

      if (viewport.label === 'mobile') {
        const activeLinks = page.locator('.nav-link[aria-current="page"]');
        await expect(activeLinks).toHaveCount(1);
      }

      const slug = path.slice(1).replaceAll('/', '-') || 'home';
      await page.screenshot({
        path: `test-results/${slug}-${viewport.label}.png`,
        fullPage: true,
        animations: 'disabled'
      });
    }
  }

  await page.getByRole('button', { name: 'Keluar dari aplikasi' }).click();
  await page.waitForURL('**/login');
  await expect(page.getByRole('heading', { name: 'Masuk ke DIMENSI MITRA' })).toBeVisible();
});
