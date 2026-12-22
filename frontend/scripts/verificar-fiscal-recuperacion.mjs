// Ejecutar en frontend: node scripts/verificar-fiscal-recuperacion.mjs
// No utiliza el backend, la base de datos, ARCA ni R2.
import assert from "node:assert/strict";
import { readFile } from "node:fs/promises";
const source = await readFile(new URL("../src/components/_shared/utils/idempotencia.js", import.meta.url), "utf8");
const { createIdempotencyTracker, executeFiscalPayment, validateFiscalPaymentResponse } =
  await import("data:text/javascript;base64," + Buffer.from(source).toString("base64"));

const memory = new Map();
const storage = {
  getItem: (key) => memory.get(key) ?? null,
  setItem: (key, value) => memory.set(key, value),
  removeItem: (key) => memory.delete(key),
};
const make = (key = "test") => createIdempotencyTracker({ storage, storageKey: key });
const payload = () => ({ facturar: true, id_socio: 7, anio: 2026, mes: 3, monto: 5000, id_medio_pago: 1, fecha_pago: "2026-12-21" });
const response = (estado = "AUTORIZADO") => ({
  exito: true, items: [{ id_pago: 123 }], comprobante: { operacion: {}, lineas: [{}] },
  facturacion: { id_operacion: 10, estado, comprobantes: [{ id_comprobante: 8 }] },
});
const failure = (status, code) => Object.assign(new Error(code || "fallo"), { status, code, data: { exito: false } });
const send = (tracker, operation, fn, recovering = false) =>
  executeFiscalPayment({ tracker, operation, send: fn, recovering });
let passed = 0;
async function test(name, fn) {
  await fn();
  console.log("✓ " + name);
  passed++;
}

