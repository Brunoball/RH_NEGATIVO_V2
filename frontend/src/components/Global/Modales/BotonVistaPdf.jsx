import React, { useEffect, useRef, useState } from "react";
import { FontAwesomeIcon } from "@fortawesome/react-fontawesome";
import { faEye, faPrint } from "@fortawesome/free-solid-svg-icons";
import CrudModal from "./CrudModal";
import "./BotonVistaPdf.css";

export function VistaPdf({ doc, loadPdf, onClose, printOnLoad, footerStart }) {
  const printPending = useRef(printOnLoad);
  const [printError, setPrintError] = useState("");
  const handleLoad = (event) => {
    if (!printPending.current) return;
    printPending.current = false;
    try {
      event.currentTarget.contentWindow.print();
    } catch {
      setPrintError("Usá la impresora del visor o descargá el PDF para imprimirlo.");
    }
  };
  const [url, setUrl] = useState("");
  const [error, setError] = useState("");
  const title = [doc.tipo, doc.numero_formateado].filter(Boolean).join(" N° ");

  useEffect(() => {
    let active = true;
    let objectUrl;
    async function load() {
      try {
        const pdf = await loadPdf(doc, false);
        if (!active) return;
        if (!pdf?.size) throw new Error("El PDF está vacío.");
        objectUrl = URL.createObjectURL(pdf);
        setUrl(objectUrl);
      } catch (err) {
        if (active) setError(err.message || "No se pudo obtener el PDF.");
      }
    }
    load();
    return () => {
      active = false;
      if (objectUrl) URL.revokeObjectURL(objectUrl);
    };
  }, [doc, loadPdf]);

  return (
    <CrudModal
      open
      title="Vista previa del PDF"
      subtitle={title}
      onClose={onClose}
      closeOnBackdrop={false}
      footerStart={footerStart}
      hideSubmit
      cancelLabel="Cerrar"
      loading={!url && !error}
      loadingLabel="Cargando PDF…"
      modalClassName="pdf-preview-modal"
    >
      {error ? (
        <p role="alert">{error}</p>
      ) : navigator.pdfViewerEnabled === false ? (
        <p>Este navegador no permite ver el PDF acá. Cerrá la vista previa y usá Descargar.</p>
      ) : (
        url && (
          <>
            {printError && <p role="alert">{printError}</p>}
            <iframe title={title || "Comprobante PDF"} onLoad={handleLoad}
              src={url + "#view=FitH&pagemode=none"} />
          </>
        )
      )}
    </CrudModal>
  );
}

export default function BotonVistaPdf({ doc, loadPdf, disabled, className = "mov-btn", onOpen }) {
  const [mode, setMode] = useState(null);
  const trigger = useRef(null);
  return (
    <>
      <button
        type="button"
        className={className}
        disabled={disabled}
        aria-haspopup="dialog"
        aria-label={`Ver PDF de ${doc.tipo} ${doc.numero_formateado || ""}`}
        onClick={(event) => { onOpen?.(); trigger.current = event.currentTarget; setMode("view"); }}
      >
        <FontAwesomeIcon icon={faEye} /> Ver PDF
      </button>
      {doc.estado_fiscal === "AUTORIZADO" && !doc.anulada && doc.clase !== "NOTA_CREDITO" && (
        <button
          type="button"
          className={className}
          disabled={disabled}
          aria-haspopup="dialog"
          aria-label={`Imprimir factura A4 ${doc.numero_formateado || ""}`}
          onClick={(event) => { onOpen?.(); trigger.current = event.currentTarget; setMode("print"); }}
        >
          <FontAwesomeIcon icon={faPrint} /> Imprimir A4
        </button>
      )}
      {mode && (
        <VistaPdf
          printOnLoad={mode === "print"}
          doc={doc}
          loadPdf={loadPdf}
          onClose={() => {
            setMode(null);
            trigger.current?.focus({ preventScroll: true });
          }}
        />
      )}
    </>
  );
}
