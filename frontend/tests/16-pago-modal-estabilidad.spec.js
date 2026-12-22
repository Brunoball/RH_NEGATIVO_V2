// Regresión visual de apertura: no registra pagos ni ejecuta ARCA.
const { test, expect } = require('./fixtures/auth.fixture');
const { createQuotaCategory, createQuotaSocio, currentYear } = require('./helpers/cuotas.helper');
const { todayIso } = require('./helpers/data.helper');

const period = () => Math.min(6, Math.max(1, Math.ceil(Number(todayIso().slice(5, 7)) / 2)));

for (const slowAction of ['facturacion_estado', 'cuotas_contextos_pago']) {
  test(`modal de pagos: tamaño estable cuando tarda ${slowAction}`, async ({ page, request }) => {
    const category = await createQuotaCategory(request);
    const socio = await createQuotaSocio(request, 'ESTABILIDAD MODAL', category.item.id_categoria);
    await page.setViewportSize({ width: 1366, height: 900 });
    await page.goto('/cuotas');
    await page.getByLabel('Año').selectOption(String(currentYear()));
    await page.getByLabel('Mes', { exact: true }).selectOption(String(period()));
    await page.getByRole('textbox', { name: 'ID', exact: true }).fill(String(socio.item.id_socio));
    const row = page.getByRole('row').filter({ hasText: socio.data.nombre }).last();
    await expect(row).toBeVisible();

    let release;
    const gate = new Promise((resolve) => { release = resolve; });
    const pattern = new RegExp('api\\.php\\?[^#]*action=' + slowAction + '(?:&|$)');
    const handler = async (route) => {
      if (route.request().method() === 'GET') await gate;
      await route.continue();
    };
    await page.route(pattern, handler);
    try {
      const fastAction = slowAction === 'facturacion_estado' ? 'cuotas_contextos_pago' : 'facturacion_estado';
      const firstDone = page.waitForResponse((response) =>
        response.request().method() === 'GET' && new URL(response.url()).searchParams.get('action') === fastAction
      );
      await row.getByRole('button', { name: `Registrar pago de ${socio.data.nombre}` }).click();
      const modal = page.locator('.cuotas-payment-modal[role="dialog"]');
      await expect(modal).toBeVisible();
      const body = modal.locator('.entity-modal__body');
      await expect(body).toHaveAttribute('aria-busy', 'true');
      await expect(modal.getByRole('checkbox', { name: 'Facturar pago' })).toHaveCount(0);
      await expect(modal.locator('button[type="submit"]')).toBeDisabled();
      const initial = await modal.evaluate((element) => ({ width: element.offsetWidth, height: element.offsetHeight }));
      await firstDone;
      // Sigue mostrando un único estado de carga, sin formulario parcial.
      await expect(body).toHaveAttribute('aria-busy', 'true');
      const samples = modal.evaluate(async (element) => {
        const measurements = [];
        for (let i = 0; i < 25; i++) {
          await new Promise(requestAnimationFrame);
          measurements.push({ width: element.offsetWidth, height: element.offsetHeight, animating: element.classList.contains('is-size-transitioning') });
        }
        return measurements;
      });
      release();
      await expect(body).toHaveAttribute('aria-busy', 'false', { timeout: 15000 });
      await expect(modal.getByRole('checkbox', { name: 'Facturar pago' })).toBeVisible();
      const final = await modal.evaluate((element) => ({ width: element.offsetWidth, height: element.offsetHeight }));
      expect(final).toEqual(initial);
      for (const sample of await samples) {
        expect(sample).toEqual({ ...initial, animating: false });
      }
      await modal.getByRole('button', { name: 'Cerrar', exact: true }).click();
      await expect(modal).toHaveCount(0);
    } finally {
      release();
      await page.unroute(pattern, handler);
    }
  });
}
