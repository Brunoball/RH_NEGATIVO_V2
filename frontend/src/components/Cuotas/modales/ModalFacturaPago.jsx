import React, { useCallback, useEffect, useRef, useState } from "react";
import { FontAwesomeIcon } from "@fortawesome/react-fontawesome";
import {
  faArrowsRotate,
  faDownload,
  faFileInvoice,
} from "@fortawesome/free-solid-svg-icons";
import BotonVistaPdf from "../../Global/Modales/BotonVistaPdf";
import CrudModal from "../../Global/Modales/CrudModal";
import { cuotasApi } from "../api/cuotasApi";
import "./ModalFacturaPago.css";

const MONEY = new Intl.NumberFormat("es-AR", {
  style: "currency",
  currency: "ARS",
  minimumFractionDigits: 2,
});
const money = (value) => MONEY.format(Number(value || 0));
const isoDate = (value) => {
  const match = /^(\d{4})-(\d{2})-(\d{2})/.exec(String(value || ""));
  return match ? `${match[3]}/${match[2]}/${match[1]}` : "—";
};

const tone = (doc) => {
  if (doc.estado_fiscal === "AUTORIZADO") return doc.anulada ? "is-voided" : "is-ok";
  if (doc.estado_fiscal === "RECHAZADO") return "is-error";
  if (doc.estado_fiscal === "CONFLICTO") return "is-error";
  return "is-pending";
};

export async function verPdfFiscal(doc, download = false) {
  const blob = await cuotasApi.descargarComprobanteFiscal(doc.id_comprobante, download);
  const pdf = new Blob([blob], { type: "application/pdf" });
  if (!download) return pdf;

  const url = URL.createObjectURL(pdf);
  window.setTimeout(() => URL.revokeObjectURL(url), 60000);
  const anchor = document.createElement("a");
  anchor.href = url;
  anchor.download = `${doc.clase === "NOTA_CREDITO" ? "NCC" : "FC"}-${doc.numero_formateado}.pdf`;
  document.body.appendChild(anchor);
  anchor.click();
  anchor.remove();
  return "";
}

function DocumentActions({ doc, writable, busy, onDownload, onRetry }) {
  return (
    <div className="fiscal-doc__actions">
      {doc.documento_disponible ? (
        <>
          <BotonVistaPdf
            doc={doc}
            loadPdf={verPdfFiscal}
            disabled={busy}
            className="mov-btn mov-btn--ghost"
          />
          <button
            type="button"
            className="mov-btn mov-btn--ghost"
            onClick={() => onDownload(doc)}
            disabled={busy}
            aria-label={`Descargar PDF de ${doc.tipo} ${doc.numero_formateado}`}
          >
            <FontAwesomeIcon icon={faDownload} /> Descargar
          </button>
        </>
      ) : null}
      {writable && doc.correccion && doc.estado_fiscal === "RECHAZADO" ? (
        <button type="button" className="mov-btn" disabled={busy} onClick={() => onRetry(doc)}>
          <FontAwesomeIcon icon={faArrowsRotate} /> Facturar pago existente
        </button>
      ) : null}
      {writable && doc.requiere_atencion && doc.estado_fiscal !== "CONFLICTO" ? (
        <button
          type="button"
          className="mov-btn"
          onClick={() => onRetry(doc)}
          disabled={busy}
        >
          <FontAwesomeIcon icon={faArrowsRotate} />
          {doc.estado_reversion === "PENDIENTE" && doc.autorizado ? " Completar reversión"
            : doc.autorizado ? " Reintentar documento"
            : doc.estado_fiscal === "PENDIENTE" ? " Procesar emisión" : " Conciliar con ARCA"}
        </button>
      ) : null}
    </div>
  );
}

function CuotaDescripcion({ descripcion }) {
  const match = /^cuota social\s+per[ií]odo\s+(\d+(?:\s+y\s+\d+)?)\s*\(([^)]+)\)\s*(\d{4})$/i.exec(
    String(descripcion || "").trim()
  );
  if (!match) return <span>{descripcion}</span>;

  const [, periodo, meses, anio] = match;
  const rango = meses.trim().toLowerCase().replace(/\s*[-–]\s*/g, " – ");
  return (
    <span className="fiscal-doc__concept" title={descripcion}>
      <span className="fiscal-doc__period">Período {periodo.toLowerCase()}</span>
      <span>{rango.charAt(0).toUpperCase() + rango.slice(1)} {anio}</span>
    </span>
  );
}

