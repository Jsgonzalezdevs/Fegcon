import { test } from "node:test";
import assert from "node:assert/strict";
import {
  missingRequiredData,
  birthdayMatches,
  daysUntilBirthday,
  normalizeProfile,
  profileProblems,
  readProfileForm,
} from "../lib/associate-profile.ts";
import { handleDemoRequest } from "../lib/demo/api.ts";
import { completeAffiliation, completeAssociate, completeProfile } from "./fixtures.mjs";

test("profile keeps only known fields and valid values", () => {
  const profile = normalizeProfile({
    gender: "X", marital_status: "casado", stratum: "3", children_count: "2",
    mandatory_contribution_pct: "12", instagram: "  @ana  ", hacker: "<script>",
    document_issue_date: "2020-02-30",
    savings_beneficiaries: [{ name: "Hijo", percentage: "60" }, { name: "" }],
  });
  assert.deepEqual(profile, {
    marital_status: "casado", children_count: 2, stratum: "3", instagram: "@ana",
    savings_beneficiaries: [{ name: "Hijo", document: "", relationship: "", percentage: 60 }],
  });
});

test("beneficiary percentages above 100 are reported", () => {
  const profile = normalizeProfile({
    savings_beneficiaries: [{ name: "A", percentage: 70 }, { name: "B", percentage: 40 }],
  });
  assert.equal(profileProblems(profile).length, 1);
});

test("form fields are read into the profile, including beneficiaries", () => {
  const form = new FormData();
  form.set("profile.city", "Cali");
  form.set("profile.savings.1.name", "Mamá");
  form.set("profile.savings.1.percentage", "100");
  form.set("profile.activities.0.name", "Hija");
  form.set("profile.activities.0.birth_date", "2015-06-01");
  form.set("first", "ignored");
  assert.deepEqual(readProfileForm(form), {
    city: "Cali",
    savings_beneficiaries: [{ name: "Mamá", document: "", relationship: "", percentage: 100 }],
    activity_beneficiaries: [{ name: "Hija", document: "", relationship: "", birth_date: "2015-06-01" }],
  });
});

test("birthday filters cross the year boundary", () => {
  const today = new Date(2026, 11, 20); // 20 de diciembre
  assert.equal(daysUntilBirthday("1990-12-20", today), 0);
  assert.equal(daysUntilBirthday("1990-01-05", today), 16);
  assert.ok(birthdayMatches("1990-01-05", "30dias", today));
  assert.ok(!birthdayMatches("1990-01-05", "mes", today));
  assert.ok(birthdayMatches("1990-12-01", "mes", today));
  assert.ok(!birthdayMatches(null, "mes", today));
  assert.equal(daysUntilBirthday("2000-02-29", new Date(2027, 1, 27)), 1);
});

const memoryStorage = () => {
  const data = new Map();
  return { getItem: (k) => data.get(k) ?? null, setItem: (k, v) => data.set(k, String(v)), removeItem: (k) => data.delete(k) };
};
const call = async (storage, action, method = "GET", body) =>
  (await handleDemoRequest(`/api/?action=${action}`, { method, ...(body ? { body: JSON.stringify(body) } : {}) }, storage)).json();

test("demo associates keep the affiliation form data and filter birthdays", async () => {
  const storage = memoryStorage();
  await call(storage, "login", "POST", { email: "demo", password: "demo" });
  const today = new Date();
  const iso = `1991-${String(today.getMonth() + 1).padStart(2, "0")}-${String(today.getDate()).padStart(2, "0")}`.replace("-02-29", "-02-28");
  const created = await call(storage, "associates", "POST", completeAssociate({
    firstName: "Rosa", lastName: "Cumple", documentNumber: "BD-1", birthDate: iso,
  }));
  assert.equal(created.associate.birth_date, iso);
  const { associates } = await call(storage, "associates&birthday=hoy");
  assert.ok(associates.some((row) => row.document_number === "BD-1"));
  const rosa = associates.find((row) => row.document_number === "BD-1");
  assert.equal(rosa.profile.gender, "F");
  const bad = await call(storage, "associates", "POST", completeAssociate({
    firstName: "X", lastName: "Y", documentNumber: "BD-2", birthDate: "2999-01-01",
  }));
  assert.match(bad.error, /futura/);
  const incomplete = await call(storage, "associates", "POST", {
    firstName: "X", lastName: "Y", documentNumber: "BD-3",
  });
  assert.match(incomplete.error, /Faltan datos obligatorios/);
});

