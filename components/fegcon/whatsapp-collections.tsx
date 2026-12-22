"use client";

import { useCallback, useEffect, useMemo, useState, type FormEvent } from "react";
import { apiFetch } from "@/lib/fegcon-api";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Heading } from "@/components/fegcon/associates";
import { ApiJson, money, readJson, useCapability } from "@/components/fegcon/shared";
import { AlertTriangle, CalendarClock, CheckCircle2, Clock3, MessageCircle, Save, Settings2 } from "lucide-react";

type ReminderSettings = { days_before: number; days_overdue: number; send_time: string; max_per_day: number; template: string };
type Props = { csrf: string; demo?: boolean };
const defaults: ReminderSettings = { days_before: 3, days_overdue: 1, send_time: "09:00", max_per_day: 50, template: "Hola {nombre}. Te recordamos el pago de {valor} por {obligacion}, con vencimiento el {vencimiento} ({plazo}). Mora estimada: {mora_estim}. Si ya pagaste, ignora este mensaje o envíanos el comprobante. FEGCON." };
const dateLabel = (value: string) => value ? new Intl.DateTimeFormat("es-CO", { dateStyle: "medium", timeZone: "America/Bogota" }).format(new Date(`${value}T12:00:00-05:00`)) : "Sin fecha";
const dayDistance = (value: string) => { const today = new Intl.DateTimeFormat("en-CA", { timeZone: "America/Bogota" }).format(new Date()); return Math.round((new Date(`${value}T12:00:00-05:00`).getTime() - new Date(`${today}T12:00:00-05:00`).getTime()) / 86400000); };
const phoneDigits = (value: string) => { const digits = value.replace(/\D/g, ""); if (/^3\d{9}$/.test(digits)) return `57${digits}`; if (/^573\d{9}$/.test(digits)) return digits; return ""; };