function FiscalDocument({ doc, writable, busy, onDownload, onRetry, nested = false }) {
  return (
    <article className={`fiscal-doc ${tone(doc)} ${nested ? "fiscal-doc--nested" : ""}`}>
      <div className="fiscal-doc__row">
        <header className="fiscal-doc__header">
          <div>
            <span className="fiscal-doc__type">
              <FontAwesomeIcon icon={faFileInvoice} /> {doc.tipo}
              {doc.simulado ? <em className="fiscal-doc__mock">SIMULADO</em> : null}
            </span>
            <strong>
              {doc.numero_formateado ? `N° ${doc.numero_formateado}` : "Sin número asignado"}
            </strong>
          </div>
          <span className={`fiscal-doc__status ${tone(doc)}`}>
            {doc.anulada ? "Anulada por Nota de Crédito" : doc.estado_fiscal_label}
          </span>
        </header>

        <div className="fiscal-doc__summary">
          <span>{isoDate(doc.fecha)}</span>
          <span className="fiscal-doc__amount">{money(doc.importe_total)}</span>
          <DocumentActions
            doc={doc}
            writable={writable}
            busy={busy}
            onDownload={onDownload}
            onRetry={onRetry}
          />
        </div>
      </div>

      {doc.estado_fiscal === "RECHAZADO" && !nested ? (
        <p className="fiscal-doc__message is-error">
          Este intento no generó una factura válida. No vuelvas a cobrar.
          {doc.correccion
            ? ` Pago registrado. Si corresponde, corregí la ficha en Socios y volvé a abrir el historial. Receptor actual: ${doc.correccion.nombre} · DNI ${doc.correccion.dni} · ${doc.correccion.domicilio || "Sin domicilio"}.`
            : " Revisá los datos del socio y la vigencia de todos los pagos antes de continuar."}
        </p>
      ) : null}
      {doc.rechazos_previos?.length > 0 ? (
        <details className="fiscal-doc__note">
          <summary>Rechazos anteriores ({doc.rechazos_previos.length})</summary>
          {doc.rechazos_previos.map((entry, i) => <p key={i}>{entry.creado_en} · {entry.motivo}</p>)}
        </details>
      ) : null}
      {doc.motivo ? <p className="fiscal-doc__note">Motivo: {doc.motivo}</p> : null}
      {doc.mensaje && (doc.estado_fiscal !== "AUTORIZADO" || doc.requiere_atencion) ? <p className={`fiscal-doc__message ${tone(doc)}`}>{doc.mensaje}</p> : null}

      <details className="fiscal-doc__detail">
        <summary>Detalle fiscal y cuotas</summary>
        <dl className="fiscal-doc__grid">
          <div><dt>Receptor</dt><dd>{doc.receptor || "—"}{doc.doc_nro ? ` · DNI ${doc.doc_nro}` : ""}</dd></div>
          <div><dt>CAE</dt><dd>{doc.cae || "—"}</dd></div>
          <div><dt>Vto. CAE</dt><dd>{isoDate(doc.cae_vencimiento)}</dd></div>
          <div><dt>Documento</dt><dd>{doc.estado_documental_label || "—"}</dd></div>
        </dl>
        {doc.mensaje && doc.estado_fiscal === "AUTORIZADO" && !doc.requiere_atencion ? (
          <p className="fiscal-doc__message">{doc.mensaje}</p>
        ) : null}
        {Array.isArray(doc.lineas) && doc.lineas.length ? (
          <ul className="fiscal-doc__lines" aria-label="Cuotas incluidas">
            {doc.lineas.map((line) => (
              <li key={`${line.id_pago_origen}-${line.id_periodo}-${line.anio}`}>
                <CuotaDescripcion descripcion={line.descripcion} />
                <strong>{money(line.importe)}</strong>
              </li>
            ))}
          </ul>
        ) : null}
      </details>
      {Array.isArray(doc.notas_credito) && doc.notas_credito.length ? (
        <div className="fiscal-doc__credit">
          {doc.notas_credito.map((note) => (
            <FiscalDocument
              key={note.id_comprobante}
              doc={note}
              writable={writable}
              busy={busy}
              onDownload={onDownload}
              onRetry={onRetry}
              nested
            />
          ))}
        </div>
      ) : null}
    </article>
  );
}

