import { test } from "node:test";
import assert from "node:assert/strict";
import {
  completePromissoryFile,
  promissoryChecklist,
  promissoryDocumentTypes,
} from "../lib/promissory-documents.ts";

const states = (documents) => promissoryChecklist(documents).map((item) => item.state);

test("a promissory note without files is missing every required document", () => {
  assert.equal(promissoryDocumentTypes.length, 10);
  assert.ok(states([]).every((state) => state === "falta"));
});

test("only documents under custody count as received", () => {
  const byLabel = Object.fromEntries(
    promissoryChecklist([
      { label: "PAGARE ", status: "custodiado" },
      { label: "Solicitud de crédito", status: "pendiente" },
      { label: "Autorización de retención al pagador", status: "rechazado" },
      { label: "Autorización para tratamiento de datos personales", status: "retirado" },
      { label: "Cédula", status: "custodiado" },
    ]).map((item) => [item.label, item.state]),
  );
  assert.equal(byLabel["Pagaré"], "recibido");
  assert.equal(byLabel["Solicitud de crédito"], "en_revision");
  assert.equal(byLabel["Autorización de retención al pagador"], "falta");
  assert.equal(byLabel["Autorización para tratamiento de datos personales"], "falta");
  assert.equal(Object.values(byLabel).filter((state) => state === "recibido").length, 1);
});

test("a single complete scan covers the whole list", () => {
  assert.ok(states([{ label: completePromissoryFile, status: "custodiado" }]).every((state) => state === "recibido"));
  assert.ok(states([{ label: completePromissoryFile, status: "pendiente" }]).every((state) => state === "en_revision"));
});

test("labels fit the 120-byte limit the server applies", () => {
  for (const label of [completePromissoryFile, ...promissoryDocumentTypes.map((type) => type.label)])
    assert.ok(Buffer.byteLength(label) <= 120, label);
});
