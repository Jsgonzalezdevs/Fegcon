<?php
declare(strict_types=1);

/** Shared hosting API bootstrap. Compatible with PHP 7.4+. */
function config(): array {
    $path = dirname($_SERVER['DOCUMENT_ROOT'], 2) . '/.fegcon-admin.php';
    if (!is_file($path)) {
        json_response(['error' => 'La aplicación aún no fue configurada.'], 503);
    }
    $config = require $path;
    if (!is_array($config)) json_response(['error' => 'Configuración inválida.'], 503);
    return $config;
}

function db(): PDO {
    static $pdo = null;
    if ($pdo instanceof PDO) return $pdo;
    $c = config();
    $pdo = new PDO(
        'mysql:host=' . $c['db_host'] . ';dbname=' . $c['db_name'] . ';charset=utf8mb4',
        $c['db_user'],
        $c['db_password'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]
    );
    $pdo->exec("CREATE TABLE IF NOT EXISTS app_settings (setting_key VARCHAR(100) PRIMARY KEY, setting_value LONGTEXT NOT NULL, updated_by INT UNSIGNED NULL, updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS admin_migrations (migration_key VARCHAR(100) PRIMARY KEY, applied_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $roleMigration = $pdo->query("SELECT migration_key FROM admin_migrations WHERE migration_key='two_user_roles_v1'")->fetchColumn();
    if (!$roleMigration) {
        $pdo->exec("ALTER TABLE internal_users MODIFY role ENUM('administrador','afiliaciones','creditos','cartera','tesoreria','consulta','superadmin','operador') NOT NULL DEFAULT 'operador'");
        $primaryAdmin = $pdo->query("SELECT id FROM internal_users WHERE role IN ('administrador','superadmin') ORDER BY id ASC LIMIT 1")->fetchColumn();
        $q = $pdo->prepare("UPDATE internal_users SET role=CASE WHEN id=? THEN 'superadmin' ELSE 'operador' END");
        $q->execute([$primaryAdmin ? (int) $primaryAdmin : 0]);
        $pdo->exec("ALTER TABLE internal_users MODIFY role ENUM('superadmin','operador') NOT NULL DEFAULT 'operador'");
        $pdo->exec("INSERT INTO admin_migrations (migration_key) VALUES ('two_user_roles_v1')");
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS approval_requests (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, requested_by INT UNSIGNED NOT NULL, operation VARCHAR(80) NOT NULL, summary VARCHAR(255) NOT NULL, payload_json LONGTEXT NOT NULL, status ENUM('pendiente','aprobada','rechazada') NOT NULL DEFAULT 'pendiente', reviewed_by INT UNSIGNED NULL, reviewed_at TIMESTAMP NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, FOREIGN KEY (requested_by) REFERENCES internal_users(id), FOREIGN KEY (reviewed_by) REFERENCES internal_users(id), KEY approval_requests_status_date_idx (status, created_at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS monthly_usury_rates (effective_month CHAR(7) PRIMARY KEY, rate_percent DECIMAL(6,3) NOT NULL, updated_by INT UNSIGNED NOT NULL, updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, FOREIGN KEY (updated_by) REFERENCES internal_users(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS financial_products (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, product_type ENUM('ahorro','credito') NOT NULL, name VARCHAR(150) NOT NULL, code VARCHAR(40) NOT NULL, parameters_json LONGTEXT NOT NULL, active TINYINT(1) NOT NULL DEFAULT 1, created_by INT UNSIGNED NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE KEY product_type_code (product_type, code)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $seed = $pdo->prepare('INSERT INTO financial_products(product_type,name,code,parameters_json,active) VALUES(?,?,?,?,1) ON DUPLICATE KEY UPDATE name=VALUES(name),parameters_json=VALUES(parameters_json),active=1');
    $seed->execute(['ahorro','Aportes FEGCON','APORTES-FEGCON',json_encode(['ahorros_a_la_vista_pct'=>30,'aportes_pct'=>70,'disponibilidad'=>'inmediata'],JSON_UNESCAPED_UNICODE)]);
    $seed->execute(['credito','Libre inversión','LIBRE-INVERSION',json_encode(['tasa_fija_mensual_pct'=>2,'base_interes'=>'saldo_pendiente','plazo_minimo_meses'=>1,'plazo_maximo_meses'=>60,'multiplicadores_cupo'=>[3,4,5]],JSON_UNESCAPED_UNICODE)]);
    $pdo->exec("CREATE TABLE IF NOT EXISTS savings_transactions (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, associate_id INT UNSIGNED NOT NULL, product_id INT UNSIGNED NOT NULL, movement_type ENUM('aporte','retiro') NOT NULL, amount DECIMAL(14,2) NOT NULL, status ENUM('pendiente','aplicado','anulado') NOT NULL DEFAULT 'aplicado', reference VARCHAR(100) NULL, recorded_by INT UNSIGNED NOT NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, FOREIGN KEY (associate_id) REFERENCES associates(id), FOREIGN KEY (product_id) REFERENCES financial_products(id), FOREIGN KEY (recorded_by) REFERENCES internal_users(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $savingsSplitMigration = $pdo->query("SELECT migration_key FROM admin_migrations WHERE migration_key='savings_split_30_70_v1'")->fetchColumn();
    if (!$savingsSplitMigration) {
        foreach (['vista_amount' => 'DECIMAL(14,2) NOT NULL DEFAULT 0', 'contributions_amount' => 'DECIMAL(14,2) NOT NULL DEFAULT 0'] as $column => $definition) {
            $check = $pdo->prepare('SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=? AND column_name=?');
            $check->execute(['savings_transactions', $column]);
            if (!(int) $check->fetchColumn()) $pdo->exec('ALTER TABLE savings_transactions ADD COLUMN ' . $column . ' ' . $definition);
        }
        $updateSplit = $pdo->prepare('UPDATE savings_transactions SET vista_amount=?,contributions_amount=? WHERE id=?');
        $associateIds = $pdo->query("SELECT DISTINCT associate_id FROM savings_transactions WHERE status='aplicado' ORDER BY associate_id")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($associateIds as $associateId) {
            $vista = 0.0; $contributions = 0.0;
            $movements = $pdo->prepare("SELECT id,movement_type,amount FROM savings_transactions WHERE associate_id=? AND status='aplicado' ORDER BY created_at,id");
            $movements->execute([(int)$associateId]);
            foreach ($movements as $movement) {
                $amount = (float)$movement['amount']; $vistaPart = 0.0; $contributionPart = 0.0;
                if ($movement['movement_type'] === 'aporte') {
                    $vistaPart = round($amount * 0.30, 2); $contributionPart = $amount - $vistaPart;
                    $vista += $vistaPart; $contributions += $contributionPart;
                } else {
                    $fromVista = min(max(0.0, $vista), $amount); $vistaPart = -$fromVista; $vista -= $fromVista;
                    $contributionPart = -($amount - $fromVista); $contributions += $contributionPart;
                }
                $updateSplit->execute([$vistaPart,$contributionPart,(int)$movement['id']]);
            }
        }
        $pdo->exec("INSERT INTO admin_migrations(migration_key) VALUES('savings_split_30_70_v1')");
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS credit_applications (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, associate_id INT UNSIGNED NOT NULL, product_id INT UNSIGNED NOT NULL, requested_amount DECIMAL(14,2) NOT NULL, requested_term_months INT UNSIGNED NOT NULL, purpose VARCHAR(255) NULL, status ENUM('borrador','en_revision','aprobada','rechazada','desembolsada') NOT NULL DEFAULT 'en_revision', created_by INT UNSIGNED NOT NULL, reviewed_by INT UNSIGNED NULL, reviewed_at TIMESTAMP NULL, decision_note VARCHAR(255) NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, FOREIGN KEY (associate_id) REFERENCES associates(id), FOREIGN KEY (product_id) REFERENCES financial_products(id), FOREIGN KEY (created_by) REFERENCES internal_users(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    foreach (['credit_channel' => "ENUM('libranza','independiente') NOT NULL DEFAULT 'libranza'", 'required_cosigners' => 'TINYINT UNSIGNED NULL'] as $column => $definition) {
        $check = $pdo->prepare('SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=? AND column_name=?');
        $check->execute(['credit_applications', $column]);
        if (!(int) $check->fetchColumn()) $pdo->exec('ALTER TABLE credit_applications ADD COLUMN ' . $column . ' ' . $definition);
    }
    try { $pdo->exec('ALTER TABLE credit_applications ADD COLUMN reviewed_by INT UNSIGNED NULL, ADD COLUMN reviewed_at TIMESTAMP NULL, ADD COLUMN decision_note VARCHAR(255) NULL'); } catch (Throwable $ignored) {}
    try { $pdo->exec('ALTER TABLE credit_applications ADD COLUMN approved_multiplier TINYINT UNSIGNED NULL, ADD COLUMN monthly_installment DECIMAL(14,2) NULL'); } catch (Throwable $ignored) {}
    foreach (['disbursed_on' => 'DATE NULL', 'first_due_date' => 'DATE NULL'] as $column => $definition) {
        $check = $pdo->prepare('SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=? AND column_name=?');
        $check->execute(['credit_applications', $column]);
        if (!(int) $check->fetchColumn()) $pdo->exec('ALTER TABLE credit_applications ADD COLUMN ' . $column . ' ' . $definition);
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS credit_installments (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, credit_application_id BIGINT UNSIGNED NOT NULL, installment_number SMALLINT UNSIGNED NOT NULL, due_date DATE NOT NULL, principal_amount DECIMAL(14,2) NOT NULL, interest_amount DECIMAL(14,2) NOT NULL, total_amount DECIMAL(14,2) NOT NULL, paid_amount DECIMAL(14,2) NOT NULL DEFAULT 0, status ENUM('pendiente','pagada','anulada') NOT NULL DEFAULT 'pendiente', created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, FOREIGN KEY (credit_application_id) REFERENCES credit_applications(id), UNIQUE KEY credit_installment_number (credit_application_id,installment_number), KEY credit_installment_due (due_date,status)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS affiliation_requests (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, document_number VARCHAR(50) NOT NULL, first_name VARCHAR(100) NOT NULL, last_name VARCHAR(100) NOT NULL, email VARCHAR(190) NULL, phone VARCHAR(50) NULL, company_name VARCHAR(190) NULL, documents_status ENUM('pendientes','completos') NOT NULL DEFAULT 'pendientes', status ENUM('en_revision','aprobada','rechazada') NOT NULL DEFAULT 'en_revision', created_by INT UNSIGNED NOT NULL, reviewed_by INT UNSIGNED NULL, reviewed_at TIMESTAMP NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, FOREIGN KEY (created_by) REFERENCES internal_users(id), FOREIGN KEY (reviewed_by) REFERENCES internal_users(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $affiliationHistoryMigration = $pdo->query("SELECT migration_key FROM admin_migrations WHERE migration_key='affiliation_cycles_v1'")->fetchColumn();
    if (!$affiliationHistoryMigration) {
        $indexes = $pdo->query("SELECT DISTINCT index_name FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='affiliation_requests' AND column_name='document_number' AND non_unique=0 AND index_name<>'PRIMARY'")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($indexes as $indexName) {
            if (preg_match('/^[A-Za-z0-9_]+$/', (string)$indexName)) $pdo->exec('ALTER TABLE affiliation_requests DROP INDEX `' . $indexName . '`');
        }
        $hasIndex = $pdo->query("SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='affiliation_requests' AND index_name='affiliation_document_idx'")->fetchColumn();
        if (!(int)$hasIndex) $pdo->exec('ALTER TABLE affiliation_requests ADD INDEX affiliation_document_idx (document_number, status)');
        $pdo->exec("INSERT INTO admin_migrations(migration_key) VALUES('affiliation_cycles_v1')");
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS configuration_catalog (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, category VARCHAR(80) NOT NULL, label VARCHAR(190) NOT NULL, payload LONGTEXT NOT NULL, active TINYINT(1) NOT NULL DEFAULT 1, created_by INT UNSIGNED NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, UNIQUE KEY category_label (category,label)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $requirementsMigration = $pdo->query("SELECT migration_key FROM admin_migrations WHERE migration_key='affiliation_requirements_v1'")->fetchColumn();
    if (!$requirementsMigration) {
        $hasChecklist = $pdo->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='affiliation_requests' AND column_name='documents_checklist'")->fetchColumn();
        if (!(int)$hasChecklist) $pdo->exec('ALTER TABLE affiliation_requests ADD COLUMN documents_checklist LONGTEXT NULL AFTER documents_status');
        $existingRequirements = $pdo->query("SELECT COUNT(*) FROM configuration_catalog WHERE category='documento_afiliacion'")->fetchColumn();
        if (!(int)$existingRequirements) {
            $seed = $pdo->prepare("INSERT INTO configuration_catalog(category,label,payload) VALUES('documento_afiliacion',?,?)");
            foreach ([
                ['Formato de afiliación al fondo', 'Formulario FEGCON diligenciado y firmado: datos personales, información laboral, beneficiarios y deducciones autorizadas.', 'todos', 1],
                ['Autorización para tratamiento de datos personales', 'Firmada y con huella. Autoriza el tratamiento de datos y la consulta en centrales de riesgo (Ley 1581 de 2012).', 'todos', 2],
                ['Autorización de descuento por libranza', 'Firmada por el asociado para descontar aportes y cuotas por nómina o libranza (Ley 1527 de 2012). Gerencia la exige a todos los solicitantes.', 'todos', 3],
            ] as [$label, $description, $scope, $sort]) {
                $seed->execute([$label, json_encode(['description' => $description, 'applies_to' => $scope, 'sort' => $sort], JSON_UNESCAPED_UNICODE)]);
            }
        }
        $pdo->exec("INSERT INTO admin_migrations(migration_key) VALUES('affiliation_requirements_v1')");
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS payments (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, associate_id INT UNSIGNED NOT NULL, payment_method_id INT UNSIGNED NULL, concept VARCHAR(150) NOT NULL, amount DECIMAL(14,2) NOT NULL, reference VARCHAR(100) NULL, status ENUM('pendiente','aplicado','anulado') NOT NULL DEFAULT 'aplicado', received_on DATE NOT NULL, recorded_by INT UNSIGNED NOT NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, FOREIGN KEY (associate_id) REFERENCES associates(id), FOREIGN KEY (payment_method_id) REFERENCES configuration_catalog(id), FOREIGN KEY (recorded_by) REFERENCES internal_users(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    foreach (['credit_installment_id' => 'BIGINT UNSIGNED NULL'] as $column => $definition) {
        $check = $pdo->prepare('SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=? AND column_name=?');
        $check->execute(['payments', $column]);
        if (!(int) $check->fetchColumn()) $pdo->exec('ALTER TABLE payments ADD COLUMN ' . $column . ' ' . $definition);
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS receivables (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, associate_id INT UNSIGNED NOT NULL, reference VARCHAR(100) NOT NULL, due_date DATE NOT NULL, amount DECIMAL(14,2) NOT NULL, status ENUM('por_vencer','vencida','pagada','anulada') NOT NULL DEFAULT 'por_vencer', created_by INT UNSIGNED NOT NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, FOREIGN KEY (associate_id) REFERENCES associates(id), FOREIGN KEY (created_by) REFERENCES internal_users(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS payroll_collections (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, period_label VARCHAR(100) NOT NULL, expected_amount DECIMAL(14,2) NOT NULL DEFAULT 0, collected_amount DECIMAL(14,2) NOT NULL DEFAULT 0, status ENUM('borrador','enviado','recibido','conciliado') NOT NULL DEFAULT 'borrador', created_by INT UNSIGNED NOT NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, FOREIGN KEY (created_by) REFERENCES internal_users(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    foreach (['company_id' => 'INT UNSIGNED NULL', 'collection_date' => 'DATE NULL'] as $column => $definition) {
        $check = $pdo->prepare('SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=? AND column_name=?');
        $check->execute(['payroll_collections', $column]);
        if (!(int) $check->fetchColumn()) $pdo->exec('ALTER TABLE payroll_collections ADD COLUMN ' . $column . ' ' . $definition);
    }
    $uniquePayroll = $pdo->prepare('SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name=? AND index_name=?');
    $uniquePayroll->execute(['payroll_collections', 'payroll_company_date_unique']);
    if (!(int) $uniquePayroll->fetchColumn()) $pdo->exec('ALTER TABLE payroll_collections ADD UNIQUE KEY payroll_company_date_unique (company_id,collection_date)');
    $pdo->exec("CREATE TABLE IF NOT EXISTS payroll_collection_items (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, payroll_collection_id BIGINT UNSIGNED NOT NULL, associate_id INT UNSIGNED NOT NULL, charge_type ENUM('aporte','cuota_credito','convenio') NOT NULL, credit_application_id BIGINT UNSIGNED NULL, reference VARCHAR(190) NOT NULL, amount DECIMAL(14,2) NOT NULL, collected_amount DECIMAL(14,2) NOT NULL DEFAULT 0, status ENUM('pendiente','recaudado','anulado') NOT NULL DEFAULT 'pendiente', created_by INT UNSIGNED NOT NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, FOREIGN KEY (payroll_collection_id) REFERENCES payroll_collections(id), FOREIGN KEY (associate_id) REFERENCES associates(id), FOREIGN KEY (credit_application_id) REFERENCES credit_applications(id), FOREIGN KEY (created_by) REFERENCES internal_users(id), KEY payroll_collection_items_collection_idx (payroll_collection_id,status)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS promissory_notes (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, associate_id INT UNSIGNED NOT NULL, credit_application_id BIGINT UNSIGNED NULL, note_number VARCHAR(100) NOT NULL UNIQUE, status ENUM('borrador','pendiente_firma','firmado','custodiado','anulado') NOT NULL DEFAULT 'borrador', notes VARCHAR(255) NULL, created_by INT UNSIGNED NOT NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, FOREIGN KEY (associate_id) REFERENCES associates(id), FOREIGN KEY (credit_application_id) REFERENCES credit_applications(id), FOREIGN KEY (created_by) REFERENCES internal_users(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS promissory_documents (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, promissory_note_id BIGINT UNSIGNED NOT NULL, label VARCHAR(120) NOT NULL, original_name VARCHAR(255) NOT NULL, storage_key VARCHAR(64) NOT NULL UNIQUE, mime_type VARCHAR(80) NOT NULL, byte_size INT UNSIGNED NOT NULL, status ENUM('pendiente','custodiado','rechazado','retirado') NOT NULL DEFAULT 'pendiente', created_by INT UNSIGNED NOT NULL, reviewed_by INT UNSIGNED NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, reviewed_at TIMESTAMP NULL, FOREIGN KEY (promissory_note_id) REFERENCES promissory_notes(id), FOREIGN KEY (created_by) REFERENCES internal_users(id), FOREIGN KEY (reviewed_by) REFERENCES internal_users(id), KEY promissory_documents_note_status_idx (promissory_note_id,status)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS credit_documents (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, credit_application_id BIGINT UNSIGNED NOT NULL, label VARCHAR(80) NOT NULL, original_name VARCHAR(255) NOT NULL, storage_key VARCHAR(64) NOT NULL UNIQUE, mime_type VARCHAR(80) NOT NULL, byte_size INT UNSIGNED NOT NULL, status ENUM('pendiente','custodiado','rechazado','retirado') NOT NULL DEFAULT 'pendiente', created_by INT UNSIGNED NOT NULL, reviewed_by INT UNSIGNED NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, reviewed_at TIMESTAMP NULL, FOREIGN KEY (credit_application_id) REFERENCES credit_applications(id), FOREIGN KEY (created_by) REFERENCES internal_users(id), FOREIGN KEY (reviewed_by) REFERENCES internal_users(id), KEY credit_documents_application_status_idx (credit_application_id,status)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS affiliation_document_files (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, affiliation_request_id BIGINT UNSIGNED NOT NULL, requirement_id INT UNSIGNED NOT NULL, original_name VARCHAR(255) NOT NULL, storage_key VARCHAR(64) NOT NULL UNIQUE, mime_type VARCHAR(80) NOT NULL, byte_size INT UNSIGNED NOT NULL, status ENUM('pendiente','custodiado','rechazado','retirado') NOT NULL DEFAULT 'pendiente', created_by INT UNSIGNED NOT NULL, reviewed_by INT UNSIGNED NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, reviewed_at TIMESTAMP NULL, FOREIGN KEY (affiliation_request_id) REFERENCES affiliation_requests(id), FOREIGN KEY (created_by) REFERENCES internal_users(id), FOREIGN KEY (reviewed_by) REFERENCES internal_users(id), KEY affiliation_files_request_status_idx (affiliation_request_id,status)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    foreach (['payment_method' => "VARCHAR(30) NULL", 'priority' => "VARCHAR(10) NOT NULL DEFAULT 'normal'"] as $column => $definition) {
        $check=$pdo->prepare('SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=? AND column_name=?');
        $check->execute(['credit_applications',$column]);
        if (!(int)$check->fetchColumn()) $pdo->exec('ALTER TABLE credit_applications ADD COLUMN '.$column.' '.$definition);
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS associate_charges (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, associate_id INT UNSIGNED NOT NULL, frequency VARCHAR(10) NOT NULL, due_date DATE NOT NULL, description VARCHAR(255) NOT NULL, amount DECIMAL(14,2) NOT NULL, status VARCHAR(15) NOT NULL DEFAULT 'pendiente', created_by INT UNSIGNED NOT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, FOREIGN KEY (associate_id) REFERENCES associates(id), FOREIGN KEY (created_by) REFERENCES internal_users(id), KEY charge_period (due_date,frequency)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS whatsapp_collection_consents (associate_id INT UNSIGNED PRIMARY KEY, status ENUM('autorizado','revocado') NOT NULL, consented_at TIMESTAMP NULL, updated_by INT UNSIGNED NOT NULL, updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, FOREIGN KEY (associate_id) REFERENCES associates(id), FOREIGN KEY (updated_by) REFERENCES internal_users(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS whatsapp_collection_log (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, associate_id INT UNSIGNED NOT NULL, obligation_type ENUM('receivable','installment') NOT NULL, obligation_id BIGINT UNSIGNED NOT NULL, phone VARCHAR(50) NOT NULL, status ENUM('abierto') NOT NULL DEFAULT 'abierto', created_by INT UNSIGNED NOT NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, FOREIGN KEY (associate_id) REFERENCES associates(id), FOREIGN KEY (created_by) REFERENCES internal_users(id), KEY whatsapp_collection_associate_date_idx (associate_id,created_at), KEY whatsapp_collection_obligation_idx (obligation_type,obligation_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS associate_benefits (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, associate_id INT UNSIGNED NOT NULL, catalog_id INT UNSIGNED NULL, entry_type VARCHAR(10) NOT NULL, used_on DATE NOT NULL, description VARCHAR(255) NOT NULL, amount DECIMAL(14,2) NOT NULL DEFAULT 0, created_by INT UNSIGNED NOT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, FOREIGN KEY (associate_id) REFERENCES associates(id), FOREIGN KEY (catalog_id) REFERENCES configuration_catalog(id), FOREIGN KEY (created_by) REFERENCES internal_users(id), KEY benefit_associate_date (associate_id,used_on)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    // Formato de afiliación FEGCON: fecha de nacimiento, dirección y perfil completo;
    // datos del convenio de las empresas y cuenta bancaria de desembolso del crédito.
    if (!$pdo->query("SELECT migration_key FROM admin_migrations WHERE migration_key='associate_profile_v1'")->fetchColumn()) {
    $columnCheck=$pdo->prepare('SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=? AND column_name=?');
    foreach ([
        ['associates','birth_date','DATE NULL'],['associates','address','VARCHAR(255) NULL'],['associates','job_title','VARCHAR(150) NULL'],['associates','affiliation_date','DATE NULL'],['associates','profile_json','LONGTEXT NULL'],
        ['affiliation_requests','birth_date','DATE NULL'],['affiliation_requests','address','VARCHAR(255) NULL'],['affiliation_requests','job_title','VARCHAR(150) NULL'],['affiliation_requests','profile_json','LONGTEXT NULL'],
        ['companies','address','VARCHAR(255) NULL'],['companies','city','VARCHAR(120) NULL'],['companies','phone','VARCHAR(50) NULL'],['companies','legal_rep_name','VARCHAR(160) NULL'],['companies','legal_rep_document','VARCHAR(50) NULL'],
        ['credit_applications','disbursement_bank','VARCHAR(80) NULL'],['credit_applications','disbursement_account_type','VARCHAR(20) NULL'],['credit_applications','disbursement_account_number','VARCHAR(40) NULL'],['credit_applications','disbursement_holder_name','VARCHAR(160) NULL'],['credit_applications','disbursement_holder_document','VARCHAR(50) NULL'],
    ] as [$table,$column,$definition]) {
        $columnCheck->execute([$table,$column]);
        if (!(int)$columnCheck->fetchColumn()) $pdo->exec('ALTER TABLE '.$table.' ADD COLUMN '.$column.' '.$definition);
    }
    $pdo->exec("INSERT INTO admin_migrations(migration_key) VALUES('associate_profile_v1')");
    }
    // Formatos de crédito FEGCON: frecuencia de descuento, costos que se restan del desembolso y codeudores.
    if (!$pdo->query("SELECT migration_key FROM admin_migrations WHERE migration_key='credit_form_data_v1'")->fetchColumn()) {
        $columnCheck=$pdo->prepare('SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=? AND column_name=?');
        foreach (['payment_frequency' => 'VARCHAR(10) NULL', 'guarantee_fee' => 'DECIMAL(14,2) NULL', 'bureau_fee' => 'DECIMAL(14,2) NULL', 'cosigners_json' => 'LONGTEXT NULL'] as $column => $definition) {
            $columnCheck->execute(['credit_applications',$column]);
            if (!(int)$columnCheck->fetchColumn()) $pdo->exec('ALTER TABLE credit_applications ADD COLUMN '.$column.' '.$definition);
        }
        $pdo->exec("INSERT INTO admin_migrations(migration_key) VALUES('credit_form_data_v1')");
    }
    return $pdo;
}

function start_session(): void {
    if (session_status() === PHP_SESSION_ACTIVE) return;
    session_name('fegcon_admin');
    session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => true, 'httponly' => true, 'samesite' => 'Strict']);
    session_start();
}

function json_response(array $body, int $status = 200): void {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, private');
    echo json_encode($body, JSON_UNESCAPED_UNICODE);
    exit;
}

function body(): array {
    $input = json_decode((string) file_get_contents('php://input'), true);
    return is_array($input) ? $input : [];
}

function clean($value): string { return is_string($value) ? trim($value) : ''; }
function normalize_document_number(string $value): string { return strtoupper(preg_replace('/[\s.\-]/u', '', $value) ?? ''); }
function normalize_whatsapp_phone(string $value): string {
    $digits = preg_replace('/\D+/', '', $value) ?? '';
    if (preg_match('/^3\d{9}$/', $digits)) $digits = '57'.$digits;
    return preg_match('/^573\d{9}$/', $digits) ? $digits : '';
}

function role_permission_defaults(): array {
    $modules = ['inicio','associates','affiliations','companies','savings','credits','promissory','receivables','payroll','payments','whatsapp','convenios','reports','rules','approvals'];
    $permissions = [];
    foreach ($modules as $module) $permissions[$module] = ['view' => true, 'manage' => !in_array($module, ['inicio','reports','rules','approvals'], true)];
    return $permissions;
}

function role_permissions(PDO $db, string $role = 'operador'): array {
    if ($role === 'superadmin') return ['all' => true];
    $stored = $db->query('SELECT setting_value FROM app_settings WHERE setting_key="role_permissions"')->fetchColumn();
    $saved = is_string($stored) ? (json_decode($stored, true) ?: []) : [];
    $defaults = role_permission_defaults();
    $permissions = is_array($saved['operador'] ?? null) ? $saved['operador'] : [];
    foreach ($defaults as $module => $capabilities) {
        $value = is_array($permissions[$module] ?? null) ? $permissions[$module] : [];
        $defaults[$module] = [
            'view' => array_key_exists('view', $value) ? (bool)$value['view'] : $capabilities['view'],
            'manage' => array_key_exists('manage', $value) ? (bool)$value['manage'] : $capabilities['manage'],
        ];
        if (!$defaults[$module]['view']) $defaults[$module]['manage'] = false;
    }
    return $defaults;
}

function enforce_module_permission(PDO $db, string $action, string $method, array $query = []): void {
    $routes = [
        'business-rules' => ['rules', ['GET' => 'view', 'POST' => 'manage']],
        'approval-requests' => ['approvals', ['GET' => 'view']],
        'associates' => ['associates', ['GET' => 'view', 'POST' => 'manage', 'PATCH' => 'manage', 'DELETE' => 'manage']],
        'affiliations' => ['affiliations', ['GET' => 'view', 'POST' => 'manage', 'PATCH' => 'manage']],
        'affiliation-documents' => ['affiliations', ['PATCH' => 'manage']],
        'affiliation-requirements' => ['affiliations', ['GET' => 'view']],
        'affiliation-requirement-template' => ['affiliations', ['GET' => 'view']],
        'affiliation-document-files' => ['affiliations', ['GET' => 'view', 'POST' => 'manage', 'DELETE' => 'manage']],
        'affiliation-document-file' => ['affiliations', ['GET' => 'view']],
        'savings-transactions' => ['savings', ['GET' => 'view', 'POST' => 'manage']],
        'savings-balance' => ['savings', ['GET' => 'view']],
        'credit-capacity' => ['credits', ['GET' => 'view']],
        'credit-applications' => ['credits', ['GET' => 'view', 'POST' => 'manage', 'PATCH' => 'manage']],
        'credit-installments' => ['credits', ['GET' => 'view']],
        'credit-documents' => ['credits', ['GET' => 'view', 'POST' => 'manage', 'DELETE' => 'manage']],
        'credit-document-file' => ['credits', ['GET' => 'view']],
        'promissory-notes' => ['promissory', ['GET' => 'view', 'POST' => 'manage']],
        'promissory-documents' => ['promissory', ['GET' => 'view', 'POST' => 'manage', 'DELETE' => 'manage']],
        'promissory-document-file' => ['promissory', ['GET' => 'view']],
        'receivables' => ['receivables', ['GET' => 'view', 'POST' => 'manage']],
        'whatsapp-collections' => ['whatsapp', ['GET' => 'view', 'POST' => 'manage', 'PATCH' => 'manage']],
        'payments' => ['payments', ['GET' => 'view', 'POST' => 'manage']],
        'companies' => ['companies', ['GET' => 'view', 'POST' => 'manage', 'PATCH' => 'manage']],
        'catalog' => ['convenios', ['GET' => 'view', 'POST' => 'manage']],
        'products' => ['credits', ['GET' => 'view']],
        'payroll-collections' => ['payroll', ['GET' => 'view', 'POST' => 'manage', 'PATCH' => 'manage']],
        'payroll-items' => ['payroll', ['GET' => 'view', 'POST' => 'manage', 'PATCH' => 'manage', 'DELETE' => 'manage']],
        'associate-charges' => ['payroll', ['GET' => 'view', 'POST' => 'manage', 'PATCH' => 'manage']],
        'associate-benefits' => ['convenios', ['GET' => 'view', 'POST' => 'manage']],
        'dashboard' => ['inicio', ['GET' => 'view']],
    ];
    if (!isset($routes[$action]) || !isset($routes[$action][1][$method])) return;
    $current = require_user();
    if ($current['role'] === 'superadmin') return;
    $module = $action === 'products' && ($query['type'] ?? '') === 'ahorro' ? 'savings' : $routes[$action][0];
    $capability = $routes[$action][1][$method];
    $permissions = role_permissions($db, $current['role']);
    if (empty($permissions[$module][$capability])) json_response(['error' => 'Tu perfil no tiene acceso a este módulo o acción.'], 403);
}

function user(): ?array {
    start_session();
    if (!isset($_SESSION['user']) || !is_array($_SESSION['user'])) return null;
    $database = db();
    $stmt = $database->prepare('SELECT active,full_name,email,role FROM internal_users WHERE id=? LIMIT 1');
    $stmt->execute([(int) ($_SESSION['user']['id'] ?? 0)]);
    $account = $stmt->fetch();
    if (!$account || !(int)$account['active']) {
        $_SESSION = [];
        session_destroy();
        return null;
    }
    $role = (string)$account['role'];
    return ['id' => (int)$_SESSION['user']['id'], 'name' => $account['full_name'], 'email' => $account['email'], 'role' => $role, 'role_label' => $role === 'superadmin' ? 'Superadmin' : 'Supervisor', 'permissions' => role_permissions($database, $role)];
}

function require_user(array $roles = []): array {
    $current = user();
    if (!$current) json_response(['error' => 'Sesión requerida.'], 401);
    if ($roles && !in_array($current['role'], $roles, true)) json_response(['error' => 'No tienes permisos para esta acción.'], 403);
    return $current;
}

function queue_operator_change(PDO $db, array $current, string $operation, string $summary, array $payload): void {
    if ($current['role'] !== 'operador') return;
    $stmt = $db->prepare('INSERT INTO approval_requests (requested_by, operation, summary, payload_json) VALUES (?, ?, ?, ?)');
    $stmt->execute([$current['id'], $operation, substr($summary, 0, 255), json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
    audit($db, $current['id'], 'solicitud_cambio', (int) $db->lastInsertId(), 'solicitar', $summary);
    json_response(['ok' => true, 'pending_approval' => true, 'message' => 'Tu solicitud quedó pendiente de revisión.'], 202);
}

function require_core_product(PDO $db, int $productId, string $type): void {
    $code = $type === 'ahorro' ? 'APORTES-FEGCON' : 'LIBRE-INVERSION';
    $stmt = $db->prepare('SELECT id FROM financial_products WHERE id=? AND product_type=? AND code=? AND active=1 LIMIT 1');
    $stmt->execute([$productId, $type, $code]);
    if (!$stmt->fetchColumn()) throw new RuntimeException('El producto no corresponde a las reglas vigentes de FEGCON.');
}

function active_savings_balance(PDO $db, int $associateId, bool $lockAssociate = false): float {
    $components = active_savings_components($db, $associateId, $lockAssociate);
    return $components['vista'] + $components['aportes'];
}

function active_savings_components(PDO $db, int $associateId, bool $lockAssociate = false): array {
    $associate = $db->prepare('SELECT id FROM associates WHERE id=? AND status="activo"' . ($lockAssociate ? ' FOR UPDATE' : ''));
    $associate->execute([$associateId]);
    if (!$associate->fetchColumn()) throw new RuntimeException('El asociado no existe o no está activo.');
    $balance = $db->prepare("SELECT COALESCE(SUM(vista_amount),0) AS vista,COALESCE(SUM(contributions_amount),0) AS aportes FROM savings_transactions WHERE associate_id=? AND status='aplicado'");
    $balance->execute([$associateId]);
    $row = $balance->fetch() ?: [];
    return ['vista' => (float)($row['vista'] ?? 0), 'aportes' => (float)($row['aportes'] ?? 0)];
}

function valid_iso_date($value): bool {
    if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) return false;
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    return $date instanceof DateTimeImmutable && $date->format('Y-m-d') === $value;
}

function create_credit_installments(PDO $db, int $creditId, float $principal, int $months, float $monthlyPayment, string $firstDueDate): void {
    if (!valid_iso_date($firstDueDate) || $principal <= 0 || $months < 1 || $months > 60) {
        throw new RuntimeException('La fecha de primera cuota o el plazo no son válidos.');
    }
    $first = new DateTimeImmutable($firstDueDate);
    $day = (int)$first->format('d');
    $balance = round($principal, 2);
    $insert = $db->prepare('INSERT INTO credit_installments(credit_application_id,installment_number,due_date,principal_amount,interest_amount,total_amount) VALUES(?,?,?,?,?,?)');
    for ($number = 1; $number <= $months; $number++) {
        $monthIndex = ((int)$first->format('Y') * 12) + ((int)$first->format('n') - 1) + ($number - 1);
        $year = intdiv($monthIndex, 12); $monthNumber = ($monthIndex % 12) + 1;
        $month = new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $monthNumber));
        $dueDate = $month->setDate($year, $monthNumber, min($day, (int)$month->format('t')))->format('Y-m-d');
        $interest = round($balance * 0.02, 2);
        $principalDue = $number === $months ? $balance : min($balance, round($monthlyPayment - $interest, 2));
        if ($principalDue <= 0) throw new RuntimeException('La cuota aprobada no alcanza a amortizar el capital.');
        $total = round($principalDue + $interest, 2);
        $insert->execute([$creditId,$number,$dueDate,$principalDue,$interest,$total]);
        $balance = round(max(0, $balance - $principalDue), 2);
    }
    if ($balance > 0.01) throw new RuntimeException('El plan de cuotas no cubre el saldo total.');
}

function record_savings_transaction(PDO $db, int $associateId, int $productId, string $type, float $amount, string $reference, int $userId): int {
    $vista = $type === 'aporte' ? round($amount * 0.30, 2) : -$amount;
    $contributions = $type === 'aporte' ? $amount - $vista : 0;
    $q = $db->prepare('INSERT INTO savings_transactions(associate_id,product_id,movement_type,amount,vista_amount,contributions_amount,reference,recorded_by) VALUES(?,?,?,?,?,?,?,?)');
    $q->execute([$associateId,$productId,$type,$amount,$vista,$contributions,substr($reference,0,100),$userId]);
    return (int)$db->lastInsertId();
}

function private_document_directory(): string {
    $directory = dirname($_SERVER['DOCUMENT_ROOT'], 2) . '/fegcon-private-documents';
    if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) throw new RuntimeException('No fue posible crear la carpeta privada de documentos.');
    @chmod($directory, 0700);
    $root = realpath($directory);
    $publicRoot = realpath((string) $_SERVER['DOCUMENT_ROOT']);
    if (!$root || !$publicRoot || strncmp($root . DIRECTORY_SEPARATOR, $publicRoot . DIRECTORY_SEPARATOR, strlen($publicRoot . DIRECTORY_SEPARATOR)) === 0) throw new RuntimeException('La carpeta privada no puede estar dentro del sitio público.');
    return $root;
}

function private_document_path(string $key): string {
    if (!preg_match('/\A[a-f0-9]{48}\.(pdf|jpg|png)\z/', $key)) throw new RuntimeException('Archivo privado no válido.');
    return private_document_directory() . DIRECTORY_SEPARATOR . $key;
}

function private_credit_document_path(int $associateId, int $creditId, string $key): string {
    if ($associateId < 1 || $creditId < 1 || !preg_match('/\\A[a-f0-9]{48}\\.(pdf|jpg|png)\\z/', $key)) throw new RuntimeException('Archivo privado no válido.');
    $root = private_document_directory();
    $directory = $root . DIRECTORY_SEPARATOR . 'associate-' . $associateId . DIRECTORY_SEPARATOR . 'credit-' . $creditId;
    if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) throw new RuntimeException('No fue posible crear la carpeta privada del crédito.');
    @chmod($directory, 0700);
    $resolved = realpath($directory);
    if (!$resolved || strncmp($resolved . DIRECTORY_SEPARATOR, $root . DIRECTORY_SEPARATOR, strlen($root . DIRECTORY_SEPARATOR)) !== 0) throw new RuntimeException('La carpeta privada del crédito no es válida.');
    return $resolved . DIRECTORY_SEPARATOR . $key;
}

/** Requisitos documentales de afiliación (catálogo `documento_afiliacion`). */
function affiliation_requirements(PDO $db, bool $includeInactive = false): array {
    $rows = $db->query('SELECT id,label,payload,active FROM configuration_catalog WHERE category="documento_afiliacion"' . ($includeInactive ? '' : ' AND active=1'))->fetchAll();
    $requirements = [];
    foreach ($rows as $row) {
        $payload = json_decode((string)$row['payload'], true) ?: [];
        $template = is_array($payload['template'] ?? null) ? $payload['template'] : null;
        $requirements[] = [
            'id' => (int)$row['id'],
            'label' => (string)$row['label'],
            'description' => (string)($payload['description'] ?? ''),
            'applies_to' => ($payload['applies_to'] ?? 'todos') === 'libranza' ? 'libranza' : 'todos',
            'sort' => (int)($payload['sort'] ?? 99),
            'active' => (int)$row['active'],
            'template' => $template ? ['name' => (string)($template['original_name'] ?? 'formato'), 'mime_type' => (string)($template['mime_type'] ?? ''), 'byte_size' => (int)($template['byte_size'] ?? 0)] : null,
        ];
    }
    usort($requirements, static fn(array $a, array $b): int => [$a['sort'], $a['label']] <=> [$b['sort'], $b['label']]);
    return $requirements;
}

function affiliation_received_ids($value): array {
    if (is_string($value)) $value = json_decode($value, true);
    $ids = [];
    foreach (is_array($value) ? $value : [] as $entry) { $id = (int)$entry; if ($id > 0) $ids[$id] = $id; }
    sort($ids);
    return array_values($ids);
}

/** Solo conserva identificadores de requisitos activos. */
function normalize_affiliation_documents(PDO $db, $value): array {
    $active = array_column(affiliation_requirements($db), 'id');
    return array_values(array_filter(affiliation_received_ids($value), static fn(int $id): bool => in_array($id, $active, true)));
}

/** Nombres de los requisitos obligatorios pendientes para una solicitud. */
function affiliation_missing_documents(PDO $db, array $request, ?array $requirements = null): array {
    $raw = $request['documents_checklist'] ?? null;
    // Solicitudes anteriores a la lista de requisitos que ya figuraban completas.
    if (($raw === null || $raw === '') && ($request['documents_status'] ?? '') === 'completos') return [];
    $received = affiliation_received_ids($raw);
    $missing = [];
    foreach ($requirements ?? affiliation_requirements($db) as $requirement) {
        if (!$requirement['active']) continue;
        if ($requirement['applies_to'] === 'libranza' && trim((string)($request['company_name'] ?? '')) === '') continue;
        if (!in_array($requirement['id'], $received, true)) $missing[] = $requirement['label'];
    }
    return $missing;
}

function affiliation_document_labels(PDO $db, array $ids): array {
    $labels = [];
    foreach (affiliation_requirements($db) as $requirement) if (in_array($requirement['id'], $ids, true)) $labels[] = $requirement['label'];
    return $labels;
}

function insert_affiliation_request(PDO $db, array $v, int $createdBy): int {
    $doc = substr(clean($v['document_number'] ?? ''), 0, 50); $company = substr(clean($v['company'] ?? ''), 0, 190);
    $received = normalize_affiliation_documents($db, $v['documents_received'] ?? []);
    $checklist = json_encode($received, JSON_THROW_ON_ERROR);
    $status = affiliation_missing_documents($db, ['company_name' => $company, 'documents_checklist' => $checklist]) ? 'pendientes' : 'completos';
    $extra = associate_extra_fields($v); assert_associate_complete($v, $extra);
    $q = $db->prepare('INSERT INTO affiliation_requests(document_number,first_name,last_name,email,phone,company_name,documents_status,documents_checklist,created_by,birth_date,address,job_title,profile_json) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)');
    $q->execute([$doc, substr(clean($v['first_name'] ?? ''), 0, 100), substr(clean($v['last_name'] ?? ''), 0, 100), substr(clean($v['email'] ?? ''), 0, 190), substr(clean($v['phone'] ?? ''), 0, 50), $company, $status, $checklist, $createdBy, $extra['birth_date'], $extra['address'], $extra['job_title'], $extra['profile_json']]);
    return (int)$db->lastInsertId();
}

function update_affiliation_documents(PDO $db, int $id, $received, int $userId): array {
    $q = $db->prepare('SELECT * FROM affiliation_requests WHERE id=? FOR UPDATE'); $q->execute([$id]); $request = $q->fetch();
    if (!$request || $request['status'] !== 'en_revision') throw new RuntimeException('Solo puedes actualizar documentos de solicitudes en revisión.');
    $ids = normalize_affiliation_documents($db, $received);
    $request['documents_checklist'] = json_encode($ids, JSON_THROW_ON_ERROR);
    $missing = affiliation_missing_documents($db, $request);
    $q = $db->prepare('UPDATE affiliation_requests SET documents_checklist=?,documents_status=? WHERE id=?');
    $q->execute([$request['documents_checklist'], $missing ? 'pendientes' : 'completos', $id]);
    audit($db, $userId, 'afiliacion', $id, 'documentos', $missing ? 'Faltan: ' . implode(', ', $missing) : 'Documentos completos');
    return $missing;
}

/** Campos del formato de afiliación (mismo listado que lib/associate-profile.ts). */
function associate_profile_spec(): array {
    $money = ['number', 0, 999999999999];
    return [
        'document_issue_place'=>['text',120],'document_issue_date'=>['date'],'birth_city'=>['text',120],'birth_country'=>['text',80],'residence_country'=>['text',80],
        'gender'=>['select',['F','M']],'marital_status'=>['select',['soltero','casado','union_libre','viudo','divorciado']],'children_count'=>['number',0,30],'dependents_count'=>['number',0,30],
        'education_level'=>['select',['ninguno','primaria','bachillerato','tecnologico','universitario','especializacion']],'professional_title'=>['text',150],
        'city'=>['text',120],'housing_type'=>['select',['propia','familiar','arrendada']],'residence_time'=>['text',60],'stratum'=>['select',['1','2','3','4','5','6']],'home_phone'=>['text',50],
        'instagram'=>['text',120],'facebook'=>['text',120],'x_twitter'=>['text',120],
        'contract_term'=>['select',['indefinido','fijo','labor_contratada']],'employer_tax_id'=>['text',50],'is_independent'=>['select',['si','no']],'economic_activity'=>['text',150],'monthly_income'=>$money,
        'admission_fee'=>$money,'mandatory_contribution_pct'=>['number',5,10],'programmed_savings'=>$money,
    ];
}

function profile_text($value, int $max): string {
    if (!is_scalar($value)) return '';
    return mb_substr(trim(preg_replace('/[\x00-\x1F\x7F]/u', ' ', (string)$value) ?? ''), 0, $max);
}

/** Limpia el perfil del formato de afiliación y valida beneficiarios. */
function normalize_associate_profile($input): array {
    if (is_string($input)) $input = json_decode($input, true);
    $source = is_array($input) ? $input : [];
    $profile = [];
    foreach (associate_profile_spec() as $key => $rule) {
        $raw = $source[$key] ?? null;
        if ($raw === null || trim((string)$raw) === '') continue;
        if ($rule[0] === 'select') { if (in_array((string)$raw, $rule[1], true)) $profile[$key] = (string)$raw; }
        elseif ($rule[0] === 'number') { $n = str_replace(',', '.', (string)$raw); if (is_numeric($n) && (float)$n >= $rule[1] && (float)$n <= $rule[2]) $profile[$key] = 0 + $n; }
        elseif ($rule[0] === 'date') { if (valid_iso_date($raw)) $profile[$key] = $raw; }
        else { $value = profile_text($raw, $rule[1]); if ($value !== '') $profile[$key] = $value; }
    }
    $savings = []; $total = 0.0;
    foreach (array_slice(is_array($source['savings_beneficiaries'] ?? null) ? $source['savings_beneficiaries'] : [], 0, 3) as $row) {
        if (!is_array($row)) continue; $name = profile_text($row['name'] ?? '', 160); if ($name === '') continue;
        $pct = is_numeric($row['percentage'] ?? null) && (float)$row['percentage'] > 0 && (float)$row['percentage'] <= 100 ? 0 + $row['percentage'] : null; $total += (float)$pct;
        $savings[] = ['name' => $name, 'document' => profile_text($row['document'] ?? '', 50), 'relationship' => profile_text($row['relationship'] ?? '', 60), 'percentage' => $pct];
    }
    if ($total > 100) throw new RuntimeException('Los porcentajes de los beneficiarios de ahorros y aportes suman más de 100%.');
    if ($savings) $profile['savings_beneficiaries'] = $savings;
    $activities = [];
    foreach (array_slice(is_array($source['activity_beneficiaries'] ?? null) ? $source['activity_beneficiaries'] : [], 0, 3) as $row) {
        if (!is_array($row)) continue; $name = profile_text($row['name'] ?? '', 160); if ($name === '') continue;
        $activities[] = ['name' => $name, 'document' => profile_text($row['document'] ?? '', 50), 'relationship' => profile_text($row['relationship'] ?? '', 60), 'birth_date' => valid_iso_date($row['birth_date'] ?? null) ? $row['birth_date'] : ''];
    }
    if ($activities) $profile['activity_beneficiaries'] = $activities;
    return $profile;
}

/** Datos del formato que viven en columnas propias (cumpleaños, dirección, cargo, ingreso). */
function associate_extra_fields(array $v): array {
    $birth = $v['birthDate'] ?? $v['birth_date'] ?? '';
    $affiliation = $v['affiliationDate'] ?? $v['affiliation_date'] ?? '';
    if ($birth !== '' && $birth !== null && !valid_iso_date($birth)) throw new RuntimeException('La fecha de nacimiento no es válida.');
    if ($birth && $birth > date('Y-m-d')) throw new RuntimeException('La fecha de nacimiento no puede ser futura.');
    if ($affiliation !== '' && $affiliation !== null && !valid_iso_date($affiliation)) throw new RuntimeException('La fecha de ingreso al fondo no es válida.');
    if ($affiliation && $affiliation > date('Y-m-d')) throw new RuntimeException('La fecha de ingreso al fondo no puede ser futura.');
    $profile = normalize_associate_profile($v['profile'] ?? []);
    return [
        'birth_date' => $birth ?: null,
        'address' => profile_text($v['address'] ?? '', 255) ?: null,
        'job_title' => profile_text($v['jobTitle'] ?? $v['job_title'] ?? '', 150) ?: null,
        'affiliation_date' => $affiliation ?: null,
        'profile_json' => $profile ? json_encode($profile, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) : null,
    ];
}

/**
 * Gerencia exige todo el formato al registrar un asociado o una afiliación nueva
 * (mismas excepciones que missingRequiredData() en lib/associate-profile.ts).
 */
function associate_required_missing(array $v, array $extra): array {
    $profile = $extra['profile_json'] ? (json_decode($extra['profile_json'], true) ?: []) : [];
    $has = static fn($value): bool => $value !== null && trim((string)$value) !== '';
    $independent = ($profile['is_independent'] ?? '') === 'si';
    $missing = [];
    if (!$extra['birth_date']) $missing[] = 'fecha de nacimiento';
    if (!$extra['address']) $missing[] = 'dirección de residencia';
    if (!$has($v['email'] ?? null)) $missing[] = 'correo electrónico';
    if (!$has($v['phone'] ?? null)) $missing[] = 'celular';
    if (!$independent && !$extra['job_title']) $missing[] = 'cargo actual';
    $labels = ['document_issue_place'=>'lugar de expedición','document_issue_date'=>'fecha de expedición','birth_city'=>'ciudad de nacimiento','birth_country'=>'país de nacimiento','residence_country'=>'país de residencia','gender'=>'sexo','marital_status'=>'estado civil','children_count'=>'número de hijos','dependents_count'=>'personas a cargo','education_level'=>'nivel de estudios','professional_title'=>'título profesional','city'=>'ciudad','housing_type'=>'vivienda','residence_time'=>'tiempo en la residencia','stratum'=>'estrato','contract_term'=>'término del contrato','employer_tax_id'=>'NIT o C.C. del contratista','is_independent'=>'si es independiente','economic_activity'=>'actividad económica','monthly_income'=>'ingresos','admission_fee'=>'cuota de admisión','mandatory_contribution_pct'=>'cuota obligatoria','programmed_savings'=>'ahorro programado'];
    foreach ($labels as $key => $label) {
        if ($key === 'professional_title' && !in_array($profile['education_level'] ?? '', ['tecnologico','universitario','especializacion'], true)) continue;
        if (in_array($key, ['contract_term','employer_tax_id'], true) && $independent) continue;
        if ($key === 'economic_activity' && !$independent) continue;
        if (!array_key_exists($key, $profile) || !$has($profile[$key])) $missing[] = $label;
    }
    if (!$has($profile['instagram'] ?? null) && !$has($profile['facebook'] ?? null) && !$has($profile['x_twitter'] ?? null)) $missing[] = 'al menos una red social';
    $savings = $profile['savings_beneficiaries'] ?? [];
    if (!$savings) $missing[] = 'beneficiario de ahorros y aportes';
    else { $total = 0.0; foreach ($savings as $row) { if (($row['percentage'] ?? null) === null) { $missing[] = 'porcentaje de cada beneficiario'; $total = 100; break; } $total += (float)$row['percentage']; } if (abs($total - 100) > 0.01) $missing[] = 'porcentajes de beneficiarios que sumen 100%'; }
    return $missing;
}

function assert_associate_complete(array $v, array $extra): void {
    $missing = associate_required_missing($v, $extra);
    if ($missing) throw new RuntimeException('Faltan datos obligatorios del formato de afiliación: ' . implode(', ', array_slice($missing, 0, 8)) . (count($missing) > 8 ? ' y ' . (count($missing) - 8) . ' más' : '') . '.');
}

/** Datos de la cuenta bancaria donde se consigna el desembolso del crédito. */
function credit_disbursement_account(array $v): array {
    $bank = profile_text($v['disbursement_bank'] ?? '', 80); $type = (string)($v['disbursement_account_type'] ?? ''); $number = preg_replace('/[^0-9A-Za-z-]/', '', (string)($v['disbursement_account_number'] ?? ''));
    if ($type !== '' && !in_array($type, ['ahorros','corriente','billetera'], true)) throw new RuntimeException('Selecciona un tipo de cuenta válido.');
    if (($bank !== '' || $number !== '' || $type !== '') && ($bank === '' || $number === '' || $type === '')) throw new RuntimeException('Completa banco, tipo y número de la cuenta de destino.');
    if (strlen($number) > 40) throw new RuntimeException('El número de cuenta es demasiado largo.');
    if (($v['payment_method'] ?? '') === 'transferencia' || ($v['payment_method'] ?? '') === 'consignacion') { if ($number === '') throw new RuntimeException('Para pagar por transferencia o consignación registra la cuenta de destino del crédito.'); }
    // El asociado puede pedir que se gire a la cuenta de otra persona: se registra el titular.
    $thirdParty = ($v['disbursement_owner'] ?? '') === 'tercero' && $number !== '';
    $holder = $thirdParty ? profile_text($v['disbursement_holder_name'] ?? '', 160) : ''; $holderDocument = $thirdParty ? profile_text($v['disbursement_holder_document'] ?? '', 50) : '';
    if ($thirdParty && ($holder === '' || $holderDocument === '')) throw new RuntimeException('Si la cuenta es de otra persona, registra el nombre y el documento del titular.');
    return ['disbursement_bank' => $bank ?: null, 'disbursement_account_type' => $type ?: null, 'disbursement_account_number' => $number ?: null, 'disbursement_holder_name' => $holder ?: null, 'disbursement_holder_document' => $holderDocument ?: null];
}

/** Datos de una empresa con convenio de libranza. */
function company_fields(array $v): array {
    $email = profile_text($v['contact_email'] ?? '', 190);
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) throw new RuntimeException('El correo de contacto no es válido.');
    $name = profile_text($v['company_name'] ?? $v['name'] ?? '', 190);
    if ($name === '') throw new RuntimeException('El nombre de la empresa es obligatorio.');
    return ['name' => $name, 'tax_id' => profile_text($v['tax_id'] ?? '', 50) ?: null, 'contact_name' => profile_text($v['contact_name'] ?? '', 160) ?: null, 'contact_email' => $email ?: null,
        'address' => profile_text($v['address'] ?? '', 255) ?: null, 'city' => profile_text($v['city'] ?? '', 120) ?: null, 'phone' => profile_text($v['phone'] ?? '', 50) ?: null,
        'legal_rep_name' => profile_text($v['legal_rep_name'] ?? '', 160) ?: null, 'legal_rep_document' => profile_text($v['legal_rep_document'] ?? '', 50) ?: null];
}

/** Marca un requisito como recibido cuando se custodia su escaneo firmado. */
function mark_affiliation_document_received(PDO $db, int $affiliationId, int $requirementId, int $userId): ?array {
    $q = $db->prepare('SELECT status,documents_checklist FROM affiliation_requests WHERE id=?'); $q->execute([$affiliationId]); $request = $q->fetch();
    if (!$request || $request['status'] !== 'en_revision') return null;
    $ids = affiliation_received_ids($request['documents_checklist'] ?? null); $ids[] = $requirementId;
    return update_affiliation_documents($db, $affiliationId, $ids, $userId);
}

function verify_csrf(): void {
    start_session();
    $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if (!is_string($token) || !isset($_SESSION['csrf']) || !hash_equals($_SESSION['csrf'], $token)) {
        json_response(['error' => 'Solicitud no válida.'], 419);
    }
}

function audit(PDO $db, int $userId, string $entity, int $entityId, string $action, string $detail = ''): void {
    $stmt = $db->prepare('INSERT INTO audit_log (user_id, entity, entity_id, action, detail, ip_address) VALUES (?, ?, ?, ?, ?, ?)');
    $stmt->execute([$userId, $entity, $entityId, $action, $detail, substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45)]);
}

function apply_approved_change(PDO $db, int $requesterId, int $reviewerId, string $operation, array $v): array {
    switch ($operation) {
        case 'associate_charge_create':
        case 'associate_benefit_create':
            $v=validate_associate_entry($db,$operation,$v);
            if ($operation==='associate_charge_create') {
                $q=$db->prepare('INSERT INTO associate_charges(associate_id,frequency,due_date,description,amount,created_by) VALUES(?,?,?,?,?,?)');
                $q->execute([$v['associate_id'],$v['frequency'],$v['due_date'],$v['description'],$v['amount'],$requesterId]);
            } else {
                $q=$db->prepare('INSERT INTO associate_benefits(associate_id,catalog_id,entry_type,used_on,description,amount,created_by) VALUES(?,?,?,?,?,?,?)');
                $q->execute([$v['associate_id'],$v['catalog_id'],$v['entry_type'],$v['used_on'],$v['description'],$v['amount'],$requesterId]);
            }
            $id=(int)$db->lastInsertId();audit($db,$reviewerId,$operation,$id,'registrar',$v['description']);return ['id'=>$id];
        case 'associate_charge_status':
            $id=(int)($v['id']??0);$status=clean($v['status']??'');
            if(!in_array($status,['pagado','anulado'],true))throw new RuntimeException('Estado inválido.');
            $q=$db->prepare('UPDATE associate_charges SET status=? WHERE id=? AND status="pendiente"');$q->execute([$status,$id]);
            if(!$q->rowCount())throw new RuntimeException('El cobro ya fue atendido o no existe.');
            audit($db,$reviewerId,'cobro_individual',$id,$status,'');return ['id'=>$id];
        case 'credit_terms':
            $terms=credit_terms($v);$id=(int)($v['id']??0);
            $q=$db->prepare('SELECT id FROM credit_applications WHERE id=? FOR UPDATE');$q->execute([$id]);if(!$q->fetchColumn())throw new RuntimeException('El crédito no existe.');
            $q=$db->prepare('UPDATE credit_applications SET payment_method=?,priority=? WHERE id=?');$q->execute([$terms['payment_method'],$terms['priority'],$id]);
            if(array_key_exists('disbursement_account_number',$v)){$account=credit_disbursement_account($v);$q=$db->prepare('UPDATE credit_applications SET disbursement_bank=?,disbursement_account_type=?,disbursement_account_number=?,disbursement_holder_name=?,disbursement_holder_document=? WHERE id=?');$q->execute([...array_values($account),$id]);}
            audit($db,$reviewerId,'credito',$id,'actualizar','Forma de pago y prioridad');return ['id'=>$id];
        case 'credit_form_data':
            $id=(int)($v['id']??0);$data=credit_form_data($db,$v);
            $q=$db->prepare('UPDATE credit_applications SET payment_frequency=?,guarantee_fee=?,bureau_fee=?,cosigners_json=? WHERE id=?');$q->execute([$data['payment_frequency'],$data['guarantee_fee'],$data['bureau_fee'],$data['cosigners_json'],$id]);
            audit($db,$reviewerId,'credito',$id,'actualizar','Costos y codeudores');return ['id'=>$id];
        case 'company_create':
            $c=company_fields($v);$q=$db->prepare('INSERT INTO companies(name,tax_id,contact_name,contact_email,address,city,phone,legal_rep_name,legal_rep_document) VALUES(?,?,?,?,?,?,?,?,?)');$q->execute(array_values($c));$id=(int)$db->lastInsertId();audit($db,$reviewerId,'empresa',$id,'crear_aprobado',$c['name']);return ['entity'=>'empresa','id'=>$id];
        case 'company_update':
            $id=(int)($v['id']??0);$c=company_fields($v);$q=$db->prepare('SELECT id FROM companies WHERE id=? FOR UPDATE');$q->execute([$id]);if(!$q->fetchColumn())throw new RuntimeException('La empresa no existe.');
            $q=$db->prepare('UPDATE companies SET name=?,tax_id=?,contact_name=?,contact_email=?,address=?,city=?,phone=?,legal_rep_name=?,legal_rep_document=? WHERE id=?');$q->execute([...array_values($c),$id]);audit($db,$reviewerId,'empresa',$id,'actualizar_aprobado',$c['name']);return ['entity'=>'empresa','id'=>$id];
        case 'associate_create':
            $first = clean($v['firstName'] ?? ''); $last = clean($v['lastName'] ?? ''); $document = clean($v['documentNumber'] ?? '');
            if (!$first || !$last || !$document) throw new RuntimeException('Datos del asociado incompletos.');
            $companyId = null; $companyName = clean($v['company'] ?? '');
            if ($companyName !== '') {
                $q = $db->prepare('SELECT id FROM companies WHERE name=? LIMIT 1'); $q->execute([$companyName]); $companyId = $q->fetchColumn();
                if (!$companyId) { $q = $db->prepare('INSERT INTO companies(name) VALUES (?)'); $q->execute([$companyName]); $companyId = (int) $db->lastInsertId(); }
            }
            $extra = associate_extra_fields($v); assert_associate_complete($v, $extra);
            $q = $db->prepare('INSERT INTO associates(document_type,document_number,first_name,last_name,email,phone,company_id,status,birth_date,address,job_title,affiliation_date,profile_json) VALUES(?,?,?,?,?,?,?,"activo",?,?,?,?,?)');
            $q->execute([clean($v['documentType'] ?? '') ?: 'CC', $document, $first, $last, clean($v['email'] ?? '') ?: null, clean($v['phone'] ?? '') ?: null, $companyId ?: null, $extra['birth_date'], $extra['address'], $extra['job_title'], $extra['affiliation_date'] ?? date('Y-m-d'), $extra['profile_json']]);
            $id = (int) $db->lastInsertId();
            $q = $db->prepare('INSERT INTO associate_events(associate_id,event_type,title,description,created_by) VALUES (?,"registro","Registro aprobado","El registro fue revisado y aprobado por la Superadmin.",?)'); $q->execute([$id, $reviewerId]);
            audit($db, $reviewerId, 'asociado', $id, 'crear_aprobado', $document); return ['entity' => 'asociado', 'id' => $id];
        case 'associate_update':
            $id=(int)($v['id']??0);$first=clean($v['firstName']??'');$last=clean($v['lastName']??'');$document=clean($v['documentNumber']??'');if(!$id||!$first||!$last||!$document)throw new RuntimeException('Datos del asociado incompletos.');
            $companyId=null;$companyName=clean($v['company']??'');if($companyName!==''){$q=$db->prepare('SELECT id FROM companies WHERE name=? LIMIT 1');$q->execute([$companyName]);$companyId=$q->fetchColumn();if(!$companyId){$q=$db->prepare('INSERT INTO companies(name) VALUES(?)');$q->execute([$companyName]);$companyId=(int)$db->lastInsertId();}}
            $extra=associate_extra_fields($v);$q=$db->prepare('UPDATE associates SET document_type=?,document_number=?,first_name=?,last_name=?,email=?,phone=?,company_id=?,birth_date=?,address=?,job_title=?,affiliation_date=COALESCE(?,affiliation_date),profile_json=? WHERE id=?');$q->execute([clean($v['documentType']??'')?:'CC',$document,$first,$last,clean($v['email']??'')?:null,clean($v['phone']??'')?:null,$companyId?:null,$extra['birth_date'],$extra['address'],$extra['job_title'],$extra['affiliation_date'],$extra['profile_json'],$id]);if(!$q->rowCount()&&!$db->query('SELECT id FROM associates WHERE id='.(int)$id)->fetchColumn())throw new RuntimeException('El asociado no existe.');
            $q=$db->prepare('INSERT INTO associate_events(associate_id,event_type,title,description,created_by) VALUES (? ,"actualizacion","Datos actualizados","La Superadmin aprobó la actualización de datos.",?)');$q->execute([$id,$reviewerId]);audit($db,$reviewerId,'asociado',$id,'actualizar_aprobado',$document);return ['entity'=>'asociado','id'=>$id];
        case 'associate_retire':
            $id=(int)($v['id']??0);if(!$id)throw new RuntimeException('El asociado no existe.');$q=$db->prepare('UPDATE associates SET status="retirado" WHERE id=? AND status="activo"');$q->execute([$id]);if(!$q->rowCount())throw new RuntimeException('El asociado ya fue retirado o no existe.');$q=$db->prepare('INSERT INTO associate_events(associate_id,event_type,title,description,created_by) VALUES (? ,"retiro","Asociado retirado","La Superadmin autorizó el retiro del asociado.",?)');$q->execute([$id,$reviewerId]);audit($db,$reviewerId,'asociado',$id,'retirar_aprobado','');return ['entity'=>'asociado','id'=>$id];
        case 'promissory_document_create':
            $id=(int)($v['document_id']??0);$q=$db->prepare('SELECT storage_key FROM promissory_documents WHERE id=? AND status="pendiente"');$q->execute([$id]);$key=$q->fetchColumn();if(!$key||!is_file(private_document_path((string)$key)))throw new RuntimeException('El archivo privado ya no está disponible para revisión.');$q=$db->prepare('UPDATE promissory_documents SET status="custodiado",reviewed_by=?,reviewed_at=NOW() WHERE id=? AND status="pendiente"');$q->execute([$reviewerId,$id]);if(!$q->rowCount())throw new RuntimeException('El documento ya fue atendido o no existe.');audit($db,$reviewerId,'documento_pagare',$id,'custodiar_aprobado',substr(clean($v['label']??''),0,120));return ['entity'=>'documento_pagare','id'=>$id];
        case 'promissory_document_delete':
            $id=(int)($v['document_id']??0);$q=$db->prepare('UPDATE promissory_documents SET status="retirado",reviewed_by=?,reviewed_at=NOW() WHERE id=? AND status="custodiado"');$q->execute([$reviewerId,$id]);if(!$q->rowCount())throw new RuntimeException('El documento ya fue retirado o no existe.');audit($db,$reviewerId,'documento_pagare',$id,'retirar_aprobado',substr(clean($v['label']??''),0,120));return ['entity'=>'documento_pagare','id'=>$id];
        case 'credit_document_create':
            $id=(int)($v['document_id']??0);$q=$db->prepare('SELECT d.storage_key,c.associate_id,c.id AS credit_id FROM credit_documents d JOIN credit_applications c ON c.id=d.credit_application_id WHERE d.id=? AND d.status="pendiente"');$q->execute([$id]);$document=$q->fetch();if(!$document||!is_file(private_credit_document_path((int)$document['associate_id'],(int)$document['credit_id'],(string)$document['storage_key'])))throw new RuntimeException('El soporte privado ya no está disponible para revisión.');$q=$db->prepare('UPDATE credit_documents SET status="custodiado",reviewed_by=?,reviewed_at=NOW() WHERE id=? AND status="pendiente"');$q->execute([$reviewerId,$id]);if(!$q->rowCount())throw new RuntimeException('El soporte ya fue atendido o no existe.');audit($db,$reviewerId,'documento_credito',$id,'custodiar_aprobado',substr(clean($v['label']??''),0,80));return ['entity'=>'documento_credito','id'=>$id];
        case 'credit_document_delete':
            $id=(int)($v['document_id']??0);$q=$db->prepare('UPDATE credit_documents SET status="retirado",reviewed_by=?,reviewed_at=NOW() WHERE id=? AND status="custodiado"');$q->execute([$reviewerId,$id]);if(!$q->rowCount())throw new RuntimeException('El soporte ya fue retirado o no existe.');audit($db,$reviewerId,'documento_credito',$id,'retirar_aprobado',substr(clean($v['label']??''),0,80));return ['entity'=>'documento_credito','id'=>$id];
        case 'savings_transaction':
            $associate = (int) ($v['associate_id'] ?? 0); $product = (int) ($v['product_id'] ?? 0); $amount = (float) ($v['amount'] ?? 0); $type = clean($v['movement_type'] ?? '');
            if (!$associate || !$product || $amount <= 0 || !in_array($type, ['aporte','retiro'], true)) throw new RuntimeException('Movimiento de ahorro inválido.');
            require_core_product($db, $product, 'ahorro');
            $balance = active_savings_components($db, $associate, true);
            if ($type === 'retiro' && $amount > $balance['vista']) throw new RuntimeException('El retiro supera el saldo disponible a la vista. Los aportes del 70% no están disponibles para retiro inmediato.');
            $id = record_savings_transaction($db,$associate,$product,$type,$amount,clean($v['reference'] ?? ''),$requesterId); audit($db,$reviewerId,'ahorro',$id,'registrar_aprobado',$type); return ['entity'=>'ahorro','id'=>$id];
        case 'credit_application':
            $associate = (int) ($v['associate_id'] ?? 0); $product = (int) ($v['product_id'] ?? 0); $amount = (float) ($v['amount'] ?? 0); $term = (int) ($v['term_months'] ?? 0); $channel=clean($v['credit_channel']??'');
            if (!$associate || !$product || $amount <= 0 || $term < 1 || $term > 60 || !in_array($channel,['libranza','independiente'],true)) throw new RuntimeException('Solicitud de crédito inválida.');
            require_core_product($db, $product, 'credito');
            $balance = active_savings_components($db, $associate, true);
            if ($amount > max(0,$balance['aportes']) * 5) throw new RuntimeException('El monto solicitado supera el cupo máximo de cinco veces los aportes.');
            // Preserve pending requests created before payment metadata was introduced.
            $terms=array_key_exists('payment_method',$v)?credit_terms($v):['payment_method'=>null,'priority'=>'normal'];
            // Solicitudes en cola antes de la cuenta de destino conservan su "destino" en texto.
            $account=array_key_exists('disbursement_account_number',$v)?credit_disbursement_account($v):['disbursement_bank'=>null,'disbursement_account_type'=>null,'disbursement_account_number'=>null,'disbursement_holder_name'=>null,'disbursement_holder_document'=>null];
            $q = $db->prepare('INSERT INTO credit_applications(associate_id,product_id,requested_amount,requested_term_months,purpose,credit_channel,payment_method,priority,created_by,disbursement_bank,disbursement_account_type,disbursement_account_number,disbursement_holder_name,disbursement_holder_document) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?)'); $q->execute([$associate,$product,$amount,$term,substr(clean($v['purpose'] ?? ''),0,255),$channel,$terms['payment_method'],$terms['priority'],$requesterId,...array_values($account)]);
            $id = (int) $db->lastInsertId(); audit($db,$reviewerId,'credito',$id,'solicitar_aprobado','Solicitud'); return ['entity'=>'credito','id'=>$id];
        case 'credit_decision':
            $id=(int)($v['id']??0); $status=clean($v['status']??''); if (!$id || !in_array($status,['aprobada','rechazada'],true)) throw new RuntimeException('Decisión de crédito inválida.');
            $q=$db->prepare('SELECT associate_id,requested_amount,requested_term_months,credit_channel FROM credit_applications WHERE id=? AND status="en_revision" FOR UPDATE');$q->execute([$id]);$application=$q->fetch();if(!$application)throw new RuntimeException('La solicitud ya fue procesada.');$multiplier=(int)($v['multiplier']??0);$monthly=null;$cosigners=null;if($status==='aprobada'){
                $requiredLabels=$application['credit_channel']==='libranza'?['desprendible_1','desprendible_2','certificacion_laboral']:['declaracion_renta'];
                $q=$db->prepare('SELECT label FROM credit_documents WHERE credit_application_id=? AND status="custodiado"');$q->execute([$id]);$available=$q->fetchAll(PDO::FETCH_COLUMN);$missing=array_values(array_diff($requiredLabels,$available));if($missing)throw new RuntimeException('No se puede aprobar: faltan documentos custodiados del expediente de crédito.');
                if($application['credit_channel']==='independiente'){$cosigners=(int)($v['required_cosigners']??0);if(!in_array($cosigners,[1,2],true))throw new RuntimeException('Define si esta solicitud independiente requiere uno o dos codeudores.');}
                if(!in_array($multiplier,[3,4,5],true))throw new RuntimeException('Selecciona el cupo aprobado: 3, 4 o 5 veces los aportes.');$balance=active_savings_components($db,(int)$application['associate_id'],true);$base=max(0,$balance['aportes']);if((float)$application['requested_amount']>$base*$multiplier)throw new RuntimeException('El monto solicitado supera el cupo del multiplicador elegido.');$term=(int)$application['requested_term_months'];$principal=(float)$application['requested_amount'];$monthly=$principal*.02/(1-pow(1.02,-$term));}
            $q=$db->prepare('UPDATE credit_applications SET status=?,reviewed_by=?,reviewed_at=NOW(),decision_note=?,approved_multiplier=?,monthly_installment=?,required_cosigners=? WHERE id=? AND status="en_revision"');$q->execute([$status,$reviewerId,substr(clean($v['note']??''),0,255),$status==='aprobada'?$multiplier:null,$monthly,$cosigners,$id]);if(!$q->rowCount())throw new RuntimeException('La solicitud ya fue procesada.');
            audit($db,$reviewerId,'credito',$id,$status,$status==='aprobada'?'Multiplicador x'.$multiplier.' · Cuota '.number_format((float)$monthly,2,'.',''):'Solicitud rechazada'); return ['entity'=>'credito','id'=>$id,'monthly_installment'=>$monthly];
        case 'credit_disbursement':
            $id=(int)($v['id']??0);$disbursedOn=clean($v['disbursed_on']??'');$firstDueDate=clean($v['first_due_date']??'');
            if(!$id||!valid_iso_date($disbursedOn)||!valid_iso_date($firstDueDate)||$firstDueDate<=$disbursedOn)throw new RuntimeException('Indica la fecha real del desembolso y una primera cuota posterior.');
            $q=$db->prepare('SELECT requested_amount,requested_term_months,monthly_installment FROM credit_applications WHERE id=? AND status="aprobada" FOR UPDATE');$q->execute([$id]);$credit=$q->fetch();if(!$credit||!$credit['monthly_installment'])throw new RuntimeException('Solo se puede desembolsar un crédito aprobado con cuota calculada.');
            $q=$db->prepare('UPDATE credit_applications SET status="desembolsada",disbursed_on=?,first_due_date=? WHERE id=? AND status="aprobada"');$q->execute([$disbursedOn,$firstDueDate,$id]);if(!$q->rowCount())throw new RuntimeException('El crédito ya fue desembolsado o cambió de estado.');
            create_credit_installments($db,$id,(float)$credit['requested_amount'],(int)$credit['requested_term_months'],(float)$credit['monthly_installment'],$firstDueDate);
            audit($db,$reviewerId,'credito',$id,'desembolsar',$disbursedOn.' · primera cuota '.$firstDueDate);return ['entity'=>'credito','id'=>$id];
        case 'affiliation_create':
            $doc=substr(clean($v['document_number']??''),0,50);$first=substr(clean($v['first_name']??''),0,100);$last=substr(clean($v['last_name']??''),0,100);if(!$doc||!$first||!$last)throw new RuntimeException('Datos de afiliación incompletos.');
            $key=normalize_document_number($doc);$q=$db->query('SELECT document_number,status FROM associates');foreach($q->fetchAll() as $existing){if(normalize_document_number((string)$existing['document_number'])===$key&&$existing['status']!=='retirado')throw new RuntimeException('Esta persona ya está registrada en FEGCON y todavía no ha sido retirada.');}
            $q=$db->query('SELECT document_number FROM affiliation_requests WHERE status="en_revision"');foreach($q->fetchAll(PDO::FETCH_COLUMN) as $existing){if(normalize_document_number((string)$existing)===$key)throw new RuntimeException('Ya existe una solicitud pendiente para este documento.');}
            $id=insert_affiliation_request($db,$v,$requesterId);audit($db,$reviewerId,'afiliacion',$id,'crear_aprobado',$doc);return ['entity'=>'afiliacion','id'=>$id];
        case 'affiliation_documents':
            $id=(int)($v['id']??0);if(!$id)throw new RuntimeException('Selecciona la solicitud de afiliación.');update_affiliation_documents($db,$id,$v['documents_received']??[],$reviewerId);return ['entity'=>'afiliacion','id'=>$id];
        case 'affiliation_document_file_create':
            $id=(int)($v['document_id']??0);$q=$db->prepare('SELECT storage_key,affiliation_request_id,requirement_id FROM affiliation_document_files WHERE id=? AND status="pendiente"');$q->execute([$id]);$file=$q->fetch();if(!$file||!is_file(private_document_path((string)$file['storage_key'])))throw new RuntimeException('El escaneo privado ya no está disponible para revisión.');$q=$db->prepare('UPDATE affiliation_document_files SET status="custodiado",reviewed_by=?,reviewed_at=NOW() WHERE id=? AND status="pendiente"');$q->execute([$reviewerId,$id]);if(!$q->rowCount())throw new RuntimeException('El escaneo ya fue atendido o no existe.');mark_affiliation_document_received($db,(int)$file['affiliation_request_id'],(int)$file['requirement_id'],$reviewerId);audit($db,$reviewerId,'documento_afiliacion',$id,'custodiar_aprobado',substr(clean($v['label']??''),0,120));return ['entity'=>'documento_afiliacion','id'=>$id];
        case 'affiliation_decision':
            $id=(int)($v['id']??0);$status=clean($v['status']??'');if(!$id||!in_array($status,['aprobada','rechazada'],true))throw new RuntimeException('Decisión de afiliación inválida.');
            $q=$db->prepare('SELECT * FROM affiliation_requests WHERE id=? FOR UPDATE');$q->execute([$id]);$r=$q->fetch();if(!$r||$r['status']!=='en_revision')throw new RuntimeException('La solicitud ya fue procesada.');
            if($status==='aprobada'){
                $missingDocuments=affiliation_missing_documents($db,$r);if($missingDocuments)throw new RuntimeException('No se puede aprobar: faltan documentos obligatorios ('.implode(', ',$missingDocuments).'). Márcalos como recibidos antes de aprobar.');
                $key=normalize_document_number((string)$r['document_number']);$existingAssociate=null;$q=$db->query('SELECT * FROM associates');foreach($q->fetchAll() as $candidate){if(normalize_document_number((string)$candidate['document_number'])===$key){$existingAssociate=$candidate;break;}}
                if($existingAssociate&&$existingAssociate['status']!=='retirado')throw new RuntimeException('No se puede aprobar: la persona todavía figura como asociada.');
                $companyId=null;if($r['company_name']){$q=$db->prepare('SELECT id FROM companies WHERE name=?');$q->execute([$r['company_name']]);$companyId=$q->fetchColumn();if(!$companyId){$q=$db->prepare('INSERT INTO companies(name) VALUES(?)');$q->execute([$r['company_name']]);$companyId=(int)$db->lastInsertId();}}
                if($existingAssociate){$associateId=(int)$existingAssociate['id'];$q=$db->prepare('UPDATE associates SET document_number=?,first_name=?,last_name=?,email=?,phone=?,company_id=?,status="activo",affiliation_date=CURDATE() WHERE id=? AND status="retirado"');$q->execute([$r['document_number'],$r['first_name'],$r['last_name'],$r['email']?:null,$r['phone']?:null,$companyId?:null,$associateId]);if(!$q->rowCount())throw new RuntimeException('No se pudo reactivar el registro del asociado.');$q=$db->prepare('INSERT INTO associate_events(associate_id,event_type,title,description,created_by) VALUES(?,"reingreso","Asociado reingresado","Reingresó mediante una nueva afiliación aprobada. El historial anterior se conservó.",?)');$q->execute([$associateId,$reviewerId]);}
                else{$q=$db->prepare('INSERT INTO associates(document_number,first_name,last_name,email,phone,company_id,status,affiliation_date) VALUES(?,?,?,?,?,? ,"activo",CURDATE())');$q->execute([$r['document_number'],$r['first_name'],$r['last_name'],$r['email']?:null,$r['phone']?:null,$companyId?:null]);$associateId=(int)$db->lastInsertId();$q=$db->prepare('INSERT INTO associate_events(associate_id,event_type,title,description,created_by) VALUES(?,"registro","Registro aprobado","El registro fue revisado y aprobado.",?)');$q->execute([$associateId,$reviewerId]);}
                $q=$db->prepare('UPDATE associates SET birth_date=COALESCE(?,birth_date),address=COALESCE(?,address),job_title=COALESCE(?,job_title),profile_json=COALESCE(?,profile_json) WHERE id=?');$q->execute([$r['birth_date']??null,$r['address']??null,$r['job_title']??null,$r['profile_json']??null,$associateId]);
            }
            $q=$db->prepare('UPDATE affiliation_requests SET status=?,reviewed_by=?,reviewed_at=NOW() WHERE id=?');$q->execute([$status,$reviewerId,$id]);audit($db,$reviewerId,'afiliacion',$id,$status,'Decisión aprobada');return ['entity'=>'afiliacion','id'=>$id];
        case 'payment_create':
            $associate=(int)($v['associate_id']??0);$amount=(float)($v['amount']??0);$concept=substr(clean($v['concept']??''),0,150);if(!$associate||$amount<=0||!$concept)throw new RuntimeException('Datos de pago incompletos.');
            $installmentId=(int)($v['credit_installment_id']??0);if($installmentId){$q=$db->prepare('SELECT i.total_amount,i.paid_amount,i.status,c.associate_id FROM credit_installments i JOIN credit_applications c ON c.id=i.credit_application_id WHERE i.id=? AND c.status="desembolsada" FOR UPDATE');$q->execute([$installmentId]);$installment=$q->fetch();if(!$installment||(int)$installment['associate_id']!==$associate||$installment['status']!=='pendiente')throw new RuntimeException('La cuota ya fue pagada o no pertenece a este asociado.');$remaining=round((float)$installment['total_amount']-(float)$installment['paid_amount'],2);if($amount>$remaining)throw new RuntimeException('El pago supera el saldo pendiente de esta cuota.');$paid=round((float)$installment['paid_amount']+$amount,2);$installmentStatus=$paid+0.001>=(float)$installment['total_amount']?'pagada':'pendiente';$q=$db->prepare('UPDATE credit_installments SET paid_amount=?,status=? WHERE id=?');$q->execute([$paid,$installmentStatus,$installmentId]);}
            $q=$db->prepare('INSERT INTO payments(associate_id,credit_installment_id,payment_method_id,concept,amount,reference,received_on,recorded_by) VALUES(?,?,?,?,?,?,?,?)');$q->execute([$associate,$installmentId?:null,(int)($v['payment_method_id']??0)?:null,$concept,$amount,substr(clean($v['reference']??''),0,100),clean($v['received_on']??'')?:date('Y-m-d'),$requesterId]);$id=(int)$db->lastInsertId();audit($db,$reviewerId,'pago',$id,'registrar_aprobado',$concept);return ['entity'=>'pago','id'=>$id];
        case 'payroll_collection_create':
            $company=(int)($v['company_id']??0);$date=clean($v['collection_date']??'');$parsed=DateTimeImmutable::createFromFormat('!Y-m-d',$date);$dateValid=$parsed&&$parsed->format('Y-m-d')===$date;$day=$dateValid?(int)$parsed->format('d'):0;if(!$company||!$dateValid||!in_array($day,[10,20],true))throw new RuntimeException('Selecciona una empresa y un día de cobro 10 o 20.');$q=$db->prepare('SELECT name FROM companies WHERE id=? AND active=1');$q->execute([$company]);$companyName=$q->fetchColumn();if(!$companyName)throw new RuntimeException('La empresa no existe o está inactiva.');$period=substr(clean($v['period_label']??($companyName.' · '.$date)),0,100);$q=$db->prepare('SELECT id FROM payroll_collections WHERE company_id=? AND collection_date=? LIMIT 1');$q->execute([$company,$date]);if($q->fetchColumn())throw new RuntimeException('Ya existe una relación para esta empresa y fecha.');$q=$db->prepare('INSERT INTO payroll_collections(company_id,collection_date,period_label,expected_amount,created_by) VALUES(?,?,?,?,?)');$q->execute([$company,$date,$period,0,$requesterId]);$id=(int)$db->lastInsertId();audit($db,$reviewerId,'cobro_nomina',$id,'crear_aprobado',$period);return ['entity'=>'cobro_nomina','id'=>$id];
        case 'payroll_item_create':
            $collection=(int)($v['payroll_collection_id']??0);$associate=(int)($v['associate_id']??0);$type=clean($v['charge_type']??'');$credit=(int)($v['credit_application_id']??0);$amount=(float)($v['amount']??0);$reference=substr(clean($v['reference']??''),0,190);if(!$collection||!$associate||!in_array($type,['aporte','cuota_credito','convenio'],true)||$amount<=0||!$reference)throw new RuntimeException('Completa asociado, tipo de cobro, concepto y valor.');$q=$db->prepare('SELECT c.company_id,c.status,a.company_id AS associate_company,a.status AS associate_status FROM payroll_collections c JOIN associates a ON a.id=? WHERE c.id=?');$q->execute([$associate,$collection]);$context=$q->fetch();if(!$context||$context['status']!=='borrador')throw new RuntimeException('La relación no existe o ya fue enviada.');if($context['associate_status']!=='activo')throw new RuntimeException('Solo puedes incluir asociados activos.');if((int)$context['company_id']!==(int)$context['associate_company'])throw new RuntimeException('El asociado no pertenece a la empresa de esta relación.');if($type==='cuota_credito'){$q=$db->prepare('SELECT monthly_installment FROM credit_applications WHERE id=? AND associate_id=? AND status IN ("aprobada","desembolsada")');$q->execute([$credit,$associate]);$installment=$q->fetchColumn();if($installment===false||$installment===null)throw new RuntimeException('Selecciona un crédito aprobado que tenga cuota mensual definida.');}else $credit=null;$q=$db->prepare('INSERT INTO payroll_collection_items(payroll_collection_id,associate_id,charge_type,credit_application_id,reference,amount,created_by) VALUES(?,?,?,?,?,?,?)');$q->execute([$collection,$associate,$type,$credit?:null,$reference,$amount,$requesterId]);$id=(int)$db->lastInsertId();$q=$db->prepare('UPDATE payroll_collections SET expected_amount=(SELECT COALESCE(SUM(amount),0) FROM payroll_collection_items WHERE payroll_collection_id=? AND status<>"anulado") WHERE id=?');$q->execute([$collection,$collection]);audit($db,$reviewerId,'cobro_nomina_detalle',$id,'crear_aprobado',$reference);return ['entity'=>'cobro_nomina_detalle','id'=>$id];
        case 'payroll_item_reconcile':
            $id=(int)($v['id']??0);$collected=(float)($v['collected_amount']??-1);if(!$id||$collected<0)throw new RuntimeException('Valor recaudado inválido.');$q=$db->prepare('SELECT i.amount,i.payroll_collection_id,i.status,c.status AS collection_status FROM payroll_collection_items i JOIN payroll_collections c ON c.id=i.payroll_collection_id WHERE i.id=? FOR UPDATE');$q->execute([$id]);$item=$q->fetch();if(!$item||$item['status']==='anulado'||$item['collection_status']!=='recibido')throw new RuntimeException('El recaudo solo se registra después de recibir la relación de la empresa.');if($collected>(float)$item['amount'])throw new RuntimeException('El recaudo no puede superar el valor cobrado.');$status=$collected>=(float)$item['amount']?'recaudado':'pendiente';$q=$db->prepare('UPDATE payroll_collection_items SET collected_amount=?,status=? WHERE id=?');$q->execute([$collected,$status,$id]);$q=$db->prepare('UPDATE payroll_collections SET collected_amount=(SELECT COALESCE(SUM(collected_amount),0) FROM payroll_collection_items WHERE payroll_collection_id=? AND status<>"anulado") WHERE id=?');$q->execute([(int)$item['payroll_collection_id'],(int)$item['payroll_collection_id']]);audit($db,$reviewerId,'cobro_nomina_detalle',$id,'conciliar',number_format($collected,2,'.',''));return ['entity'=>'cobro_nomina_detalle','id'=>$id];
        case 'payroll_item_void':
            $id=(int)($v['id']??0);if(!$id)throw new RuntimeException('Selecciona un concepto de la relación.');$q=$db->prepare('SELECT i.payroll_collection_id,i.status,c.status AS collection_status FROM payroll_collection_items i JOIN payroll_collections c ON c.id=i.payroll_collection_id WHERE i.id=? FOR UPDATE');$q->execute([$id]);$item=$q->fetch();if(!$item||$item['collection_status']!=='borrador'||$item['status']==='anulado')throw new RuntimeException('Solo puedes retirar conceptos activos de una relación en borrador.');$q=$db->prepare('UPDATE payroll_collection_items SET status="anulado" WHERE id=?');$q->execute([$id]);$collection=(int)$item['payroll_collection_id'];$q=$db->prepare('UPDATE payroll_collections SET expected_amount=(SELECT COALESCE(SUM(amount),0) FROM payroll_collection_items WHERE payroll_collection_id=? AND status<>"anulado"),collected_amount=(SELECT COALESCE(SUM(collected_amount),0) FROM payroll_collection_items WHERE payroll_collection_id=? AND status<>"anulado") WHERE id=?');$q->execute([$collection,$collection,$collection]);audit($db,$reviewerId,'cobro_nomina_detalle',$id,'anular','Concepto retirado del borrador');return ['entity'=>'cobro_nomina_detalle','id'=>$id];
        case 'payroll_collection_status':
            $id=(int)($v['id']??0);$status=clean($v['status']??'');if(!$id||!in_array($status,['enviado','recibido','conciliado'],true))throw new RuntimeException('Estado de relación inválido.');$q=$db->prepare('SELECT status FROM payroll_collections WHERE id=? FOR UPDATE');$q->execute([$id]);$current=$q->fetchColumn();$allowed=['borrador'=>'enviado','enviado'=>'recibido','recibido'=>'conciliado'];if(!$current||($allowed[$current]??'')!==$status)throw new RuntimeException('Completa cada etapa en orden antes de continuar.');if($status==='enviado'){$q=$db->prepare('SELECT COUNT(*) FROM payroll_collection_items WHERE payroll_collection_id=? AND status<>"anulado"');$q->execute([$id]);if((int)$q->fetchColumn()===0)throw new RuntimeException('Agrega al menos un concepto antes de enviar la relación.');}if($status==='conciliado'){$q=$db->prepare('SELECT COUNT(*) FROM payroll_collection_items WHERE payroll_collection_id=? AND status<>"anulado" AND collected_amount<amount');$q->execute([$id]);if((int)$q->fetchColumn()>0)throw new RuntimeException('Registra los recaudos pendientes antes de conciliar la relación.');}$q=$db->prepare('UPDATE payroll_collections SET status=? WHERE id=?');$q->execute([$status,$id]);audit($db,$reviewerId,'cobro_nomina',$id,$status,'Cambio de estado');return ['entity'=>'cobro_nomina','id'=>$id];
        case 'promissory_note_create':
            $associate=(int)($v['associate_id']??0);$credit=(int)($v['credit_application_id']??0);$number=substr(clean($v['note_number']??''),0,100);if(!$associate||!$credit||!$number)throw new RuntimeException('Asociado, crédito aprobado y número de pagaré son obligatorios.');$q=$db->prepare('SELECT id FROM credit_applications WHERE id=? AND associate_id=? AND status IN ("aprobada","desembolsada")');$q->execute([$credit,$associate]);if(!$q->fetchColumn())throw new RuntimeException('El crédito no corresponde al asociado o aún no ha sido aprobado.');$q=$db->prepare('INSERT INTO promissory_notes(associate_id,credit_application_id,note_number,status,notes,created_by) VALUES(?,?,?,?,?,?)');$q->execute([$associate,$credit,$number,'borrador',substr(clean($v['notes']??''),0,255),$requesterId]);$id=(int)$db->lastInsertId();audit($db,$reviewerId,'pagare',$id,'crear_aprobado',$number);return ['entity'=>'pagare','id'=>$id];
        case 'receivable_create':
            $associate=(int)($v['associate_id']??0);$amount=(float)($v['amount']??0);$ref=substr(clean($v['reference']??''),0,100);$date=clean($v['due_date']??'');if(!$associate||$amount<=0||!$ref||!$date)throw new RuntimeException('Datos de cartera incompletos.');$q=$db->prepare('INSERT INTO receivables(associate_id,reference,due_date,amount,created_by) VALUES(?,?,?,?,?)');$q->execute([$associate,$ref,$date,$amount,$requesterId]);$id=(int)$db->lastInsertId();audit($db,$reviewerId,'cartera',$id,'crear_aprobado',$ref);return ['entity'=>'cartera','id'=>$id];
        case 'catalog_item_create':
            $category=clean($v['category']??'');$label=substr(clean($v['label']??''),0,190);if($category!=='convenio'||!$label)throw new RuntimeException('Datos del convenio incompletos.');$payload=is_array($v['payload']??null)?$v['payload']:[];$q=$db->prepare('INSERT INTO configuration_catalog(category,label,payload,created_by) VALUES(?,?,?,?)');$q->execute([$category,$label,json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),$requesterId]);$id=(int)$db->lastInsertId();audit($db,$reviewerId,'convenio',$id,'crear_aprobado',$label);return ['entity'=>'convenio','id'=>$id];
        default: throw new RuntimeException('Tipo de cambio no autorizado.');
    }
}

/** Trusted query fragments only; the requested associate is always a bound parameter. */
function history_rows(PDO $db, string $selectSql, string $alias, string $orderSql): array {
    $associateId = (int) ($_GET['associate_id'] ?? 0);
    if ($associateId < 0) json_response(['error' => 'Selecciona un asociado válido.'], 422);
    $sql = $selectSql;
    $params = [];
    if ($associateId > 0) {
        $sql .= ' WHERE ' . $alias . '.associate_id=?';
        $params[] = $associateId;
    }
    $sql .= ' ORDER BY ' . $orderSql;
    // The operational feed remains bounded; an individual file reads that person's full history.
    if (!$associateId) $sql .= ' LIMIT 100';
    $statement = $db->prepare($sql);
    $statement->execute($params);
    return $statement->fetchAll();
}

/** Archivos con declaración de salud (Ley 1581 de 2012, art. 5). Mismos nombres que lib/promissory-documents.ts. */
function sensitive_promissory_label(string $label): bool {
    return in_array($label, ['Solicitud individual de seguro de vida grupo (AXA Colpatria)', 'Expediente completo (todos los formatos en un archivo)'], true);
}

/** Frecuencia, costos y codeudores que piden los formatos. Mismas reglas que lib/credit-form-data.ts. */
function credit_form_data(PDO $db, array $v): array {
    $q = $db->prepare('SELECT c.requested_amount,a.document_number FROM credit_applications c JOIN associates a ON a.id=c.associate_id WHERE c.id=?');
    $q->execute([(int)($v['id'] ?? 0)]); $credit = $q->fetch();
    if (!$credit) throw new RuntimeException('El crédito no existe.');
    $frequency = clean($v['payment_frequency'] ?? '');
    if (!in_array($frequency, ['', 'mensual', 'quincenal'], true)) throw new RuntimeException('Selecciona una frecuencia de descuento válida.');
    $fees = [];
    foreach (['guarantee_fee' => 'la garantía FRG', 'bureau_fee' => 'Datacrédito'] as $key => $label) {
        $raw = $v[$key] ?? null;
        if ($raw === null || (is_string($raw) && trim($raw) === '')) { $fees[$key] = null; continue; }
        if (!is_numeric($raw) || !is_finite((float)$raw) || (float)$raw < 0) throw new RuntimeException('El valor de ' . $label . ' debe ser cero o positivo.');
        $fees[$key] = round((float)$raw, 2);
    }
    if ((float)$fees['guarantee_fee'] + (float)$fees['bureau_fee'] >= (float)$credit['requested_amount']) throw new RuntimeException('Los costos no pueden igualar ni superar el valor del crédito.');
    $cosigners = []; $seen = [normalize_document_number((string)$credit['document_number'])];
    foreach (is_array($v['cosigners'] ?? null) ? $v['cosigners'] : [] as $entry) {
        if (!is_array($entry)) continue;
        $person = [];
        foreach (['name' => 160, 'document' => 50, 'phone' => 50, 'address' => 255, 'company' => 190, 'email' => 190] as $key => $max) $person[$key] = profile_text($entry[$key] ?? '', $max);
        if (implode('', $person) === '') continue;
        if ($person['name'] === '' || $person['document'] === '' || $person['phone'] === '' || $person['address'] === '') throw new RuntimeException('Completa nombre, cédula, teléfono y dirección de cada codeudor.');
        $documentKey = normalize_document_number($person['document']);
        if (in_array($documentKey, $seen, true)) throw new RuntimeException('El codeudor debe ser una persona distinta del asociado y del otro codeudor.');
        $seen[] = $documentKey; $cosigners[] = $person;
    }
    if (count($cosigners) > 2) throw new RuntimeException('El pagaré admite máximo dos codeudores.');
    return ['payment_frequency' => $frequency ?: null, 'guarantee_fee' => $fees['guarantee_fee'], 'bureau_fee' => $fees['bureau_fee'], 'cosigners_json' => $cosigners ? json_encode($cosigners, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) : null];
}

function credit_terms(array $v): array {
    $method=clean($v['payment_method']??'');$priority=clean($v['priority']??'normal');
    if(!in_array($method,['libranza','transferencia','efectivo','consignacion'],true)||!in_array($priority,['alta','normal','baja'],true))throw new RuntimeException('Selecciona una forma de pago y prioridad válidas.');
    return ['payment_method'=>$method,'priority'=>$priority];
}
function validate_associate_entry(PDO $db,string $operation,array $v): array {
    $a=(int)($v['associate_id']??0);$q=$db->prepare('SELECT id FROM associates WHERE id=? AND status="activo"');$q->execute([$a]);if(!$q->fetchColumn())throw new RuntimeException('Selecciona un asociado activo.');
    $description=substr(clean($v['description']??''),0,255);$amount=$v['amount']??null;
    if(!$description||!is_numeric($amount)||!is_finite((float)$amount)||(float)$amount<0||(float)$amount>999999999999.99)throw new RuntimeException('Indica una descripción y un valor válido.');
    $v['associate_id']=$a;$v['description']=$description;$v['amount']=round((float)$amount,2);
    if($operation==='associate_charge_create') {
        if(!in_array($v['frequency']??'', ['quincenal','mensual'],true)||!valid_iso_date(clean($v['due_date']??''))||$v['amount']<=0)throw new RuntimeException('Indica frecuencia, vencimiento y valor positivo.');
    } else {
        if(!in_array($v['entry_type']??'', ['convenio','compra','beneficio'],true)||!valid_iso_date(clean($v['used_on']??'')))throw new RuntimeException('Indica tipo y fecha de uso válidos.');
        $v['catalog_id']=(int)($v['catalog_id']??0)?:null;
        if($v['entry_type']==='convenio'&&!$v['catalog_id'])throw new RuntimeException('Selecciona el convenio utilizado.');
        if($v['catalog_id']){$q=$db->prepare('SELECT id FROM configuration_catalog WHERE id=? AND category="convenio" AND active=1');$q->execute([$v['catalog_id']]);if(!$q->fetchColumn())throw new RuntimeException('El convenio no está disponible.');}
    }
    return $v;
}
