// Claves de idempotencia para operaciones fiscales.
//
// Una clave identifica UNA confirmación del usuario. Si la respuesta de esa
// confirmación se pierde (red caída, 5xx, navegador sin respuesta) y el usuario
// vuelve a confirmar exactamente los mismos datos, se reutiliza la misma clave:
// el backend devuelve el resultado original en lugar de duplicar el cobro o la
// factura. Si los datos cambian, se genera una clave nueva.

export const newIdempotencyKey = () => {
  try {
    if (typeof crypto !== "undefined" && typeof crypto.randomUUID === "function") {
      return crypto.randomUUID().replace(/-/g, "");
    }
    if (typeof crypto !== "undefined" && typeof crypto.getRandomValues === "function") {
      const bytes = new Uint8Array(16);
      crypto.getRandomValues(bytes);
      return Array.from(bytes, (byte) => byte.toString(16).padStart(2, "0")).join("");
    }
  } catch {
    // Se usa el respaldo inferior.
  }
  return `${Date.now().toString(36)}${Math.random().toString(36).slice(2)}${Math.random()
    .toString(36)
    .slice(2)}`.slice(0, 40);
};

// Sólo respuestas funcionales explícitas del backend pueden descartar una
// operación que nunca se confirmó. HTTP 200 inválido, 401, 408, 409 ambiguo,
// 429, 5xx y errores de red conservan la intención.
const DEFINITIVE_CODES = new Set([
  "VALIDATION_ERROR", "FACTURAR_INVALIDO", "IDEMPOTENCIA_REQUERIDA",
  "FACTURACION_DESHABILITADA", "FACTURACION_NO_HABILITADA",
  "FACTURACION_CONFIGURACION_INCOMPLETA", "FACTURACION_SIN_MIGRACION",
  "RECEPTOR_SIN_DOCUMENTO", "RECEPTOR_INEXISTENTE", "E2E_SCOPE_BLOCKED",
  "SOCIO_NO_ENCONTRADO", "SOCIO_INACTIVO", "CUOTA_NO_CORRESPONDE",
  "CUOTA_YA_REGISTRADA", "MODALIDAD_NO_DISPONIBLE", "INSCRIPCION_YA_REGISTRADA", "INSCRIPCION_YA_FACTURADA", "MONTO_INVALIDO",
  "MONTO_NO_CONFIGURADO", "CATEGORIA_INACTIVA", "PAGO_FAMILIAR_DESACTUALIZADO",
  "INSCRIPCION_NO_FACTURABLE",
  "INSCRIPCION_NO_ENCONTRADA", "MEDIO_PAGO_INSCRIPCION_INVALIDO", "MONTO_INSCRIPCION_INVALIDO",
]);

export const isDefinitiveFiscalPaymentError = (error) =>
  [400, 404, 409, 422].includes(Number(error?.status)) &&
  DEFINITIVE_CODES.has(error?.code) && error?.data?.exito === false;

export const createIdempotencyTracker = ({ storage, storageKey } = {}) => {
  let current = null;
  try {
    const saved = storageKey && JSON.parse(storage?.getItem(storageKey) || "null");
    if (saved && typeof saved.key === "string" &&
        /^[A-Za-z0-9_-]{16,80}$/.test(saved.key) &&
        saved.payload?.facturar === true && typeof saved.multiple === "boolean" &&
        [undefined, "cuota", "inscripcion_nueva", "inscripcion_existente"].includes(saved.kind)) {
      current = saved;
    }
  } catch { /* almacenamiento no disponible */ }

  const persist = () => {
    try {
      if (!storageKey) return;
      if (current) storage?.setItem(storageKey, JSON.stringify(current));
      else storage?.removeItem(storageKey);
    } catch { /* protección en memoria si el navegador bloquea storage */ }
  };
  return {
    pending: () => current,
    begin(payload, multiple = false, kind = "cuota") {
      if (current) throw new Error("Hay un cobro fiscal sin confirmar. Recuperá primero esa operación.");
      if (payload?.facturar !== true || typeof multiple !== "boolean" || !["cuota", "inscripcion_nueva", "inscripcion_existente"].includes(kind)) throw new Error("Intención fiscal inválida.");
      // Copia serializada: nunca depende del formulario que el usuario edite después.
      current = { key: newIdempotencyKey(), payload: JSON.parse(JSON.stringify(payload)), multiple, kind };
      persist();
      return current;
    },
    request(operation) {
      if (!current || operation?.key !== current.key) throw new Error("La operación fiscal cambió.");
      return { ...current.payload, idempotency_key: current.key };
    },
    reset() {
      current = null;
      persist();
    },
  };
};

// Una respuesta HTTP exitosa pero incompleta no confirma un cobro fiscal.
export const validateFiscalPaymentResponse = (response, kind = "cuota") => {
  if (response?.exito !== true || !Array.isArray(response.items) || !response.items.length ||
      (kind === "cuota" ? !response.comprobante : !Number(response.item?.id_inscripcion)) || !Number(response.facturacion?.id_operacion) ||
      !Array.isArray(response.facturacion?.comprobantes) || !response.facturacion.comprobantes.length ||
      !["AUTORIZADO", "PENDIENTE", "RECHAZADO", "PARCIAL"].includes(response.facturacion?.estado)) {
    throw new Error("El servidor no confirmó el resultado del cobro fiscal.");
  }
  return response;
};


// En recuperación, ciertos conflictos pueden indicar que la primera petición
// todavía estaba siendo confirmada. Conservamos la clave en esos casos.
const AMBIGUOUS_ON_RECOVERY = new Set([
  "CUOTA_YA_REGISTRADA", "MODALIDAD_NO_DISPONIBLE",
  "INSCRIPCION_YA_REGISTRADA", "INSCRIPCION_YA_FACTURADA", "INSCRIPCION_NO_ENCONTRADA",
  "FACTURACION_NO_HABILITADA", "FACTURACION_DESHABILITADA",
  "FACTURACION_CONFIGURACION_INCOMPLETA", "FACTURACION_SIN_MIGRACION",
]);

export const executeFiscalPayment = async ({ tracker, operation, send, recovering = false }) => {
  try {
    const response = validateFiscalPaymentResponse(
      await send(tracker.request(operation), operation.multiple, operation.kind || "cuota"),
      operation.kind || "cuota",
    );
    tracker.reset();
    return response;
  } catch (err) {
    if (isDefinitiveFiscalPaymentError(err) && (!recovering || !AMBIGUOUS_ON_RECOVERY.has(err.code))) {
      tracker.reset();
      throw err;
    }
    const uncertain = new Error(
      "No se pudo confirmar el resultado. No vuelvas a cobrar. Usá Recuperar cobro para consultar/reintentar la operación original. " +
      (err?.message || ""),
    );
    uncertain.fiscalUncertain = true;
    throw uncertain;
  }
};
