"use client";

import { Download, FileCheck2, Paperclip, Upload, X } from "lucide-react";
import {
  useCallback,
  useEffect,
  useState,
  type FormEvent,
  type ReactNode,
} from "react";

import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Textarea } from "@/components/ui/textarea";
import { readJson } from "@/components/fegcon/shared";
import {
  receivedDocumentIds,
  requirementApplies,
  requirementScopeLabels,
  type AffiliationRequirement,
  type RequirementScope,
} from "@/lib/affiliation-requirements";
import { apiFetch } from "@/lib/fegcon-api";
import { AssociateProfileSummary } from "@/components/fegcon/associate-profile-fields";
import { birthdayLabel, formatDate, parseProfile } from "@/lib/associate-profile";
import { privateDocumentHref } from "@/lib/private-document";

export function requirementTemplateHref(id: number) {
  return privateDocumentHref(
    "/api/?action=affiliation-requirement-template&id=" + id,
  );
}

export function useAffiliationRequirements(
  includeInactive = false,
  enabled = true,
) {
  const [requirements, setRequirements] = useState<AffiliationRequirement[]>(
    [],
  );
  const [loading, setLoading] = useState(enabled);
  const [error, setError] = useState("");
  const load = useCallback(async () => {
    if (!enabled) return;
    setLoading(true);
    setError("");
    try {
      const response = await apiFetch(
        `/api/?action=affiliation-requirements${includeInactive ? "&all=1" : ""}`,
        { credentials: "same-origin" },
      );
      const data = await readJson(response);
      if (!response.ok)
        throw new Error(
          data.error || "No fue posible consultar los requisitos.",
        );
      setRequirements(data.requirements || []);
    } catch (reason) {
      setError(
        reason instanceof Error
          ? reason.message
          : "No fue posible consultar los requisitos.",
      );
    } finally {
      setLoading(false);
    }
  }, [includeInactive, enabled]);
  useEffect(() => {
    const timer = window.setTimeout(() => void load(), 0);
    return () => window.clearTimeout(timer);
  }, [load]);
  return { requirements, loading, error, reload: load };
}

/** Lista de documentos para marcar como recibidos en una afiliación. */
export function RequirementChecklist({
  requirements,
  company,
  selected,
  onChange,
  disabled = false,
  renderExtra,
}: {
  requirements: AffiliationRequirement[];
  company: string;
  selected: number[];
  onChange: (ids: number[]) => void;
  disabled?: boolean;
  /** Contenido adicional bajo cada requisito (p. ej. escaneos adjuntos). */
  renderExtra?: (item: AffiliationRequirement) => ReactNode;
}) {
  const active = requirements.filter((item) => Number(item.active));
  if (!active.length)
    return (
      <p className="requirement-empty">
        No hay documentos requeridos configurados. El Superadmin puede
        agregarlos en Centro de control → Requisitos de afiliación.
      </p>
    );
  return (
    <fieldset className="requirement-checklist" disabled={disabled}>
      <legend>Documentos requeridos</legend>
      {active.map((item) => {
        const applies = requirementApplies(item, company);
        const checked = selected.includes(Number(item.id));
        return (
          <div
            key={item.id}
            className={`requirement-check ${applies ? "" : "is-optional"}`}
          >
            <div className="requirement-check-main">
            <label>
              <input
                type="checkbox"
                checked={checked}
                onChange={(event) =>
                  onChange(
                    event.target.checked
                      ? [...selected, Number(item.id)]
                      : selected.filter((id) => id !== Number(item.id)),
                  )
                }
              />
              <span>
                <b>{item.label}</b>
                <small>
                  {item.description}
                  {!applies &&
                    " · No es obligatorio: la solicitud no indica empresa para descuento por nómina."}
                </small>
              </span>
            </label>
            {renderExtra?.(item)}
            </div>
            {item.template && (
              <a
                className="text-button"
                href={requirementTemplateHref(Number(item.id))}
              >
                <Download aria-hidden="true" />
                Formato
              </a>
            )}
          </div>
        );
      })}
    </fieldset>
  );
}

const emptyDraft = {
  label: "",
  description: "",
  applies_to: "todos" as RequirementScope,
};

