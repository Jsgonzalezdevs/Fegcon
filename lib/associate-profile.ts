/**
 * Campos del "Formato de afiliación al Fondo de Empleados FEGCON".
 * La misma lista existe en PHP (`associate_profile_spec` en cpanel/api/bootstrap.php);
 * si agregas un campo aquí, agrégalo también allá.
 */
export type ProfileFieldType = "text" | "date" | "number" | "tel" | "select";

export type ProfileField = {
  key: string;
  label: string;
  type: ProfileFieldType;
  max?: number;
  min?: number;
  options?: [string, string][];
  help?: string;
};

export type ProfileSection = {
  id: string;
  title: string;
  fields: ProfileField[];
};

export const profileSections: ProfileSection[] = [
  {
    id: "identificacion",
    title: "Documento y nacimiento",
    fields: [
      { key: "document_issue_place", label: "Lugar de expedición", type: "text", max: 120 },
      { key: "document_issue_date", label: "Fecha de expedición", type: "date" },
      { key: "birth_city", label: "Ciudad de nacimiento", type: "text", max: 120 },
      { key: "birth_country", label: "País de nacimiento", type: "text", max: 80 },
      { key: "residence_country", label: "País de residencia", type: "text", max: 80 },
    ],
  },
  {
    id: "personal",
    title: "Información personal",
    fields: [
      { key: "gender", label: "Sexo", type: "select", options: [["F", "Femenino"], ["M", "Masculino"]] },
      {
        key: "marital_status",
        label: "Estado civil",
        type: "select",
        options: [
          ["soltero", "Soltero(a)"],
          ["casado", "Casado(a)"],
          ["union_libre", "Unión libre"],
          ["viudo", "Viudo(a)"],
          ["divorciado", "Divorciado(a)"],
        ],
      },
      { key: "children_count", label: "Número de hijos", type: "number", min: 0, max: 30 },
      { key: "dependents_count", label: "Personas a cargo", type: "number", min: 0, max: 30 },
      {
        key: "education_level",
        label: "Nivel de estudios",
        type: "select",
        options: [
          ["ninguno", "Ninguno"],
          ["primaria", "Primaria"],
          ["bachillerato", "Bachillerato"],
          ["tecnologico", "Técnico o tecnológico"],
          ["universitario", "Universitario"],
          ["especializacion", "Especialización o posgrado"],
        ],
      },
      { key: "professional_title", label: "Título profesional", type: "text", max: 150 },
    ],
  },
  {
    id: "residencia",
    title: "Residencia y redes sociales",
    fields: [
      { key: "city", label: "Ciudad / municipio", type: "text", max: 120 },
      {
        key: "housing_type",
        label: "Vivienda",
        type: "select",
        options: [["propia", "Propia"], ["familiar", "Familiar"], ["arrendada", "Arrendada"]],
      },
      { key: "residence_time", label: "Tiempo en la residencia", type: "text", max: 60, help: "Ej.: 3 años" },
      {
        key: "stratum",
        label: "Estrato",
        type: "select",
        options: ["1", "2", "3", "4", "5", "6"].map((value) => [value, value]),
      },
      { key: "home_phone", label: "Teléfono de residencia", type: "tel", max: 50, help: "Opcional si no tiene teléfono fijo" },
      { key: "instagram", label: "Instagram", type: "text", max: 120, help: "Basta con una red social; escribe \"No tiene\" si no usa" },
      { key: "facebook", label: "Facebook", type: "text", max: 120, help: "Usuario o enlace" },
      { key: "x_twitter", label: "X (Twitter)", type: "text", max: 120, help: "Usuario o enlace" },
    ],
  },
  {
    id: "laboral",
    title: "Información laboral",
    fields: [
      {
        key: "contract_term",
        label: "Término del contrato",
        type: "select",
        options: [["indefinido", "Indefinido"], ["fijo", "Fijo"], ["labor_contratada", "Labor contratada"]],
      },
      { key: "employer_tax_id", label: "NIT o C.C. del contratista", type: "text", max: 50 },
      { key: "is_independent", label: "¿Es independiente?", type: "select", options: [["si", "Sí"], ["no", "No"]] },
      { key: "economic_activity", label: "Actividad económica", type: "text", max: 150 },
      { key: "monthly_income", label: "Ingresos mensuales", type: "number", min: 0, max: 999999999999 },
    ],
  },
  {
    id: "deducciones",
    title: "Deducciones autorizadas",
    fields: [
      { key: "admission_fee", label: "Cuota de admisión ($)", type: "number", min: 0, max: 999999999999 },
      {
        key: "mandatory_contribution_pct",
        label: "Cuota obligatoria (% del salario)",
        type: "number",
        min: 5,
        max: 10,
        help: "Entre 5% y 10% del salario devengado",
      },
      { key: "programmed_savings", label: "Ahorro programado ($)", type: "number", min: 0, max: 999999999999 },
    ],
  },
];

