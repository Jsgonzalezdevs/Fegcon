/**
 * Documentos que FEGCON exige para afiliar a un nuevo asociado.
 * El Superadmin los administra en Centro de control → Requisitos de afiliación;
 * estos valores solo se usan como punto de partida (mismo contenido que la
 * migración `affiliation_requirements_v1` del backend PHP).
 */
export type RequirementScope = "todos" | "libranza";

export type AffiliationRequirement = {
  id: number;
  label: string;
  description: string;
  applies_to: RequirementScope;
  sort: number;
  active: number;
  template: { name: string; mime_type: string; byte_size: number } | null;
};

export const defaultAffiliationRequirements: Omit<
  AffiliationRequirement,
  "id" | "active" | "template"
>[] = [
  {
    label: "Formato de afiliación al fondo",
    description:
      "Formulario FEGCON diligenciado y firmado: datos personales, información laboral, beneficiarios y deducciones autorizadas.",
    applies_to: "todos",
    sort: 1,
  },
  {
    label: "Autorización para tratamiento de datos personales",
    description:
      "Firmada y con huella. Autoriza el tratamiento de datos y la consulta en centrales de riesgo (Ley 1581 de 2012).",
    applies_to: "todos",
    sort: 2,
  },
  {
    label: "Autorización de descuento por libranza",
    description:
      "Firmada por el asociado para descontar aportes y cuotas por nómina o libranza (Ley 1527 de 2012). Gerencia la exige a todos los solicitantes.",
    applies_to: "todos",
    sort: 3,
  },
];

export const requirementScopeLabels: Record<RequirementScope, string> = {
  todos: "Todos los solicitantes",
  libranza: "Solo quien trabaja en una empresa (descuento por nómina)",
};

/** ¿El requisito aplica a esta solicitud? Libranza solo si indicó empresa. */
export function requirementApplies(
  requirement: Pick<AffiliationRequirement, "applies_to" | "active">,
  companyName: unknown,
): boolean {
  if (!Number(requirement.active)) return false;
  if (requirement.applies_to === "libranza")
    return String(companyName ?? "").trim() !== "";
  return true;
}

export function receivedDocumentIds(value: unknown): number[] {
  const list = Array.isArray(value) ? value : [];
  return [
    ...new Set(
      list.map((entry) => Number(entry)).filter((id) => Number.isInteger(id) && id > 0),
    ),
  ].sort((a, b) => a - b);
}

/** Nombres de los requisitos obligatorios que aún no se han recibido. */
export function missingAffiliationDocuments(
  requirements: AffiliationRequirement[],
  received: unknown,
  companyName: unknown,
): string[] {
  const ids = receivedDocumentIds(received);
  return requirements
    .filter(
      (requirement) =>
        requirementApplies(requirement, companyName) &&
        !ids.includes(Number(requirement.id)),
    )
    .map((requirement) => requirement.label);
}