test("demo company can be completed with legal representative data", async () => {
  const storage = memoryStorage();
  await call(storage, "login", "POST", { email: "demo", password: "demo" });
  const { companies } = await call(storage, "companies");
  const target = companies[2];
  const updated = await call(storage, "companies", "PATCH", {
    id: target.id, name: target.name, address: "Cra 1", phone: "300", legal_rep_name: "Rep", legal_rep_document: "123",
  });
  assert.equal(updated.ok, true);
  const after = (await call(storage, "companies")).companies.find((c) => c.id === target.id);
  assert.equal(after.legal_rep_name, "Rep");
});

test("approved affiliation copies the form data to the new associate", async () => {
  const storage = memoryStorage();
  await call(storage, "login", "POST", { email: "demo", password: "demo" });
  const { requirements } = await call(storage, "affiliation-requirements");
  const created = await call(storage, "affiliations", "POST", completeAffiliation({
    document_number: "AF-PROFILE", first_name: "Marta", last_name: "Perfil", company: "",
    address: "Calle 9", profile: { ...completeProfile, birth_city: "Pasto" },
    documents_received: requirements.map((item) => item.id),
  }));
  const approved = await call(storage, "affiliations", "PATCH", { id: created.id, status: "aprobada" });
  assert.equal(approved.ok, true);
  const { associates } = await call(storage, "associates&q=AF-PROFILE");
  assert.equal(associates[0].birth_date, "1990-05-04");
  assert.equal(associates[0].profile.birth_city, "Pasto");
});

test("demo credit by transfer requires the destination account", async () => {
  const storage = memoryStorage();
  await call(storage, "login", "POST", { email: "demo", password: "demo" });
  const response = await call(storage, "credit-applications", "POST", {
    associate_id: 1, product_id: 1, amount: 1000, term_months: 6,
    credit_channel: "libranza", payment_method: "transferencia", priority: "normal",
  });
  assert.match(response.error, /cuenta de destino/);
});

test("required data follows the conditional rules of the form", () => {
  const core = { birthDate: "1990-01-01", address: "x", email: "a@b.co", phone: "1", jobTitle: "" };
  const independent = normalizeProfile({ ...completeProfile, is_independent: "si", contract_term: "", employer_tax_id: "", economic_activity: "Comercio" });
  assert.deepEqual(missingRequiredData(core, independent), []);
  const employee = normalizeProfile({ ...completeProfile, education_level: "universitario" });
  assert.deepEqual(missingRequiredData({ ...core, jobTitle: "Aux" }, employee).map(([, label]) => label), ["Título profesional"]);
  const split = normalizeProfile({ ...completeProfile, savings_beneficiaries: [{ name: "A", percentage: 50 }] });
  assert.match(missingRequiredData({ ...core, jobTitle: "Aux" }, split)[0][1], /100%/);
});

test("demo credit can be sent to a third-party account with its holder", async () => {
  const storage = memoryStorage();
  await call(storage, "login", "POST", { email: "demo", password: "demo" });
  const base = {
    associate_id: 1, product_id: 1, amount: 1000, term_months: 6, credit_channel: "libranza",
    payment_method: "transferencia", priority: "normal", disbursement_bank: "Banco", disbursement_account_type: "ahorros",
    disbursement_account_number: "123", disbursement_owner: "tercero",
  };
  assert.match((await call(storage, "credit-applications", "POST", base)).error, /titular/);
  const ok = await call(storage, "credit-applications", "POST", { ...base, disbursement_holder_name: "Hermana", disbursement_holder_document: "55" });
  assert.ok(ok.id, JSON.stringify(ok));
});
