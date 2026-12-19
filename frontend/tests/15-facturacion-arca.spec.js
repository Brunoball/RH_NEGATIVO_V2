// Facturación electrónica ARCA (Factura C / Nota de Crédito C) + documentos privados.
//
// SEGURIDAD: toda solicitud de Playwright lleva X-RH-E2E y el backend la fuerza
// al entorno MOCK (simulador WSFE + almacenamiento local privado). Ninguna
// prueba puede emitir comprobantes reales ni escribir en R2, aunque
// ARCA_ENABLED/ARCA_ALLOW_REAL_EMISSION estuvieran activos. El servidor de
// testing debe tener FISCAL_E2E_MOCK_ENABLED=true en su .env privado.
const crypto = require('crypto');
const { test, expect } = require('./fixtures/auth.fixture');
const { apiBinaryResult, apiCall, apiResult, createApiSession, closeApiSession, expectApiError } = require('./helpers/api.helper');
const { todayIso } = require('./helpers/data.helper');
const { userData } = require('./fixtures/configuracion.fixture');
const { cuotaFamilyData } = require('./fixtures/cuotas.fixture');
const {
  createQuotaCategory,
  createQuotaSocio,
  currentYear,
  quotaCatalogs,
} = require('./helpers/cuotas.helper');

const key = () => crypto.randomUUID().replace(/-/g, '');
const scenario = (name) => ({ 'X-RH-E2E-FISCAL': name });
const YEAR = currentYear();

let ctx = null;
let fiscal = null;

async function newSocio(request, label) {
  const { item } = await createQuotaSocio(request, `FE ${label}`, ctx.category.item.id_categoria);
  return item;
}

function paymentBody(socio, periodId, extra = {}) {
  return {
    id_socio: socio.id_socio,
    anio: YEAR,
    mes: periodId,
    fecha_pago: todayIso(),
    id_medio_pago: ctx.medium.id_medio_pago,
    aplicar_familia: false,
    ...extra,
  };
}

async function payInvoiced(request, socio, periodId, { headers = {}, extra = {}, idempotencyKey = key() } = {}) {
  return apiCall(request, 'cuotas_registrar_pago', {
    method: 'POST',
    data: { ...paymentBody(socio, periodId, extra), facturar: true, idempotency_key: idempotencyKey },
    headers,
  });
}

async function documentsFor(request, socio, periodId) {
  const response = await apiCall(request, 'facturacion_comprobantes', {
    params: { id_socio: socio.id_socio, anio: YEAR, id_periodo: periodId },
  });
  return response.comprobantes;
}

async function paidRow(request, socio, periodId) {
  const response = await apiCall(request, 'cuotas_listar', {
    params: { estado: 'PAGADOS', anio: YEAR, mes: periodId, id_socio: socio.id_socio, incluir_catalogos: 0 },
  });
  return (response.items || [])[0] || null;
}

// Contabilidad ubica los cobros por FECHA DE PAGO (hoy), no por período aplicado.
async function memberIncome(request, socio) {
  const paymentPeriod = Math.max(1, Math.min(6, Math.ceil(Number(todayIso().slice(5, 7)) / 2)));
  const response = await apiCall(request, 'contable_ingresos_socios', {
    params: { anio: YEAR, periodo: paymentPeriod, id_socio: socio.id_socio },
  });
  const items = response.detalle?.items || [];
  return {
    count: items.length,
    total: items.reduce((sum, item) => sum + Number(item.monto ?? item.importe ?? 0), 0),
  };
}

async function retry(request, idComprobante) {
  return apiCall(request, 'facturacion_reintentar', { method: 'POST', data: { id_comprobante: idComprobante } });
}

test.describe.configure({ mode: 'serial' });

// Preparación común a todos los grupos del archivo (API e interfaz).
test.beforeAll(async ({ request }) => {
  expect(process.env.PW_ENVIRONMENT).toBe('local');
  const estado = await apiCall(request, 'facturacion_estado');
  fiscal = estado.facturacion;
  expect(fiscal, 'Se requiere un servidor aislado con MOCK disponible').toMatchObject({
    disponible: true, simulado: true, modo: 'SIMULADO',
  });
  const catalogs = await quotaCatalogs(request);
  ctx = { category: await createQuotaCategory(request), medium: catalogs.medium };
});