export function AffiliationRequirementsPanel({ csrf }: { csrf: string }) {
  const { requirements, loading, error, reload } =
    useAffiliationRequirements(true);
  const [draft, setDraft] = useState(emptyDraft);
  const [editing, setEditing] = useState<number | null>(null);
  const [busy, setBusy] = useState(false);
  const [notice, setNotice] = useState("");
  const [actionError, setActionError] = useState("");

  const send = async (
    url: string,
    init: RequestInit,
    fallback: string,
  ): Promise<boolean> => {
    setBusy(true);
    setNotice("");
    setActionError("");
    try {
      const response = await apiFetch(url, {
        credentials: "same-origin",
        ...init,
        headers: { "X-CSRF-Token": csrf, ...(init.headers || {}) },
      });
      const data = await readJson(response);
      if (!response.ok) throw new Error(data.error || fallback);
      setNotice(data.message || "Cambios guardados.");
      await reload();
      return true;
    } catch (reason) {
      setActionError(reason instanceof Error ? reason.message : fallback);
      return false;
    } finally {
      setBusy(false);
    }
  };
  const saveJson = (method: "POST" | "PATCH", body: Record<string, unknown>) =>
    send(
      "/api/?action=affiliation-requirements",
      {
        method,
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify(body),
      },
      "No fue posible guardar el requisito.",
    );

  const submit = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    if (busy) return;
    const ok = await saveJson(
      editing ? "PATCH" : "POST",
      editing ? { id: editing, ...draft } : draft,
    );
    if (ok) {
      setDraft(emptyDraft);
      setEditing(null);
    }
  };
  const uploadTemplate = async (id: number, file: File | undefined) => {
    if (!file) return;
    const body = new FormData();
    body.set("id", String(id));
    body.set("file", file);
    await send(
      "/api/?action=affiliation-requirement-template",
      { method: "POST", body },
      "No fue posible cargar el formato.",
    );
  };
  const removeTemplate = async (item: AffiliationRequirement) => {
    if (!window.confirm(`¿Retirar el formato de "${item.label}"?`)) return;
    await send(
      `/api/?action=affiliation-requirement-template&id=${item.id}`,
      { method: "DELETE" },
      "No fue posible retirar el formato.",
    );
  };
  const move = async (index: number, direction: -1 | 1) => {
    const ordered = [...requirements];
    const target = index + direction;
    if (target < 0 || target >= ordered.length) return;
    [ordered[index], ordered[target]] = [ordered[target], ordered[index]];
    for (const [position, item] of ordered.entries())
      if (item.sort !== position + 1)
        if (!(await saveJson("PATCH", { id: item.id, sort: position + 1 })))
          return;
    setNotice("Orden actualizado.");
  };

  return (
    <section className="data-panel mt-6 requirements-panel">
      <div className="table-tools">
        <div>
          <b>Requisitos de afiliación</b>
          <small>
            Documentos que debe entregar cada nuevo asociado. Una afiliación
            solo puede aprobarse cuando los obligatorios están marcados como
            recibidos.
          </small>
        </div>
        <Button
          variant="outline"
          type="button"
          onClick={() => void reload()}
          disabled={loading || busy}
        >
          Actualizar
        </Button>
      </div>
      {(error || actionError) && (
        <div className="px-6 pt-4">
          <div className="auth-error" role="alert">
            {actionError || error}
          </div>
        </div>
      )}
      {notice && (
        <p className="px-6 pt-3" role="status">
          {notice}
        </p>
      )}
      {loading ? (
        <div className="empty-state">Consultando requisitos…</div>
      ) : requirements.length ? (
        <ol className="requirement-list">
          {requirements.map((item, index) => (
            <li
              key={item.id}
              className={Number(item.active) ? "" : "is-inactive"}
            >
              <span className="requirement-mark">
                <FileCheck2 aria-hidden="true" />
              </span>
              <div className="requirement-copy">
                <b>
                  {item.label}
                  {!Number(item.active) && <em> · Inactivo</em>}
                </b>
                <small>{item.description || "Sin descripción"}</small>
                <small className="requirement-scope">
                  Aplica a: {requirementScopeLabels[item.applies_to]}
                </small>
                <div className="requirement-template">
                  {item.template ? (
                    <>
                      <a
                        className="text-button"
                        href={requirementTemplateHref(item.id)}
                      >
                        <Download aria-hidden="true" />
                        {item.template.name}
                      </a>
                      <button
                        type="button"
                        className="text-button"
                        disabled={busy}
                        onClick={() => void removeTemplate(item)}
                      >
                        Retirar formato
                      </button>
                    </>
                  ) : (
                    <small>Sin formato en blanco cargado.</small>
                  )}
                  <label className="text-button requirement-upload">
                    <Upload aria-hidden="true" />
                    {item.template ? "Reemplazar formato" : "Cargar formato"}
                    <input
                      type="file"
                      accept="application/pdf,image/jpeg,image/png"
                      className="sr-only"
                      disabled={busy}
                      onChange={(event) => {
                        void uploadTemplate(item.id, event.target.files?.[0]);
                        event.target.value = "";
                      }}
                    />
                  </label>
                </div>
              </div>
              <div className="requirement-actions">
                <Button
                  variant="outline"
                  type="button"
                  aria-label={`Subir ${item.label}`}
                  disabled={busy || index === 0}
                  onClick={() => void move(index, -1)}
                >
                  ↑
                </Button>
                <Button
                  variant="outline"
                  type="button"
                  aria-label={`Bajar ${item.label}`}
                  disabled={busy || index === requirements.length - 1}
                  onClick={() => void move(index, 1)}
                >
                  ↓
                </Button>
                <Button
                  variant="outline"
                  type="button"
                  disabled={busy}
                  onClick={() => {
                    setEditing(item.id);
                    setDraft({
                      label: item.label,
                      description: item.description,
                      applies_to: item.applies_to,
                    });
                  }}
                >
                  Editar
                </Button>
                <Button
                  variant="outline"
                  type="button"
                  disabled={busy}
                  onClick={() =>
                    void saveJson("PATCH", {
                      id: item.id,
                      active: !Number(item.active),
                    })
                  }
                >
                  {Number(item.active) ? "Desactivar" : "Activar"}
                </Button>
              </div>
            </li>
          ))}
        </ol>
      ) : (
        !error && (
          <div className="empty-state">
            <b>Aún no hay requisitos</b>
            <small>
              Agrega los documentos que debe entregar cada nuevo asociado.
            </small>
          </div>
        )
      )}
      <form className="p-6 grid gap-3 md:grid-cols-2" onSubmit={submit}>
        <b className="md:col-span-2">
          {editing ? "Editar requisito" : "Agregar requisito"}
        </b>
        <label>
          Nombre del documento
          <Input
            value={draft.label}
            maxLength={190}
            required
            onChange={(event) =>
              setDraft({ ...draft, label: event.target.value })
            }
          />
        </label>
        <label>
          ¿A quién aplica?
          <select
            className="w-full rounded-md border p-2"
            value={draft.applies_to}
            onChange={(event) =>
              setDraft({
                ...draft,
                applies_to: event.target.value as RequirementScope,
              })
            }
          >
            <option value="todos">{requirementScopeLabels.todos}</option>
            <option value="libranza">{requirementScopeLabels.libranza}</option>
          </select>
        </label>
        <label className="md:col-span-2">
          Descripción para el equipo
          <Textarea
            value={draft.description}
            maxLength={500}
            rows={2}
            onChange={(event) =>
              setDraft({ ...draft, description: event.target.value })
            }
          />
        </label>
        <div className="md:col-span-2 flex gap-3">
          <Button className="violet-button" type="submit" disabled={busy}>
            {busy
              ? "Guardando…"
              : editing
                ? "Guardar cambios"
                : "Agregar requisito"}
          </Button>
          {editing && (
            <Button
              variant="outline"
              type="button"
              disabled={busy}
              onClick={() => {
                setEditing(null);
                setDraft(emptyDraft);
              }}
            >
              Cancelar edición
            </Button>
          )}
        </div>
      </form>
    </section>
  );
}