export function WhatsAppCollectionsScreen({ csrf, demo = false }: Props) {
  const canManage = useCapability("whatsapp");
  const [settings, setSettings] = useState<ReminderSettings>(defaults);
  const [receivables, setReceivables] = useState<ApiJson[]>([]);
  const [associates, setAssociates] = useState<ApiJson[]>([]);
  const [consents, setConsents] = useState<Record<string, string>>({});
  const [logs, setLogs] = useState<ApiJson[]>([]);
  const [filter, setFilter] = useState("todas");
  const [search, setSearch] = useState("");
  const [loading, setLoading] = useState(true);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");
  const [settingsOpen, setSettingsOpen] = useState(false);
  const [preview, setPreview] = useState("");

  const load = useCallback(async () => {
    setLoading(true); setError("");
    try {
      const [receivableResponse, reminderResponse] = await Promise.all([
        apiFetch("/api/?action=receivables", { credentials: "same-origin" }),
        apiFetch("/api/?action=whatsapp-collections", { credentials: "same-origin" }),
      ]);
      const [r, w] = await Promise.all([readJson(receivableResponse), readJson(reminderResponse)]);
      if (!receivableResponse.ok || !reminderResponse.ok) throw new Error(r.error || w.error || "No fue posible cargar la cartera.");
      setReceivables(r.receivables || []); setAssociates(w.associates || []); setSettings({ ...defaults, ...(w.settings || {}) });
      setConsents(Object.fromEntries((w.consents || []).map((item: ApiJson) => [String(item.associate_id), String(item.status)])));
      setLogs(w.logs || []);
    } catch (reason) { setError(reason instanceof Error ? reason.message : "No fue posible cargar los recordatorios."); }
    finally { setLoading(false); }
  }, []);
  useEffect(() => { void load(); }, [load]);

  const associateMap = useMemo(() => new Map(associates.map((a) => [String(a.id), a])), [associates]);
  const eligible = useMemo(() => receivables.filter((row) => !["pagada", "anulada"].includes(String(row.status))), [receivables]);
  const filtered = useMemo(() => eligible.filter((row) => {
    const person = associateMap.get(String(row.associate_id));
    const days = dayDistance(String(row.due_date));
    const name = `${person?.first_name || row.first_name || ""} ${person?.last_name || row.last_name || ""} ${row.reference || ""}`.toLocaleLowerCase("es-CO");
    const dueMatch = filter === "vencidas" ? days < 0 : filter === "por_vencer" ? days >= 0 : filter === "seguimiento" ? (days >= 0 && days <= settings.days_before) || (days < 0 && -days >= settings.days_overdue) : true;
    return dueMatch && name.includes(search.toLocaleLowerCase("es-CO"));
  }), [eligible, associateMap, filter, search, settings.days_before, settings.days_overdue]);
  const dailyQueue = useMemo(() => [...filtered].sort((a, b) => String(a.due_date).localeCompare(String(b.due_date))).slice(0, settings.max_per_day), [filtered, settings.max_per_day]);
  const outstanding = eligible.reduce((sum, row) => sum + Number(row.amount || 0), 0);
  const overdueCount = eligible.filter((row) => dayDistance(String(row.due_date)) < 0).length;

  const saveSettings = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault(); setBusy(true); setError(""); setNotice("");
    try {
      const response = await apiFetch("/api/?action=whatsapp-collections", { method: "POST", credentials: "same-origin", headers: { "Content-Type": "application/json", "X-CSRF-Token": csrf }, body: JSON.stringify({ kind: "settings", ...settings }) });
      const data = await readJson(response); if (!response.ok) throw new Error(data.error || "No fue posible guardar la configuración.");
      setSettings({ ...defaults, ...data.settings }); setNotice(data.message || "Preferencias guardadas.");
    } catch (reason) { setError(reason instanceof Error ? reason.message : "No fue posible guardar la configuración."); }
    finally { setBusy(false); }
  };

  const setConsent = async (associateId: number, status: "autorizado" | "revocado") => {
    if (status === "autorizado" && !window.confirm("Confirma que el asociado autorizó recibir recordatorios de cobro por WhatsApp y que esa autorización quedó registrada.")) return;
    setBusy(true); setError(""); setNotice("");
    try {
      const response = await apiFetch("/api/?action=whatsapp-collections", { method: "PATCH", credentials: "same-origin", headers: { "Content-Type": "application/json", "X-CSRF-Token": csrf }, body: JSON.stringify({ associate_id: associateId, status }) });
      const data = await readJson(response); if (!response.ok) throw new Error(data.error || "No fue posible actualizar la autorización.");
      setConsents((current) => ({ ...current, [String(associateId)]: status })); setNotice(data.message || "Autorización actualizada.");
    } catch (reason) { setError(reason instanceof Error ? reason.message : "No fue posible actualizar la autorización."); }
    finally { setBusy(false); }
  };

  const openWhatsApp = async (row: ApiJson) => {
    const person = associateMap.get(String(row.associate_id));
    const phone = phoneDigits(String(person?.phone || "")) || (demo ? phoneDigits("3005550101") : "");
    if (!person || !phone || consents[String(row.associate_id)] !== "autorizado") { setError("Verifica el celular colombiano y la autorización vigente antes de abrir WhatsApp."); return; }
    const distance = dayDistance(String(row.due_date));
    const lateInterest = Number(row.late_interest || 0);
    const message = settings.template.replaceAll("{nombre}", `${person.first_name || ""} ${person.last_name || ""}`.trim()).replaceAll("{valor}", money(Number(row.amount || 0))).replaceAll("{obligacion}", String(row.reference || "obligación pendiente")).replaceAll("{vencimiento}", dateLabel(String(row.due_date))).replaceAll("{dias_mora}", String(Math.max(0, -distance))).replaceAll("{plazo}", distance < 0 ? `${-distance} días de mora` : distance === 0 ? "vence hoy" : `vence en ${distance} días`).replaceAll("{mora_estim}", row.late_interest == null ? "no calculada" : `${money(lateInterest)} (estimada)` ).replaceAll("{total_estimado}", row.late_interest == null ? "no calculado" : money(Number(row.amount || 0) + lateInterest));
    if (demo) { setPreview(message); setNotice("Vista previa demo: no se abrió WhatsApp y no se envió el mensaje."); return; }
    const chat = window.open(`https://wa.me/${phone}?text=${encodeURIComponent(message)}`, "_blank");
    if (!chat) { setError("El navegador bloqueó la ventana. Permite las ventanas emergentes y vuelve a intentarlo."); return; }
    chat.opener = null;
    setBusy(true); setError(""); setNotice("");
    try {
      const response = await apiFetch("/api/?action=whatsapp-collections", { method: "POST", credentials: "same-origin", headers: { "Content-Type": "application/json", "X-CSRF-Token": csrf }, body: JSON.stringify({ kind: "log", associate_id: Number(row.associate_id), obligation_id: Number(row.id), obligation_type: row.credit_application_id ? "installment" : "receivable", phone }) });
      const data = await readJson(response); if (!response.ok) throw new Error(data.error || "Se abrió el enlace, pero no se pudo registrar la actividad.");
      setNotice(data.message); await load();
    } catch (reason) { setError(reason instanceof Error ? reason.message : "No fue posible registrar la apertura del enlace."); }
    finally { setBusy(false); }
  };

  return <section className="records-screen whatsapp-screen">
    <Heading eyebrow="GESTIÓN DE CARTERA" title="WhatsApp de cobros" text="Organiza recordatorios de obligaciones, con monto, fecha límite y seguimiento por asociado." />
    {(error || notice) && <div className={`flash-message ${error ? "error" : "success"}`} role="status">{error || notice}</div>}
    <div className="whatsapp-automation-note"><CalendarClock size={20}/><div><b>Recordatorios listos para revisión</b><span>Enlace wa.me con texto personalizado. La persona encargada revisa el mensaje y pulsa Enviar en WhatsApp.</span></div><strong>Sin envío automático</strong></div>
    <div className="whatsapp-metrics"><article><small>Obligaciones abiertas</small><b>{loading ? "—" : eligible.length}</b></article><article><small>Saldo abierto</small><b>{loading ? "—" : money(outstanding)}</b></article><article><small>Vencidas</small><b>{loading ? "—" : overdueCount}</b></article><article><small>Enlaces abiertos</small><b>{logs.length}</b></article></div>
    <article className="whatsapp-preview"><b>Importante</b><p>wa.me solo abre el chat con el texto precargado. No envía el mensaje ni confirma su entrega. Verifica saldo, vencimiento, destinatario y autorización. El enlace no cambia las políticas de WhatsApp Business para este tipo de comunicación.</p></article>
    <div className="whatsapp-toolbar"><label>Buscar asociado u obligación<Input value={search} onChange={(event) => setSearch(event.target.value)} placeholder="Nombre o referencia" /></label><label>Estado<select value={filter} onChange={(event) => setFilter(event.target.value)}><option value="todas">Todas las abiertas</option><option value="seguimiento">Ventana de seguimiento</option><option value="vencidas">Vencidas</option><option value="por_vencer">Por vencer</option></select></label><Button variant="outline" onClick={() => setSettingsOpen((value) => !value)}><Settings2 size={16}/> Configurar mensajes</Button></div>
    {preview && <article className="whatsapp-preview"><b>Vista previa de demostración</b><p>{preview}</p><Button variant="outline" size="sm" onClick={() => setPreview("")}>Cerrar</Button></article>}
    {settingsOpen && <form className="whatsapp-settings" onSubmit={saveSettings}><div className="whatsapp-settings-head"><div><b>Criterios de priorización</b><span>Define días y hora para organizar la cola de revisión.</span></div><span className="whatsapp-channel-locked">El envío se confirma manualmente</span></div><div className="whatsapp-settings-grid"><label>Días antes del vencimiento<Input type="number" min="0" max="30" value={settings.days_before} onChange={(event) => setSettings({ ...settings, days_before: Number(event.target.value) })}/></label><label>Días después del vencimiento<Input type="number" min="0" max="90" value={settings.days_overdue} onChange={(event) => setSettings({ ...settings, days_overdue: Number(event.target.value) })}/></label><label>Hora de revisión<Input type="time" value={settings.send_time} onChange={(event) => setSettings({ ...settings, send_time: event.target.value })}/></label><label>Casos a priorizar por día<Input type="number" min="1" max="500" value={settings.max_per_day} onChange={(event) => setSettings({ ...settings, max_per_day: Number(event.target.value) })}/></label></div><label>Mensaje · variables: {"{nombre}, {valor}, {obligacion}, {vencimiento}, {dias_mora}, {plazo}, {mora_estim}, {total_estimado}"}<textarea rows={4} maxLength={1500} value={settings.template} onChange={(event) => setSettings({ ...settings, template: event.target.value })}/></label><div className="whatsapp-settings-foot"><span>La programación organiza la revisión. Cada mensaje se envía manualmente desde WhatsApp.</span><Button type="submit" disabled={busy || !canManage}><Save size={16}/> Guardar configuración</Button></div></form>}
    {!loading && filtered.length > 0 && <small className="whatsapp-queue-count">Mostrando {dailyQueue.length} casos prioritarios de {filtered.length} para la revisión de hoy.</small>}
    {loading ? <div className="empty-state"><b>Cargando obligaciones…</b></div> : dailyQueue.length === 0 ? <div className="empty-state"><b>No hay obligaciones para este filtro</b><small>Cuando exista cartera abierta, aparecerá aquí con su fecha límite.</small></div> : <div className="whatsapp-obligations">{dailyQueue.map((row) => { const person = associateMap.get(String(row.associate_id)); const distance = dayDistance(String(row.due_date)); const authorized = consents[String(row.associate_id)] === "autorizado"; const phone = phoneDigits(String(person?.phone || "")); const hasPhone = Boolean(phone || demo); return <article className="whatsapp-obligation" key={`${row.id}-${row.associate_id}`}><div className="whatsapp-obligation-main"><div><small>{row.reference || "Obligación"} · #{row.id}</small><h3>{person ? `${person.first_name} ${person.last_name}` : `${row.first_name || "Asociado"} ${row.last_name || ""}`}</h3><span>{demo ? "Contacto de demostración" : person?.phone || "Sin celular válido"}</span></div><div className="whatsapp-amount"><b>{money(Number(row.amount || 0))}</b><span>{distance < 0 ? <><AlertTriangle size={14}/> Vencida hace {-distance} días</> : distance === 0 ? <><Clock3 size={14}/> Vence hoy</> : <>Vence en {distance} días</>}</span></div></div><div className="whatsapp-obligation-foot"><span>Fecha límite: <b>{dateLabel(String(row.due_date))}</b> · permiso <strong className={authorized ? "consent-yes" : "consent-no"}>{authorized ? "vigente" : consents[String(row.associate_id)] === "revocado" ? "revocado" : "pendiente"}</strong></span><div>{canManage && <Button variant="outline" size="sm" disabled={busy || !hasPhone} onClick={() => void setConsent(Number(row.associate_id), authorized ? "revocado" : "autorizado")}>{authorized ? "Revocar autorización" : "Confirmar autorización"}</Button>}<Button size="sm" disabled={busy || !authorized || !hasPhone || !canManage} onClick={() => void openWhatsApp(row)}><MessageCircle size={15}/> {demo ? "Ver mensaje" : "Abrir wa.me"}</Button></div></div></article>; })}</div>}
    <section className="whatsapp-history"><div><Heading eyebrow="TRAZABILIDAD" title="Enlaces abiertos" text="Este registro confirma solo la apertura de wa.me; el envío debe confirmarlo la persona operadora." /></div>{logs.length ? <div className="whatsapp-log-list">{logs.slice(0, 8).map((item) => <article key={item.id}><CheckCircle2 size={16}/><span><b>{item.first_name} {item.last_name}</b> · wa.me abierto; envío no confirmado<small>{dateLabel(String(item.created_at || "").slice(0, 10))} · {item.phone} · {item.opened_by}</small></span></article>)}</div> : <p className="whatsapp-log-empty">Aún no hay enlaces abiertos.</p>}</section>
  </section>;
}