export type SavingsBeneficiary = { name: string; document: string; relationship: string; percentage: number | null };
export type ActivityBeneficiary = { name: string; document: string; relationship: string; birth_date: string };

export type AssociateProfile = Record<string, string | number | null> & {
  savings_beneficiaries?: SavingsBeneficiary[];
  activity_beneficiaries?: ActivityBeneficiary[];
};

export const BENEFICIARY_ROWS = 3;

const datePattern = /^\d{4}-\d{2}-\d{2}$/;

export function isValidDate(value: unknown): value is string {
  if (typeof value !== "string" || !datePattern.test(value)) return false;
  const date = new Date(`${value}T00:00:00Z`);
  return !Number.isNaN(date.getTime()) && date.toISOString().slice(0, 10) === value;
}

const text = (value: unknown, max: number) =>
  String(value ?? "")
    .replace(/[\u0000-\u001f\u007f]/g, " ")
    .trim()
    .slice(0, max);

/** Limpia el perfil: solo conserva campos conocidos y valores válidos. */
export function normalizeProfile(input: unknown): AssociateProfile {
  const source = (input && typeof input === "object" ? input : {}) as Record<string, unknown>;
  const profile: AssociateProfile = {};
  for (const field of profileSections.flatMap((section) => section.fields)) {
    const raw = source[field.key];
    if (raw === undefined || raw === null || String(raw).trim() === "") continue;
    if (field.type === "select") {
      const value = String(raw);
      if (field.options?.some(([option]) => option === value)) profile[field.key] = value;
    } else if (field.type === "number") {
      const value = Number(String(raw).replace(",", "."));
      if (Number.isFinite(value) && value >= (field.min ?? 0) && value <= (field.max ?? Infinity))
        profile[field.key] = value;
    } else if (field.type === "date") {
      if (isValidDate(raw)) profile[field.key] = raw;
    } else {
      const value = text(raw, field.max ?? 120);
      if (value) profile[field.key] = value;
    }
  }
  const savings = (Array.isArray(source.savings_beneficiaries) ? source.savings_beneficiaries : [])
    .slice(0, BENEFICIARY_ROWS)
    .map((row) => {
      const item = (row ?? {}) as Record<string, unknown>;
      const percentage = Number(item.percentage);
      return {
        name: text(item.name, 160),
        document: text(item.document, 50),
        relationship: text(item.relationship, 60),
        percentage:
          String(item.percentage ?? "").trim() !== "" && Number.isFinite(percentage) && percentage > 0 && percentage <= 100
            ? percentage
            : null,
      };
    })
    .filter((row) => row.name);
  if (savings.length) profile.savings_beneficiaries = savings;
  const activities = (Array.isArray(source.activity_beneficiaries) ? source.activity_beneficiaries : [])
    .slice(0, BENEFICIARY_ROWS)
    .map((row) => {
      const item = (row ?? {}) as Record<string, unknown>;
      return {
        name: text(item.name, 160),
        document: text(item.document, 50),
        relationship: text(item.relationship, 60),
        birth_date: isValidDate(item.birth_date) ? item.birth_date : "",
      };
    })
    .filter((row) => row.name);
  if (activities.length) profile.activity_beneficiaries = activities;
  return profile;
}

/** Problemas que impiden guardar el perfil (mismas reglas que el servidor). */
export function profileProblems(profile: AssociateProfile): string[] {
  const total = (profile.savings_beneficiaries ?? []).reduce(
    (sum, row) => sum + (row.percentage ?? 0),
    0,
  );
  return total > 100
    ? ["Los porcentajes de los beneficiarios de ahorros y aportes suman más de 100%."]
    : [];
}

/** Lee los campos `profile.*` de un formulario. */
export function readProfileForm(form: FormData): AssociateProfile {
  const raw: Record<string, unknown> = {};
  const savings: Record<string, unknown>[] = [];
  const activities: Record<string, unknown>[] = [];
  for (const [name, value] of form.entries()) {
    if (typeof value !== "string" || !name.startsWith("profile.")) continue;
    const parts = name.split(".");
    if (parts.length === 4 && (parts[1] === "savings" || parts[1] === "activities")) {
      const list = parts[1] === "savings" ? savings : activities;
      const index = Number(parts[2]);
      list[index] = { ...(list[index] || {}), [parts[3]]: value };
    } else if (parts.length === 2) raw[parts[1]] = value;
  }
  raw.savings_beneficiaries = savings.filter(Boolean);
  raw.activity_beneficiaries = activities.filter(Boolean);
  return normalizeProfile(raw);
}