test.describe('Facturación electrónica ARCA (simulada)', () => {



  test('32/33. el backend fuerza el modo simulado para Playwright y no expone secretos', async ({ request }) => {
    const estado = await apiCall(request, 'facturacion_estado');
    expect(estado.facturacion.simulado).toBe(true);
    expect(estado.facturacion.modo).toBe('SIMULADO');
    const text = JSON.stringify(estado);
    for (const forbidden of ['R2_', 'SECRET', 'rhnegativo.key', '/private/', 'Token', 'Sign']) {
      expect(text).not.toContain(forbidden);
    }
  });

  test('1/11/30. pago con facturación: Factura C autorizada, PDF privado y vínculo en Pagados', async ({ request }) => {
    const socio = await newSocio(request, 'NORMAL');
    const before = await memberIncome(request, socio);
    const result = await payInvoiced(request, socio, 1);

    expect(result.facturacion.estado).toBe('AUTORIZADO');
    expect(result.facturacion.comprobantes).toHaveLength(1);
    const invoice = result.facturacion.comprobantes[0];
    expect(invoice.tipo).toBe('Factura C');
    expect(invoice.numero_formateado).toMatch(/^\d{5}-\d{8}$/);
    expect(invoice.cae).toMatch(/^\d{14}$/);
    expect(invoice.simulado).toBe(true);
    expect(Number(invoice.importe_total)).toBe(Number(result.items[0].monto));
    expect(invoice.documento_disponible).toBe(true);

    const row = await paidRow(request, socio, 1);
    expect(row.facturacion.id_comprobante).toBe(invoice.id_comprobante);
    expect(row.facturacion.documento_disponible).toBe(true);

    const pdf = await apiBinaryResult(request, 'facturacion_comprobante_pdf', { params: { id_comprobante: invoice.id_comprobante } });
    expect(pdf.status).toBe(200);
    expect(pdf.headers['content-type']).toContain('application/pdf');
    expect(pdf.headers['cache-control']).toContain('no-store');
    expect(pdf.buffer.subarray(0, 5).toString()).toBe('%PDF-');
    expect(pdf.buffer.toString('latin1')).toContain('%%EOF');

    // 34. Contabilidad: la factura no agrega un segundo ingreso.
    const after = await memberIncome(request, socio);
    expect(after.count).toBe(before.count + 1);
    expect(Math.round((after.total - before.total) * 100)).toBe(Math.round(Number(result.items[0].monto) * 100));
  });

  test('2/12. pago sin facturación conserva el flujo existente y se elimina normalmente', async ({ request }) => {
    const socio = await newSocio(request, 'SIN FACTURA');
    const result = await apiCall(request, 'cuotas_registrar_pago', { method: 'POST', data: paymentBody(socio, 2) });
    expect(result.facturacion).toBeUndefined();
    const row = await paidRow(request, socio, 2);
    expect(row.facturacion).toBeNull();
    await apiCall(request, 'cuotas_eliminar_pago', { method: 'POST', data: { id_pago: result.items[0].id_pago } });
    expect(await documentsFor(request, socio, 2)).toHaveLength(0);
  });

  test('4. varios meses en un pago: una sola Factura C con el detalle', async ({ request }) => {
    const socio = await newSocio(request, 'VARIOS MESES');
    const result = await apiCall(request, 'cuotas_registrar_pagos', {
      method: 'POST',
      data: {
        facturar: true,
        idempotency_key: key(),
        fecha_pago: todayIso(),
        id_medio_pago: ctx.medium.id_medio_pago,
        pagos: [1, 2, 3].map((mes) => ({ id_socio: socio.id_socio, anio: YEAR, mes })),
      },
    });
    expect(result.items).toHaveLength(3);
    expect(result.facturacion.comprobantes).toHaveLength(1);
    const total = result.items.reduce((sum, item) => sum + Number(item.monto), 0);
    expect(Number(result.facturacion.comprobantes[0].importe_total)).toBeCloseTo(total, 2);
    const docs = await documentsFor(request, socio, 2);
    expect(docs).toHaveLength(1);
    expect(docs[0].lineas).toHaveLength(3);
    for (const item of result.items) {
      const row = await paidRow(request, socio, item.id_periodo);
      expect(row.facturacion.id_comprobante).toBe(docs[0].id_comprobante);
    }
  });

  test('5. pago familiar: una factura por integrante receptor, sin duplicar', async ({ request }) => {
    const first = await newSocio(request, 'FAM UNO');
    const second = await newSocio(request, 'FAM DOS');
    const family = cuotaFamilyData();
    const saved = await apiCall(request, 'familias_guardar', {
      method: 'POST',
      data: {
        nombre: family.nombre,
        observaciones: family.descripcion,
        integrantes: [first, second].map((member) => ({ id_socio: member.id_socio, desde: todayIso() })),
      },
    });
    const period = Math.max(1, Math.min(6, Math.ceil(Number(todayIso().slice(5, 7)) / 2)));
    const context = await apiCall(request, 'cuotas_contexto_pago', {
      params: { id_socio: first.id_socio, anio: YEAR, mes: period, fecha_pago: todayIso() },
    });
    const members = (context.familia?.integrantes || []).filter((member) => member.puede_pagar);
    expect(members.length).toBe(2);
    const result = await apiCall(request, 'cuotas_registrar_pagos', {
      method: 'POST',
      data: {
        modo_pago: 'FAMILIAR',
        facturar: true,
        idempotency_key: key(),
        fecha_pago: todayIso(),
        id_medio_pago: ctx.medium.id_medio_pago,
        pagos: members.map((member) => ({
          id_socio: member.id_socio,
          anio: YEAR,
          mes: period,
          id_familia: saved.item.id_familia,
          monto_esperado: Number(member.monto_sugerido),
        })),
      },
    });
    expect(result.facturacion.comprobantes).toHaveLength(2);
    const receivers = result.facturacion.comprobantes.map((doc) => doc.id_socio_receptor).sort();
    expect(receivers).toEqual([first.id_socio, second.id_socio].sort());
    for (const doc of result.facturacion.comprobantes) {
      const paid = result.items.find((item) => item.id_socio === doc.id_socio_receptor);
      expect(Number(doc.importe_total)).toBeCloseTo(Number(paid.monto), 2);
    }
  });

  test('6. monto personalizado/descuento: la factura refleja el importe económico real', async ({ request }) => {
    const socio = await newSocio(request, 'PERSONALIZADO');
    const result = await payInvoiced(request, socio, 3, { extra: { monto: 3210.5, monto_personalizado: true } });
    expect(result.items[0].tipo_pago).toBe('MONTO_PERSONALIZADO');
    expect(result.facturacion.comprobantes[0].importe_total).toBe('3210.50');
  });

  test('7. condonación: nunca se factura', async ({ request }) => {
    const socio = await newSocio(request, 'CONDONA');
    await apiCall(request, 'cuotas_condonar_pago', {
      method: 'POST',
      data: { id_socio: socio.id_socio, anio: YEAR, mes: 4, fecha_condonacion: todayIso(), facturar: true },
    });
    expect(await documentsFor(request, socio, 4)).toHaveLength(0);
  });

  test('8/9. código de barras usa el mismo servicio; consultar el cupón no factura', async ({ request }) => {
    const socio = await newSocio(request, 'BARRAS');
    // Lo que hace el lector antes de confirmar (y la impresión de cupones): sólo lectura.
    await apiCall(request, 'cuotas_contexto_pago', { params: { id_socio: socio.id_socio, anio: YEAR, mes: 5, fecha_pago: todayIso() } });
    await apiCall(request, 'cuotas_listar', { params: { estado: 'DEUDORES', anio: YEAR, mes: 5, id_socio: socio.id_socio } });
    expect(await documentsFor(request, socio, 5)).toHaveLength(0);
    const result = await payInvoiced(request, socio, 5, { extra: { monto: Number((await apiCall(request, 'cuotas_contexto_pago', { params: { id_socio: socio.id_socio, anio: YEAR, mes: 5, fecha_pago: todayIso() } })).principal.monto_sugerido) } });
    expect(result.facturacion.estado).toBe('AUTORIZADO');
  });

  test('11/13/14. pago facturado: el borrado directo exige NC; la reversión emite NC C asociada', async ({ request }) => {
    const socio = await newSocio(request, 'REVERSION');
    const result = await payInvoiced(request, socio, 6);
    const paymentId = result.items[0].id_pago;
    const invoice = result.facturacion.comprobantes[0];
    const income = await memberIncome(request, socio);

    await expectApiError(request, 'cuotas_eliminar_pago', { method: 'POST', data: { id_pago: paymentId } }, {
      status: 409,
      code: 'PAGO_FACTURADO_REQUIERE_NC',
    });
    await expectApiError(request, 'facturacion_revertir_pago', {
      method: 'POST', data: { id_pago: paymentId, motivo: '', idempotency_key: key() },
    }, { code: 'MOTIVO_REQUERIDO' });

    const reversal = await apiCall(request, 'facturacion_revertir_pago', {
      method: 'POST', data: { id_pago: paymentId, motivo: 'PW E2E REVERSION DE PRUEBA', idempotency_key: key() },
    });
    expect(reversal.reversion.completada).toBe(true);
    expect(reversal.nota_credito.tipo).toBe('Nota de Crédito C');
    expect(reversal.nota_credito.id_comprobante_asociado).toBe(invoice.id_comprobante);
    expect(reversal.nota_credito.importe_total).toBe(invoice.importe_total);
    expect(reversal.factura.anulada).toBe(true);
    expect(await paidRow(request, socio, 6)).toBeNull();

    const docs = await documentsFor(request, socio, 6);
    expect(docs).toHaveLength(1);
    expect(docs[0].autorizado).toBe(true);
    expect(docs[0].cae).toBe(invoice.cae);
    expect(docs[0].notas_credito).toHaveLength(1);
    expect(docs[0].lineas[0].vinculo_activo).toBe(false);
    expect(docs[0].lineas[0].id_pago_origen).toBe(paymentId);
    for (const id of [invoice.id_comprobante, reversal.nota_credito.id_comprobante]) {
      const pdf = await apiBinaryResult(request, 'facturacion_comprobante_pdf', { params: { id_comprobante: id } });
      expect(pdf.status).toBe(200);
    }
    const after = await memberIncome(request, socio);
    expect(after.count).toBe(income.count - 1);

    // No se puede emitir otra NC para la misma reversión.
    await expectApiError(request, 'facturacion_revertir_pago', {
      method: 'POST', data: { id_pago: paymentId, motivo: 'PW E2E OTRA VEZ', idempotency_key: key() },
    }, { code: 'PAGO_SIN_FACTURA' });
  });

  test('36. reversión de factura agrupada: se revierte la operación completa', async ({ request }) => {
    const socio = await newSocio(request, 'AGRUPADA');
    const result = await apiCall(request, 'cuotas_registrar_pagos', {
      method: 'POST',
      data: {
        facturar: true, idempotency_key: key(), fecha_pago: todayIso(), id_medio_pago: ctx.medium.id_medio_pago,
        pagos: [4, 5].map((mes) => ({ id_socio: socio.id_socio, anio: YEAR, mes })),
      },
    });
    const reversal = await apiCall(request, 'facturacion_revertir_pago', {
      method: 'POST', data: { id_pago: result.items[0].id_pago, motivo: 'PW E2E AGRUPADA', idempotency_key: key() },
    });
    expect(reversal.reversion.completada).toBe(true);
    expect(await paidRow(request, socio, 4)).toBeNull();
    expect(await paidRow(request, socio, 5)).toBeNull();
    expect(Number(reversal.nota_credito.importe_total)).toBeCloseTo(
      result.items.reduce((sum, item) => sum + Number(item.monto), 0),
      2,
    );
  });

  test('15. rechazo de Factura C: el pago queda registrado sin factura y se informa', async ({ request }) => {
    const socio = await newSocio(request, 'RECHAZO FC');
    const result = await payInvoiced(request, socio, 1, { headers: scenario('RECHAZO') });
    expect(result.facturacion.estado).toBe('RECHAZADO');
    expect(result.mensaje).toContain('rechaz');
    const row = await paidRow(request, socio, 1);
    expect(row).not.toBeNull();
    expect(row.facturacion).toBeNull();
    expect(row.historial_fiscal).toBe(true);
    await apiCall(request, 'cuotas_eliminar_pago', { method: 'POST', data: { id_pago: row.id_pago } });
  });

  test('V2. rechazo corregido usa el mismo pago y una revisión de un solo uso', async ({ request }) => {
    const socio = await newSocio(request, 'REINTENTO');
    const result = await payInvoiced(request, socio, 1, { headers: scenario('RECHAZO') });
    const payment = result.items[0].id_pago;
    const [doc] = await documentsFor(request, socio, 1);
    expect(doc.estado_fiscal).toBe('RECHAZADO');
    expect(doc.cae).toBeNull();
    expect(doc.documento_disponible).toBe(false);
    expect(doc.detalle_rechazo.length).toBeGreaterThan(0);
    expect((await paidRow(request, socio, 1)).factura_rechazada).toBe(true);
    const data = { id_comprobante: doc.id_comprobante, revision_rechazo: doc.correccion.revision };
    const fixed = await apiCall(request, 'facturacion_reintentar', { method: 'POST', data });
    expect(fixed.comprobante.estado_fiscal).toBe('AUTORIZADO');
    await expectApiError(request, 'facturacion_reintentar', { method: 'POST', data }, { status: 409, code: 'REVISION_INVALIDA' });
    expect((await paidRow(request, socio, 1)).id_pago).toBe(payment);
    const docs = await documentsFor(request, socio, 1);
    expect(docs).toHaveLength(1);
    expect(docs[0].rechazos_previos).toHaveLength(1);
    expect(docs[0].cae).toBe(fixed.comprobante.cae);
  });

  test('V2. autorización parcial por receptor y recuperación individual', async ({ request }) => {
    const members = [await newSocio(request, 'PARCIAL UNO'), await newSocio(request, 'PARCIAL DOS')];
    const data = { facturar: true, idempotency_key: key(), fecha_pago: todayIso(), id_medio_pago: ctx.medium.id_medio_pago,
      pagos: members.map((s) => ({ id_socio: s.id_socio, anio: YEAR, mes: 2 })) };
    const res = await apiCall(request, 'cuotas_registrar_pagos', { method: 'POST', data, headers: scenario('RECHAZO_PRIMERO') });
    expect(res.facturacion.estado).toBe('PARCIAL');
    expect(res.facturacion.totales).toMatchObject({ autorizados: 1, rechazados: 1 });
    const ok = res.facturacion.comprobantes.find(d => d.autorizado);
    const bad = members.find(s => s.id_socio !== ok.id_socio_receptor);
    const [doc] = await documentsFor(request, bad, 2);
    await apiCall(request, 'facturacion_reintentar', { method: 'POST',
      data: { id_comprobante: doc.id_comprobante, revision_rechazo: doc.correccion.revision } });
    const replay = await apiCall(request, 'cuotas_registrar_pagos', { method: 'POST', data });
    expect(replay.facturacion.estado).toBe('AUTORIZADO');
    expect(replay.facturacion.comprobantes.find(d => d.id_comprobante === ok.id_comprobante).cae).toBe(ok.cae);
    expect(replay.items.map(p => p.id_pago)).toEqual(res.items.map(p => p.id_pago));
  });

  test('V2. la lectura negativa transitoria conserva el comprobante y el pago', async ({ request }) => {
    const socio = await newSocio(request, 'LECTURA');
    const result = await payInvoiced(request, socio, 2, { headers: scenario('LECTURA_DEMORADA') });
    const [doc] = result.facturacion.comprobantes;
    expect(doc.estado_fiscal).toBe('INCIERTO');
    expect(doc.documento_disponible).toBe(false);
    const after = await retry(request, doc.id_comprobante);
    expect(after.comprobante.estado_fiscal).toBe('AUTORIZADO');
    expect((await retry(request, doc.id_comprobante)).comprobante.cae).toBe(after.comprobante.cae);
    expect((await paidRow(request, socio, 2)).id_pago).toBe(result.items[0].id_pago);
    expect(await documentsFor(request, socio, 2)).toHaveLength(1);
  });

  test('16. rechazo de Nota de Crédito: no hay reversión económica', async ({ request }) => {
    const socio = await newSocio(request, 'RECHAZO NC');
    const result = await payInvoiced(request, socio, 2);
    await expectApiError(request, 'facturacion_revertir_pago', {
      method: 'POST', data: { id_pago: result.items[0].id_pago, motivo: 'PW E2E RECHAZO NC', idempotency_key: key() },
      headers: scenario('RECHAZO'),
    }, { status: 422, code: 'NC_RECHAZADA' });
    const row = await paidRow(request, socio, 2);
    expect(row.id_pago).toBe(result.items[0].id_pago);
    expect(row.facturacion.estado_fiscal).toBe('AUTORIZADO');
  });

  test('17/18. timeout: resultado incierto conciliado con FECompConsultar sin reemitir', async ({ request }) => {
    const socio = await newSocio(request, 'TIMEOUT');
    const authorized = await payInvoiced(request, socio, 3, { headers: scenario('TIMEOUT_AUTORIZADO') });
    expect(authorized.facturacion.estado).toBe('AUTORIZADO');

    const other = await newSocio(request, 'TIMEOUT SIN PROC');
    const pending = await payInvoiced(request, other, 3, { headers: scenario('TIMEOUT_SIN_PROCESAR') });
    expect(pending.facturacion.estado).toBe('PENDIENTE');
    const doc = pending.facturacion.comprobantes[0];
    await expectApiError(request, 'cuotas_eliminar_pago', { method: 'POST', data: { id_pago: pending.items[0].id_pago } }, { code: 'FACTURACION_EN_CURSO' });
    const recovered = await retry(request, doc.id_comprobante);
    expect(recovered.comprobante.estado_fiscal).toBe('AUTORIZADO');
    expect(await documentsFor(request, other, 3)).toHaveLength(1);
  });

  test('19/20. doble confirmación y reintento: misma clave, un único cobro y factura', async ({ request }) => {
    const socio = await newSocio(request, 'IDEMPOTENCIA');
    const sameKey = key();
    const [a, b] = await Promise.all([
      apiResult(request, 'cuotas_registrar_pago', { method: 'POST', data: { ...paymentBody(socio, 4), facturar: true, idempotency_key: sameKey } }),
      apiResult(request, 'cuotas_registrar_pago', { method: 'POST', data: { ...paymentBody(socio, 4), facturar: true, idempotency_key: sameKey } }),
    ]);
    expect([a.status, b.status].filter((status) => status === 200).length).toBeGreaterThanOrEqual(1);
    const replay = await payInvoiced(request, socio, 4, { idempotencyKey: sameKey });
    expect(replay.reintento_idempotente).toBe(true);
    expect(await documentsFor(request, socio, 4)).toHaveLength(1);
    await expectApiError(request, 'cuotas_registrar_pago', {
      method: 'POST', data: { ...paymentBody(socio, 5), facturar: true, idempotency_key: sameKey },
    }, { code: 'IDEMPOTENCIA_CONFLICTO' });
  });

  test('21/22. solicitudes concurrentes: un solo pago por cuota y numeración sin duplicados', async ({ request }) => {
    const socio = await newSocio(request, 'CONCURRENTE');
    const results = await Promise.all([1, 2].map(() => apiResult(request, 'cuotas_registrar_pago', {
      method: 'POST', data: { ...paymentBody(socio, 6), facturar: true, idempotency_key: key() },
    })));
    expect(results.filter((r) => r.ok)).toHaveLength(1);
    expect(results.find((r) => !r.ok).body.codigo).toBe('CUOTA_YA_REGISTRADA');
    expect(await documentsFor(request, socio, 6)).toHaveLength(1);

    // Las altas de socios se hacen en serie (regla existente de numeración de socios);
    // lo concurrente es la facturación.
    const socios = [];
    for (const i of [1, 2, 3]) socios.push(await newSocio(request, `NUMERACION ${i}`));
    const paid = await Promise.all(socios.map((s) => payInvoiced(request, s, 1)));
    const numbers = paid
      .flatMap((p) => p.facturacion.comprobantes)
      .filter((doc) => doc.autorizado)
      .map((doc) => doc.numero);
    expect(new Set(numbers).size).toBe(numbers.length);
    for (const p of paid) {
      for (const doc of p.facturacion.comprobantes.filter((d) => !d.autorizado)) {
        expect((await retry(request, doc.id_comprobante)).comprobante.estado_fiscal).toBe('AUTORIZADO');
      }
    }
  });

  test('23/24/25. falla de PDF o de almacenamiento: recuperación documental sin nueva emisión', async ({ request }) => {
    for (const [label, name] of [['PDF', 'FALLA_PDF'], ['R2', 'FALLA_STORAGE']]) {
      const socio = await newSocio(request, `DOC ${label}`);
      const result = await payInvoiced(request, socio, 2, { headers: scenario(name) });
      const doc = result.facturacion.comprobantes[0];
      expect(doc.autorizado).toBe(true);
      expect(doc.documento_disponible).toBe(false);
      const pdf = await apiResult(request, 'facturacion_comprobante_pdf', { params: { id_comprobante: doc.id_comprobante } });
      expect(pdf.body.codigo).toBe('DOCUMENTO_PENDIENTE');
      const recovered = await retry(request, doc.id_comprobante);
      expect(recovered.comprobante.documento_disponible).toBe(true);
      expect(recovered.comprobante.numero).toBe(doc.numero);
      expect(recovered.comprobante.cae).toBe(doc.cae);
    }
  });

  test('26. factura autorizada con falla posterior de DB: se concilia sin duplicar', async ({ request }) => {
    const socio = await newSocio(request, 'FALLA DB');
    const result = await payInvoiced(request, socio, 5, { headers: scenario('FALLA_DB_POST_AUTORIZACION') });
    const doc = result.facturacion.comprobantes[0];
    expect(doc.autorizado).toBe(false);
    const recovered = await retry(request, doc.id_comprobante);
    expect(recovered.comprobante.estado_fiscal).toBe('AUTORIZADO');
    expect(await documentsFor(request, socio, 5)).toHaveLength(1);
  });

  test('27. NC autorizada con falla de reversión: queda pendiente y se completa', async ({ request }) => {
    const socio = await newSocio(request, 'FALLA REVERSION');
    const result = await payInvoiced(request, socio, 3);
    const reversal = await apiCall(request, 'facturacion_revertir_pago', {
      method: 'POST', data: { id_pago: result.items[0].id_pago, motivo: 'PW E2E FALLA REVERSION', idempotency_key: key() },
      headers: scenario('FALLA_REVERSION'),
    });
    expect(reversal.reversion.completada).toBe(false);
    expect(reversal.nota_credito.autorizado).toBe(true);
    expect(await paidRow(request, socio, 3)).not.toBeNull();
    const done = await retry(request, reversal.nota_credito.id_comprobante);
    expect(done.comprobante.estado_reversion).toBe('COMPLETADA');
    expect(await paidRow(request, socio, 3)).toBeNull();
  });

  test('28/29. documentos privados y permisos: sin sesión 401, rol vista sin escritura', async ({ request }) => {
    const socio = await newSocio(request, 'PERMISOS');
    const result = await payInvoiced(request, socio, 6);
    const doc = result.facturacion.comprobantes[0];
    const anonymous = await apiResult(request, 'facturacion_comprobante_pdf', { params: { id_comprobante: doc.id_comprobante }, session: null });
    expect(anonymous.status).toBe(401);
    await expectApiError(request, 'facturacion_comprobante_pdf', { params: { id_comprobante: 'x' } }, { status: 422 });

    const viewer = userData('vista');
    await apiCall(request, 'usuarios_guardar', { method: 'POST', data: viewer });
    const session = await createApiSession(request, { username: viewer.usuario, password: viewer.contrasena });
    try {
      const pdf = await apiBinaryResult(request, 'facturacion_comprobante_pdf', { params: { id_comprobante: doc.id_comprobante }, session });
      expect(pdf.status).toBe(200);
      for (const [action, data] of [
        ['facturacion_revertir_pago', { id_pago: result.items[0].id_pago, motivo: 'PW E2E VISTA', idempotency_key: key() }],
        ['facturacion_reintentar', { id_comprobante: doc.id_comprobante }],
      ]) {
        const denied = await apiResult(request, action, { method: 'POST', data, session });
        expect(denied.status).toBe(403);
      }
    } finally {
      await closeApiSession(request, session);
    }
  });

  test('30. pagos históricos sin factura siguen listándose sin comprobantes', async ({ request }) => {
    const response = await apiCall(request, 'cuotas_listar', {
      params: { estado: 'PAGADOS', anio: YEAR - 1, mes: 4, por_pagina: 20, incluir_catalogos: 0 },
    });
    for (const item of response.items || []) {
      expect(item.facturacion).toBeNull();
    }
  });
});

