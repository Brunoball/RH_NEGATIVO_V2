import React, { useEffect, useRef, useState } from "react";
import { FontAwesomeIcon } from "@fortawesome/react-fontawesome";
import { faEye } from "@fortawesome/free-solid-svg-icons";
import CrudModal from "./CrudModal";
import "./BotonVistaPdf.css";

function VistaPdf({ doc, loadPdf, onClose }) {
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
        <iframe title={title || "Comprobante PDF"} src={url + "#view=FitH&pagemode=none"} />
      )}
    </CrudModal>
  );
}

export default function BotonVistaPdf({ doc, loadPdf, disabled, className = "mov-btn" }) {
  const [open, setOpen] = useState(false);
  const trigger = useRef(null);
  return (
    <>
      <button
        ref={trigger}
        type="button"
        className={className}
        disabled={disabled}
        aria-haspopup="dialog"
        aria-label={`Ver PDF de ${doc.tipo} ${doc.numero_formateado || ""}`}
        onClick={() => setOpen(true)}
      >
        <FontAwesomeIcon icon={faEye} /> Ver PDF
      </button>
      {open && (
        <VistaPdf
          doc={doc}
          loadPdf={loadPdf}
          onClose={() => {
            setOpen(false);
            trigger.current?.focus({ preventScroll: true });
          }}
        />
      )}
    </>
  );
}