export function parseProfile(value: unknown): AssociateProfile {
  if (typeof value === "string") {
    try {
      return normalizeProfile(JSON.parse(value));
    } catch {
      return {};
    }
  }
  return normalizeProfile(value);
}

/** Texto legible de un campo del perfil. */
export function profileValue(field: ProfileField, value: unknown): string {
  if (value === undefined || value === null || value === "") return "";
  if (field.type === "select")
    return field.options?.find(([option]) => option === String(value))?.[1] ?? String(value);
  if (field.type === "date") return formatDate(String(value));
  if (field.type === "number") {
    if (field.key === "mandatory_contribution_pct") return `${value}%`;
    if (["children_count", "dependents_count"].includes(field.key)) return String(value);
    return new Intl.NumberFormat("es-CO", { style: "currency", currency: "COP", maximumFractionDigits: 0 }).format(Number(value));
  }
  return String(value);
}

export function formatDate(value: string): string {
  if (!isValidDate(value)) return value;
  const [year, month, day] = value.split("-").map(Number);
  return new Date(year, month - 1, day).toLocaleDateString("es-CO", {
    day: "numeric",
    month: "long",
    year: "numeric",
  });
}

export function ageOn(birthDate: string, today: Date = new Date()): number | null {
  if (!isValidDate(birthDate)) return null;
  const [year, month, day] = birthDate.split("-").map(Number);
  let age = today.getFullYear() - year;
  if (today.getMonth() + 1 < month || (today.getMonth() + 1 === month && today.getDate() < day)) age -= 1;
  return age >= 0 ? age : null;
}

/** Días que faltan para el próximo cumpleaños (0 = hoy). El 29 de febrero se celebra el 28 en años no bisiestos. */
export function daysUntilBirthday(birthDate: string, today: Date = new Date()): number | null {
  if (!isValidDate(birthDate)) return null;
  const [, month, day] = birthDate.split("-").map(Number);
  const start = new Date(today.getFullYear(), today.getMonth(), today.getDate());
  const occurrence = (year: number) => {
    const leap = (year % 4 === 0 && year % 100 !== 0) || year % 400 === 0;
    return new Date(year, month - 1, month === 2 && day === 29 && !leap ? 28 : day);
  };
  let next = occurrence(start.getFullYear());
  if (next < start) next = occurrence(start.getFullYear() + 1);
  return Math.round((next.getTime() - start.getTime()) / 86400000);
}

export type BirthdayFilter = "" | "hoy" | "mes" | "30dias";

export const birthdayFilterLabels: Record<Exclude<BirthdayFilter, "">, string> = {
  hoy: "Cumplen años hoy",
  mes: "Cumplen años este mes",
  "30dias": "Próximos 30 días",
};

export function birthdayMatches(birthDate: string | null | undefined, filter: BirthdayFilter, today: Date = new Date()): boolean {
  if (!filter) return true;
  if (!birthDate || !isValidDate(birthDate)) return false;
  if (filter === "mes") return Number(birthDate.slice(5, 7)) === today.getMonth() + 1;
  const days = daysUntilBirthday(birthDate, today);
  return days !== null && (filter === "hoy" ? days === 0 : days <= 30);
}

export function birthdayLabel(birthDate: string | null | undefined, today: Date = new Date()): string {
  if (!birthDate || !isValidDate(birthDate)) return "Sin registrar";
  const [, month, day] = birthDate.split("-").map(Number);
  const label = new Date(2000, month - 1, day).toLocaleDateString("es-CO", { day: "numeric", month: "long" });
  const days = daysUntilBirthday(birthDate, today);
  if (days === 0) return `${label} · ¡hoy!`;
  if (days !== null && days <= 30) return `${label} · en ${days} día${days === 1 ? "" : "s"}`;
  return label;
}

/** Resumen de una línea del perfil (para la cola de aprobaciones). */
export function profileText(profile: AssociateProfile): string {
  const parts = profileSections
    .flatMap((section) => section.fields)
    .map((field) => {
      const value = profileValue(field, profile[field.key]);
      return value ? `${field.label}: ${value}` : "";
    })
    .filter(Boolean);
  for (const row of profile.savings_beneficiaries ?? [])
    parts.push(`Beneficiario ahorros: ${row.name}${row.percentage != null ? ` (${row.percentage}%)` : ""}`);
  for (const row of profile.activity_beneficiaries ?? [])
    parts.push(`Beneficiario actividades: ${row.name}`);
  return parts.join(" · ");
}