await test("La intención se conserva antes de enviar y no cambia al editar el formulario", async () => {
  const t = make(); const p = payload(); const op = t.begin(p);
  p.monto = 9999;
  assert.equal(t.request(op).monto, 5000);
  assert.equal(make().pending().key, op.key);
  assert.throws(() => t.begin(payload()), /sin confirmar/);
  t.reset();
});
await test("Doble confirmación no genera una segunda intención pendiente", async () => {
  const t = make(); const op = t.begin(payload());
  assert.throws(() => t.begin({ ...payload(), mes: 4 }), /sin confirmar/);
  assert.equal(t.pending().key, op.key);
  t.reset();
});
for (const [name, err] of [
  ["caída de red", new Error("Failed to fetch")],
  ["respuesta inválida HTTP 200", failure(200, "BAD_RESPONSE")],
  ["HTTP 409 operación en curso", failure(409, "OPERACION_EN_CURSO")],
  ["HTTP 409 conflicto idempotente", failure(409, "IDEMPOTENCIA_CONFLICTO")],
  ["HTTP 503", failure(503, "ARCA_NO_DISPONIBLE")],
  ["HTTP 401", failure(401, "AUTH_REQUIRED")],
  ["HTTP 429", failure(429, "RATE_LIMIT")],
]) {
  await test("Conserva operación ante " + name, async () => {
    const t = make(); const op = t.begin(payload());
    await assert.rejects(send(t, op, async () => { throw err; }), e => e.fiscalUncertain);
    assert.equal(make().pending().key, op.key);
    t.reset();
  });
}
await test("Pago confirmado cuya respuesta se perdió: reenvío idéntico, un solo cobro", async () => {
  const t = make(); const op = t.begin(payload());
  const server = new Map(); let writes = 0; let first = true;
  const mock = async (body) => {
    const key = body.idempotency_key;
    if (!server.has(key)) {
      server.set(key, { body, result: response() }); writes++;
    } else assert.deepEqual(body, server.get(key).body);
    if (first) { first = false; throw new Error("respuesta perdida después del commit"); }
    return server.get(key).result;
  };
  await assert.rejects(send(t, op, mock), e => e.fiscalUncertain);
  const restored = make();
  const result = await send(restored, restored.pending(), mock, true);
  assert.equal(result.facturacion.estado, "AUTORIZADO");
  assert.equal(writes, 1); assert.equal(restored.pending(), null);
  assert.equal(make().pending(), null);
});
await test("Pago múltiple recupera el endpoint y el payload originales", async () => {
  const t = make(); const op = t.begin({ facturar: true, pagos: [payload()], fecha_pago: "2026-12-21" }, true);
  await assert.rejects(send(t, op, async () => { throw new Error("network"); }), e => e.fiscalUncertain);
  const restored = make();
  await send(restored, restored.pending(), async (body, multiple) => {
    assert.equal(multiple, true); assert.equal(body.pagos.length, 1); assert.equal(body.idempotency_key, op.key);
    return response();
  }, true);
});
for (const estado of ["AUTORIZADO", "PENDIENTE", "RECHAZADO", "PARCIAL"]) {
  await test("Estado fiscal " + estado + ": confirma registro sin recobrar", async () => {
    const t = make(), op = t.begin(payload());
    const result = await send(t, op, async () => response(estado));
    assert.equal(result.facturacion.estado, estado);
    assert.equal(t.pending(), null);
  });
}
await test("HTTP exitoso pero datos fiscales incompletos: conserva la clave", async () => {
  const t = make(), op = t.begin(payload());
  await assert.rejects(send(t, op, async () => ({ exito: true, items: [{ id_pago: 1 }] })), e => e.fiscalUncertain);
  assert.equal(t.pending().key, op.key); t.reset();
  assert.throws(() => validateFiscalPaymentResponse({ ...response(), facturacion: { estado: "AUTORIZADO" } }));
});
await test("Rechazo funcional explícito antes de guardar permite corregir datos", async () => {
  const t = make(), op = t.begin(payload());
  await assert.rejects(send(t, op, async () => { throw failure(422, "RECEPTOR_SIN_DOCUMENTO"); }));
  assert.equal(t.pending(), null);
  assert.notEqual(t.begin(payload()).key, op.key); t.reset();
});
await test("Durante recuperación, cuota ya registrada conserva la intención", async () => {
  const t = make(), op = t.begin(payload());
  await assert.rejects(send(t, op, async () => { throw failure(409, "CUOTA_YA_REGISTRADA"); }, true), e => e.fiscalUncertain);
  assert.equal(t.pending().key, op.key); t.reset();
});
await test("Separación por cuenta/entorno y respaldo en memoria", async () => {
  const a = make("a"), op = a.begin(payload());
  assert.equal(make("b").pending(), null);
  assert.equal(make("a").pending().key, op.key); a.reset();
  const fallback = createIdempotencyTracker({ storageKey: "x", storage: { getItem(){ throw Error(); }, setItem(){ throw Error(); }, removeItem(){ throw Error(); } } });
  const tmp = fallback.begin(payload()); assert.equal(fallback.request(tmp).idempotency_key, tmp.key);
  fallback.reset();
});
for (const kind of ["inscripcion_nueva", "inscripcion_existente"]) {
  await test(`Inscripción: ${kind} conserva el endpoint y la clave tras perder respuesta`, async () => {
    const t = make(kind);
    const op = t.begin({ facturar: true, id_inscripcion: 151, monto: 10000 }, false, kind);
    await assert.rejects(send(t, op, async () => { throw new Error("offline"); }), /No se pudo confirmar/);
    const restored = make(kind);
    const result = await send(restored, restored.pending(), async (data, multiple, endpoint) => {
      assert.equal(endpoint, kind);
      assert.equal(multiple, false);
      assert.equal(data.idempotency_key, op.key);
      return { exito: true, item: { id_inscripcion: 151 }, items: [{ id_inscripcion: 151 }],
        facturacion: { id_operacion: 9, estado: "AUTORIZADO", comprobantes: [{ id_comprobante: 8 }] } };
    }, true);
    assert.equal(result.item.id_inscripcion, 151);
    assert.equal(restored.pending(), null);
  });
}
await test("Durante recuperación de inscripción ya registrada se conserva clave", async () => {
  const t = make("registration-conflict");
  const op = t.begin({ facturar: true, id_socio: 8, monto: 10000 }, false, "inscripcion_nueva");
  await assert.rejects(send(t, op, async () => { throw failure(409, "INSCRIPCION_YA_REGISTRADA"); }, true), /No se pudo confirmar/);
  assert.equal(t.pending().key, op.key);
  t.reset();
});
console.log("\n" + passed + " pruebas OK. Sin acceso a ARCA, R2 o base de datos.");
