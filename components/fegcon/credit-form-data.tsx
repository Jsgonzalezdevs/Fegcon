"use client";

import { useState, type FormEvent } from "react";

import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import {
  ApiJson,
  money,
  readJson,
  useCapability,
} from "@/components/fegcon/shared";
import {
  cosignerFields,
  cosignerText,
  creditCosts,
  maxCosigners,
  parseCosigners,
  paymentFrequencies,
} from "@/lib/credit-form-data";
import { apiFetch } from "@/lib/fegcon-api";

/** Frecuencia de descuento, costos y codeudores que piden los formatos. */
export function CreditFormData({
  application,
  csrf,
  onChange,
}: {
  application: ApiJson;
  csrf: string;
  onChange: () => Promise<void>;
}) {
  const manage = useCapability("credits");
  const cosigners = parseCosigners(application.cosigners_json);
  const required = Number(application.required_cosigners) || 0;
  const costs = creditCosts(application);
  const installment = Number(application.monthly_installment) || 0;
  const [editing, setEditing] = useState(false);
  const [blocks, setBlocks] = useState(0);
  const [busy, setBusy] = useState(false);
  const [message, setMessage] = useState("");

  const submit = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    if (busy) return;
    const form = new FormData(event.currentTarget);
    setBusy(true);
    setMessage("");
    try {
      const response = await apiFetch("/api/?action=credit-applications", {
        method: "PATCH",
        credentials: "same-origin",
        headers: { "Content-Type": "application/json", "X-CSRF-Token": csrf },
        body: JSON.stringify({
          id: Number(application.id),
          operation: "formats",
          payment_frequency: form.get("payment_frequency"),
          guarantee_fee: form.get("guarantee_fee"),
          bureau_fee: form.get("bureau_fee"),
          cosigners: Array.from({ length: blocks }, (_, index) =>
            Object.fromEntries(
              cosignerFields.map((field) => [
                field.key,
                String(form.get(`cosigner_${index}_${field.key}`) ?? ""),
              ]),
            ),
          ),
        }),
      });
      const data = await readJson(response);
      if (!response.ok) throw new Error(data.error || "No fue posible guardar.");
      setMessage(
        data.pending_approval ? "Cambio enviado a revisión." : "Datos actualizados.",
      );
      setEditing(false);
      await onChange();
    } catch (reason) {
      setMessage(reason instanceof Error ? reason.message : "No fue posible guardar.");
    } finally {
      setBusy(false);
    }
  };

  return (
    <div className="credit-form-data space-y-2">
      <small className="block">
        Descuento:{" "}
        {paymentFrequencies[String(application.payment_frequency)] || "Sin registrar"}
        {application.payment_frequency === "quincenal" &&
          installment > 0 &&
          ` · ${money(installment / 2)} por quincena`}
      </small>
      <small className="block">
        {costs.recorded
          ? `Costos: FRG ${money(costs.guarantee)} · Datacrédito ${money(costs.bureau)}`
          : "Costos FRG y Datacrédito: sin registrar"}
      </small>
      {costs.recorded && (
        <small className="block">
          Valor a consignar: <b>{money(costs.net)}</b>
        </small>
      )}
      {cosigners.map((cosigner, index) => (
        <small className="block" key={cosigner.document}>
          Codeudor {index + 1}: {cosignerText(cosigner)}
        </small>
      ))}
      {cosigners.length < required && (
        <small className="block credit-form-warning">
          Falta registrar {required - cosigners.length} de {required} codeudor(es).
        </small>
      )}
      {manage && (
        <Button
          variant="outline"
          disabled={busy}
          onClick={() => {
            setBlocks(Math.min(maxCosigners, Math.max(cosigners.length, required)));
            setMessage("");
            setEditing(!editing);
          }}
        >
          {editing ? "Cancelar" : "Editar costos y codeudores"}
        </Button>
      )}
      {editing && (
        <form onSubmit={submit} className="space-y-2">
          <label>
            Frecuencia del descuento
            <select
              name="payment_frequency"
              defaultValue={application.payment_frequency || ""}
              className="w-full rounded-md border p-2"
            >
              <option value="">Sin registrar</option>
              {Object.entries(paymentFrequencies).map(([value, label]) => (
                <option key={value} value={value}>
                  {label}
                </option>
              ))}
            </select>
          </label>
          <small className="block">
            El plan sigue siendo mensual, como lo dice el pagaré. En quincenal la
            cuota se reparte en dos descuentos iguales.
          </small>
          <label>
            Garantía FRG (con IVA)
            <Input
              name="guarantee_fee"
              type="number"
              min="0"
              step="0.01"
              defaultValue={application.guarantee_fee ?? ""}
            />
          </label>
          <label>
            Datacrédito
            <Input
              name="bureau_fee"
              type="number"
              min="0"
              step="0.01"
              defaultValue={application.bureau_fee ?? ""}
            />
          </label>
          <small className="block">
            Se restan del desembolso. No cambian la deuda ni las cuotas.
          </small>
          {Array.from({ length: blocks }, (_, index) => (
            <fieldset key={index} className="disbursement-account space-y-2">
              <legend>Codeudor {index + 1}</legend>
              {cosignerFields.map((field) => (
                <label key={field.key}>
                  {field.label}
                  {field.required ? " *" : " (opcional)"}
                  <Input
                    name={`cosigner_${index}_${field.key}`}
                    maxLength={field.max}
                    type={field.key === "email" ? "email" : "text"}
                    defaultValue={cosigners[index]?.[field.key] || ""}
                  />
                </label>
              ))}
            </fieldset>
          ))}
          {blocks < maxCosigners && (
            <Button type="button" variant="outline" onClick={() => setBlocks(blocks + 1)}>
              Agregar codeudor
            </Button>
          )}
          {blocks > 0 && (
            <small className="block">
              Para quitar un codeudor, deja todos sus campos vacíos.
            </small>
          )}
          <Button type="submit" disabled={busy}>
            {busy ? "Guardando…" : "Guardar"}
          </Button>
        </form>
      )}
      {message && <small role="status">{message}</small>}
    </div>
  );
}
