import React from "react";
import { FontAwesomeIcon } from "@fortawesome/react-fontawesome";
import { faFilePdf, faPrint, faDownload } from "@fortawesome/free-solid-svg-icons";
import BotonVistaPdf from "../BotonVistaPdf";
import CrudModal from "../CrudModal";
import { normalizePaymentReceipt } from "../../../_shared/utils/comprobantePago";
import "./ModalComprobantePago.css";

const money = (value) =>
  new Intl.NumberFormat("es-AR", {
    style: "currency",
    currency: "ARS",
  }).format(Number(value || 0));

const date = (value) =>
  value
    ? new Intl.DateTimeFormat("es-AR", { timeZone: "UTC" }).format(
        new Date(`${String(value).slice(0, 10)}T00:00:00Z`),
      )
    : "—";

const textValue = (...values) => {
  const value = values.find(
    (item) => item !== null && item !== undefined && String(item).trim() !== "",
  );
  return value === undefined ? "" : String(value).trim();
};

const paymentSummary = (comprobante, receipt) => {
  const operation =
    comprobante?.operacion && typeof comprobante.operacion === "object"
      ? comprobante.operacion
      : comprobante || {};
  const lines = Array.isArray(comprobante?.lineas)
    ? comprobante.lineas
    : Array.isArray(operation?.lineas)
      ? operation.lineas
      : Array.isArray(receipt?.lineas)
        ? receipt.lineas
        : [];

  const people = new Map();
  lines.forEach((line, index) => {
    const id = textValue(line?.id_socio, line?.socio_id, line?.id_persona);
    const name = textValue(
      line?.socio,
      line?.denominacion,
      line?.nombre_socio,
      line?.persona,
    );
    const key = id ? `id:${id}` : name ? `name:${name.toLowerCase()}` : `line:${index}`;
    if (!people.has(key)) people.set(key, name);
  });

  // Si el backend no devolvió líneas, usamos la etiqueta preparada por la operación
  // únicamente para los casos simples. En pagos masivos nunca mostramos una lista larga.
  if (!people.size) {
    const label = textValue(
      operation?.socios_label,
      receipt?.socios,
      comprobante?.socios,
    );
    const names = label
      .split("·")
      .map((item) => item.trim())
      .filter(Boolean);
    names.forEach((name, index) => people.set(`label:${index}:${name}`, name));
  }

  const names = [...people.values()].filter(Boolean);
  const explicitPeopleCount = Number(operation?.cantidad_socios || 0);
  const peopleCount = explicitPeopleCount || people.size || names.length || 1;
  const showNames = peopleCount <= 2 && names.length > 0;
  const recordCount =
    Number(operation?.cantidad_registros || 0) || lines.length || 1;

  return {
    peopleCount,
    showNames,
    peopleLabel: showNames ? names.join(" · ") : `${peopleCount} socios`,
    recordCount,
    medium: textValue(
      receipt?.medio,
      receipt?.medio_pago,
      operation?.medio_pago,
      lines[0]?.medio_pago,
    ) || "—",
  };
};

function FiscalResultRow({ doc, onFiscalPdf }) {
  const [busy, setBusy] = React.useState(false);
  const [error, setError] = React.useState("");
  const downloadPdf = async () => {
    setBusy(true);
    setError("");
    try {
      await onFiscalPdf(doc, true);
    } catch (err) {
      setError(err.message || "No se pudo obtener el PDF.");
    } finally {
      setBusy(false);
    }
  };

  return (
    <li>
      <div>
        <strong>{doc.tipo}{doc.numero_formateado ? ` N° ${doc.numero_formateado}` : ""}</strong>
        {doc.simulado ? " · SIMULADO" : null}
        <div>{doc.receptor} · {doc.estado_fiscal_label}{doc.cae ? ` · CAE ${doc.cae}` : ""}</div>
      </div>
      {doc.estado_fiscal === "AUTORIZADO" && doc.documento_disponible && onFiscalPdf ? (
        <div className="fiscal-doc__actions">
          <BotonVistaPdf doc={doc} loadPdf={onFiscalPdf} disabled={busy} onOpen={() => setError("")} />
          <button type="button" className="mov-btn" disabled={busy} onClick={downloadPdf}
            aria-label={`Descargar PDF de ${doc.tipo} ${doc.numero_formateado}`} title="Descargar PDF">
            <FontAwesomeIcon icon={faDownload} /> Descargar PDF
          </button>
        </div>
      ) : <span>{doc.estado_documental_label || "PDF no disponible"}</span>}
      {error && <span role="alert">{error}</span>}
    </li>
  );
}

