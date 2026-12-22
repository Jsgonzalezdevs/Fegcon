/**
 * Prueba el backend PHP con una base MariaDB temporal y datos ficticios.
 * Instala la versión publicada, registra operación y luego actualiza al paquete
 * release/, igual que en el hosting. No toca ninguna base real.
 *
 * Requiere: brew install php mariadb.  Uso: npm run test:php
 * Con --abrir deja el sitio local encendido para revisar las pantallas; la
 * contraseña de las cuentas ficticias se toma de FEGCON_TEST_PASSWORD.
 */
import assert from "node:assert/strict";
import { execFileSync, spawn } from "node:child_process";
import { randomBytes } from "node:crypto";
import { cpSync, mkdirSync, mkdtempSync, rmSync } from "node:fs";
import { createServer } from "node:net";
import { tmpdir } from "node:os";
import { join } from "node:path";
import { completeAffiliation, completeAssociate } from "../tests/fixtures.mjs";
import {
  completePromissoryFile,
  promissoryDocumentTypes,
  sensitivePromissoryLabels,
} from "../lib/promissory-documents.ts";

/** Commit cuyo release/ está hoy en el hosting. Actualízalo al publicar. */
const publishedRef = "1d20f9c";
const keepOpen = process.argv.includes("--abrir");
const root = join(import.meta.dirname, "..");
const base = mkdtempSync(join(tmpdir(), "fegcon-php-"));
const site = join(base, "home/public_html/admin");
const data = join(base, "db");
const socket = join(base, "db.sock");
const secret = () => randomBytes(18).toString("base64url");
const children = [];
let phpLog = "";
let passed = 0;
const failures = [];

const freePort = () =>
  new Promise((resolve) => {
    const server = createServer().listen(0, "127.0.0.1", () => {
      const { port } = server.address();
      server.close(() => resolve(port));
    });
  });
const until = async (check, label) => {
  for (let i = 0; i < 100; i++) {
    try {
      if (await check()) return;
    } catch {}
    await new Promise((resolve) => setTimeout(resolve, 150));
  }
  throw new Error(`No arrancó: ${label}`);
};
const sql = (query, database = "fegcon") =>
  execFileSync("mariadb", ["--no-defaults", "-uroot", `-S${socket}`, "-N", "-B", database, "-e", query], { encoding: "utf8", stdio: ["ignore", "pipe", "pipe"] }).trim();
async function check(name, run) {
  try {
    await run();
    passed++;
    console.log(`  ok  ${name}`);
  } catch (error) {
    failures.push(name);
    console.log(`  MAL ${name}\n      ${String(error.message).split("\n").slice(0, 6).join("\n      ")}`);
  }
}

const install = (from) => {
  rmSync(join(site, "api"), { recursive: true, force: true });
  cpSync(from, site, { recursive: true });
};

let origin;
function client() {
  let cookie = "";
  let csrf = "";
  const call = async (action, { method = "GET", body, form, query = "", token = csrf } = {}) => {
    const response = await fetch(`${origin}/api/index.php?action=${action}${query}`, {
      method,
      headers: {
        ...(cookie && { Cookie: cookie }),
        ...(method !== "GET" && { "X-CSRF-Token": token }),
        ...(body && { "Content-Type": "application/json" }),
      },
      body: form ?? (body && JSON.stringify(body)),
    });
    for (const value of response.headers.getSetCookie()) cookie = value.split(";")[0];
    const bytes = Buffer.from(await response.arrayBuffer());
    let json = null;
    try {
      json = JSON.parse(bytes.toString("utf8"));
    } catch {}
    return { status: response.status, json, bytes };
  };
  const ok = async (...args) => {
    const result = await call(...args);
    assert.ok(result.status < 300, `${args[0]} respondió ${result.status}: ${result.bytes.toString("utf8").slice(0, 300)}`);
    return result.json;
  };
  const login = async (email, password) => {
    cookie = "";
    csrf = (await ok("login", { method: "POST", body: { email, password } })).csrf;
  };
  return { call, ok, login };
}
const pdf = (text) => Buffer.from(`%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\n% ${text}\ntrailer<</Root 1 0 R>>\n%%EOF\n`);
const upload = (fields, name = "documento ficticio.pdf") => {
  const form = new FormData();
  for (const [key, value] of Object.entries(fields)) form.set(key, String(value));
  form.set("file", new Blob([pdf(fields.label)], { type: "application/pdf" }), name);
  return { method: "POST", form };
};