export default function ModalFacturaPago({ open, target, writable = false, onClose, onChanged }) {
  const retrying = useRef(false);
  const [loading, setLoading] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");
  const [documents, setDocuments] = useState([]);
  const currentDocuments = documents.filter((doc) => !doc.archivado_visual);
  const archivedDocuments = documents.filter((doc) => doc.archivado_visual);

  const load = useCallback(async () => {
    if (!target) return;
    setLoading(true);
    setError("");
    try {
      const params = target.id_pago
        ? { id_pago: target.id_pago, id_socio: target.id_socio, anio: target.anio, id_periodo: target.id_periodo }
        : { id_socio: target.id_socio, anio: target.anio, id_periodo: target.id_periodo };
      const response = await cuotasApi.comprobantesFiscales(params);
      setDocuments(Array.isArray(response.comprobantes) ? response.comprobantes : []);
    } catch (requestError) {
      setDocuments([]);
      setError(requestError.message || "No se pudieron consultar los comprobantes fiscales.");
    } finally {
      setLoading(false);
    }
  }, [target]);

  useEffect(() => {
    if (!open) return;
    setNotice("");
    load();
  }, [open, load]);

  const downloadPdf = async (doc) => {
    setBusy(true);
    setError("");
    try {
      await verPdfFiscal(doc, true);
    } catch (requestError) {
      setError(requestError.message || "No se pudo obtener el PDF.");
    } finally {
      setBusy(false);
    }
  };

  const retry = async (doc) => {
    if (retrying.current) return;
    if (doc.correccion && !window.confirm(
      `¿Solicitar Factura C por ${money(doc.importe_total)} para ${doc.correccion.nombre}, DNI ${doc.correccion.dni}? Se usará el pago registrado sin volver a cobrar.`,
    )) return;
    retrying.current = true;
    setBusy(true);
    setError("");
    setNotice("");
    try {
      const response = await cuotasApi.reintentarComprobante(doc.id_comprobante, doc.correccion?.revision);
      setNotice(response.mensaje || "Se volvió a procesar el comprobante.");
      await load();
      onChanged?.();
    } catch (requestError) {
      await load();
      setError(requestError.message || "No se pudo reintentar el comprobante.");
    } finally {
      retrying.current = false;
      setBusy(false);
    }
  };

  return (
    <CrudModal
      open={open}
      title="Comprobantes fiscales"
      subtitle={target ? `${target.denominacion || `Socio ${target.id_socio}`} · ${target.periodo || ""}` : ""}
      onClose={onClose}
      hideSubmit
      cancelLabel="Cerrar"
      wide
      closeOnBackdrop={false}
      loading={loading}
      loadingLabel="Consultando comprobantes…"
      modalClassName="fiscal-docs-modal"
    >
      {error ? <div className="fiscal-docs__alert is-error" role="alert">{error}</div> : null}
      {notice ? <div className="fiscal-docs__alert" role="status">{notice}</div> : null}
      {!loading && !documents.length && !error ? (
        <p className="fiscal-docs__empty">Este pago no tiene comprobantes fiscales. Los pagos registrados sin facturar no generan factura.</p>
      ) : null}
      <div className="fiscal-docs__list">
        {currentDocuments.map((doc) => (
          <FiscalDocument
            key={doc.id_comprobante}
            doc={doc}
            writable={writable}
            busy={busy}
            onDownload={downloadPdf}
            onRetry={retry}
          />
        ))}
        {archivedDocuments.length > 0 ? (
          <details className="fiscal-doc__detail" key={target ? `${target.id_socio}-${target.anio}-${target.id_periodo}` : "archivo"}>
            <summary>Historial archivado · pruebas anuladas ({archivedDocuments.length})</summary>
            {archivedDocuments.map((doc) => (
              <FiscalDocument
                key={doc.id_comprobante}
                doc={doc}
                writable={false}
                busy={busy}
                onDownload={downloadPdf}
                onRetry={retry}
              />
            ))}
          </details>
        ) : null}
      </div>
    </CrudModal>
  );
}
