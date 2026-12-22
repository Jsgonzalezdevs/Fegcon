/**
 * Formatos que FEGCON firma y custodia con cada pagaré, según el juego de
 * formatos en blanco que entregó Gerencia en diciembre de 2026. Gerencia los
 * exige todos. El nombre es lo que se guarda como `label` del documento, así
 * que cambiarlo deja sin reconocer los archivos ya cargados con el anterior.
 */
export type PromissoryDocumentType = { label: string; description: string };

const lifeInsuranceLabel =
  "Solicitud individual de seguro de vida grupo (AXA Colpatria)";

export const promissoryDocumentTypes: PromissoryDocumentType[] = [
  {
    label: "Solicitud de crédito",
    description:
      "Datos del asociado, del codeudor, forma de pago y cuenta para el desembolso. Firman solicitante y codeudor.",
  },
  {
    label: "Solicitud numerada y comprobante de préstamo y egreso",
    description:
      "Lleva el mismo consecutivo del pagaré. El asociado firma la solicitud y el recibo del dinero.",
  },
  {
    label: "Pagaré",
    description: "Título valor numerado. Firman deudor y codeudores.",
  },
  {
    label: "Carta de instrucciones para llenar el pagaré en blanco",
    description: "Firmada y con huella del índice derecho.",
  },
  {
    label: "Autorización de retención al pagador",
    description:
      "Autoriza al pagador de la empresa a retener las cuotas de salario y prestaciones.",
  },
  {
    label: "Autorización de descuento en el salario por libranza",
    description: "Dirigida al empleador, con número y valor de las cuotas.",
  },
  {
    label: "Autorización de consulta y reporte en centrales de riesgo",
    description: "CIFIN, Datacrédito y Tusdatos. Firman deudor y codeudor.",
  },
  {
    label: "Aceptación de garantía del Fondo Regional de Garantías",
    description: "Dos páginas. Cada firmante pone nombre, firma y huella.",
  },
  {
    label: lifeInsuranceLabel,
    description:
      "Firmada y con huella. Incluye una declaración de salud: es información sensible.",
  },
  {
    label: "Autorización para tratamiento de datos personales",
    description: "Firmada y con huella (Ley 1581 de 2012).",
  },
];

/** Un solo escaneo con todos los formatos: cubre la lista completa. */
export const completePromissoryFile =
  "Expediente completo (todos los formatos en un archivo)";

/**
 * Archivos con la declaración de salud del seguro. Los datos de salud son
 * sensibles (Ley 1581 de 2012, art. 5): solo los descarga el Superadmin.
 * Mismos nombres que sensitive_promissory_label() del backend PHP.
 */
export const sensitivePromissoryLabels = [lifeInsuranceLabel, completePromissoryFile];
export const isSensitivePromissoryDocument = (label: unknown) =>
  sensitivePromissoryLabels.includes(String(label ?? ""));

export type PromissoryDocumentState = "recibido" | "en_revision" | "falta";

const normalize = (value: unknown) =>
  String(value ?? "")
    .normalize("NFD")
    .replace(/[\u0300-\u036f]/g, "")
    .replace(/\s+/g, " ")
    .trim()
    .toLowerCase();

/** Estado de cada formato obligatorio a partir de los archivos cargados. */
export function promissoryChecklist(
  documents: { label?: unknown; status?: unknown }[],
): (PromissoryDocumentType & { state: PromissoryDocumentState })[] {
  const labelsWith = (status: string) =>
    new Set(
      documents
        .filter((document) => document.status === status)
        .map((document) => normalize(document.label)),
    );
  const received = labelsWith("custodiado");
  const pending = labelsWith("pendiente");
  const covers = (labels: Set<string>, label: string) =>
    labels.has(normalize(label)) || labels.has(normalize(completePromissoryFile));
  return promissoryDocumentTypes.map((type) => ({
    ...type,
    state: covers(received, type.label)
      ? "recibido"
      : covers(pending, type.label)
        ? "en_revision"
        : "falta",
  }));
}
