/**
 * Datos que piden los formatos de crédito de FEGCON y que no estaban en la
 * solicitud: frecuencia del descuento, costos que se restan del desembolso y
 * codeudores. Mismas reglas que credit_form_data() del backend PHP.
 */
type Row = Record<string, unknown>;

export type Cosigner = {
  name: string;
  document: string;
  phone: string;
  address: string;
  company: string;
  email: string;
};

/** El pagaré identifica a cada codeudor con los cuatro primeros datos. */
export const cosignerFields: { key: keyof Cosigner; label: string; max: number; required: boolean }[] = [
  { key: "name", label: "Nombre y apellidos", max: 160, required: true },
  { key: "document", label: "Cédula", max: 50, required: true },
  { key: "phone", label: "Teléfono", max: 50, required: true },
  { key: "address", label: "Dirección", max: 255, required: true },
  { key: "company", label: "Empresa donde trabaja", max: 190, required: false },
  { key: "email", label: "Correo", max: 190, required: false },
];

export const maxCosigners = 2;

export const paymentFrequencies: Record<string, string> = {
  mensual: "Mensual",
  quincenal: "Quincenal",
};

const text = (value: unknown, max: number) =>
  typeof value === "string" || typeof value === "number"
    ? Array.from(String(value).replace(/[\u0000-\u001f\u007f]/g, " ").trim()).slice(0, max).join("")
    : "";
const documentKey = (value: string) => value.replace(/[\s.-]/g, "").toUpperCase();
const cents = (value: number) => Math.round(value * 100) / 100;

export function parseCosigners(value: unknown): Cosigner[] {
  let list = value;
  if (typeof value === "string") {
    try {
      list = JSON.parse(value);
    } catch {
      return [];
    }
  }
  if (!Array.isArray(list)) return [];
  return list
    .filter((entry): entry is Row => Boolean(entry) && typeof entry === "object")
    .map((entry) =>
      Object.fromEntries(
        cosignerFields.map((field) => [field.key, text(entry[field.key], field.max)]),
      ) as Cosigner,
    );
}

export const cosignerText = (cosigner: Cosigner) =>
  [
    cosigner.name,
    cosigner.document && `C.C. ${cosigner.document}`,
    cosigner.phone,
    cosigner.address,
    cosigner.company,
    cosigner.email,
  ]
    .filter(Boolean)
    .join(" · ");

/** Costos registrados y valor que realmente se consigna al asociado. */
export function creditCosts(row: Row) {
  const guarantee = Number(row.guarantee_fee) || 0;
  const bureau = Number(row.bureau_fee) || 0;
  const recorded = row.guarantee_fee != null || row.bureau_fee != null;
  return {
    guarantee,
    bureau,
    recorded,
    net: cents(Number(row.requested_amount) - guarantee - bureau),
  };
}

function fee(value: unknown, label: string): number | null {
  if (value == null || String(value).trim() === "") return null;
  const amount = Number(value);
  if (!Number.isFinite(amount) || amount < 0)
    throw new Error(`El valor de ${label} debe ser cero o positivo.`);
  return cents(amount);
}

/** Valida y normaliza lo que se guarda en la solicitud de crédito. */
export function normalizeCreditFormData(
  values: Row,
  requestedAmount: number,
  associateDocument: string,
) {
  const frequency = String(values.payment_frequency ?? "");
  if (frequency !== "" && !(frequency in paymentFrequencies))
    throw new Error("Selecciona una frecuencia de descuento válida.");
  const guarantee = fee(values.guarantee_fee, "la garantía FRG");
  const bureau = fee(values.bureau_fee, "Datacrédito");
  if ((guarantee ?? 0) + (bureau ?? 0) >= requestedAmount)
    throw new Error("Los costos no pueden igualar ni superar el valor del crédito.");
  const cosigners = parseCosigners(values.cosigners).filter((cosigner) =>
    Object.values(cosigner).some(Boolean),
  );
  if (cosigners.length > maxCosigners)
    throw new Error("El pagaré admite máximo dos codeudores.");
  const seen = new Set([documentKey(associateDocument)]);
  for (const cosigner of cosigners) {
    if (cosignerFields.some((field) => field.required && !cosigner[field.key]))
      throw new Error("Completa nombre, cédula, teléfono y dirección de cada codeudor.");
    const key = documentKey(cosigner.document);
    if (seen.has(key))
      throw new Error("El codeudor debe ser una persona distinta del asociado y del otro codeudor.");
    seen.add(key);
  }
  return {
    payment_frequency: frequency || null,
    guarantee_fee: guarantee,
    bureau_fee: bureau,
    cosigners_json: cosigners.length ? JSON.stringify(cosigners) : null,
  };
}
