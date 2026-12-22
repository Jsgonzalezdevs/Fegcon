"use client";

import { Input } from "@/components/ui/input";
import {
  ageOn,
  BENEFICIARY_ROWS,
  CONDITIONAL_KEYS,
  SOCIAL_KEYS,
  formatDate,
  profileSections,
  profileValue,
  type AssociateProfile,
} from "@/lib/associate-profile";

const today = () => new Date().toISOString().slice(0, 10);

/** Datos clave del formato que se guardan en columnas propias. */
export function AssociateCoreFields({
  birthDate = "",
  address = "",
  jobTitle = "",
  affiliationDate = "",
  showAffiliationDate = true,
  required = false,
}: {
  required?: boolean;
  birthDate?: string | null;
  address?: string | null;
  jobTitle?: string | null;
  affiliationDate?: string | null;
  showAffiliationDate?: boolean;
}) {
  return (
    <>
      <label>
        Fecha de nacimiento{required ? " *" : ""}
        <Input
          name="birth_date"
          type="date"
          max={today()}
          defaultValue={birthDate || ""}
        />
        <small>Se usa para el listado de cumpleaños.</small>
      </label>
      {showAffiliationDate && (
        <label>
          Fecha de ingreso al fondo
          <Input
            name="affiliation_date"
            type="date"
            max={today()}
            defaultValue={affiliationDate || ""}
          />
          <small>Si la dejas vacía se usa la fecha de hoy.</small>
        </label>
      )}
      <label>
        Dirección de residencia{required ? " *" : ""}
        <Input
          name="address"
          maxLength={255}
          autoComplete="street-address"
          defaultValue={address || ""}
        />
      </label>
      <label>
        Cargo actual{required ? " * (si es empleado)" : ""}
        <Input name="job_title" maxLength={150} defaultValue={jobTitle || ""} />
      </label>
    </>
  );
}

/** Secciones del formato de afiliación FEGCON (plegables para no saturar). */
export function AssociateProfileFields({
  profile = {},
  required = false,
}: {
  profile?: AssociateProfile;
  /** Muestra las marcas de obligatorio (registro y afiliación nuevos). */
  required?: boolean;
}) {
  const mark = (key: string) =>
    !required || key === "home_phone" || SOCIAL_KEYS.includes(key)
      ? ""
      : CONDITIONAL_KEYS[key]
        ? ` * (${CONDITIONAL_KEYS[key]})`
        : " *";
  const savings = profile.savings_beneficiaries ?? [];
  const activities = profile.activity_beneficiaries ?? [];
  return (
    <div className="profile-sections">
      <p className="profile-sections-intro">
        {required
          ? "Datos del formato de afiliación. Los marcados con * son obligatorios; al guardar se abren las secciones que falten."
          : "Datos del formato de afiliación. Completa los que falten cuando tengas el formato del asociado."}
      </p>
      {profileSections.map((section) => (
        <details key={section.id}>
          <summary>
            {section.title}
            <ProfileCount
              filled={
                section.fields.filter((field) => profile[field.key] != null)
                  .length
              }
              total={section.fields.length}
            />
          </summary>
          <div className="profile-grid">
            {section.fields.map((field) => {
              const value = profile[field.key];
              const name = `profile.${field.key}`;
              return (
                <label key={field.key}>
                  {field.label}
                  {mark(field.key)}
                  {field.type === "select" ? (
                    <select
                      name={name}
                      defaultValue={value == null ? "" : String(value)}
                      className="w-full rounded-md border p-2"
                    >
                      <option value="">Sin registrar</option>
                      {field.options?.map(([option, label]) => (
                        <option key={option} value={option}>
                          {label}
                        </option>
                      ))}
                    </select>
                  ) : (
                    <Input
                      name={name}
                      type={field.type}
                      defaultValue={value == null ? "" : String(value)}
                      maxLength={field.type === "text" || field.type === "tel" ? field.max : undefined}
                      min={field.type === "number" ? field.min : undefined}
                      max={
                        field.type === "number"
                          ? field.max
                          : field.type === "date"
                            ? today()
                            : undefined
                      }
                      step={field.type === "number" ? "any" : undefined}
                      inputMode={field.type === "number" ? "decimal" : undefined}
                    />
                  )}
                  {field.help && <small>{field.help}</small>}
                </label>
              );
            })}
          </div>
        </details>
      ))}
      <details>
        <summary>
          Beneficiarios de ahorros y aportes{required ? " *" : ""}
          <ProfileCount filled={savings.length} total={BENEFICIARY_ROWS} />
        </summary>
        <div className="beneficiary-rows">
          {Array.from({ length: BENEFICIARY_ROWS }, (_, index) => (
            <fieldset key={index}>
              <legend>Beneficiario {index + 1}</legend>
              <label>
                Nombre completo
                <Input name={`profile.savings.${index}.name`} maxLength={160} defaultValue={savings[index]?.name ?? ""} />
              </label>
              <label>
                Documento
                <Input name={`profile.savings.${index}.document`} maxLength={50} defaultValue={savings[index]?.document ?? ""} />
              </label>
              <label>
                Parentesco
                <Input name={`profile.savings.${index}.relationship`} maxLength={60} defaultValue={savings[index]?.relationship ?? ""} />
              </label>
              <label>
                Porcentaje %
                <Input
                  name={`profile.savings.${index}.percentage`}
                  type="number"
                  min={1}
                  max={100}
                  step="any"
                  defaultValue={savings[index]?.percentage ?? ""}
                />
              </label>
            </fieldset>
          ))}
          <small>
            {required
              ? "Registra al menos un beneficiario. Los porcentajes deben sumar 100%."
              : "Los porcentajes no pueden sumar más de 100%."}
          </small>
        </div>
      </details>
      <details>
        <summary>
          Beneficiarios de actividades
          <ProfileCount filled={activities.length} total={BENEFICIARY_ROWS} />
        </summary>
        <div className="beneficiary-rows">
          {Array.from({ length: BENEFICIARY_ROWS }, (_, index) => (
            <fieldset key={index}>
              <legend>Beneficiario {index + 1}</legend>
              <label>
                Nombre completo
                <Input name={`profile.activities.${index}.name`} maxLength={160} defaultValue={activities[index]?.name ?? ""} />
              </label>
              <label>
                Fecha de nacimiento
                <Input name={`profile.activities.${index}.birth_date`} type="date" max={today()} defaultValue={activities[index]?.birth_date ?? ""} />
              </label>
              <label>
                Identificación
                <Input name={`profile.activities.${index}.document`} maxLength={50} defaultValue={activities[index]?.document ?? ""} />
              </label>
              <label>
                Parentesco
                <Input name={`profile.activities.${index}.relationship`} maxLength={60} defaultValue={activities[index]?.relationship ?? ""} />
              </label>
            </fieldset>
          ))}
        </div>
      </details>
    </div>
  );
}