export default function ModalComprobantePago({
  open,
  comprobante,
  loading = false,
  onClose,
  onPrint,
  onExportPdf,
  facturacion = null,
  onFiscalPdf,
}) {
  if (!open || !comprobante) return null;

  const receipt = normalizePaymentReceipt(comprobante);
  const isWaiver = receipt.estado === "CONDONADO";
  const summary = paymentSummary(comprobante, receipt);
  const isBulkPayment = summary.peopleCount > 2;

  return (
    <CrudModal
      open={open}
      title={isWaiver ? "Registro de condonación" : "Registro de pagos"}
      subtitle={
        receipt.codigo
          ? `Operación ${receipt.codigo}`
          : "La operación fue registrada correctamente."
      }
      onClose={onClose}
      hideCancel
      hideSubmit
      closeOnBackdrop={false}
      modalClassName="payment-receipt-modal"
    >
      <section className="payment-receipt-success" role="status">
        <h2>
          ¡{isWaiver ? "Condonación realizada" : "Pago realizado"} con éxito!
        </h2>
        <p>
          {loading
            ? "Estamos completando los datos de la operación."
            : facturacion
              ? "Consultá el resultado de la facturación debajo."
              : "Elegí Imprimir o PDF sólo si necesitás generar el comprobante."}
        </p>
      </section>

      <section
        className="payment-receipt-info-summary"
        aria-label="Resumen del registro de pago"
      >
        <article className="payment-receipt-info-summary__wide">
          <span>{summary.showNames ? "Socio" : "Socios incluidos"}</span>
          <strong>{summary.peopleLabel}</strong>
        </article>
        <article>
          <span>Fecha de pago</span>
          <strong>{date(receipt.fecha)}</strong>
        </article>
        <article>
          <span>{isBulkPayment ? "Registros pagados" : "Períodos pagados"}</span>
          <strong>{summary.recordCount}</strong>
        </article>
        <article>
          <span>Medio de pago</span>
          <strong>{summary.medium}</strong>
        </article>
      </section>

      {facturacion ? (
        <section
          className={`fiscal-result ${
            facturacion.estado === "AUTORIZADO"
              ? "is-ok"
              : facturacion.estado === "RECHAZADO"
                ? "is-error"
                : "is-pending"
          }`}
          role="status"
          aria-label="Resultado de la facturación"
        >
          <strong>{facturacion.mensaje}</strong>
          <ul>
            {(facturacion.comprobantes || []).map((doc) => (
              <FiscalResultRow key={doc.id_comprobante} doc={doc} onFiscalPdf={onFiscalPdf} />
            ))}
          </ul>
          <small>
            Podés volver a consultar la facturación desde el ícono del ojo en Cuotas.
          </small>
        </section>
      ) : null}

      {isBulkPayment && (
        <p className="payment-receipt-bulk-note">
          Para mantener el registro compacto, los nombres no se muestran en pagos de
          más de 2 socios.
        </p>
      )}

      <div className="payment-receipt-footer">
        <div className="payment-receipt-total-pill">
          <span>Total:</span>
          <strong>{money(receipt.monto)}</strong>
        </div>

        <div className="payment-receipt-actions">
          <button
            className="mov-btn mov-btn--ghost payment-receipt-actions__close"
            type="button"
            onClick={onClose}
          >
            Cerrar
          </button>
          {!facturacion && (
            <>
              <button
                className="mov-btn payment-receipt-actions__print"
                type="button"
                onClick={onPrint}
              >
                <FontAwesomeIcon icon={faPrint} />
                Imprimir
              </button>
              <button
                className="mov-btn payment-receipt-actions__pdf"
                type="button"
                onClick={onExportPdf}
              >
                <FontAwesomeIcon icon={faFilePdf} />
                PDF
              </button>
            </>
          )}
        </div>
      </div>
    </CrudModal>
  );
}
