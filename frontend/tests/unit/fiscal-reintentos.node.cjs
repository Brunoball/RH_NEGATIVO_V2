const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const source = fs.readFileSync(path.resolve(__dirname, '../../src/components/_shared/utils/idempotencia.js'));
const load = () => import('data:text/javascript;base64,'+source.toString('base64'));
test('Reintento tras timeout y 503 conserva la clave, cambiar el importe la rota', async () => {
  const tracker = (await load()).createIdempotencyTracker();
  const body = {id_socio:1,monto:50,facturar:true};
  const key = tracker.keyFor(body);
  for (const status of [0,503]) {
    tracker.markUncertain({status});
    assert.equal(tracker.keyFor({...body}),key);
  }
  tracker.markUncertain({});
  assert.notEqual(tracker.keyFor({...body,monto:51}),key);
});
test('Cerrar la operación inicia una nueva clave', async () => {
  const tracker = (await load()).createIdempotencyTracker();
  const key = tracker.keyFor({mes:1});
  tracker.markUncertain({});
  tracker.reset();
  assert.notEqual(tracker.keyFor({mes:1}),key);
});
