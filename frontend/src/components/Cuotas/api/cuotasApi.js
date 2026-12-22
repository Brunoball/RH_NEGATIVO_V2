import { apiDownload, apiGet, apiPost } from "../../_shared/api/apiClient";

export const cuotasApi = {
  listar: (params) => apiGet("cuotas_listar", params),
  totalesEstado: (params) => apiGet("cuotas_totales_estado", params),
  catalogos: (params) => apiGet("cuotas_catalogos", params),
  contextoPago: (params) => apiGet("cuotas_contexto_pago", params),
  contextosPago: (params) => apiGet("cuotas_contextos_pago", params),
  registrarPago: (payload) => apiPost("cuotas_registrar_pago", payload),
  registrarInscripcion: (payload) => apiPost("cuotas_registrar_inscripcion", payload),
  facturarInscripcion: (payload) => apiPost("cuotas_facturar_inscripcion", payload),
  condonarInscripcion: (payload) => apiPost("cuotas_condonar_inscripcion", payload),
  eliminarInscripcion: (idInscripcion) =>
    apiPost("cuotas_eliminar_inscripcion", { id_inscripcion: idInscripcion }),
  registrarPagos: (payload) => apiPost("cuotas_registrar_pagos", payload),
  condonarPago: (payload) => apiPost("cuotas_condonar_pago", payload),
  eliminarPago: (idPago) =>
    apiPost("cuotas_eliminar_pago", { id_pago: idPago }),

  // Facturación electrónica (Factura C / Nota de Crédito C). El backend
  // determina importes, receptor, tipo, punto de venta, numeración y CAE.
  estadoFacturacion: () => apiGet("facturacion_estado"),
  comprobantesFiscales: (params) => apiGet("facturacion_comprobantes", params),
  revertirInscripcionFacturada: (payload) => apiPost("facturacion_revertir_inscripcion", payload),
  revertirPagoFacturado: (payload) => apiPost("facturacion_revertir_pago", payload),
  reintentarComprobante: (idComprobante, revision) =>
    apiPost("facturacion_reintentar", { id_comprobante: idComprobante, revision_rechazo: revision }),
  descargarComprobanteFiscal: (idComprobante, descargar = false) =>
    apiDownload("facturacion_comprobante_pdf", {
      id_comprobante: idComprobante,
      ...(descargar ? { descargar: 1 } : {}),
    }),
};