function ProfileCount({ filled, total }: { filled: number; total: number }) {
  return (
    <small className={filled ? "is-filled" : ""}>
      {filled ? `${filled} de ${total}` : "Sin datos"}
    </small>
  );
}

/** Vista de solo lectura del formato de afiliación. */
export function AssociateProfileSummary({
  profile,
}: {
  profile: AssociateProfile;
}) {
  const sections = profileSections
    .map((section) => ({
      ...section,
      rows: section.fields
        .map((field) => [field.label, profileValue(field, profile[field.key])])
        .filter(([, value]) => value),
    }))
    .filter((section) => section.rows.length);
  const savings = profile.savings_beneficiaries ?? [];
  const activities = profile.activity_beneficiaries ?? [];
  if (!sections.length && !savings.length && !activities.length)
    return (
      <div className="profile-summary">
        <p>FORMATO DE AFILIACIÓN</p>
        <h2>Sin datos adicionales</h2>
        <small>
          Usa &quot;Editar&quot; en el directorio para completar los datos del
          formato de afiliación.
        </small>
      </div>
    );
  return (
    <div className="profile-summary">
      <p>FORMATO DE AFILIACIÓN</p>
      <h2>Datos del asociado</h2>
      {sections.map((section) => (
        <section key={section.id}>
          <h3>{section.title}</h3>
          <dl>
            {section.rows.map(([label, value]) => (
              <div key={label}>
                <dt>{label}</dt>
                <dd>{value}</dd>
              </div>
            ))}
          </dl>
        </section>
      ))}
      {savings.length > 0 && (
        <section>
          <h3>Beneficiarios de ahorros y aportes</h3>
          <ul>
            {savings.map((row, index) => (
              <li key={index}>
                <b>{row.name}</b>
                <small>
                  {[row.relationship, row.document && `Doc. ${row.document}`, row.percentage != null && `${row.percentage}%`]
                    .filter(Boolean)
                    .join(" · ")}
                </small>
              </li>
            ))}
          </ul>
        </section>
      )}
      {activities.length > 0 && (
        <section>
          <h3>Beneficiarios de actividades</h3>
          <ul>
            {activities.map((row, index) => {
              const age = ageOn(row.birth_date);
              return (
                <li key={index}>
                  <b>{row.name}</b>
                  <small>
                    {[
                      row.relationship,
                      row.document && `Doc. ${row.document}`,
                      row.birth_date && `${formatDate(row.birth_date)}${age !== null ? ` (${age} años)` : ""}`,
                    ]
                      .filter(Boolean)
                      .join(" · ")}
                  </small>
                </li>
              );
            })}
          </ul>
        </section>
      )}
    </div>
  );
}
