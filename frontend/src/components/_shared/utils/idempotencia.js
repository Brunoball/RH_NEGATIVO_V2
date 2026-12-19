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

export const createIdempotencyTracker = () => {
  let current = null;
  return {
    keyFor(payload) {
      const fingerprint = JSON.stringify(payload);
      if (current && current.fingerprint === fingerprint && current.uncertain) {
        return current.key;
      }
      current = { key: newIdempotencyKey(), fingerprint, uncertain: false };
      return current.key;
    },
    // Resultado desconocido: se conserva la clave para un reintento idéntico.
    markUncertain(error) {
      const status = Number(error?.status || 0);
      if (current && (!status || status >= 500)) current.uncertain = true;
      else current = null;
    },
    reset() {
      current = null;
    },
  };
};
