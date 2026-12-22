import { test } from "node:test";
import assert from "node:assert/strict";
import {
  missingAffiliationDocuments,
  receivedDocumentIds,
} from "../lib/affiliation-requirements.ts";
import { handleDemoRequest } from "../lib/demo/api.ts";
import { completeAffiliation } from "./fixtures.mjs";

const requirements = [
  { id: 1, label: "Formato de afiliación", description: "", applies_to: "todos", sort: 1, active: 1, template: null },
  { id: 2, label: "Datos personales", description: "", applies_to: "todos", sort: 2, active: 1, template: null },
  { id: 3, label: "Libranza", description: "", applies_to: "libranza", sort: 3, active: 1, template: null },
  { id: 4, label: "Inactivo", description: "", applies_to: "todos", sort: 4, active: 0, template: null },
];

test("libranza is only required when the applicant names an employer", () => {
  assert.deepEqual(missingAffiliationDocuments(requirements, [1, 2], ""), []);
  assert.deepEqual(missingAffiliationDocuments(requirements, [1, 2], "Constructora"), ["Libranza"]);
  assert.deepEqual(missingAffiliationDocuments(requirements, [], "  "), ["Formato de afiliación", "Datos personales"]);
});

test("received ids ignore junk and duplicates", () => {
  assert.deepEqual(receivedDocumentIds(["2", 2, 1, -1, "x", null]), [1, 2]);
  assert.deepEqual(receivedDocumentIds("1,2"), []);
});

const memoryStorage = () => {
  const data = new Map();
  return {
    getItem: (key) => data.get(key) ?? null,
    setItem: (key, value) => data.set(key, String(value)),
    removeItem: (key) => data.delete(key),
  };
};
const call = async (storage, action, method = "GET", body) =>
  (await handleDemoRequest(
    `/api/?action=${action}`,
    { method, ...(body ? { body: JSON.stringify(body) } : {}) },
    storage,
  )).json();

test("demo affiliation cannot be approved until required documents are received", async () => {
  const storage = memoryStorage();
  await call(storage, "login", "POST", { email: "demo", password: "demo" });
  const { requirements: list } = await call(storage, "affiliation-requirements");
  assert.equal(list.length, 3);
  const created = await call(storage, "affiliations", "POST", completeAffiliation({
    document_number: "REQ-1", first_name: "Ana", last_name: "Prueba",
    company: "Empresa Demo", documents_received: [list[0].id],
  }));
  const blocked = await call(storage, "affiliations", "PATCH", { id: created.id, status: "aprobada" });
  assert.match(blocked.error, /faltan documentos obligatorios/);
  const updated = await call(storage, "affiliation-documents", "PATCH", {
    id: created.id, documents_received: list.map((item) => item.id),
  });
  assert.deepEqual(updated.documents_missing, []);
  const approved = await call(storage, "affiliations", "PATCH", { id: created.id, status: "aprobada" });
  assert.equal(approved.ok, true);
});

test("demo signed scan marks the requirement as received and is listed", async () => {
  const storage = memoryStorage();
  await call(storage, "login", "POST", { email: "demo", password: "demo" });
  const { requirements: list } = await call(storage, "affiliation-requirements");
  const created = await call(storage, "affiliations", "POST", completeAffiliation({
    document_number: "REQ-2", first_name: "Luis", last_name: "Escaneo", company: "",
  }));
  const body = new FormData();
  body.set("affiliation_id", String(created.id));
  body.set("requirement_id", String(list[0].id));
  body.set("file", new Blob(["%PDF"], { type: "application/pdf" }), "formato.pdf");
  const uploaded = await (await handleDemoRequest(
    "/api/?action=affiliation-document-files", { method: "POST", body }, storage,
  )).json();
  assert.equal(uploaded.ok, true);
  assert.deepEqual(uploaded.documents_missing, [list[1].label, list[2].label]);
  const { files } = await call(storage, `affiliation-document-files&affiliation_id=${created.id}`);
  assert.equal(files.length, 1);
  assert.equal(files[0].original_name, "formato.pdf");
  const { requests } = await call(storage, "affiliations");
  const row = requests.find((item) => item.id === created.id);
  assert.equal(row.document_files, 1);
  assert.deepEqual(row.documents_received, [list[0].id]);
});
