"use client";

import { apiFetch } from "@/lib/fegcon-api";

import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import {
  Table,
  TableBody,
  TableCell,
  TableHead,
  TableHeader,
  TableRow,
} from "@/components/ui/table";
import { Plus, X } from "lucide-react";
import { useCallback, useEffect, useRef, useState, type FormEvent } from "react";

import { Heading } from "@/components/fegcon/associates";
import {
  ApiJson,
  readJson,
  useCapability,
  View,
} from "@/components/fegcon/shared";

export function CompaniesPanel({
  csrf,
  role,
  go,
}: {
  csrf: string;
  role: string;
  go: (view: View) => void;
}) {
  const canManage = useCapability("companies");
  const [showCreateForm, setShowCreateForm] = useState(false);
  const [editing, setEditing] = useState<ApiJson | null>(null);
  const addButtonRef = useRef<HTMLButtonElement>(null);
  const closeCreateForm = () => {
    setShowCreateForm(false);
    setEditing(null);
    addButtonRef.current?.focus();
  };
  const [companies, setCompanies] = useState<ApiJson[]>([]),
    [loading, setLoading] = useState(true),
    [saving, setSaving] = useState(false),
    [error, setError] = useState(""),
    [notice, setNotice] = useState("");
  const load = useCallback(async () => {
    setLoading(true);
    setError("");
    try {
      const response = await apiFetch("/api/?action=companies", {
        credentials: "same-origin",
      });
      const data = await readJson(response);
      if (!response.ok)
        throw new Error(data.error || "No fue posible consultar las empresas.");
      setCompanies(data.companies || []);
    } catch (reason) {
      setError(
        reason instanceof Error
          ? reason.message
          : "No fue posible consultar las empresas.",
      );
    } finally {
      setLoading(false);
    }
  }, []);
  useEffect(() => {
    const timer = window.setTimeout(() => {
      void load();
    }, 0);
    return () => window.clearTimeout(timer);
  }, [load]);
  const submit = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    if (saving) return;
    const form = event.currentTarget;
    const values = new FormData(form);
    setSaving(true);
    setError("");
    setNotice("");
    try {
      const response = await apiFetch("/api/?action=companies", {
        method: editing ? "PATCH" : "POST",
        credentials: "same-origin",
        headers: { "Content-Type": "application/json", "X-CSRF-Token": csrf },
        body: JSON.stringify({
          ...(editing ? { id: Number(editing.id) } : {}),
          ...Object.fromEntries(
            companyFields.map(({ name }) => [name, values.get(name) ?? ""]),
          ),
        }),
      });
      const data = await readJson(response);
      if (!response.ok)
        throw new Error(data.error || "No fue posible guardar la empresa.");
      form.reset();
      closeCreateForm();
      if (data.pending_approval) {
        setNotice(data.message || "La empresa quedó pendiente de aprobación.");
        go("mis_solicitudes");
        return;
      }
      setNotice(
        data.message ||
          (editing
            ? "Datos de la empresa actualizados."
            : "Empresa registrada para los cobros de nómina."),
      );
      await load();
    } catch (reason) {
      setError(
        reason instanceof Error
          ? reason.message
          : "No fue posible guardar la empresa.",
      );
    } finally {
      setSaving(false);
    }
  };
  return (
    <div className="page">
      <Heading
        eyebrow="CONVENIOS DE LIBRANZA"
        title="Empresas con convenio"
        text="Empresas con las que FEGCON tiene convenio de libranza. No son asociadas: los estatutos solo admiten personas naturales como asociados."
      />
      <section className="data-panel">
        <div className="table-tools">
          <div>
            <b>Empresas de libranza</b>
            <small>Contactos y datos que usarás en los cobros de nómina.</small>
          </div>
          <div className="flex flex-wrap items-center gap-2">
            {canManage && (
              <Button
                ref={addButtonRef}
                className="violet-button"
                type="button"
                aria-expanded={showCreateForm}
                aria-controls="create-company-form"
                onClick={() => {
                  setEditing(null);
                  setShowCreateForm(true);
                }}
              >
                <Plus aria-hidden="true" />
                Agregar empresa
              </Button>
            )}
            <Button
              variant="outline"
              onClick={() => void load()}
              disabled={loading}
            >
              Actualizar
            </Button>
          </div>
          <small>{companies.length} activas</small>
        </div>
        {error && (
          <div className="px-6 pt-4">
            <div
              className="auth-error flex items-center justify-between gap-3"
              role="alert"
            >
              <span>{error}</span>
              <Button
                variant="outline"
                onClick={() => void load()}
                disabled={loading}
              >
                Reintentar
              </Button>
            </div>
          </div>
        )}
        {notice && (
          <p className="px-6 pt-3" role="status">
            {notice}
          </p>
        )}
        {canManage && showCreateForm && (
          <form
            id="create-company-form"
            aria-labelledby="create-company-title"
            className="p-6 grid gap-3 border-b md:grid-cols-2"
            onSubmit={submit}
          >
            <div className="flex items-center justify-between gap-3 md:col-span-2">
              <b id="create-company-title">
                {editing ? `Editar ${editing.name}` : "Crear empresa"}
              </b>
              <Button
                type="button"
                variant="ghost"
                size="icon"
                aria-label="Cerrar formulario de crear empresa"
                title="Cerrar"
                onClick={closeCreateForm}
                disabled={saving}
              >
                <X aria-hidden="true" />
              </Button>
            </div>
            {companyFields.map((field) => (
              <label key={`${editing?.id ?? "new"}-${field.name}`}>
                {field.label}
                <Input
                  name={field.name}
                  type={field.type ?? "text"}
                  maxLength={field.max}
                  inputMode={field.numeric ? "numeric" : undefined}
                  autoFocus={field.name === "name"}
                  required={field.name === "name"}
                  defaultValue={editing?.[field.name] ?? ""}
                  disabled={saving}
                />
              </label>
            ))}
            <div className="md:col-span-2">
              <Button className="violet-button" type="submit" disabled={saving}>
                {saving
                  ? "Guardando…"
                  : role === "operador"
                    ? "Enviar para revisión"
                    : editing
                      ? "Guardar cambios"
                      : "Registrar empresa"}
              </Button>
              {role === "operador" && (
                <small className="ml-3">
                  La empresa quedará disponible cuando se complete la revisión.
                </small>
              )}
            </div>
          </form>
        )}
        {!canManage && (
          <div className="empty-state role-read-only-note">
            <b>Modo de consulta</b>
            <small>
              Este perfil puede consultar las empresas, pero no tiene habilitada
              su gestión.
            </small>
          </div>
        )}
        {loading ? (
          <div className="empty-state">Consultando empresas…</div>
        ) : error ? (
          <div className="empty-state">
            <b>No se pudieron consultar las empresas</b>
            <small>{error}</small>
            <Button variant="outline" onClick={() => void load()}>
              Reintentar
            </Button>
          </div>
        ) : companies.length ? (
          <Table>
            <TableHeader>
              <TableRow>
                <TableHead>Empresa</TableHead>
                <TableHead>Representante legal</TableHead>
                <TableHead>Dirección y teléfono</TableHead>
                <TableHead>Contacto</TableHead>
                {canManage && <TableHead>Acciones</TableHead>}
              </TableRow>
            </TableHeader>
            <TableBody>
              {companies.map((company) => (
                <TableRow key={company.id}>
                  <TableCell>
                    <b>{company.name}</b>
                    <small className="block text-slate-500">
                      NIT {company.tax_id || "sin registrar"}
                    </small>
                  </TableCell>
                  <TableCell>
                    {company.legal_rep_name || "—"}
                    {company.legal_rep_document && (
                      <small className="block text-slate-500">
                        C.C. {company.legal_rep_document}
                      </small>
                    )}
                  </TableCell>
                  <TableCell>
                    {[company.address, company.city].filter(Boolean).join(", ") || "—"}
                    {company.phone && (
                      <small className="block text-slate-500">
                        Tel. {company.phone}
                      </small>
                    )}
                  </TableCell>
                  <TableCell>
                    {company.contact_name || "—"}
                    {company.contact_email && (
                      <small className="block text-slate-500">
                        {company.contact_email}
                      </small>
                    )}
                  </TableCell>
                  {canManage && (
                    <TableCell>
                      <Button
                        variant="outline"
                        onClick={() => {
                          setEditing(company);
                          setShowCreateForm(true);
                          setNotice("");
                        }}
                      >
                        {missingCompanyData(company).length
                          ? `Completar (${missingCompanyData(company).length})`
                          : "Editar"}
                      </Button>
                    </TableCell>
                  )}
                </TableRow>
              ))}
            </TableBody>
          </Table>
        ) : (
          <div className="empty-state">
            <b>Aún no hay empresas de libranza</b>
            <small>
              Registra una empresa para tenerla disponible en los cobros de
              nómina.
            </small>
          </div>
        )}
      </section>
    </div>
  );
}

const companyFields: {
  name: string;
  label: string;
  max: number;
  type?: string;
  numeric?: boolean;
}[] = [
  { name: "name", label: "Nombre de la empresa", max: 190 },
  { name: "tax_id", label: "NIT", max: 50, numeric: true },
  { name: "address", label: "Dirección", max: 255 },
  { name: "city", label: "Ciudad / municipio", max: 120 },
  { name: "phone", label: "Teléfono", max: 50, type: "tel" },
  { name: "legal_rep_name", label: "Representante legal", max: 160 },
  { name: "legal_rep_document", label: "Cédula del representante legal", max: 50, numeric: true },
  { name: "contact_name", label: "Contacto de nómina", max: 160 },
  { name: "contact_email", label: "Correo de contacto", max: 190, type: "email" },
];

/** Datos del convenio que la Gerencia pidió tener por empresa. */
export function missingCompanyData(company: ApiJson): string[] {
  return [
    ["tax_id", "NIT"],
    ["address", "dirección"],
    ["phone", "teléfono"],
    ["legal_rep_name", "representante legal"],
    ["legal_rep_document", "cédula del representante"],
  ]
    .filter(([key]) => !String(company?.[key] ?? "").trim())
    .map(([, label]) => label);
}