test.describe('Facturación electrónica · interfaz', () => {


  const currentPeriod = () => Math.max(1, Math.min(6, Math.ceil(Number(todayIso().slice(5, 7)) / 2)));
  const rowByText = (page, text) => page.getByRole('row').filter({ hasText: text }).last();

  async function openDebt(page, socio) {
    await page.goto('/cuotas');
    await expect(page.getByRole('heading', { name: 'Cuotas' })).toBeVisible();
    await page.getByLabel('Año').selectOption(String(YEAR));
    await page.getByLabel('Mes', { exact: true }).selectOption(String(currentPeriod()));
    await page.getByRole('textbox', { name: 'ID', exact: true }).fill(String(socio.id_socio));
    const row = rowByText(page, socio.nombre);
    await expect(row).toBeVisible();
    return row;
  }

  test('3/10/11/13 UI. "Facturar pago" marcado por defecto, ojo en Pagados, PDF y reversión con NC', async ({ page, request }) => {
    const socio = await newSocio(request, 'UI');
    const row = await openDebt(page, socio);
    await row.getByRole('button', { name: `Registrar pago de ${socio.nombre}` }).click();
    const dialog = page.getByRole('dialog').filter({ hasText: socio.nombre }).last();
    const option = dialog.getByRole('checkbox', { name: 'Facturar pago' });
    await expect(option).toBeChecked();
    await dialog.getByLabel('Medio de pago *').selectOption(String(ctx.medium.id_medio_pago));
    await dialog.getByRole('button', { name: 'Registrar pago', exact: true }).click();

    const receipt = page.getByRole('dialog', { name: 'Registro de pagos' });
    await expect(receipt.getByRole('status', { name: 'Resultado de la facturación' })).toContainText('Factura C');
    await expect(receipt.getByRole('status', { name: 'Resultado de la facturación' })).toContainText('SIMULADO');
    await receipt.locator('.payment-receipt-actions__close').click();
    expect(await documentsFor(request, socio, currentPeriod())).toHaveLength(1);

    await page.getByRole('tab', { name: /Pagados/ }).click();
    await page.getByRole('textbox', { name: 'ID', exact: true }).fill(String(socio.id_socio));
    const paid = rowByText(page, socio.nombre);
    await paid.getByRole('button', { name: `Ver comprobantes fiscales de ${socio.nombre}` }).click();
    const docs = page.getByRole('dialog', { name: 'Comprobantes fiscales' });
    await expect(docs).toContainText('Factura C');
    await expect(docs).toContainText('Autorizado');
    const download = page.waitForEvent('download');
    await docs.getByRole('button', { name: /Descargar PDF de Factura C/ }).click();
    expect((await download).suggestedFilename()).toMatch(/^FC-\d{5}-\d{8}\.pdf$/);
    await docs.getByRole('button', { name: 'Cerrar', exact: true }).last().click();

    await paid.getByRole('button', { name: `Eliminar pago de ${socio.nombre}` }).click();
    const reversal = page.getByRole('dialog', { name: 'Revertir pago facturado' });
    await expect(reversal).toContainText('Se emitirá una Nota de Crédito C');
    await reversal.getByRole('textbox').fill('PW E2E REVERSION DESDE UI');
    await reversal.getByRole('button', { name: 'Emitir Nota de Crédito y revertir', exact: true }).click();
    await expect(page.getByText(/Nota de Crédito C autorizada/).first()).toBeVisible({ timeout: 30000 });
    const after = await documentsFor(request, socio, currentPeriod());
    expect(after[0].anulada).toBe(true);
  });

  test('2/3 UI. desmarcar "Facturar pago" registra el pago sin factura', async ({ page, request }) => {
    const socio = await newSocio(request, 'UI SIN FACTURA');
    const row = await openDebt(page, socio);
    await row.getByRole('button', { name: `Registrar pago de ${socio.nombre}` }).click();
    const dialog = page.getByRole('dialog').filter({ hasText: socio.nombre }).last();
    await dialog.getByRole('checkbox', { name: 'Facturar pago' }).uncheck();
    await dialog.getByLabel('Medio de pago *').selectOption(String(ctx.medium.id_medio_pago));
    await dialog.getByRole('button', { name: 'Registrar pago', exact: true }).click();
    const receipt = page.getByRole('dialog', { name: 'Registro de pagos' });
    await expect(receipt).toContainText('Pago realizado con éxito');
    await expect(receipt.getByRole('status', { name: 'Resultado de la facturación' })).toHaveCount(0);
    expect(await documentsFor(request, socio, currentPeriod())).toHaveLength(0);
  });

  test('V2 UI. rechazo visible y confirmación sin segundo cobro', async ({ page, request }) => {
    const socio = await newSocio(request, 'UI REINTENTO');
    const result = await payInvoiced(request, socio, currentPeriod(), { headers: scenario('RECHAZO') });
    await page.goto('/cuotas');
    await page.getByRole('tab', { name: /Pagados/ }).click();
    await page.getByLabel('Año').selectOption(String(YEAR));
    await page.getByLabel('Mes', { exact: true }).selectOption(String(currentPeriod()));
    await page.getByRole('textbox', { name: 'ID', exact: true }).fill(String(socio.id_socio));
    const paid = rowByText(page, socio.nombre);
    await paid.getByRole('button', { name: `Ver comprobantes fiscales de ${socio.nombre}` }).click();
    const docs = page.getByRole('dialog', { name: 'Comprobantes fiscales' });
    await expect(docs).toContainText('Rechazado por ARCA');
    await expect(docs.getByRole('button', { name: /Descargar PDF/ })).toHaveCount(0);
    const action = docs.getByRole('button', { name: 'Facturar pago existente' });
    page.once('dialog', (d) => d.dismiss());
    await action.click();
    await expect(action).toBeEnabled();
    page.once('dialog', (d) => d.accept());
    await action.click();
    await expect(docs).toContainText('Rechazos anteriores (1)');
    await expect(docs.getByRole('button', { name: /Descargar PDF de Factura C/ })).toBeVisible();
    expect((await paidRow(request, socio, currentPeriod())).id_pago).toBe(result.items[0].id_pago);
  });

  test('8 UI. lector de código de barras: mismo checkbox y misma facturación', async ({ page, request }) => {
    const socio = await newSocio(request, 'UI BARRAS');
    await page.setViewportSize({ width: 1366, height: 900 });
    await openDebt(page, socio);
    const context = await apiCall(request, 'cuotas_contexto_pago', {
      params: { id_socio: socio.id_socio, anio: YEAR, mes: currentPeriod(), fecha_pago: todayIso() },
    });
    await page.setViewportSize({ width: 1366, height: 900 });
    await page.getByRole('button', { name: 'Cód. barras', exact: true }).click();
    const dialog = page.getByRole('dialog', { name: 'Registro por código de barras' });
    await dialog.getByLabel('Código de barras').fill(context.principal.codigo_barra);
    await expect(dialog.getByText(socio.nombre, { exact: true })).toBeVisible();
    await expect(dialog.getByRole('checkbox', { name: 'Facturar pago' })).toBeChecked();
    await dialog.locator('label').filter({ hasText: 'Medio de pago' }).getByRole('combobox').selectOption(String(ctx.medium.id_medio_pago));
    await dialog.getByRole('button', { name: 'Registrar pago', exact: true }).click();
    const confirm = page.getByRole('dialog', { name: 'Confirmar pago' });
    await expect(confirm).toContainText('Se emitirá al registrar');
    await confirm.getByRole('button', { name: 'Registrar pago', exact: true }).click();
    await expect(page.getByText(/Factura C autorizada/).first()).toBeVisible({ timeout: 30000 });
    expect(await documentsFor(request, socio, currentPeriod())).toHaveLength(1);
  });
});