type AffiliationFile = {
  id: number;
  requirement_id: number;
  original_name: string;
  byte_size: number;
  status: "pendiente" | "custodiado";
  created_at: string;
};

const fileSize = (bytes: number) =>
  bytes >= 1024 * 1024
    ? `${(bytes / 1024 / 1024).toFixed(1)} MB`
    : `${Math.max(1, Math.round(bytes / 1024))} KB`;

/**
 * Expediente de documentos de una solicitud: lista de chequeo y escaneos
 * firmados custodiados en la carpeta privada (prueba de la autorización).
 */
export function AffiliationDocumentsPanel({
  request,
  title,
  requirements,
  csrf,
  role,
  canManage,
  onClose,
  onChanged,
}: {
  request: Record<string, unknown>;
  title: string;
  requirements: AffiliationRequirement[];
  csrf: string;
  role: string;
  canManage: boolean;
  onClose: () => void;
  onChanged: (message: string, tone: "success" | "info") => void;
}) {
  const requestId = Number(request.id);
  const editable = canManage && request.status === "en_revision";
  const [selection, setSelection] = useState<number[]>(() =>
    receivedDocumentIds(request.documents_received),
  );
  const [files, setFiles] = useState<AffiliationFile[]>([]);
  const [filesLoading, setFilesLoading] = useState(true);
  const [busy, setBusy] = useState(false);
  const [notice, setNotice] = useState("");
  const [error, setError] = useState("");

  const loadFiles = useCallback(async () => {
    setFilesLoading(true);
    try {
      const response = await apiFetch(
        `/api/?action=affiliation-document-files&affiliation_id=${requestId}`,
        { credentials: "same-origin" },
      );
      const data = await readJson(response);
      if (!response.ok)
        throw new Error(data.error || "No fue posible consultar los escaneos.");
      setFiles(data.files || []);
    } catch (reason) {
      setError(
        reason instanceof Error
          ? reason.message
          : "No fue posible consultar los escaneos.",
      );
    } finally {
      setFilesLoading(false);
    }
  }, [requestId]);
  useEffect(() => {
    const timer = window.setTimeout(() => void loadFiles(), 0);
    return () => window.clearTimeout(timer);
  }, [loadFiles]);

  const run = async (
    url: string,
    init: RequestInit,
    fallback: string,
  ): Promise<Record<string, unknown> | null> => {
    setBusy(true);
    setNotice("");
    setError("");
    try {
      const response = await apiFetch(url, {
        credentials: "same-origin",
        ...init,
        headers: { "X-CSRF-Token": csrf, ...(init.headers || {}) },
      });
      const data = await readJson(response);
      if (!response.ok) throw new Error(data.error || fallback);
      return data;
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : fallback);
      return null;
    } finally {
      setBusy(false);
    }
  };

  const upload = async (requirementId: number, file: File | undefined) => {
    if (!file) return;
    const body = new FormData();
    body.set("affiliation_id", String(requestId));
    body.set("requirement_id", String(requirementId));
    body.set("file", file);
    const data = await run(
      "/api/?action=affiliation-document-files",
      { method: "POST", body },
      "No fue posible guardar el escaneo.",
    );
    if (!data) return;
    if (!data.pending_approval)
      setSelection((current) =>
        current.includes(requirementId)
          ? current
          : [...current, requirementId],
      );
    setNotice(String(data.message || "Escaneo guardado."));
    await loadFiles();
    onChanged("", "success");
  };
  const remove = async (file: AffiliationFile) => {
    if (!window.confirm(`¿Retirar el escaneo "${file.original_name}"?`)) return;
    const data = await run(
      `/api/?action=affiliation-document-files&id=${file.id}`,
      { method: "DELETE" },
      "No fue posible retirar el escaneo.",
    );
    if (!data) return;
    setNotice(String(data.message || "Escaneo retirado."));
    await loadFiles();
    onChanged("", "success");
  };
  const save = async () => {
    const data = await run(
      "/api/?action=affiliation-documents",
      {
        method: "PATCH",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({ id: requestId, documents_received: selection }),
      },
      "No fue posible guardar los documentos.",
    );
    if (!data) return;
    onChanged(
      String(data.message || "Documentos actualizados."),
      data.pending_approval ? "info" : "success",
    );
    onClose();
  };

  const known = new Set(requirements.map((item) => Number(item.id)));
  const orphanFiles = files.filter(
    (file) => !known.has(Number(file.requirement_id)),
  );
  const fileList = (list: AffiliationFile[]) =>
    list.length > 0 && (
      <ul className="requirement-files">
        {list.map((file) => (
          <li key={file.id}>
            <a
              className="text-button"
              href={privateDocumentHref(
                "/api/?action=affiliation-document-file&id=" + file.id,
              )}
            >
              <Paperclip aria-hidden="true" />
              {file.original_name}
            </a>
            <small>
              {fileSize(Number(file.byte_size))} ·{" "}
              {file.status === "pendiente"
                ? "Pendiente de revisión"
                : "Custodiado"}
            </small>
            {role === "superadmin" && file.status === "custodiado" && (
              <button
                type="button"
                className="text-button"
                disabled={busy}
                aria-label={`Retirar ${file.original_name}`}
                onClick={() => void remove(file)}
              >
                <X aria-hidden="true" />
              </button>
            )}
          </li>
        ))}
      </ul>
    );

  return (
    <section
      className="data-panel record-form-panel"
      aria-labelledby="affiliation-docs-title"
    >
      <div className="record-form-heading">
        <div>
          <p>DOCUMENTOS DE AFILIACIÓN</p>
          <h2 id="affiliation-docs-title">{title}</h2>
          <small>
            {editable
              ? "Adjunta el escaneo firmado de cada documento o márcalo como recibido en físico."
              : "Consulta los documentos recibidos y los escaneos custodiados."}
          </small>
        </div>
        <Button
          type="button"
          variant="outline"
          disabled={busy}
          onClick={onClose}
        >
          <X aria-hidden="true" />
          {editable ? "Cancelar" : "Cerrar"}
        </Button>
      </div>
      <div className="p-6">
        {error && (
          <div className="auth-error mb-3" role="alert">
            {error}
          </div>
        )}
        {notice && (
          <p className="requirement-notice" role="status">
            {notice}
          </p>
        )}
        <RequirementChecklist
          requirements={requirements}
          company={String(request.company_name || "")}
          selected={selection}
          onChange={setSelection}
          disabled={busy || !editable}
          renderExtra={(item) => (
            <div className="requirement-evidence">
              {fileList(
                files.filter(
                  (file) => Number(file.requirement_id) === Number(item.id),
                ),
              )}
              {editable && (
                <label className="text-button requirement-upload">
                  <Upload aria-hidden="true" />
                  Adjuntar escaneo firmado
                  <input
                    type="file"
                    accept="application/pdf,image/jpeg,image/png"
                    className="sr-only"
                    disabled={busy}
                    onChange={(event) => {
                      void upload(Number(item.id), event.target.files?.[0]);
                      event.target.value = "";
                    }}
                  />
                </label>
              )}
            </div>
          )}
        />
        {filesLoading && <small>Consultando escaneos…</small>}
        {orphanFiles.length > 0 && (
          <div className="requirement-evidence mt-3">
            <b>Otros escaneos (requisitos ya desactivados)</b>
            {fileList(orphanFiles)}
          </div>
        )}
        <div className="affiliation-applicant">
          <p>
            <b>Nacimiento:</b>{" "}
            {request.birth_date
              ? `${formatDate(String(request.birth_date))} (${birthdayLabel(String(request.birth_date))})`
              : "Sin registrar"}
            {" · "}
            <b>Dirección:</b> {String(request.address || "Sin registrar")}
            {request.job_title ? (
              <>
                {" · "}
                <b>Cargo:</b> {String(request.job_title)}
              </>
            ) : null}
          </p>
          <AssociateProfileSummary profile={parseProfile(request.profile)} />
        </div>
        {editable && (
          <Button
            className="violet-button mt-4"
            type="button"
            disabled={busy}
            onClick={() => void save()}
          >
            {busy
              ? "Guardando…"
              : role === "operador"
                ? "Enviar para revisión"
                : "Guardar documentos"}
          </Button>
        )}
      </div>
    </section>
  );
}

