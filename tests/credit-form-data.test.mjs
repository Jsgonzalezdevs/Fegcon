import { test } from "node:test";
import assert from "node:assert/strict";
import { readFile } from "node:fs/promises";
import {
  cosignerFields,
  creditCosts,
  normalizeCreditFormData,
  parseCosigners,
} from "../lib/credit-form-data.ts";
import {
  isSensitivePromissoryDocument,
  sensitivePromissoryLabels,
} from "../lib/promissory-documents.ts";
import { handleDemoRequest } from "../lib/demo/api.ts";

const person = (extra = {}) => ({
  name: "Codeudor Demo", document: "1.234.567", phone: "3000000000",
  address: "Calle 1", company: "", email: "", ...extra,
});
const save = (values, amount = 1000000, document = "DEMO-1") =>
  normalizeCreditFormData(values, amount, document);

test("costs reduce the deposit without being invented when missing", () => {
  assert.deepEqual(save({}), { payment_frequency: null, guarantee_fee: null, bureau_fee: null, cosigners_json: null });
  assert.equal(save({ guarantee_fee: "0" }).guarantee_fee, 0);
  assert.equal(creditCosts({ requested_amount: "1000000.00", guarantee_fee: "35700.50", bureau_fee: "12000" }).net, 952299.5);
  assert.equal(creditCosts({ requested_amount: 1000000, guarantee_fee: null, bureau_fee: null }).recorded, false);
  assert.throws(() => save({ guarantee_fee: "-1" }), /FRG/);
  assert.throws(() => save({ bureau_fee: "abc" }), /Datacrédito/);
  assert.throws(() => save({ guarantee_fee: "900000", bureau_fee: "100000" }), /costos/);
});

test("cosigners need the data the note asks for and must be different people", () => {
  assert.equal(parseCosigners(save({ cosigners: [person(), {}] }).cosigners_json).length, 1);
  assert.throws(() => save({ cosigners: [person({ phone: " " })] }), /Completa nombre/);
  assert.throws(() => save({ cosigners: [person(), person({ document: "1234567" })] }), /distinta/);
  assert.throws(() => save({ cosigners: [person({ document: "demo 1" })] }), /distinta/);
  assert.throws(() => save({ cosigners: ["1", "2", "3"].map((document) => person({ document })) }), /máximo dos/);
  assert.deepEqual(parseCosigners("no es json"), []);
  assert.throws(() => save({ payment_frequency: "semanal" }), /frecuencia/);
});

test("demo saves the data without touching debt or installments", async () => {
  const data = new Map();
  const storage = {
    getItem: (key) => data.get(key) ?? null,
    setItem: (key, value) => data.set(key, String(value)),
    removeItem: (key) => data.delete(key),
  };
  const call = async (action, method = "GET", body) =>
    (await handleDemoRequest(`/api/?action=${action}`, { method, ...(body ? { body: JSON.stringify(body) } : {}) }, storage)).json();
  await call("login", "POST", { email: "demo", password: "demo" });
  const find = async () => (await call("credit-applications")).applications.find((row) => row.id === 3);
  const before = await find();
  const saved = await call("credit-applications", "PATCH", {
    id: 3, operation: "formats", payment_frequency: "quincenal", guarantee_fee: "20000", bureau_fee: "5000", cosigners: [person()],
  });
  assert.equal(saved.ok, true);
  const after = await find();
  assert.equal(after.payment_frequency, "quincenal");
  assert.equal(creditCosts(after).net, before.requested_amount - 25000);
  for (const key of ["requested_amount", "monthly_installment", "status", "installment_count"])
    assert.equal(after[key], before[key]);
});

test("PHP keeps the same names, limits and sensitive files as the interface", async () => {
  const php = await readFile(new URL("../cpanel/api/bootstrap.php", import.meta.url), "utf8");
  const sensitive = php.match(/function sensitive_promissory_label[\s\S]*?\n}/)[0];
  assert.equal(sensitivePromissoryLabels.length, 2);
  for (const label of sensitivePromissoryLabels) assert.ok(sensitive.includes(`'${label}'`), label);
  assert.equal(isSensitivePromissoryDocument("Pagaré"), false);
  const form = php.match(/function credit_form_data[\s\S]*?\n}/)[0];
  for (const field of cosignerFields) {
    assert.ok(form.includes(`'${field.key}' => ${field.max}`), field.key);
    assert.equal(form.includes(`$person['${field.key}'] === ''`), field.required, field.key);
  }
});