/**
 * Gerencia (27-nov-2026): todos los datos del formato son obligatorios para
 * registrar un asociado o una afiliación nueva. Excepciones lógicas:
 * - Teléfono de residencia: opcional (no todos tienen fijo).
 * - Redes sociales: basta con una (se puede escribir "No tiene").
 * - Título profesional: solo con estudios técnicos, universitarios o posgrado.
 * - Contrato y NIT del contratista: solo si no es independiente.
 * - Actividad económica: solo si es independiente.
 * - Beneficiarios de actividades: opcionales; de ahorros, al menos uno y 100%.
 * La misma regla vive en PHP: associate_required_missing().
 */
export type CoreData = {
  birthDate?: unknown;
  address?: unknown;
  email?: unknown;
  phone?: unknown;
  jobTitle?: unknown;
};

const filled = (value: unknown) => value !== undefined && value !== null && String(value).trim() !== "";

export const SOCIAL_KEYS = ["instagram", "facebook", "x_twitter"];

export function isProfileFieldRequired(key: string, profile: AssociateProfile): boolean {
  if (key === "home_phone" || SOCIAL_KEYS.includes(key)) return false;
  if (key === "professional_title")
    return ["tecnologico", "universitario", "especializacion"].includes(String(profile.education_level ?? ""));
  if (key === "contract_term" || key === "employer_tax_id") return profile.is_independent !== "si";
  if (key === "economic_activity") return profile.is_independent === "si";
  return true;
}

/** Campos que solo se exigen según otras respuestas del formato. */
export const CONDITIONAL_KEYS: Record<string, string> = {
  professional_title: "si tiene estudios técnicos o superiores",
  contract_term: "si es empleado",
  employer_tax_id: "si es empleado",
  economic_activity: "si es independiente",
};

/** Datos obligatorios que faltan. Devuelve [clave del campo, etiqueta]. */
export function missingRequiredData(core: CoreData, profile: AssociateProfile): [string, string][] {
  const missing: [string, string][] = [];
  if (!filled(core.birthDate)) missing.push(["birth_date", "Fecha de nacimiento"]);
  if (!filled(core.address)) missing.push(["address", "Dirección de residencia"]);
  if (!filled(core.email)) missing.push(["email", "Correo electrónico"]);
  if (!filled(core.phone)) missing.push(["phone", "Celular"]);
  if (profile.is_independent !== "si" && !filled(core.jobTitle)) missing.push(["job_title", "Cargo actual"]);
  for (const field of profileSections.flatMap((section) => section.fields))
    if (isProfileFieldRequired(field.key, profile) && !filled(profile[field.key]))
      missing.push([`profile.${field.key}`, field.label]);
  if (!SOCIAL_KEYS.some((key) => filled(profile[key])))
    missing.push(["profile.instagram", "Al menos una red social (o escribe \"No tiene\")"]);
  const savings = profile.savings_beneficiaries ?? [];
  if (!savings.length) missing.push(["profile.savings.0.name", "Al menos un beneficiario de ahorros y aportes"]);
  else if (savings.some((row) => row.percentage == null))
    missing.push(["profile.savings.0.percentage", "Porcentaje de cada beneficiario de ahorros"]);
  else if (Math.abs(savings.reduce((sum, row) => sum + (row.percentage ?? 0), 0) - 100) > 0.01)
    missing.push(["profile.savings.0.percentage", "Los porcentajes de los beneficiarios deben sumar 100%"]);
  return missing;
}

export function missingDataMessage(missing: [string, string][]): string {
  const labels = missing.map(([, label]) => label);
  const shown = labels.slice(0, 6).join(", ");
  return `Faltan datos obligatorios del formato de afiliación: ${shown}${labels.length > 6 ? ` y ${labels.length - 6} más` : ""}.`;
}

/** Abre las secciones con datos faltantes y lleva el foco al primero. */
export function revealMissing(form: HTMLFormElement, missing: [string, string][]) {
  for (const element of form.querySelectorAll("[aria-invalid=true]")) element.removeAttribute("aria-invalid");
  let first: HTMLElement | null = null;
  for (const [name] of missing) {
    const field = form.querySelector<HTMLElement>(`[name="${name}"]`);
    if (!field) continue;
    const details = field.closest("details");
    if (details) details.open = true;
    field.setAttribute("aria-invalid", "true");
    first ??= field;
  }
  first?.focus();
}