const cleanUp = () => {
  for (const child of children.splice(0).reverse()) child.kill("SIGKILL");
  rmSync(base, { recursive: true, force: true, maxRetries: 5, retryDelay: 200 });
};
for (const signal of ["SIGINT", "SIGTERM", "SIGHUP", "SIGALRM"])
  process.on(signal, () => {
    cleanUp();
    process.exit(1);
  });

try {
  mkdirSync(site, { recursive: true });
  execFileSync("mariadb-install-db", ["--no-defaults", `--datadir=${data}`, "--auth-root-authentication-method=normal", "--skip-test-db"], { stdio: "ignore" });
  const dbPort = await freePort();
  children.push(spawn("mariadbd", ["--no-defaults", `--datadir=${data}`, `--socket=${socket}`, `--port=${dbPort}`, "--bind-address=127.0.0.1", "--innodb-flush-log-at-trx-commit=0", "--innodb-flush-method=nosync", "--innodb-doublewrite=0", `--pid-file=${join(base, "db.pid")}`], { stdio: "ignore" }));
  await until(() => sql("SELECT 1", "mysql") === "1", "MariaDB");
  const dbPassword = secret();
  sql(`CREATE DATABASE fegcon CHARACTER SET utf8mb4; CREATE USER 'fegcon'@'127.0.0.1' IDENTIFIED BY '${dbPassword}'; GRANT ALL ON fegcon.* TO 'fegcon'@'127.0.0.1'`, "mysql");

  const published = join(base, "publicada");
  mkdirSync(published);
  execFileSync("tar", ["-x", "-C", published], {
    input: execFileSync("git", ["archive", publishedRef, "release/public"], { cwd: root, maxBuffer: 256 * 1024 * 1024 }),
  });
  install(join(published, "release/public"));
  const webPort = await freePort();
  origin = `http://127.0.0.1:${webPort}`;
  const php = spawn("php", ["-d", "display_errors=0", "-d", "log_errors=1", "-d", "error_reporting=E_ALL", "-d", `opcache.revalidate_freq=${process.env.OPCACHE_FREQ ?? 0}`, "-d", `session.save_path=${base}`, "-d", "upload_max_filesize=20M", "-d", "post_max_size=25M", "-S", `127.0.0.1:${webPort}`, "-t", site], { stdio: ["ignore", "ignore", "pipe"] });
  php.stderr.on("data", (chunk) => (phpLog += chunk));
  children.push(php);
  await until(async () => (await fetch(`${origin}/setup.php`)).ok, "PHP");

  const admin = client();
  const operator = client();
  const password = process.env.FEGCON_TEST_PASSWORD || secret();
  const adminLogin = ["superadmin@example.com", password];
  const operatorLogin = ["supervisor@example.com", password];
  let associate, product, credit;

  console.log("Versión publicada");
  await check("instala y crea la Superadmin", async () => {
    const response = await fetch(`${origin}/setup.php`, {
      method: "POST",
      body: new URLSearchParams({ db_host: `127.0.0.1;port=${dbPort}`, db_name: "fegcon", db_user: "fegcon", db_password: dbPassword, full_name: "Superadmin Ficticia", email: adminLogin[0], admin_password: adminLogin[1] }),
    });
    assert.match(await response.text(), /Configuración terminada/);
    await admin.login(...adminLogin);
    await admin.ok("users", { method: "POST", body: { full_name: "Supervisor Ficticio", email: operatorLogin[0], role: "operador", password: operatorLogin[1] } });
  });
  await check("registra asociado, ahorro y crédito", async () => {
    associate = (await admin.ok("associates", { method: "POST", body: completeAssociate({ firstName: "Ana", lastName: "Ficticia", documentNumber: "1.000.001" }) })).associate.id;
    const products = (await admin.ok("products")).products;
    product = products.find((row) => row.code === "LIBRE-INVERSION").id;
    await admin.ok("savings-transactions", { method: "POST", body: { associate_id: associate, product_id: products.find((row) => row.code === "APORTES-FEGCON").id, movement_type: "aporte", amount: 1000000 } });
    credit = (await admin.ok("credit-applications", { method: "POST", body: { associate_id: associate, product_id: product, amount: 1000000, term_months: 12, credit_channel: "libranza", payment_method: "transferencia", priority: "normal", disbursement_bank: "Banco Ficticio", disbursement_account_type: "ahorros", disbursement_account_number: "000111" } })).id;
  });

  console.log("Actualización a la versión nueva");
  install(join(root, "release/public"));
  const find = async (id = credit) => (await admin.ok("credit-applications")).applications.find((row) => Number(row.id) === Number(id));
  const person = (extra = {}) => ({ name: "Íñigo Ñáñez", document: "2.000.002", phone: "3000000000", address: "Calle 2 # 3-4", company: "", email: "", ...extra });
  const formats = (values = {}) => ({ method: "PATCH", body: { id: credit, operation: "formats", payment_frequency: "quincenal", guarantee_fee: "30000.50", bureau_fee: "8000", cosigners: [person()], ...values } });
  await check("conserva los datos y agrega las 4 columnas", async () => {
    await admin.login(...adminLogin);
    await operator.login(...operatorLogin);
    const row = await find();
    assert.equal(Number(row.requested_amount), 1000000);
    assert.equal(row.disbursement_account_number, "000111");
    for (const key of ["payment_frequency", "guarantee_fee", "bureau_fee", "cosigners_json"]) assert.equal(row[key], null, key);
    assert.equal(sql("SELECT COUNT(*) FROM admin_migrations WHERE migration_key='credit_form_data_v1'"), "1");
  });
  await check("Superadmin guarda costos y codeudor", async () => {
    await admin.ok("credit-applications", formats());
    const row = await find();
    assert.deepEqual([row.payment_frequency, row.guarantee_fee, row.bureau_fee].map(String), ["quincenal", "30000.50", "8000.00"]);
    assert.deepEqual(JSON.parse(row.cosigners_json), [person()]);
    assert.equal(Number(row.requested_amount), 1000000);
  });
  await check("rechaza datos inválidos sin cambiar nada", async () => {
    const before = JSON.stringify(await find());
    const invalid = {
      "costo negativo": { guarantee_fee: "-1" },
      "costo no numérico": { bureau_fee: "abc" },
      "costos mayores que el crédito": { guarantee_fee: "999999", bureau_fee: "1" },
      "frecuencia desconocida": { payment_frequency: "semanal" },
      "codeudor incompleto": { cosigners: [person({ phone: " " })] },
      "codeudor igual al asociado": { cosigners: [person({ document: "1000001" })] },
      "codeudor repetido": { cosigners: [person(), person({ document: "2000002" })] },
      "tres codeudores": { cosigners: ["5", "6", "7"].map((document) => person({ document })) },
      "crédito inexistente": { id: 999999 },
    };
    for (const [name, values] of Object.entries(invalid)) {
      const { status, json } = await admin.call("credit-applications", formats(values));
      assert.equal(status, 422, name);
      assert.ok(json?.error && json.error !== "No fue posible guardar.", `${name}: ${json?.error}`);
    }
    assert.equal((await admin.call("credit-applications", { ...formats(), token: "falso" })).status, 419);
    assert.equal((await client().call("credit-applications", formats())).status >= 400, true);
    assert.equal(JSON.stringify(await find()), before);
  });
  const decide = async (decision) => {
    const pending = (await admin.ok("approval-requests")).requests.find((row) => row.status === "pendiente");
    await admin.ok("approval-requests", { method: "PATCH", body: { id: pending.id, decision } });
    return pending;
  };
  await check("los cambios del Supervisor esperan aprobación", async () => {
    const sent = await operator.ok("credit-applications", formats({ guarantee_fee: "50000", cosigners: [person(), person({ document: "3" })] }));
    assert.equal(sent.pending_approval, true);
    assert.equal((await find()).guarantee_fee, "30000.50");
    const request = await decide("aprobada");
    assert.equal(request.operation, "credit_form_data");
    assert.equal(request.payload.cosigners.length, 2);
    assert.equal((await find()).guarantee_fee, "50000.00");
    assert.equal(JSON.parse((await find()).cosigners_json).length, 2);
    await operator.ok("credit-applications", formats({ guarantee_fee: "1" }));
    await decide("rechazada");
    assert.equal((await find()).guarantee_fee, "50000.00");
  });
  await check("permite dejar los datos vacíos", async () => {
    await admin.ok("credit-applications", formats({ payment_frequency: "", guarantee_fee: "", bureau_fee: "", cosigners: [] }));
    const row = await find();
    for (const key of ["payment_frequency", "guarantee_fee", "bureau_fee", "cosigners_json"]) assert.equal(row[key], null, key);
    await admin.ok("credit-applications", formats());
  });
  await check("no aprueba sin soportes y aprueba con ellos", async () => {
    const approval = { method: "PATCH", body: { id: credit, status: "aprobada", multiplier: 3 } };
    assert.equal((await admin.call("credit-applications", approval)).status, 422);
    for (const label of ["desprendible_1", "desprendible_2", "certificacion_laboral"])
      await admin.ok("credit-documents", upload({ credit_application_id: credit, label }));
    await admin.ok("credit-applications", approval);
    assert.equal((await find()).monthly_installment, "94559.60");
  });
  await check("desembolsa con 12 cuotas y los costos no cambian la deuda", async () => {
    await admin.ok("credit-applications", { method: "PATCH", body: { id: credit, status: "desembolsada", disbursed_on: "2026-12-01", first_due_date: "2027-01-01" } });
    const { installments } = await admin.ok("credit-installments", { query: `&credit_application_id=${credit}` });
    assert.equal(installments.length, 12);
    assert.equal(installments.reduce((sum, row) => sum + Math.round(row.principal_amount * 100), 0), 100000000);
    assert.equal((await find()).guarantee_fee, "30000.50");
  });
  await check("registra el pago de una cuota", async () => {
    const [first] = (await admin.ok("credit-installments", { query: `&credit_application_id=${credit}` })).installments;
    await admin.ok("payments", { method: "POST", body: { associate_id: associate, credit_installment_id: first.id, concept: "Cuota 1", amount: Number(first.total_amount), received_on: "2027-01-01" } });
    assert.equal((await admin.ok("credit-installments", { query: `&credit_application_id=${credit}` })).installments.length, 11);
  });
  let note;
  await check("guarda los formatos del pagaré con su nombre exacto", async () => {
    await admin.ok("promissory-notes", { method: "POST", body: { associate_id: associate, credit_application_id: credit, note_number: "PAG-FICTICIO-1" } });
    note = (await admin.ok("promissory-notes")).notes[0].id;
    const labels = [...promissoryDocumentTypes.map((type) => type.label), completePromissoryFile];
    for (const label of labels) await admin.ok("promissory-documents", upload({ note_id: note, label }));
    const { documents } = await admin.ok("promissory-documents", { query: `&note_id=${note}` });
    assert.deepEqual(documents.map((row) => row.label).sort(), labels.sort());
    assert.equal(Number((await admin.ok("promissory-notes")).notes[0].document_count), 11);
  });
  await check("solo la Superadmin descarga los datos de salud", async () => {
    const { documents } = await operator.ok("promissory-documents", { query: `&note_id=${note}` });
    let blocked = 0;
    for (const document of documents) {
      const query = `&id=${document.id}`;
      const sensitive = sensitivePromissoryLabels.includes(document.label);
      const seen = await operator.call("promissory-document-file", { query });
      assert.equal(seen.status, sensitive ? 403 : 200, document.label);
      if (sensitive) blocked++;
      const original = await admin.call("promissory-document-file", { query });
      assert.equal(original.status, 200);
      assert.deepEqual(original.bytes, pdf(document.label));
    }
    assert.equal(blocked, 2);
    assert.equal((await client().call("promissory-document-file", { query: `&id=${documents[0].id}` })).status >= 400, true);
  });
  await check("el Supervisor sube un formato y queda pendiente", async () => {
    const sent = await operator.ok("promissory-documents", upload({ note_id: note, label: sensitivePromissoryLabels[0] }));
    assert.equal(sent.pending_approval, true);
    assert.equal((await decide("aprobada")).operation, "promissory_document_create");
    assert.equal(Number((await admin.ok("promissory-notes")).notes[0].document_count), 12);
  });
  await check("no permite retirar más del ahorro a la vista", async () => {
    const products = (await admin.ok("products")).products;
    const move = (amount) => admin.call("savings-transactions", { method: "POST", body: { associate_id: associate, product_id: products.find((row) => row.code === "APORTES-FEGCON").id, movement_type: "retiro", amount } });
    assert.equal((await move(300001)).status, 422);
    assert.equal((await move(300000)).status, 201);
  });
  await check("recibe una solicitud de afiliación", async () => {
    await admin.ok("affiliations", { method: "POST", body: completeAffiliation({ first_name: "Luis", last_name: "Ficticio", document_type: "CC", document_number: "4000004" }) });
    assert.equal((await admin.ok("affiliations")).requests.length, 1);
  });
  await check("todas las consultas de las pantallas responden", async () => {
    for (const action of ["me", "dashboard", "associates", "companies", "affiliations", "affiliation-requirements", "products", "savings-transactions", "credit-applications", "credit-installments", "receivables", "payments", "payroll-collections", "promissory-notes", "approval-requests", "audit-log", "users", "settings", "role-permissions", "business-rules", "catalog", "whatsapp-collections"])
      assert.ok((await admin.ok(action)) !== null, action);
  });
  if (keepOpen) {
    console.log(`\nSitio local: ${origin}\nCuentas: ${adminLogin[0]} y ${operatorLogin[0]}. Ctrl+C para cerrar.`);
    await new Promise(() => setInterval(() => {}, 1000));
  }
  await check("instala la versión nueva en una base vacía", async () => {
    sql("DROP DATABASE fegcon; CREATE DATABASE fegcon CHARACTER SET utf8mb4", "mysql");
    rmSync(join(base, "home/.fegcon-admin.php"));
    await fetch(`${origin}/setup.php`, { method: "POST", body: new URLSearchParams({ db_host: `127.0.0.1;port=${dbPort}`, db_name: "fegcon", db_user: "fegcon", db_password: dbPassword, full_name: "Superadmin Ficticia", email: adminLogin[0], admin_password: adminLogin[1] }) });
    const fresh = client();
    await fresh.login(...adminLogin);
    assert.deepEqual((await fresh.ok("credit-applications")).applications, []);
    assert.equal(sql("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema='fegcon' AND table_name='credit_applications' AND column_name IN ('payment_frequency','guarantee_fee','bureau_fee','cosigners_json')"), "4");
  });
  await check("PHP no registra errores ni avisos", () => {
    const lines = phpLog.split("\n").filter((line) => /PHP (Fatal|Parse|Warning|Notice|Deprecated)|Uncaught/.test(line));
    assert.deepEqual([...new Set(lines.map((line) => line.replace(/^\[[^\]]*\]\s*/, "")))].slice(0, 8), []);
  });
} finally {
  cleanUp();
}
console.log(`\n${passed} bien, ${failures.length} con error`);
process.exitCode = failures.length ? 1 : 0;
