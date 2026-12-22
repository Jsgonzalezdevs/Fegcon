<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

$action = clean($_GET['action'] ?? '');
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$db = db();
enforce_module_permission($db, $action, $method, $_GET);

if ($action === 'login' && $method === 'POST') {
    start_session();
    $now = time();
    if (isset($_SESSION['login_locked_until']) && $_SESSION['login_locked_until'] > $now) {
        json_response(['error' => 'Demasiados intentos. Intenta de nuevo en unos minutos.'], 429);
    }
    $input = body();
    $email = strtolower(clean($input['email'] ?? ''));
    $password = (string) ($input['password'] ?? '');
    $stmt = $db->prepare('SELECT id, full_name, email, role, password_hash FROM internal_users WHERE email = ? AND active = 1 LIMIT 1');
    $stmt->execute([$email]);
    $account = $stmt->fetch();
    if (!$account || !password_verify($password, $account['password_hash'])) {
        $_SESSION['login_attempts'] = (int) ($_SESSION['login_attempts'] ?? 0) + 1;
        if ($_SESSION['login_attempts'] >= 5) $_SESSION['login_locked_until'] = $now + 300;
        json_response(['error' => 'Correo o contraseña incorrectos.'], 401);
    }
    session_regenerate_id(true);
    $_SESSION['login_attempts'] = 0;
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
    $_SESSION['user'] = ['id' => (int) $account['id'], 'name' => $account['full_name'], 'email' => $account['email'], 'role' => $account['role']];
    audit($db, (int) $account['id'], 'sesion', (int) $account['id'], 'inicio');
    json_response(['user' => user(), 'csrf' => $_SESSION['csrf']]);
}

if ($action === 'logout' && $method === 'POST') {
    verify_csrf();
    $current = require_user();
    audit($db, $current['id'], 'sesion', $current['id'], 'cierre');
    $_SESSION = [];
    session_destroy();
    json_response(['ok' => true]);
}

if ($action === 'me' && $method === 'GET') {
    $current = user();
    if (!$current) json_response(['user' => null]);
    start_session();
    json_response(['user' => $current, 'csrf' => $_SESSION['csrf'] ?? '']);
}

if ($action === 'role-permissions' && $method === 'GET') {
    require_user(['superadmin']);
    json_response(['role' => 'supervisor', 'modules' => role_permission_defaults(), 'permissions' => role_permissions($db)]);
}

if ($action === 'role-permissions' && $method === 'POST') {
    $current = require_user(['superadmin']); verify_csrf(); $input = body();
    $allowed = role_permission_defaults(); $submitted = is_array($input['permissions'] ?? null) ? $input['permissions'] : [];
    $normalized = [];
    foreach ($allowed as $module => $capabilities) {
        $value = is_array($submitted[$module] ?? null) ? $submitted[$module] : [];
        $view = filter_var($value['view'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $manage = filter_var($value['manage'] ?? false, FILTER_VALIDATE_BOOLEAN) && $view && $capabilities['manage'];
        $normalized[$module] = ['view' => $view, 'manage' => $manage];
    }
    $save = $db->prepare('INSERT INTO app_settings(setting_key,setting_value,updated_by) VALUES("role_permissions",?,?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value),updated_by=VALUES(updated_by)');
    $save->execute([json_encode(['operador' => $normalized], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $current['id']]);
    audit($db, $current['id'], 'permisos', 0, 'actualizar', 'Permisos del perfil Supervisor');
    json_response(['ok' => true, 'permissions' => $normalized, 'message' => 'Permisos del perfil Supervisor actualizados.']);
}

if ($action === 'business-rules' && $method === 'GET') {
    require_user();
    $rates = $db->query('SELECT effective_month,rate_percent FROM monthly_usury_rates ORDER BY effective_month DESC')->fetchAll();
    $currentMonth = (new DateTimeImmutable('now', new DateTimeZone('America/Bogota')))->format('Y-m'); $currentRate = null;
    foreach ($rates as $rateRow) if ($rateRow['effective_month'] === $currentMonth) { $currentRate = (float) $rateRow['rate_percent']; break; }
    $storedCopy = $db->query('SELECT setting_value FROM app_settings WHERE setting_key="policy_copy"')->fetchColumn();
    $policyCopy = is_string($storedCopy) ? json_decode($storedCopy, true) : null;
    json_response(['rules' => [
        'policy_copy' => is_array($policyCopy) ? $policyCopy : null,
        'savings' => ['at_sight_percent' => 30, 'contributions_percent' => 70, 'at_sight_availability' => 'inmediata', 'credit_base' => 'aportes'],
        'credit' => ['product' => 'Libre inversión', 'fixed_monthly_rate_percent' => 2, 'interest_basis' => 'saldo pendiente', 'min_term_months' => 1, 'max_term_months' => 60, 'credit_multiplier_options' => [3,4,5], 'multiplier_decision' => 'superadmin_por_solicitud', 'payroll_requirements' => ['dos últimos desprendibles de pago', 'certificación laboral'], 'independent_requirements' => ['declaración de renta', 'un codeudor o dos según monto']],
        'late_interest' => ['formula' => 'capital_de_cuota × (tasa_de_usura_vigente ÷ 100) ÷ 360 × días_en_mora', 'day_basis' => 360, 'effective_month' => $currentMonth, 'usury_rate_percent' => $currentRate, 'history' => $rates],
        'collections' => ['associate_frequency' => ['quincenal','mensual'], 'channels' => ['WhatsApp'], 'payroll_days' => [10,20], 'concepts' => ['aportes','cuotas de crédito','convenios']],
        'documents' => ['approximate_count' => 7, 'custody' => 'FEGCON', 'storage' => 'carpeta digital por asociado', 'document_names_confirmed' => false],
        'permissions' => ['roles' => ['superadmin','operador'], 'operator_writes_require_approval' => true],
    ]]);
}

if ($action === 'business-rules' && $method === 'POST') {
    $current = require_user(['superadmin']); verify_csrf(); $v = body();
    $month = clean($v['effective_month'] ?? ''); $rate = $v['usury_rate_percent'] ?? null;
    if (!preg_match('/^\\d{4}-(0[1-9]|1[0-2])$/', $month) || !is_numeric($rate) || (float) $rate <= 0 || (float) $rate > 100) json_response(['error' => 'Indica el mes y la tasa de usura vigente aplicable.'], 422);
    $save = $db->prepare('INSERT INTO monthly_usury_rates(effective_month,rate_percent,updated_by) VALUES(?,?,?) ON DUPLICATE KEY UPDATE rate_percent=VALUES(rate_percent),updated_by=VALUES(updated_by)');
    $save->execute([$month, (float) $rate, $current['id']]);
    audit($db, $current['id'], 'regla_financiera', 0, 'actualizar', 'Tasa de usura vigente ' . $month);
    json_response(['ok' => true]);
}

if ($action === 'approval-requests' && $method === 'GET') {
    $current = require_user();
    if ($current['role'] === 'superadmin') {
        $rows = $db->query('SELECT r.id,r.operation,r.summary,r.payload_json,r.status,r.created_at,r.reviewed_at,u.full_name AS requested_by_name FROM approval_requests r JOIN internal_users u ON u.id=r.requested_by ORDER BY (r.status="pendiente") DESC,r.created_at DESC LIMIT 200')->fetchAll();
    } else {
        $q = $db->prepare('SELECT id,operation,summary,status,created_at,reviewed_at FROM approval_requests WHERE requested_by=? ORDER BY created_at DESC LIMIT 100'); $q->execute([$current['id']]); $rows = $q->fetchAll();
    }
    foreach ($rows as &$row) if (isset($row['payload_json'])) $row['payload'] = json_decode($row['payload_json'], true) ?: [];
    json_response(['requests' => $rows]);
}

if ($action === 'approval-requests' && $method === 'PATCH') {
    $current = require_user(['superadmin']); verify_csrf(); $v = body();
    $id = (int) ($v['id'] ?? 0); $decision = clean($v['decision'] ?? '');
    if (!$id || !in_array($decision, ['aprobada','rechazada'], true)) json_response(['error' => 'Decisión de aprobación inválida.'], 422);
    try {
        $db->beginTransaction();
        $q = $db->prepare('SELECT * FROM approval_requests WHERE id=? FOR UPDATE'); $q->execute([$id]); $request = $q->fetch();
        if (!$request || $request['status'] !== 'pendiente') throw new RuntimeException('La solicitud ya fue atendida.');
        if ($decision === 'aprobada') {
            $result = apply_approved_change($db, (int) $request['requested_by'], $current['id'], $request['operation'], json_decode($request['payload_json'], true) ?: []);
        } elseif ($request['operation'] === 'promissory_document_create') {
            $payload = json_decode($request['payload_json'], true) ?: [];
            $q = $db->prepare('UPDATE promissory_documents SET status="rechazado",reviewed_by=?,reviewed_at=NOW() WHERE id=? AND status="pendiente"');
            $q->execute([$current['id'], (int)($payload['document_id'] ?? 0)]);
            if (!$q->rowCount()) throw new RuntimeException('El documento ya fue atendido o no existe.');
            audit($db, $current['id'], 'documento_pagare', (int)$payload['document_id'], 'rechazar_custodia', substr(clean($payload['label'] ?? ''), 0, 120));
        } elseif ($request['operation'] === 'affiliation_document_file_create') {
            $payload = json_decode($request['payload_json'], true) ?: [];
            $q = $db->prepare('UPDATE affiliation_document_files SET status="rechazado",reviewed_by=?,reviewed_at=NOW() WHERE id=? AND status="pendiente"');
            $q->execute([$current['id'], (int)($payload['document_id'] ?? 0)]);
            if (!$q->rowCount()) throw new RuntimeException('El escaneo ya fue atendido o no existe.');
            audit($db, $current['id'], 'documento_afiliacion', (int)$payload['document_id'], 'rechazar_custodia', substr(clean($payload['label'] ?? ''), 0, 120));
        } elseif ($request['operation'] === 'credit_document_create') {
            $payload = json_decode($request['payload_json'], true) ?: [];
            $q = $db->prepare('UPDATE credit_documents SET status="rechazado",reviewed_by=?,reviewed_at=NOW() WHERE id=? AND status="pendiente"');
            $q->execute([$current['id'], (int)($payload['document_id'] ?? 0)]);
            if (!$q->rowCount()) throw new RuntimeException('El documento ya fue atendido o no existe.');
            audit($db, $current['id'], 'documento_credito', (int)$payload['document_id'], 'rechazar_custodia', substr(clean($payload['label'] ?? ''), 0, 80));
        }
        $q = $db->prepare('UPDATE approval_requests SET status=?,reviewed_by=?,reviewed_at=NOW() WHERE id=?'); $q->execute([$decision, $current['id'], $id]);
        audit($db, $current['id'], 'solicitud_cambio', $id, $decision, $request['summary']);
        $db->commit(); json_response(['ok' => true, 'message' => $decision === 'aprobada' ? 'Cambio aprobado y aplicado.' : 'Solicitud rechazada.']);
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->rollBack();
        json_response(['error' => $error instanceof RuntimeException ? $error->getMessage() : 'No fue posible procesar la solicitud.'], 422);
    }
}

if ($action === 'associates' && $method === 'GET') {
    require_user();
    $q = '%' . clean($_GET['q'] ?? '') . '%';
    // Filtro de cumpleaños: hoy, este mes o próximos 30 días (incluye el cambio de año).
    $birthday = clean($_GET['birthday'] ?? ''); $birthdaySql = ''; $order = 'a.created_at DESC,a.id DESC';
    if (in_array($birthday, ['hoy','mes','30dias'], true)) {
        $order = 'IF(DATE_FORMAT(a.birth_date,"%m%d")>=DATE_FORMAT(CURDATE(),"%m%d"),0,1),DATE_FORMAT(a.birth_date,"%m%d"),a.first_name';
        if ($birthday === 'hoy') $birthdaySql = ' AND DATE_FORMAT(a.birth_date,"%m%d")=DATE_FORMAT(CURDATE(),"%m%d")';
        elseif ($birthday === 'mes') $birthdaySql = ' AND MONTH(a.birth_date)=MONTH(CURDATE())';
        else { $from = date('md'); $to = date('md', strtotime('+30 days')); $birthdaySql = $from <= $to ? ' AND DATE_FORMAT(a.birth_date,"%m%d") BETWEEN "'.$from.'" AND "'.$to.'"' : ' AND (DATE_FORMAT(a.birth_date,"%m%d")>="'.$from.'" OR DATE_FORMAT(a.birth_date,"%m%d")<="'.$to.'")'; }
        $birthdaySql .= ' AND a.status="activo"';
    }
    $stmt = $db->prepare('SELECT a.id, a.document_type, a.document_number, a.first_name, a.last_name, a.email, a.phone, a.company_id, a.status, a.created_at, a.birth_date, a.address, a.job_title, a.affiliation_date, a.profile_json, c.name AS company FROM associates a LEFT JOIN companies c ON c.id = a.company_id WHERE (CONCAT(a.first_name, " ", a.last_name) LIKE ? OR a.document_number LIKE ? OR c.name LIKE ?)' . $birthdaySql . ' ORDER BY ' . $order . ' LIMIT ' . ($birthdaySql ? 500 : 100));
    $stmt->execute([$q, $q, $q]);
    $rows = $stmt->fetchAll();
    foreach ($rows as &$row) { $row['profile'] = $row['profile_json'] ? (json_decode($row['profile_json'], true) ?: new stdClass()) : new stdClass(); unset($row['profile_json']); }
    unset($row);
    json_response(['associates' => $rows]);
}

if ($action === 'associates' && $method === 'POST') {
    $current = require_user(['superadmin', 'operador']);
    verify_csrf();
    $input = body();
    $first = clean($input['firstName'] ?? ''); $last = clean($input['lastName'] ?? ''); $document = clean($input['documentNumber'] ?? '');
    if (!$first || !$last || !$document) json_response(['error' => 'Nombres, apellidos y documento son obligatorios.'], 422);
    $email = clean($input['email'] ?? ''); if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) json_response(['error' => 'El correo electrónico no es válido.'], 422);
    try { $extra = associate_extra_fields($input); assert_associate_complete($input, $extra); } catch (RuntimeException $error) { json_response(['error' => $error->getMessage()], 422); }
    queue_operator_change($db, $current, 'associate_create', 'Crear asociado ' . $document, $input);
    $companyName = clean($input['company'] ?? '');
    try {
        $db->beginTransaction();
        $companyId = null;
        if ($companyName !== '') {
            $company = $db->prepare('SELECT id FROM companies WHERE name = ? LIMIT 1'); $company->execute([$companyName]);
            $companyId = $company->fetchColumn();
            if (!$companyId) { $newCompany = $db->prepare('INSERT INTO companies (name) VALUES (?)'); $newCompany->execute([$companyName]); $companyId = (int) $db->lastInsertId(); }
        }
        $insert = $db->prepare('INSERT INTO associates (document_type, document_number, first_name, last_name, email, phone, company_id, status, birth_date, address, job_title, affiliation_date, profile_json) VALUES (?, ?, ?, ?, ?, ?, ?, "activo", ?, ?, ?, ?, ?)');
        $insert->execute([clean($input['documentType'] ?? '') ?: 'CC', $document, $first, $last, $email ?: null, clean($input['phone'] ?? '') ?: null, $companyId ?: null, $extra['birth_date'], $extra['address'], $extra['job_title'], $extra['affiliation_date'] ?? date('Y-m-d'), $extra['profile_json']]);
        $id = (int) $db->lastInsertId();
        $event = $db->prepare('INSERT INTO associate_events (associate_id, event_type, title, description, created_by) VALUES (?, "registro", "Registro aprobado", "El registro fue autorizado.", ?)');
        $event->execute([$id, $current['id']]);
        audit($db, $current['id'], 'asociado', $id, 'crear', $document);
        $db->commit();
        json_response(['associate' => ['id' => $id, 'firstName' => $first, 'lastName' => $last, 'documentNumber' => $document, 'company' => $companyName, 'email' => $email, 'phone' => clean($input['phone'] ?? ''), 'status' => 'activo', 'birth_date' => $extra['birth_date'], 'address' => $extra['address'], 'job_title' => $extra['job_title'], 'affiliation_date' => $extra['affiliation_date'] ?? date('Y-m-d'), 'profile' => $extra['profile_json'] ? json_decode($extra['profile_json'], true) : new stdClass()]], 201);
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->rollBack();
        $duplicate = $error instanceof PDOException && ($error->errorInfo[1] ?? 0) == 1062;
        json_response(['error' => $duplicate ? 'Ese documento ya está registrado.' : 'No fue posible guardar el asociado.'], $duplicate ? 422 : 500);
    }
}

if ($action === 'associates' && $method === 'PATCH') {
    $current = require_user(['superadmin', 'operador']); verify_csrf(); $v = body();
    $id=(int)($v['id']??0);$first=clean($v['firstName']??'');$last=clean($v['lastName']??'');$document=clean($v['documentNumber']??'');$email=clean($v['email']??'');
    if(!$id||!$first||!$last||!$document)json_response(['error'=>'Nombres, apellidos y documento son obligatorios.'],422);
    if($email!==''&&!filter_var($email,FILTER_VALIDATE_EMAIL))json_response(['error'=>'El correo electrónico no es válido.'],422);
    try{$extra=associate_extra_fields($v);}catch(RuntimeException $error){json_response(['error'=>$error->getMessage()],422);}
    queue_operator_change($db,$current,'associate_update','Actualizar datos del asociado '.$document,$v);
    try {
        $db->beginTransaction();$exists=$db->prepare('SELECT id FROM associates WHERE id=? FOR UPDATE');$exists->execute([$id]);if(!$exists->fetchColumn())throw new RuntimeException('El asociado no existe.');
        $companyId=null;$companyName=clean($v['company']??'');if($companyName!==''){$q=$db->prepare('SELECT id FROM companies WHERE name=? LIMIT 1');$q->execute([$companyName]);$companyId=$q->fetchColumn();if(!$companyId){$q=$db->prepare('INSERT INTO companies(name) VALUES(?)');$q->execute([$companyName]);$companyId=(int)$db->lastInsertId();}}
        $q=$db->prepare('UPDATE associates SET document_type=?,document_number=?,first_name=?,last_name=?,email=?,phone=?,company_id=?,birth_date=?,address=?,job_title=?,affiliation_date=COALESCE(?,affiliation_date),profile_json=? WHERE id=?');$q->execute([clean($v['documentType']??'')?:'CC',$document,$first,$last,$email?:null,clean($v['phone']??'')?:null,$companyId?:null,$extra['birth_date'],$extra['address'],$extra['job_title'],$extra['affiliation_date'],$extra['profile_json'],$id]);
        $q=$db->prepare('INSERT INTO associate_events(associate_id,event_type,title,description,created_by) VALUES (?,"actualizacion","Datos actualizados","Los datos del asociado fueron actualizados.",?)');$q->execute([$id,$current['id']]);audit($db,$current['id'],'asociado',$id,'actualizar',$document);$db->commit();json_response(['ok'=>true,'message'=>'Datos del asociado actualizados.']);
    } catch (Throwable $error) { if($db->inTransaction())$db->rollBack();json_response(['error'=>$error instanceof RuntimeException?$error->getMessage():'No fue posible actualizar el asociado.'],422); }
}

if ($action === 'associates' && $method === 'DELETE') {
    $current=require_user(['superadmin','operador']);verify_csrf();$id=(int)($_GET['id']??0);if(!$id)json_response(['error'=>'Selecciona el asociado que deseas retirar.'],422);
    $lookup=$db->prepare('SELECT first_name,last_name,document_number FROM associates WHERE id=? AND status="activo"');$lookup->execute([$id]);$person=$lookup->fetch();if(!$person)json_response(['error'=>'El asociado ya fue retirado o no existe.'],422);
    queue_operator_change($db,$current,'associate_retire','Retirar a '.$person['first_name'].' '.$person['last_name'],['id'=>$id,'name'=>$person['first_name'].' '.$person['last_name'],'documentNumber'=>$person['document_number']]);
    try {$db->beginTransaction();$q=$db->prepare('UPDATE associates SET status="retirado" WHERE id=? AND status="activo"');$q->execute([$id]);if(!$q->rowCount())throw new RuntimeException('El asociado ya fue retirado o no existe.');$q=$db->prepare('INSERT INTO associate_events(associate_id,event_type,title,description,created_by) VALUES (?,"retiro","Asociado retirado","El retiro fue autorizado.",?)');$q->execute([$id,$current['id']]);audit($db,$current['id'],'asociado',$id,'retirar','');$db->commit();json_response(['ok'=>true,'message'=>'Asociado retirado. El historial financiero se conservó.']);}
    catch (Throwable $error) {if($db->inTransaction())$db->rollBack();json_response(['error'=>$error instanceof RuntimeException?$error->getMessage():'No fue posible retirar el asociado.'],422);}
}

if ($action === 'settings' && $method === 'GET') {
    require_user(['superadmin']);
    $rows = $db->query('SELECT setting_key, setting_value FROM app_settings')->fetchAll();
    $settings = [];
    foreach ($rows as $row) $settings[$row['setting_key']] = json_decode($row['setting_value'], true);
    json_response(['settings' => $settings]);
}

if ($action === 'settings' && $method === 'POST') {
    $current = require_user(['superadmin']); verify_csrf();
    $input = body();
    $hasOrganization = is_array($input['organization'] ?? null);
    $organization = $hasOrganization ? $input['organization'] : [];
    $organization = ['name' => substr(clean($organization['name'] ?? ''), 0, 190), 'nit' => substr(clean($organization['nit'] ?? ''), 0, 50), 'email' => substr(clean($organization['email'] ?? ''), 0, 190), 'currency' => 'COP'];
    $save = $db->prepare('INSERT INTO app_settings (setting_key, setting_value, updated_by) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value), updated_by=VALUES(updated_by)');
    if ($hasOrganization) $save->execute(['organization', json_encode($organization, JSON_UNESCAPED_UNICODE), $current['id']]);
    $modules = [];
    if (is_array($input['modules'] ?? null)) {
        $allowed = ['afiliaciones', 'ahorros', 'creditos', 'cobros', 'pagos'];
        $modules = array_fill_keys($allowed, false);
        foreach ($allowed as $key) $modules[$key] = !empty($input['modules'][$key]);
        $save->execute(['modules', json_encode($modules, JSON_UNESCAPED_UNICODE), $current['id']]);
    } else {
        $existing = $db->query('SELECT setting_value FROM app_settings WHERE setting_key="modules"')->fetchColumn();
        $modules = is_string($existing) ? (json_decode($existing, true) ?: []) : [];
    }
    if (is_array($input['policy_copy'] ?? null)) {
        $defaults = [
            'savings' => '', 'credit' => '', 'collections' => '',
            'documents' => '', 'roles' => '',
        ];
        $copy = [];
        foreach ($defaults as $key => $_) {
            $value = $input['policy_copy'][$key] ?? '';
            if (!is_string($value) || mb_strlen($value) > 5000) {
                json_response(['error' => 'Revisa los textos: cada campo admite hasta 5.000 caracteres.'], 422);
            }
            $copy[$key] = trim($value);
        }
        $save->execute(['policy_copy', json_encode($copy, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $current['id']]);
    }
    $changed = array_filter([$hasOrganization ? 'datos del fondo' : null, is_array($input['modules'] ?? null) ? 'módulos' : null, is_array($input['policy_copy'] ?? null) ? 'textos informativos' : null]);
    audit($db, $current['id'], 'configuracion', 0, 'actualizar', $changed ? 'Actualización de ' . implode(', ', $changed) : 'Configuración general');
    json_response(['organization' => $organization, 'modules' => $modules]);
}

if ($action === 'products' && $method === 'GET') {
    require_user();
    $type = clean($_GET['type'] ?? '');
    $stmt = $db->prepare('SELECT id, product_type, name, code, parameters_json, active FROM financial_products WHERE (? = "" OR product_type = ?) AND code IN ("APORTES-FEGCON","LIBRE-INVERSION") ORDER BY product_type, name');
    $stmt->execute([$type, $type]);
    $products = $stmt->fetchAll();
    foreach ($products as &$product) $product['parameters'] = json_decode($product['parameters_json'], true) ?: [];
    json_response(['products' => $products]);
}

if ($action === 'products' && $method === 'POST') {
    $current = require_user(['superadmin']); verify_csrf(); $input = body();
    $type = clean($input['type'] ?? ''); $name = substr(clean($input['name'] ?? ''), 0, 150); $code = strtoupper(substr(clean($input['code'] ?? ''), 0, 40));
    $canonical = ['ahorro' => ['name' => 'Aportes FEGCON', 'code' => 'APORTES-FEGCON'], 'credito' => ['name' => 'Libre inversión', 'code' => 'LIBRE-INVERSION']];
    if (!isset($canonical[$type]) || $name !== $canonical[$type]['name'] || $code !== $canonical[$type]['code']) json_response(['error' => 'FEGCON tiene una única línea de libre inversión y un único producto de aportes.'], 422);
    $parameters = $type === 'ahorro' ? ['ahorros_a_la_vista_pct' => 30, 'aportes_pct' => 70, 'disponibilidad' => 'inmediata'] : ['tasa_fija_mensual_pct' => 2, 'base_interes' => 'saldo_pendiente', 'plazo_minimo_meses' => 1, 'plazo_maximo_meses' => 60, 'multiplicadores_cupo' => [3,4,5]];
    $save = $db->prepare('INSERT INTO financial_products (product_type, name, code, parameters_json, created_by) VALUES (?, ?, ?, ?, ?)');
    try { $save->execute([$type, $name, $code, json_encode($parameters, JSON_UNESCAPED_UNICODE), $current['id']]); audit($db, $current['id'], 'producto', (int)$db->lastInsertId(), 'crear', $code); json_response(['ok' => true], 201); } catch (Throwable $e) { json_response(['error' => 'El código del producto ya existe.'], 422); }
}

if ($action === 'savings-transactions' && $method === 'GET') {
    require_user();
    $rows = history_rows($db, 'SELECT t.*, a.first_name, a.last_name, p.name AS product_name FROM savings_transactions t JOIN associates a ON a.id=t.associate_id JOIN financial_products p ON p.id=t.product_id', 't', 't.created_at DESC,t.id DESC');
    json_response(['transactions' => $rows]);
}
if ($action === 'savings-transactions' && $method === 'POST') {
    $user = require_user(['superadmin','operador']); verify_csrf(); $v = body();
    $associate = (int)($v['associate_id'] ?? 0); $product = (int)($v['product_id'] ?? 0); $amount = (float)($v['amount'] ?? 0); $type = clean($v['movement_type'] ?? '');
    if (!$associate || !$product || $amount <= 0 || !in_array($type, ['aporte','retiro'], true)) json_response(['error' => 'Completa asociado, producto, tipo y valor.'], 422);
    try { require_core_product($db, $product, 'ahorro'); } catch (RuntimeException $error) { json_response(['error' => $error->getMessage()], 422); }
    queue_operator_change($db, $user, 'savings_transaction', 'Registrar ' . $type . ' de ahorro', $v);
    try {
        $db->beginTransaction();
        $balance = active_savings_components($db, $associate, true);
        if ($type === 'retiro' && $amount > $balance['vista']) throw new RuntimeException('El retiro supera el saldo disponible a la vista. Los aportes del 70% no están disponibles para retiro inmediato.');
        $id = record_savings_transaction($db,$associate,$product,$type,$amount,clean($v['reference'] ?? ''),$user['id']); audit($db,$user['id'],'ahorro',$id,'registrar',$type); $db->commit(); json_response(['ok'=>true],201);
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->rollBack();
        json_response(['error' => $error instanceof RuntimeException ? $error->getMessage() : 'No fue posible guardar el movimiento.'], 422);
    }
}
if ($action === 'savings-balance' && $method === 'GET') { require_user();$associate=(int)($_GET['associate_id']??0);if(!$associate)json_response(['error'=>'Selecciona un asociado.'],422);try{$balance=active_savings_components($db,$associate);}catch(RuntimeException $error){json_response(['error'=>$error->getMessage()],422);}$total=$balance['vista']+$balance['aportes'];json_response(['total_savings'=>$total,'vista_balance'=>$balance['vista'],'contributions_balance'=>$balance['aportes']]); }
if ($action === 'credit-capacity' && $method === 'GET') { require_user();$associate=(int)($_GET['associate_id']??0);if(!$associate)json_response(['error'=>'Selecciona un asociado.'],422);try{$balance=active_savings_components($db,$associate);}catch(RuntimeException $error){json_response(['error'=>$error->getMessage()],422);}$total=$balance['vista']+$balance['aportes'];$base=max(0,$balance['aportes']);json_response(['total_savings'=>$total,'vista_balance'=>$balance['vista'],'contributions_balance'=>$balance['aportes'],'credit_limits'=>['3'=>$base*3,'4'=>$base*4,'5'=>$base*5]]); }
if ($action === 'credit-applications' && $method === 'GET') { require_user(); $rows=history_rows($db,"SELECT c.*,a.first_name,a.last_name,p.name AS product_name,COALESCE((SELECT SUM(s.vista_amount+s.contributions_amount) FROM savings_transactions s WHERE s.associate_id=c.associate_id AND s.status='aplicado'),0) AS savings_balance,(SELECT COUNT(*) FROM credit_installments i WHERE i.credit_application_id=c.id) AS installment_count FROM credit_applications c JOIN associates a ON a.id=c.associate_id JOIN financial_products p ON p.id=c.product_id",'c','c.created_at DESC,c.id DESC'); json_response(['applications'=>$rows]); }
if ($action === 'credit-installments' && $method === 'GET') {
    require_user();$associate=(int)($_GET['associate_id']??0);$credit=(int)($_GET['credit_application_id']??0);
    $sql='SELECT i.*,c.associate_id,c.requested_amount,a.first_name,a.last_name FROM credit_installments i JOIN credit_applications c ON c.id=i.credit_application_id JOIN associates a ON a.id=c.associate_id WHERE i.status="pendiente" AND c.status="desembolsada"';$params=[];
    if($associate){$sql.=' AND c.associate_id=?';$params[]=$associate;}if($credit){$sql.=' AND c.id=?';$params[]=$credit;}$sql.=' ORDER BY i.due_date,i.credit_application_id,i.installment_number LIMIT 300';$q=$db->prepare($sql);$q->execute($params);json_response(['installments'=>$q->fetchAll()]);
}
if ($action === 'credit-applications' && $method === 'POST') { $user=require_user(['superadmin','operador']); verify_csrf(); $v=body(); $a=(int)($v['associate_id']??0);$p=(int)($v['product_id']??0);$amount=(float)($v['amount']??0);$term=(int)($v['term_months']??0);$channel=clean($v['credit_channel']??'');if(!$a||!$p||$amount<=0||$term<1||$term>60||!in_array($channel,['libranza','independiente'],true)) json_response(['error'=>'Completa asociado, modalidad, línea, monto y un plazo de 1 a 60 meses.'],422);try{require_core_product($db,$p,'credito');$active=$db->prepare('SELECT id FROM associates WHERE id=? AND status="activo"');$active->execute([$a]);if(!$active->fetchColumn())throw new RuntimeException('Selecciona un asociado activo.');$balance=active_savings_components($db,$a); }catch(RuntimeException $error){json_response(['error'=>$error->getMessage()],422);} $base=max(0,$balance['aportes']);if($amount>$base*5)json_response(['error'=>'El monto supera el cupo máximo de cinco veces los aportes registrados.'],422);try{$terms=credit_terms($v);$account=credit_disbursement_account($v);}catch(RuntimeException $error){json_response(['error'=>$error->getMessage()],422);}$v['disbursement_account_number']=$account['disbursement_account_number']??'';queue_operator_change($db,$user,'credit_application','Crear solicitud de crédito',$v); $q=$db->prepare('INSERT INTO credit_applications (associate_id,product_id,requested_amount,requested_term_months,purpose,credit_channel,payment_method,priority,created_by,disbursement_bank,disbursement_account_type,disbursement_account_number,disbursement_holder_name,disbursement_holder_document) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)');$q->execute([$a,$p,$amount,$term,substr(clean($v['purpose']??''),0,255),$channel,$terms['payment_method'],$terms['priority'],$user['id'],...array_values($account)]);$id=(int)$db->lastInsertId();audit($db,$user['id'],'credito',$id,'solicitar','Solicitud');json_response(['ok'=>true,'id'=>$id],201); }
if ($action === 'credit-applications' && $method === 'PATCH') {
    $user=require_user(['superadmin','operador']);verify_csrf();$v=body();$id=(int)($v['id']??0);$status=clean($v['status']??'');
    if(($v['operation']??'')==='terms') {
        try{credit_terms($v);if(array_key_exists('disbursement_account_number',$v))credit_disbursement_account($v);queue_operator_change($db,$user,'credit_terms','Actualizar forma de pago y prioridad #'.$id,$v);$db->beginTransaction();$result=apply_approved_change($db,$user['id'],$user['id'],'credit_terms',$v);$db->commit();json_response(['ok'=>true]);}
        catch(Throwable $error){if($db->inTransaction())$db->rollBack();json_response(['error'=>$error instanceof RuntimeException?$error->getMessage():'No fue posible guardar.'],422);}
    }
    if(($v['operation']??'')==='formats') {
        try{credit_form_data($db,$v);queue_operator_change($db,$user,'credit_form_data','Actualizar costos y codeudores del crédito #'.$id,$v);$db->beginTransaction();$result=apply_approved_change($db,$user['id'],$user['id'],'credit_form_data',$v);$db->commit();json_response(['ok'=>true]);}
        catch(Throwable $error){if($db->inTransaction())$db->rollBack();json_response(['error'=>$error instanceof RuntimeException?$error->getMessage():'No fue posible guardar.'],422);}
    }
    if(!$id||!in_array($status,['aprobada','rechazada','desembolsada'],true))json_response(['error'=>'Decisión inválida.'],422);
    if($status==='desembolsada'){
        if(!valid_iso_date(clean($v['disbursed_on']??''))||!valid_iso_date(clean($v['first_due_date']??''))||clean($v['first_due_date'])<=clean($v['disbursed_on']))json_response(['error'=>'Indica la fecha real del desembolso y una primera cuota posterior.'],422);
        queue_operator_change($db,$user,'credit_disbursement','Desembolsar crédito #'.$id,$v);
        try{$db->beginTransaction();$result=apply_approved_change($db,$user['id'],$user['id'],'credit_disbursement',$v);$db->commit();json_response(['ok'=>true,'id'=>$result['id'],'message'=>'Crédito desembolsado y plan de cuotas creado.']);}
        catch(Throwable $error){if($db->inTransaction())$db->rollBack();json_response(['error'=>$error instanceof RuntimeException?$error->getMessage():'No fue posible desembolsar el crédito.'],422);}
    }
    if($user['role']!=='superadmin')json_response(['error'=>'Esta acción no está disponible para tu perfil.'],403);
    try {
        $db->beginTransaction();$result=apply_approved_change($db,$user['id'],$user['id'],'credit_decision',$v);$db->commit();json_response(['ok'=>true,'monthly_installment'=>$result['monthly_installment']??null]);
    } catch (Throwable $error) {
        if($db->inTransaction())$db->rollBack();
        json_response(['error'=>$error instanceof RuntimeException?$error->getMessage():'No fue posible procesar la solicitud.'],422);
    }
}

if ($action === 'affiliations' && $method === 'GET') {
    require_user(); $requirements = affiliation_requirements($db);
    $rows = $db->query('SELECT r.*,(SELECT COUNT(*) FROM affiliation_document_files f WHERE f.affiliation_request_id=r.id AND f.status="custodiado") AS document_files FROM affiliation_requests r ORDER BY r.created_at DESC LIMIT 100')->fetchAll();
    foreach ($rows as &$row) {
        $row['documents_received'] = affiliation_received_ids($row['documents_checklist'] ?? null);
        $row['profile'] = !empty($row['profile_json']) ? (json_decode($row['profile_json'], true) ?: new stdClass()) : new stdClass(); unset($row['profile_json']);
        $row['documents_missing'] = $row['status'] === 'en_revision' ? affiliation_missing_documents($db, $row, $requirements) : [];
        unset($row['documents_checklist']);
    }
    json_response(['requests' => $rows]);
}
if ($action === 'affiliation-documents' && $method === 'PATCH') {
    $user=require_user(['superadmin','operador']);verify_csrf();$v=body();$id=(int)($v['id']??0);
    $q=$db->prepare('SELECT first_name,last_name,status FROM affiliation_requests WHERE id=?');$q->execute([$id]);$request=$q->fetch();
    if(!$request||$request['status']!=='en_revision')json_response(['error'=>'Solo puedes actualizar documentos de solicitudes en revisión.'],422);
    $ids=normalize_affiliation_documents($db,$v['documents_received']??[]);
    $payload=['id'=>$id,'name'=>$request['first_name'].' '.$request['last_name'],'documents_received'=>$ids,'documents_labels'=>affiliation_document_labels($db,$ids)];
    queue_operator_change($db,$user,'affiliation_documents','Actualizar documentos de afiliación de '.$payload['name'],$payload);
    try{$db->beginTransaction();$missing=update_affiliation_documents($db,$id,$ids,(int)$user['id']);$db->commit();json_response(['ok'=>true,'documents_missing'=>$missing,'message'=>$missing?'Documentos actualizados. Aún faltan: '.implode(', ',$missing).'.':'Documentos completos. La solicitud ya puede aprobarse.']);}
    catch(Throwable $e){if($db->inTransaction())$db->rollBack();json_response(['error'=>$e instanceof RuntimeException?$e->getMessage():'No fue posible actualizar los documentos.'],422);}
}
if ($action === 'affiliation-requirements' && $method === 'GET') {
    $current=require_user();$all=$current['role']==='superadmin'&&($_GET['all']??'')==='1';
    json_response(['requirements'=>affiliation_requirements($db,$all)]);
}
if ($action === 'affiliation-requirements' && in_array($method,['POST','PATCH'],true)) {
    $current=require_user(['superadmin']);verify_csrf();$v=body();$id=(int)($v['id']??0);
    $existing=null;$payload=[];
    if($method==='PATCH'){
        $q=$db->prepare('SELECT id,label,payload,active FROM configuration_catalog WHERE id=? AND category="documento_afiliacion"');$q->execute([$id]);$existing=$q->fetch();
        if(!$existing)json_response(['error'=>'El requisito no existe.'],404);
        $payload=json_decode((string)$existing['payload'],true)?:[];
    }
    $label=array_key_exists('label',$v)?substr(clean($v['label']),0,190):($existing['label']??'');
    if($label==='')json_response(['error'=>'Escribe el nombre del documento requerido.'],422);
    if(array_key_exists('description',$v)){$description=clean($v['description']);if(mb_strlen($description)>500)json_response(['error'=>'La descripción admite hasta 500 caracteres.'],422);$payload['description']=$description;}
    if(array_key_exists('applies_to',$v))$payload['applies_to']=clean($v['applies_to'])==='libranza'?'libranza':'todos';
    if(array_key_exists('sort',$v))$payload['sort']=max(1,min(999,(int)$v['sort']));
    $payload+=['description'=>'','applies_to'=>'todos','sort'=>(int)$db->query('SELECT COUNT(*) FROM configuration_catalog WHERE category="documento_afiliacion"')->fetchColumn()+1];
    $active=array_key_exists('active',$v)?(filter_var($v['active'],FILTER_VALIDATE_BOOLEAN)?1:0):(int)($existing['active']??1);
    try{
        $json=json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
        if($existing){$q=$db->prepare('UPDATE configuration_catalog SET label=?,payload=?,active=? WHERE id=?');$q->execute([$label,$json,$active,$id]);}
        else{$q=$db->prepare('INSERT INTO configuration_catalog(category,label,payload,active,created_by) VALUES("documento_afiliacion",?,?,?,?)');$q->execute([$label,$json,$active,$current['id']]);$id=(int)$db->lastInsertId();}
        audit($db,$current['id'],'requisito_afiliacion',$id,$existing?($active?'actualizar':'desactivar'):'crear',$label);
        json_response(['ok'=>true,'id'=>$id,'message'=>$existing?'Requisito actualizado.':'Requisito agregado.'],$existing?200:201);
    }catch(Throwable $e){json_response(['error'=>'Ya existe un requisito con ese nombre.'],422);}
}
if ($action === 'affiliation-requirement-template' && $method === 'GET') {
    require_user();$id=(int)($_GET['id']??0);$q=$db->prepare('SELECT label,payload FROM configuration_catalog WHERE id=? AND category="documento_afiliacion"');$q->execute([$id]);$row=$q->fetch();
    $template=$row?(json_decode((string)$row['payload'],true)['template']??null):null;if(!is_array($template))json_response(['error'=>'Este requisito no tiene formato cargado.'],404);
    try{$path=private_document_path((string)$template['storage_key']);}catch(Throwable $error){json_response(['error'=>'Archivo no válido.'],404);}if(!is_file($path))json_response(['error'=>'El formato no se encuentra en la carpeta privada.'],404);
    $name=(string)($template['original_name']??'formato');$fallback=preg_replace('/[^A-Za-z0-9._-]/','_',basename($name));header('Content-Type: '.$template['mime_type']);header('Content-Length: '.filesize($path));header('Content-Disposition: attachment; filename="'.$fallback.'"; filename*=UTF-8\'\''.rawurlencode($name));header('X-Content-Type-Options: nosniff');header('Cache-Control: no-store, private');readfile($path);exit;
}
if ($action === 'affiliation-requirement-template' && in_array($method,['POST','DELETE'],true)) {
    $current=require_user(['superadmin']);verify_csrf();$id=(int)($method==='POST'?($_POST['id']??0):($_GET['id']??0));
    $q=$db->prepare('SELECT label,payload FROM configuration_catalog WHERE id=? AND category="documento_afiliacion"');$q->execute([$id]);$row=$q->fetch();if(!$row)json_response(['error'=>'El requisito no existe.'],404);
    $payload=json_decode((string)$row['payload'],true)?:[];$previous=is_array($payload['template']??null)?(string)($payload['template']['storage_key']??''):'';
    if($method==='POST'){
        $upload=$_FILES['file']??null;if(!is_array($upload)||(int)($upload['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK)json_response(['error'=>'Selecciona el formato en PDF, JPG o PNG.'],422);
        $size=(int)($upload['size']??0);if($size<1||$size>15*1024*1024)json_response(['error'=>'El archivo debe pesar menos de 15 MB.'],422);
        if(!is_uploaded_file((string)($upload['tmp_name']??'')))json_response(['error'=>'El archivo recibido no es válido.'],422);
        if(!class_exists('finfo'))json_response(['error'=>'El servidor no puede verificar el tipo del archivo.'],503);
        $mime=(new finfo(FILEINFO_MIME_TYPE))->file($upload['tmp_name']);$types=['application/pdf'=>'pdf','image/jpeg'=>'jpg','image/png'=>'png'];if(!isset($types[$mime]))json_response(['error'=>'Solo se permiten formatos PDF, JPG o PNG.'],422);
        $original=substr(preg_replace('/[\x00-\x1F\x7F]/','',basename((string)($upload['name']??'formato'))),0,255);$key=bin2hex(random_bytes(24)).'.'.$types[$mime];
        try{$path=private_document_path($key);if(!move_uploaded_file($upload['tmp_name'],$path))throw new RuntimeException('No fue posible guardar el formato.');@chmod($path,0600);}catch(Throwable $e){json_response(['error'=>$e instanceof RuntimeException?$e->getMessage():'No fue posible guardar el formato.'],500);}
        $payload['template']=['storage_key'=>$key,'original_name'=>$original,'mime_type'=>$mime,'byte_size'=>$size];
    } else unset($payload['template']);
    $q=$db->prepare('UPDATE configuration_catalog SET payload=? WHERE id=?');$q->execute([json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),$id]);
    if($previous!==''){try{$old=private_document_path($previous);if(is_file($old))@unlink($old);}catch(Throwable $e){}}
    audit($db,$current['id'],'requisito_afiliacion',$id,$method==='POST'?'cargar_formato':'retirar_formato',$row['label']);
    json_response(['ok'=>true,'message'=>$method==='POST'?'Formato cargado. El equipo ya puede descargarlo.':'Formato retirado.']);
}
if ($action === 'affiliation-document-files' && $method === 'GET') {
    $current=require_user();$affiliationId=(int)($_GET['affiliation_id']??0);if(!$affiliationId)json_response(['error'=>'Selecciona la solicitud de afiliación.'],422);
    $fields='id,affiliation_request_id,requirement_id,original_name,mime_type,byte_size,status,created_at,reviewed_at';
    if($current['role']==='superadmin'){$q=$db->prepare('SELECT '.$fields.' FROM affiliation_document_files WHERE affiliation_request_id=? AND status IN ("custodiado","pendiente") ORDER BY created_at DESC');$q->execute([$affiliationId]);}
    else{$q=$db->prepare('SELECT '.$fields.' FROM affiliation_document_files WHERE affiliation_request_id=? AND (status="custodiado" OR (status="pendiente" AND created_by=?)) ORDER BY created_at DESC');$q->execute([$affiliationId,$current['id']]);}
    json_response(['files'=>$q->fetchAll()]);
}
if ($action === 'affiliation-document-files' && $method === 'POST') {
    $current=require_user(['superadmin','operador']);verify_csrf();$affiliationId=(int)($_POST['affiliation_id']??0);$requirementId=(int)($_POST['requirement_id']??0);$upload=$_FILES['file']??null;
    $q=$db->prepare('SELECT id,first_name,last_name,status FROM affiliation_requests WHERE id=?');$q->execute([$affiliationId]);$request=$q->fetch();
    if(!$request||$request['status']!=='en_revision')json_response(['error'=>'Los escaneos se adjuntan a solicitudes en revisión.'],422);
    $requirement=null;foreach(affiliation_requirements($db) as $item){if($item['id']===$requirementId)$requirement=$item;}
    if(!$requirement||!is_array($upload))json_response(['error'=>'Selecciona el documento requerido y adjunta el escaneo.'],422);
    if((int)($upload['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK)json_response(['error'=>'No se pudo recibir el archivo. Vuelve a seleccionarlo.'],422);
    $size=(int)($upload['size']??0);if($size<1||$size>15*1024*1024)json_response(['error'=>'El archivo debe pesar menos de 15 MB.'],422);
    if(!is_uploaded_file((string)($upload['tmp_name']??''))||!class_exists('finfo'))json_response(['error'=>'El archivo recibido no es válido o el servidor no puede verificarlo.'],422);
    $mime=(new finfo(FILEINFO_MIME_TYPE))->file($upload['tmp_name']);$types=['application/pdf'=>'pdf','image/jpeg'=>'jpg','image/png'=>'png'];if(!isset($types[$mime]))json_response(['error'=>'Solo se permiten PDF o escaneos JPG y PNG.'],422);
    $original=substr(preg_replace('/[\x00-\x1F\x7F]/','',basename((string)($upload['name']??'documento'))),0,255);$storageKey=bin2hex(random_bytes(24)).'.'.$types[$mime];$storedPath=null;$name=$request['first_name'].' '.$request['last_name'];
    try {
        $storedPath=private_document_path($storageKey);if(!move_uploaded_file($upload['tmp_name'],$storedPath))throw new RuntimeException('No fue posible guardar el archivo privado.');@chmod($storedPath,0600);
        $db->beginTransaction();$status=$current['role']==='superadmin'?'custodiado':'pendiente';$reviewedBy=$status==='custodiado'?$current['id']:null;$reviewedAt=$status==='custodiado'?date('Y-m-d H:i:s'):null;
        $q=$db->prepare('INSERT INTO affiliation_document_files(affiliation_request_id,requirement_id,original_name,storage_key,mime_type,byte_size,status,created_by,reviewed_by,reviewed_at) VALUES(?,?,?,?,?,?,?,?,?,?)');$q->execute([$affiliationId,$requirementId,$original,$storageKey,$mime,$size,$status,$current['id'],$reviewedBy,$reviewedAt]);$fileId=(int)$db->lastInsertId();$missing=null;
        if($status==='pendiente'){$summary='Revisar escaneo de '.$requirement['label'].' de '.$name;$payload=['document_id'=>$fileId,'affiliation_id'=>$affiliationId,'name'=>$name,'label'=>$requirement['label'],'original_name'=>$original,'mime_type'=>$mime,'byte_size'=>$size];$q=$db->prepare('INSERT INTO approval_requests(requested_by,operation,summary,payload_json) VALUES(?,?,?,?)');$q->execute([$current['id'],'affiliation_document_file_create',substr($summary,0,255),json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)]);audit($db,$current['id'],'solicitud_cambio',(int)$db->lastInsertId(),'solicitar',$summary);}
        else{audit($db,$current['id'],'documento_afiliacion',$fileId,'custodiar',$requirement['label']);$missing=mark_affiliation_document_received($db,$affiliationId,$requirementId,(int)$current['id']);}
        $db->commit();
        $message=$status==='pendiente'?'El escaneo quedó privado y pendiente de revisión. Al aprobarlo, el documento se marca como recibido.':($missing?'Escaneo guardado y documento marcado como recibido. Aún faltan: '.implode(', ',$missing).'.':'Escaneo guardado. Documentos completos: la solicitud ya puede aprobarse.');
        json_response(['ok'=>true,'pending_approval'=>$status==='pendiente','documents_missing'=>$missing,'message'=>$message],201);
    } catch(Throwable $error){if($db->inTransaction())$db->rollBack();if($storedPath&&is_file($storedPath))@unlink($storedPath);json_response(['error'=>$error instanceof RuntimeException?$error->getMessage():'No fue posible guardar el escaneo.'],422);}
}
if ($action === 'affiliation-document-files' && $method === 'DELETE') {
    $current=require_user(['superadmin']);verify_csrf();$id=(int)($_GET['id']??0);$q=$db->prepare('SELECT id,status FROM affiliation_document_files WHERE id=?');$q->execute([$id]);$file=$q->fetch();
    if(!$file||$file['status']!=='custodiado')json_response(['error'=>'El escaneo ya fue retirado o no existe.'],422);
    $q=$db->prepare('UPDATE affiliation_document_files SET status="retirado",reviewed_by=?,reviewed_at=NOW() WHERE id=? AND status="custodiado"');$q->execute([$current['id'],$id]);audit($db,$current['id'],'documento_afiliacion',$id,'retirar','Escaneo de afiliación');
    json_response(['ok'=>true,'message'=>'Escaneo retirado de la vista operativa; se conserva en la carpeta privada. Si el documento ya no es válido, desmárcalo como recibido.']);
}
if ($action === 'affiliation-document-file' && $method === 'GET') {
    $current=require_user();$id=(int)($_GET['id']??0);$q=$db->prepare('SELECT original_name,storage_key,mime_type,status,created_by FROM affiliation_document_files WHERE id=?');$q->execute([$id]);$document=$q->fetch();
    if(!$document||!in_array($document['status'],['custodiado','pendiente','rechazado'],true))json_response(['error'=>'El escaneo no está disponible.'],404);
    if($document['status']!=='custodiado'&&$current['role']!=='superadmin'&&!($document['status']==='pendiente'&&(int)$document['created_by']===(int)$current['id']))json_response(['error'=>'No tienes permiso para abrir este escaneo.'],403);
    try{$path=private_document_path($document['storage_key']);}catch(Throwable $error){json_response(['error'=>'Archivo privado no válido.'],404);}if(!is_file($path))json_response(['error'=>'El archivo no se encuentra en la carpeta privada.'],404);
    $fallback=preg_replace('/[^A-Za-z0-9._-]/','_',basename($document['original_name']));header('Content-Type: '.$document['mime_type']);header('Content-Length: '.filesize($path));header('Content-Disposition: attachment; filename="'.$fallback.'"; filename*=UTF-8\'\''.rawurlencode($document['original_name']));header('X-Content-Type-Options: nosniff');header('Cache-Control: no-store, private');readfile($path);exit;
}
if ($action === 'affiliations' && $method === 'POST') {
    $user=require_user(['superadmin','operador']);verify_csrf();$v=body();$doc=substr(clean($v['document_number']??''),0,50);$first=substr(clean($v['first_name']??''),0,100);$last=substr(clean($v['last_name']??''),0,100);
    if(!$doc||!$first||!$last)json_response(['error'=>'Documento, nombres y apellidos son obligatorios.'],422);
    $key=normalize_document_number($doc);$q=$db->query('SELECT document_number,status FROM associates');foreach($q->fetchAll() as $existing){if(normalize_document_number((string)$existing['document_number'])===$key&&$existing['status']!=='retirado')json_response(['error'=>'Esta persona ya está registrada en FEGCON y todavía no ha sido retirada.'],422);}
    $q=$db->query('SELECT document_number FROM affiliation_requests WHERE status="en_revision"');foreach($q->fetchAll(PDO::FETCH_COLUMN) as $existing){if(normalize_document_number((string)$existing)===$key)json_response(['error'=>'Ya existe una solicitud pendiente para este documento.'],422);}
    $email=clean($v['email']??'');if($email!==''&&!filter_var($email,FILTER_VALIDATE_EMAIL))json_response(['error'=>'El correo electrónico no es válido.'],422);
    try{assert_associate_complete($v,associate_extra_fields($v));}catch(RuntimeException $error){json_response(['error'=>$error->getMessage()],422);}
    $v['documents_received']=normalize_affiliation_documents($db,$v['documents_received']??[]);$v['documents_labels']=affiliation_document_labels($db,$v['documents_received']);
    queue_operator_change($db,$user,'affiliation_create','Crear solicitud de afiliación '.$doc,$v);
    try{$id=insert_affiliation_request($db,$v,(int)$user['id']);audit($db,$user['id'],'afiliacion',$id,'crear',$doc);json_response(['ok'=>true,'id'=>$id],201);}catch(Throwable $e){json_response(['error'=>$e instanceof RuntimeException?$e->getMessage():'No se pudo guardar la solicitud de afiliación.'],422);}
}
if ($action === 'affiliations' && $method === 'PATCH') {
    $user=require_user(['superadmin','operador']);verify_csrf();$v=body();$id=(int)($v['id']??0);$status=clean($v['status']??'');if(!$id||!in_array($status,['aprobada','rechazada'],true))json_response(['error'=>'Solicitud inválida.'],422);
    queue_operator_change($db,$user,'affiliation_decision','Decidir afiliación #'.$id,$v);
    try{$db->beginTransaction();$result=apply_approved_change($db,(int)$user['id'],(int)$user['id'],'affiliation_decision',$v);$db->commit();json_response(['ok'=>true,'message'=>$status==='aprobada'?'Afiliación aprobada. El historial del asociado se conservó.':'Solicitud rechazada.']);}catch(Throwable $e){if($db->inTransaction())$db->rollBack();json_response(['error'=>$e instanceof RuntimeException?$e->getMessage():'No fue posible procesar la solicitud.'],422);}
}

if (in_array($action,['associate-charges','associate-benefits'],true)) {
    $user=require_user();$charges=$action==='associate-charges';
    if($method==='GET') {
        $sql=$charges?'SELECT e.*,a.first_name,a.last_name FROM associate_charges e JOIN associates a ON a.id=e.associate_id':'SELECT e.*,a.first_name,a.last_name,c.label AS convenio FROM associate_benefits e JOIN associates a ON a.id=e.associate_id LEFT JOIN configuration_catalog c ON c.id=e.catalog_id';
        $q=$db->prepare($sql.' WHERE (?=0 OR e.associate_id=?) ORDER BY '.($charges?'e.due_date':'e.used_on').' DESC,e.id DESC');$a=(int)($_GET['associate_id']??0);$q->execute([$a,$a]);json_response(['entries'=>$q->fetchAll()]);
    }
    if($method==='POST'||($charges&&$method==='PATCH')) {
        verify_csrf();$v=body();$operation=$method==='PATCH'?'associate_charge_status':($charges?'associate_charge_create':'associate_benefit_create');
        try{if($method==='POST')$v=validate_associate_entry($db,$operation,$v);queue_operator_change($db,$user,$operation,$charges?'Cobro individual':'Uso de convenio, compra o beneficio',$v);$db->beginTransaction();$result=apply_approved_change($db,$user['id'],$user['id'],$operation,$v);$db->commit();json_response(['ok'=>true,'id'=>$result['id']],$method==='POST'?201:200);}
        catch(Throwable $error){if($db->inTransaction())$db->rollBack();json_response(['error'=>$error instanceof RuntimeException?$error->getMessage():'No fue posible guardar el registro.'],422);}
    }
    json_response(['error'=>'Método no permitido.'],405);
}

if ($action === 'catalog' && $method === 'GET') { $user=require_user();$category=clean($_GET['category']??'');if($user['role']!=='superadmin'&&$category!=='convenio')json_response(['error'=>'No tienes permisos para esta acción.'],403);$q=$db->prepare('SELECT id,category,label,payload,active FROM configuration_catalog WHERE (?="" OR category=?) AND active=1 ORDER BY category,label');$q->execute([$category,$category]);$rows=$q->fetchAll();foreach($rows as &$row)$row['payload']=json_decode($row['payload'],true)?:[];json_response(['items'=>$rows]); }
if ($action === 'catalog' && $method === 'POST') { $v=body();$category=substr(clean($v['category']??''),0,80);$user=$category==='convenio'?require_user(['superadmin','operador']):require_user(['superadmin']);verify_csrf();$label=substr(clean($v['label']??''),0,190);$allowed=['documento_afiliacion','periodo_cobro','medio_pago','flujo_aprobacion','rol_operativo','plantilla_documento','convenio'];if(!$category||!$label||!in_array($category,$allowed,true))json_response(['error'=>'Categoría o nombre inválido.'],422);queue_operator_change($db,$user,'catalog_item_create','Crear convenio '.$label,$v);$q=$db->prepare('INSERT INTO configuration_catalog(category,label,payload,created_by) VALUES (?,?,?,?)');try{$payload=is_array($v['payload']??null)?$v['payload']:[];$q->execute([$category,$label,json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),$user['id']]);audit($db,$user['id'],'catalogo',(int)$db->lastInsertId(),'crear',$category);json_response(['ok'=>true],201);}catch(Throwable $e){json_response(['error'=>'Ya existe un elemento con ese nombre.'],422);}}
if ($action === 'payments' && $method === 'GET') { require_user();$rows=history_rows($db,'SELECT p.*,a.first_name,a.last_name,c.label AS payment_method,i.installment_number,i.credit_application_id FROM payments p JOIN associates a ON a.id=p.associate_id LEFT JOIN configuration_catalog c ON c.id=p.payment_method_id LEFT JOIN credit_installments i ON i.id=p.credit_installment_id','p','p.received_on DESC,p.id DESC');json_response(['payments'=>$rows]); }
if ($action === 'payments' && $method === 'POST') { $user=require_user(['superadmin','operador']);verify_csrf();$v=body();$a=(int)($v['associate_id']??0);$amount=(float)($v['amount']??0);$concept=substr(clean($v['concept']??''),0,150);if(!$a||$amount<=0||!$concept)json_response(['error'=>'Completa asociado, concepto y valor.'],422);queue_operator_change($db,$user,'payment_create','Registrar pago ' . $concept,$v);try{$db->beginTransaction();$result=apply_approved_change($db,$user['id'],$user['id'],'payment_create',$v);$db->commit();json_response(['ok'=>true,'id'=>$result['id'],'message'=>'Pago registrado.'],201);}catch(Throwable $error){if($db->inTransaction())$db->rollBack();json_response(['error'=>$error instanceof RuntimeException?$error->getMessage():'No fue posible registrar el pago.'],422);} }
if ($action === 'companies' && $method === 'GET') { require_user();json_response(['companies'=>$db->query('SELECT id,name,tax_id,contact_name,contact_email,address,city,phone,legal_rep_name,legal_rep_document,active,created_at FROM companies WHERE active=1 ORDER BY name')->fetchAll()]); }
if ($action === 'companies' && in_array($method,['POST','PATCH'],true)) {
    $current=require_user(['superadmin','operador']);verify_csrf();$input=body();$id=(int)($input['id']??0);
    try{$c=company_fields($input);}catch(RuntimeException $error){json_response(['error'=>$error->getMessage()],422);}
    if($method==='PATCH'&&!$id)json_response(['error'=>'Selecciona la empresa que deseas actualizar.'],422);
    $payload=['company_name'=>$c['name']]+array_diff_key($c,['name'=>1]);if($method==='PATCH')$payload=['id'=>$id]+$payload;
    queue_operator_change($db,$current,$method==='PATCH'?'company_update':'company_create',($method==='PATCH'?'Actualizar empresa ':'Registrar empresa ').$c['name'],$payload);
    try{$db->beginTransaction();$result=apply_approved_change($db,(int)$current['id'],(int)$current['id'],$method==='PATCH'?'company_update':'company_create',$payload);$db->commit();json_response(['ok'=>true,'id'=>$result['id'],'message'=>$method==='PATCH'?'Datos de la empresa actualizados.':'Empresa registrada.']);}
    catch(Throwable $error){if($db->inTransaction())$db->rollBack();json_response(['error'=>$error instanceof RuntimeException?$error->getMessage():'Ya existe una empresa con ese nombre o NIT.'],422);}
}
if ($action === 'payroll-collections' && $method === 'GET') {
    require_user();
    $rows=$db->query('SELECT p.*,c.name AS company_name,(SELECT COUNT(*) FROM payroll_collection_items i WHERE i.payroll_collection_id=p.id AND i.status<>"anulado") AS item_count FROM payroll_collections p LEFT JOIN companies c ON c.id=p.company_id ORDER BY p.collection_date DESC,p.id DESC LIMIT 100')->fetchAll();
    json_response(['collections'=>$rows]);
}
if ($action === 'payroll-collections' && $method === 'POST') {
    $current=require_user(['superadmin','operador']);verify_csrf();$payload=body();$company=(int)($payload['company_id']??0);$date=clean($payload['collection_date']??'');$parsed=DateTimeImmutable::createFromFormat('!Y-m-d',$date);$validDate=$parsed&&$parsed->format('Y-m-d')===$date;
    if(!$company||!$validDate||!in_array((int)$parsed->format('d'),[10,20],true))json_response(['error'=>'Selecciona una empresa y una fecha de cobro que sea día 10 o 20.'],422);
    queue_operator_change($db,$current,'payroll_collection_create','Crear relación de nómina '.$date,$payload);
    try{$db->beginTransaction();$result=apply_approved_change($db,$current['id'],$current['id'],'payroll_collection_create',$payload);$db->commit();json_response(['ok'=>true,'id'=>$result['id'],'message'=>'Relación creada en borrador.']);}
    catch(Throwable $error){if($db->inTransaction())$db->rollBack();json_response(['error'=>$error instanceof RuntimeException?$error->getMessage():'No fue posible crear la relación.'],422);}
}
if ($action === 'payroll-items' && $method === 'GET') {
    require_user();$collection=(int)($_GET['collection_id']??0);if(!$collection)json_response(['error'=>'Selecciona una relación de nómina.'],422);
    $q=$db->prepare('SELECT i.*,a.first_name,a.last_name,a.document_number,ca.monthly_installment FROM payroll_collection_items i JOIN associates a ON a.id=i.associate_id LEFT JOIN credit_applications ca ON ca.id=i.credit_application_id WHERE i.payroll_collection_id=? ORDER BY a.last_name,a.first_name,i.id');$q->execute([$collection]);json_response(['items'=>$q->fetchAll()]);
}
if ($action === 'payroll-items' && $method === 'POST') {
    $current=require_user(['superadmin','operador']);verify_csrf();$payload=body();$collection=(int)($payload['payroll_collection_id']??0);$associate=(int)($payload['associate_id']??0);$type=clean($payload['charge_type']??'');$amount=(float)($payload['amount']??0);$reference=clean($payload['reference']??'');
    if(!$collection||!$associate||!in_array($type,['aporte','cuota_credito','convenio'],true)||$amount<=0||$reference==='')json_response(['error'=>'Completa asociado, tipo de cobro, concepto y valor.'],422);
    queue_operator_change($db,$current,'payroll_item_create','Agregar concepto a relación de nómina',$payload);
    try{$db->beginTransaction();$result=apply_approved_change($db,$current['id'],$current['id'],'payroll_item_create',$payload);$db->commit();json_response(['ok'=>true,'id'=>$result['id']]);}
    catch(Throwable $error){if($db->inTransaction())$db->rollBack();json_response(['error'=>$error instanceof RuntimeException?$error->getMessage():'No fue posible agregar el concepto.'],422);}
}
if ($action === 'payroll-items' && $method === 'DELETE') {
    $current=require_user(['superadmin','operador']);verify_csrf();$payload=['id'=>(int)($_GET['id']??0)];if(!$payload['id'])json_response(['error'=>'Selecciona el concepto que deseas retirar.'],422);
    queue_operator_change($db,$current,'payroll_item_void','Retirar concepto de relación de nómina',$payload);
    try{$db->beginTransaction();apply_approved_change($db,$current['id'],$current['id'],'payroll_item_void',$payload);$db->commit();json_response(['ok'=>true]);}
    catch(Throwable $error){if($db->inTransaction())$db->rollBack();json_response(['error'=>$error instanceof RuntimeException?$error->getMessage():'No fue posible retirar el concepto.'],422);}
}
if ($action === 'payroll-items' && $method === 'PATCH') {
    $current=require_user(['superadmin','operador']);verify_csrf();$payload=body();$payload['id']=(int)($payload['id']??0);$payload['collected_amount']=$payload['collected_amount']??null;
    if(!$payload['id']||!is_numeric($payload['collected_amount'])||(float)$payload['collected_amount']<0)json_response(['error'=>'Indica el valor recaudado para este concepto.'],422);
    queue_operator_change($db,$current,'payroll_item_reconcile','Conciliar concepto de nómina',$payload);
    try{$db->beginTransaction();apply_approved_change($db,$current['id'],$current['id'],'payroll_item_reconcile',$payload);$db->commit();json_response(['ok'=>true]);}
    catch(Throwable $error){if($db->inTransaction())$db->rollBack();json_response(['error'=>$error instanceof RuntimeException?$error->getMessage():'No fue posible actualizar el recaudo.'],422);}
}
if ($action === 'payroll-collections' && $method === 'PATCH') {
    $current=require_user(['superadmin','operador']);verify_csrf();$payload=body();$payload['id']=(int)($payload['id']??0);$payload['status']=clean($payload['status']??'');
    if(!$payload['id']||!in_array($payload['status'],['enviado','recibido','conciliado'],true))json_response(['error'=>'Selecciona la siguiente etapa de la relación.'],422);
    queue_operator_change($db,$current,'payroll_collection_status','Cambiar estado de relación de nómina',$payload);
    try{$db->beginTransaction();apply_approved_change($db,$current['id'],$current['id'],'payroll_collection_status',$payload);$db->commit();json_response(['ok'=>true]);}
    catch(Throwable $error){if($db->inTransaction())$db->rollBack();json_response(['error'=>$error instanceof RuntimeException?$error->getMessage():'No fue posible cambiar el estado.'],422);}
}
if ($action === 'credit-documents' && $method === 'GET') {
    $current=require_user();$creditId=(int)($_GET['credit_application_id']??0);if(!$creditId)json_response(['error'=>'Selecciona una solicitud de crédito.'],422);
    if($current['role']==='superadmin'){$q=$db->prepare('SELECT id,credit_application_id,label,original_name,mime_type,byte_size,status,created_at,reviewed_at FROM credit_documents WHERE credit_application_id=? AND status<>"retirado" ORDER BY created_at DESC');$q->execute([$creditId]);}
    else{$q=$db->prepare('SELECT id,credit_application_id,label,original_name,mime_type,byte_size,status,created_at,reviewed_at FROM credit_documents WHERE credit_application_id=? AND (status="custodiado" OR (status="pendiente" AND created_by=?)) ORDER BY created_at DESC');$q->execute([$creditId,$current['id']]);}json_response(['documents'=>$q->fetchAll()]);
}
if ($action === 'credit-documents' && $method === 'POST') {
    $current=require_user(['superadmin','operador']);verify_csrf();$creditId=(int)($_POST['credit_application_id']??0);$label=clean($_POST['label']??'');$upload=$_FILES['file']??null;
    $q=$db->prepare('SELECT c.id,c.associate_id,c.credit_channel,c.status,a.first_name,a.last_name FROM credit_applications c JOIN associates a ON a.id=c.associate_id WHERE c.id=?');$q->execute([$creditId]);$credit=$q->fetch();
    if(!$credit||!in_array($credit['status'],['en_revision','aprobada'],true))json_response(['error'=>'Los soportes se adjuntan a solicitudes en revisión o aprobadas.'],422);
    $allowed=$credit['credit_channel']==='libranza'?['desprendible_1','desprendible_2','certificacion_laboral']:['declaracion_renta'];
    $labels=['desprendible_1'=>'Primer desprendible de pago','desprendible_2'=>'Segundo desprendible de pago','certificacion_laboral'=>'Certificación laboral','declaracion_renta'=>'Declaración de renta'];
    if(!$label||!in_array($label,$allowed,true)||!is_array($upload))json_response(['error'=>'Selecciona uno de los documentos requeridos para esta modalidad y adjunta el archivo.'],422);
    if((int)($upload['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK)json_response(['error'=>'No se pudo recibir el archivo. Vuelve a seleccionarlo.'],422);
    $size=(int)($upload['size']??0);if($size<1||$size>15*1024*1024)json_response(['error'=>'El archivo debe pesar menos de 15 MB.'],422);
    if(!is_uploaded_file((string)($upload['tmp_name']??''))||!class_exists('finfo'))json_response(['error'=>'El archivo recibido no es válido o el servidor no puede verificarlo.'],422);
    $mime=(new finfo(FILEINFO_MIME_TYPE))->file($upload['tmp_name']);$types=['application/pdf'=>'pdf','image/jpeg'=>'jpg','image/png'=>'png'];if(!isset($types[$mime]))json_response(['error'=>'Solo se permiten PDF o escaneos JPG y PNG.'],422);
    $original=substr(preg_replace('/[\\x00-\\x1F\\x7F]/','',basename((string)($upload['name']??'documento'))),0,255);$storageKey=bin2hex(random_bytes(24)).'.'.$types[$mime];$storedPath=null;
    try {
        $storedPath=private_credit_document_path((int)$credit['associate_id'],$creditId,$storageKey);if(!move_uploaded_file($upload['tmp_name'],$storedPath))throw new RuntimeException('No fue posible guardar el archivo privado.');@chmod($storedPath,0600);
        $db->beginTransaction();$status=$current['role']==='superadmin'?'custodiado':'pendiente';$reviewedBy=$status==='custodiado'?$current['id']:null;$reviewedAt=$status==='custodiado'?date('Y-m-d H:i:s'):null;$q=$db->prepare('INSERT INTO credit_documents(credit_application_id,label,original_name,storage_key,mime_type,byte_size,status,created_by,reviewed_by,reviewed_at) VALUES(?,?,?,?,?,?,?,?,?,?)');$q->execute([$creditId,$label,$original,$storageKey,$mime,$size,$status,$current['id'],$reviewedBy,$reviewedAt]);$documentId=(int)$db->lastInsertId();
        if($status==='pendiente'){$summary='Revisar '.$labels[$label].' del crédito #'.$creditId;$payload=['document_id'=>$documentId,'credit_application_id'=>$creditId,'label'=>$label,'original_name'=>$original,'mime_type'=>$mime,'byte_size'=>$size];$q=$db->prepare('INSERT INTO approval_requests(requested_by,operation,summary,payload_json) VALUES(?,?,?,?)');$q->execute([$current['id'],'credit_document_create',substr($summary,0,255),json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)]);audit($db,$current['id'],'solicitud_cambio',(int)$db->lastInsertId(),'solicitar',$summary);}
        else audit($db,$current['id'],'documento_credito',$documentId,'custodiar',$label);
        $db->commit();json_response(['ok'=>true,'pending_approval'=>$status==='pendiente','message'=>$status==='pendiente'?'El soporte quedó privado y pendiente de revisión.':'Soporte guardado en el expediente privado del crédito.'],201);
    } catch(Throwable $error){if($db->inTransaction())$db->rollBack();if($storedPath&&is_file($storedPath))@unlink($storedPath);json_response(['error'=>$error instanceof RuntimeException?$error->getMessage():'No fue posible guardar el soporte.'],422);}
}
if ($action === 'credit-documents' && $method === 'DELETE') {
    $current=require_user(['superadmin','operador']);verify_csrf();$id=(int)($_GET['id']??0);$q=$db->prepare('SELECT d.id,d.credit_application_id,d.label,d.status FROM credit_documents d WHERE d.id=?');$q->execute([$id]);$document=$q->fetch();if(!$document||$document['status']!=='custodiado')json_response(['error'=>'El soporte ya fue retirado o no existe.'],422);
    if($current['role']==='operador'){$summary='Retirar soporte '.$document['label'].' del crédito #'.$document['credit_application_id'];$payload=['document_id'=>$id,'credit_application_id'=>(int)$document['credit_application_id'],'label'=>$document['label']];$q=$db->prepare('INSERT INTO approval_requests(requested_by,operation,summary,payload_json) VALUES(?,?,?,?)');$q->execute([$current['id'],'credit_document_delete',substr($summary,0,255),json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)]);audit($db,$current['id'],'solicitud_cambio',(int)$db->lastInsertId(),'solicitar',$summary);json_response(['ok'=>true,'pending_approval'=>true,'message'=>'La solicitud de retiro quedó pendiente de revisión.'],202);}
    $q=$db->prepare('UPDATE credit_documents SET status="retirado",reviewed_by=?,reviewed_at=NOW() WHERE id=? AND status="custodiado"');$q->execute([$current['id'],$id]);if(!$q->rowCount())json_response(['error'=>'El soporte ya fue retirado.'],422);audit($db,$current['id'],'documento_credito',$id,'retirar',$document['label']);json_response(['ok'=>true,'message'=>'Soporte retirado de la vista operativa; se conserva en la carpeta privada.']);
}
if ($action === 'credit-document-file' && $method === 'GET') {
    $current=require_user();$id=(int)($_GET['id']??0);$q=$db->prepare('SELECT d.original_name,d.storage_key,d.mime_type,d.status,c.id AS credit_id,c.associate_id FROM credit_documents d JOIN credit_applications c ON c.id=d.credit_application_id WHERE d.id=?');$q->execute([$id]);$document=$q->fetch();if(!$document||!in_array($document['status'],['custodiado','pendiente','rechazado'],true))json_response(['error'=>'El documento no está disponible.'],404);if($document['status']!=='custodiado'&&$current['role']!=='superadmin')json_response(['error'=>'No tienes permiso para abrir este documento.'],403);
    try{$path=private_credit_document_path((int)$document['associate_id'],(int)$document['credit_id'],$document['storage_key']);}catch(Throwable $error){json_response(['error'=>'Archivo privado no válido.'],404);}if(!is_file($path))json_response(['error'=>'El archivo no se encuentra en la carpeta privada.'],404);
    $fallback=preg_replace('/[^A-Za-z0-9._-]/','_',basename($document['original_name']));header('Content-Type: '.$document['mime_type']);header('Content-Length: '.filesize($path));header('Content-Disposition: attachment; filename="'.$fallback.'"; filename*=UTF-8\'\''.rawurlencode($document['original_name']));header('X-Content-Type-Options: nosniff');header('Cache-Control: no-store, private');readfile($path);exit;
}
if ($action === 'promissory-documents' && $method === 'GET') {
    $current=require_user();$noteId=(int)($_GET['note_id']??0);if(!$noteId)json_response(['error'=>'Selecciona un pagaré.'],422);
    $condition=$current['role']==='superadmin'?'status<>"retirado"':'status="custodiado"';$q=$db->prepare('SELECT id,promissory_note_id,label,original_name,mime_type,byte_size,status,created_at,reviewed_at FROM promissory_documents WHERE promissory_note_id=? AND '.$condition.' ORDER BY created_at DESC');$q->execute([$noteId]);json_response(['documents'=>$q->fetchAll()]);
}

if ($action === 'promissory-documents' && $method === 'POST') {
    $current=require_user(['superadmin','operador']);verify_csrf();$noteId=(int)($_POST['note_id']??0);$label=substr(clean($_POST['label']??''),0,120);$upload=$_FILES['file']??null;
    if(!$noteId||!$label||!is_array($upload))json_response(['error'=>'Completa el nombre del documento y selecciona un archivo.'],422);
    if((int)($upload['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK)json_response(['error'=>'No se pudo recibir el archivo. Vuelve a seleccionarlo.'],422);
    $size=(int)($upload['size']??0);if($size<1||$size>15*1024*1024)json_response(['error'=>'El archivo debe pesar menos de 15 MB.'],422);
    $note=$db->prepare('SELECT id,note_number FROM promissory_notes WHERE id=? AND status<>"anulado"');$note->execute([$noteId]);$noteRow=$note->fetch();if(!$noteRow)json_response(['error'=>'El pagaré no existe o está anulado.'],422);
    if(!is_uploaded_file((string)($upload['tmp_name']??'')))json_response(['error'=>'El archivo recibido no es válido.'],422);
    if(!class_exists('finfo'))json_response(['error'=>'El servidor no puede verificar el tipo del archivo.'],503);
    $mime=(new finfo(FILEINFO_MIME_TYPE))->file($upload['tmp_name']);$types=['application/pdf'=>'pdf','image/jpeg'=>'jpg','image/png'=>'png'];if(!isset($types[$mime]))json_response(['error'=>'Solo se permiten documentos PDF o escaneos JPG y PNG.'],422);
    $original=substr(preg_replace('/[\x00-\x1F\x7F]/','',basename((string)($upload['name']??'documento'))),0,255);$storageKey=bin2hex(random_bytes(24)).'.'.$types[$mime];$storedPath=null;
    try {
        $storedPath=private_document_path($storageKey);if(!move_uploaded_file($upload['tmp_name'],$storedPath))throw new RuntimeException('No fue posible guardar el archivo privado.');@chmod($storedPath,0600);
        $db->beginTransaction();$status=$current['role']==='superadmin'?'custodiado':'pendiente';$reviewedBy=$status==='custodiado'?$current['id']:null;$reviewedAt=$status==='custodiado'?date('Y-m-d H:i:s'):null;$q=$db->prepare('INSERT INTO promissory_documents(promissory_note_id,label,original_name,storage_key,mime_type,byte_size,status,created_by,reviewed_by,reviewed_at) VALUES(?,?,?,?,?,?,?,?,?,?)');$q->execute([$noteId,$label,$original,$storageKey,$mime,$size,$status,$current['id'],$reviewedBy,$reviewedAt]);$documentId=(int)$db->lastInsertId();
        if($status==='pendiente'){$summary='Custodiar documento '.$label.' del pagaré '.$noteRow['note_number'];$payload=['document_id'=>$documentId,'note_id'=>$noteId,'label'=>$label,'original_name'=>$original,'mime_type'=>$mime,'byte_size'=>$size];$q=$db->prepare('INSERT INTO approval_requests(requested_by,operation,summary,payload_json) VALUES(?,?,?,?)');$q->execute([$current['id'],'promissory_document_create',substr($summary,0,255),json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)]);audit($db,$current['id'],'solicitud_cambio',(int)$db->lastInsertId(),'solicitar',$summary);}
        else audit($db,$current['id'],'documento_pagare',$documentId,'custodiar',$label);
        $db->commit();json_response(['ok'=>true,'pending_approval'=>$status==='pendiente','message'=>$status==='pendiente'?'El archivo quedó en carpeta privada y espera aprobación.':'Documento guardado bajo custodia privada.'],201);
    } catch(Throwable $error){if($db->inTransaction())$db->rollBack();if($storedPath&&is_file($storedPath))@unlink($storedPath);json_response(['error'=>$error instanceof RuntimeException?$error->getMessage():'No fue posible guardar el documento.'],422);}
}

if ($action === 'promissory-notes' && $method === 'GET') { $current=require_user();$visibleStatuses=$current['role']==='superadmin'?"('custodiado','pendiente')":"('custodiado')";$rows=history_rows($db,'SELECT n.*,a.first_name,a.last_name,(SELECT COUNT(*) FROM promissory_documents d WHERE d.promissory_note_id=n.id AND d.status IN '.$visibleStatuses.') AS document_count FROM promissory_notes n JOIN associates a ON a.id=n.associate_id','n','n.created_at DESC,n.id DESC');json_response(['notes'=>$rows]); }
if ($action === 'promissory-documents' && $method === 'DELETE') {
    $current=require_user(['superadmin','operador']);verify_csrf();$id=(int)($_GET['id']??0);if(!$id)json_response(['error'=>'Selecciona el documento.'],422);
    $q=$db->prepare('SELECT id,promissory_note_id,label,status FROM promissory_documents WHERE id=?');$q->execute([$id]);$document=$q->fetch();if(!$document||$document['status']!=='custodiado')json_response(['error'=>'El documento ya fue retirado o no existe.'],422);
    if($current['role']==='operador'){$summary='Retirar documento '.$document['label'].' del pagaré #'.$document['promissory_note_id'];$payload=['document_id'=>$id,'note_id'=>(int)$document['promissory_note_id'],'label'=>$document['label']];$q=$db->prepare('INSERT INTO approval_requests(requested_by,operation,summary,payload_json) VALUES(?,?,?,?)');$q->execute([$current['id'],'promissory_document_delete',substr($summary,0,255),json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)]);audit($db,$current['id'],'solicitud_cambio',(int)$db->lastInsertId(),'solicitar',$summary);json_response(['ok'=>true,'pending_approval'=>true,'message'=>'La solicitud de retiro quedó pendiente de revisión.'],202);}
    $q=$db->prepare('UPDATE promissory_documents SET status="retirado",reviewed_by=?,reviewed_at=NOW() WHERE id=? AND status="custodiado"');$q->execute([$current['id'],$id]);if(!$q->rowCount())json_response(['error'=>'El documento ya fue retirado.'],422);audit($db,$current['id'],'documento_pagare',$id,'retirar',$document['label']);json_response(['ok'=>true,'message'=>'Documento retirado de la vista operativa; se conserva bajo custodia privada.']);
}

if ($action === 'promissory-document-file' && $method === 'GET') {
    $current=require_user();$id=(int)($_GET['id']??0);$q=$db->prepare('SELECT label,original_name,storage_key,mime_type,status FROM promissory_documents WHERE id=?');$q->execute([$id]);$document=$q->fetch();if(!$document||!in_array($document['status'],['custodiado','pendiente','rechazado'],true))json_response(['error'=>'El documento no está disponible.'],404);if($document['status']!=='custodiado'&&$current['role']!=='superadmin')json_response(['error'=>'No tienes permiso para abrir este documento.'],403);if(sensitive_promissory_label((string)$document['label'])&&$current['role']!=='superadmin')json_response(['error'=>'Este archivo contiene datos de salud. Solo el Superadmin puede descargarlo.'],403);
    try{$path=private_document_path($document['storage_key']);}catch(Throwable $error){json_response(['error'=>'Archivo privado no válido.'],404);}if(!is_file($path))json_response(['error'=>'El archivo no se encuentra en la carpeta privada.'],404);
    $fallback=preg_replace('/[^A-Za-z0-9._-]/','_',basename($document['original_name']));header('Content-Type: '.$document['mime_type']);header('Content-Length: '.filesize($path));header('Content-Disposition: attachment; filename="'.$fallback.'"; filename*=UTF-8\'\''.rawurlencode($document['original_name']));header('X-Content-Type-Options: nosniff');header('Cache-Control: no-store, private');readfile($path);exit;
}

if ($action === 'promissory-notes' && $method === 'POST') { $u=require_user(['superadmin','operador']);verify_csrf();$v=body();$a=(int)($v['associate_id']??0);$credit=(int)($v['credit_application_id']??0);$number=substr(clean($v['note_number']??''),0,100);if(!$a||!$credit||!$number)json_response(['error'=>'Asociado, crédito aprobado y número de pagaré son obligatorios.'],422);$check=$db->prepare('SELECT id FROM credit_applications WHERE id=? AND associate_id=? AND status IN ("aprobada","desembolsada")');$check->execute([$credit,$a]);if(!$check->fetchColumn())json_response(['error'=>'Selecciona un crédito aprobado que pertenezca a este asociado.'],422);queue_operator_change($db,$u,'promissory_note_create','Registrar pagaré ' . $number,$v);try{$q=$db->prepare('INSERT INTO promissory_notes(associate_id,credit_application_id,note_number,status,notes,created_by)VALUES(?,?,?,?,?,?)');$q->execute([$a,$credit,$number,'borrador',substr(clean($v['notes']??''),0,255),$u['id']]);audit($db,$u['id'],'pagare',(int)$db->lastInsertId(),'crear',$number);json_response(['ok'=>true],201);}catch(Throwable $e){json_response(['error'=>'Ese número de pagaré ya existe.'],422);}}
if ($action === 'dashboard' && $method === 'GET') {
    $current = require_user();
    $permissions = $current['role'] === 'superadmin' ? ['all' => true] : role_permissions($db, $current['role']);
    $canView = static fn(string $module): bool => $current['role'] === 'superadmin' || !empty($permissions[$module]['view']);
    $metrics = [
        'asociados' => $canView('associates') ? (int)$db->query('SELECT COUNT(*) FROM associates WHERE status="activo"')->fetchColumn() : null,
        'afiliaciones_pendientes' => $canView('affiliations') ? (int)$db->query('SELECT COUNT(*) FROM affiliation_requests WHERE status="en_revision"')->fetchColumn() : null,
        'pagos_aplicados' => $canView('payments') ? (float)$db->query('SELECT COALESCE(SUM(amount),0) FROM payments WHERE status="aplicado"')->fetchColumn() : null,
        'cartera_abierta' => null,
    ];
    if ($canView('receivables') || $canView('credits')) {
        $receivables = $canView('receivables') ? (float)$db->query('SELECT COALESCE(SUM(amount),0) FROM receivables WHERE status IN ("por_vencer","vencida")')->fetchColumn() : 0;
        $installments = $canView('credits') ? (float)$db->query('SELECT COALESCE(SUM(total_amount-paid_amount),0) FROM credit_installments WHERE status="pendiente"')->fetchColumn() : 0;
        $metrics['cartera_abierta'] = $receivables + $installments;
    }
    json_response(['metrics' => $metrics]);
}
if ($action === 'users' && $method === 'GET') { require_user(['superadmin']);json_response(['users'=>$db->query('SELECT id,full_name,email,role,active,created_at FROM internal_users ORDER BY full_name')->fetchAll()]); }
if ($action === 'users' && $method === 'POST') { $u=require_user(['superadmin']);verify_csrf();$v=body();$name=substr(clean($v['full_name']??''),0,160);$email=strtolower(substr(clean($v['email']??''),0,190));$role=clean($v['role']??'');$password=(string)($v['password']??'');if(!$name||!filter_var($email,FILTER_VALIDATE_EMAIL)||$role!=='operador'||strlen($password)<12)json_response(['error'=>'Completa nombre, correo y una contraseña de mínimo 12 caracteres para crear una cuenta de Supervisor.'],422);try{$q=$db->prepare('INSERT INTO internal_users(full_name,email,password_hash,role)VALUES(?,?,?,"operador")');$q->execute([$name,$email,password_hash($password,PASSWORD_DEFAULT)]);audit($db,$u['id'],'usuario',(int)$db->lastInsertId(),'crear',$email);json_response(['ok'=>true],201);}catch(Throwable $e){json_response(['error'=>'Ese correo ya está registrado.'],422);}}
if ($action === 'users' && $method === 'PATCH') {
    $current=require_user(['superadmin']);verify_csrf();$payload=body();$id=(int)($payload['id']??0);$active=filter_var($payload['active']??null,FILTER_VALIDATE_BOOLEAN,FILTER_NULL_ON_FAILURE);
    if(!$id||$active===null)json_response(['error'=>'Selecciona una cuenta de Supervisor y el estado que deseas aplicar.'],422);
    if($id===$current['id'])json_response(['error'=>'No puedes desactivar tu propia cuenta Superadmin.'],422);
    $q=$db->prepare('SELECT id,full_name,email,role,active FROM internal_users WHERE id=? LIMIT 1');$q->execute([$id]);$target=$q->fetch();
    if(!$target||$target['role']!=='operador')json_response(['error'=>'Solo puedes cambiar el estado de cuentas de Supervisor.'],422);
    $q=$db->prepare('UPDATE internal_users SET active=? WHERE id=?');$q->execute([$active?1:0,$id]);
    audit($db,$current['id'],'usuario',$id,$active?'activar':'desactivar',$target['email']);
    json_response(['ok'=>true,'user'=>['id'=>$id,'active'=>$active?1:0],'message'=>$active?'Acceso del Supervisor activado.':'Acceso del Supervisor suspendido.']);
}
if ($action === 'audit-log' && $method === 'GET') { require_user(['superadmin']);$rows=$db->query('SELECT l.id,l.entity,l.entity_id,l.action,l.detail,l.created_at,u.full_name AS user_name FROM audit_log l LEFT JOIN internal_users u ON u.id=l.user_id ORDER BY l.created_at DESC,l.id DESC LIMIT 200')->fetchAll();json_response(['entries'=>$rows]); }
if ($action === 'receivables' && $method === 'GET') {
    require_user();
    $rate=$db->query("SELECT rate_percent FROM monthly_usury_rates WHERE effective_month=DATE_FORMAT(CURDATE(),'%Y-%m')")->fetchColumn();
    $rows=$db->query('SELECT r.*,a.first_name,a.last_name,GREATEST(DATEDIFF(CURDATE(),r.due_date),0) AS days_overdue FROM receivables r JOIN associates a ON a.id=r.associate_id ORDER BY r.due_date,r.id LIMIT 100')->fetchAll();
    foreach($rows as &$row){$days=(int)$row['days_overdue'];$open=!in_array($row['status'],['pagada','anulada'],true);$row['status']=$open&&$days>0?'vencida':($open?'por_vencer':$row['status']);$row['late_interest']=$open&&$days>0&&$rate!==false?(float)$row['amount']*((float)$rate/100)/360*$days:null;$row['usury_rate_percent']=$rate===false?null:(float)$rate;}
    unset($row);
    $scheduled=$db->query('SELECT i.id,i.credit_application_id,i.installment_number,c.associate_id,i.due_date,(i.total_amount-i.paid_amount) AS amount,i.status,a.first_name,a.last_name,GREATEST(DATEDIFF(CURDATE(),i.due_date),0) AS days_overdue FROM credit_installments i JOIN credit_applications c ON c.id=i.credit_application_id JOIN associates a ON a.id=c.associate_id WHERE i.status<>"anulada" AND i.total_amount>i.paid_amount ORDER BY i.due_date,i.id LIMIT 300')->fetchAll();
    foreach($scheduled as $item){$open=$item['status']==='pendiente';$days=$open?(int)$item['days_overdue']:0;$item['reference']='Crédito #'.$item['credit_application_id'].' · cuota '.$item['installment_number'];$item['status']=$open&&$days>0?'vencida':($open?'por_vencer':'pagada');$item['days_overdue']=$days;$item['late_interest']=$open&&$days>0&&$rate!==false?(float)$item['amount']*((float)$rate/100)/360*$days:null;$item['usury_rate_percent']=$rate===false?null:(float)$rate;$rows[]=$item;}
    usort($rows,static function(array $a,array $b):int{return strcmp((string)$a['due_date'],(string)$b['due_date']);});json_response(['receivables'=>$rows]);
}
if ($action === 'whatsapp-collections' && $method === 'GET') {
    require_user();
    $stored=$db->query('SELECT setting_value FROM app_settings WHERE setting_key="whatsapp_collection_settings"')->fetchColumn();
    $settings=is_string($stored)?(json_decode($stored,true)?:[]):[];
    if(!$settings)$settings=['days_before'=>3,'days_overdue'=>1,'send_time'=>'09:00','max_per_day'=>50,'template'=>'Hola {nombre}. Te recordamos el pago de {valor} por {obligacion}, con vencimiento el {vencimiento} ({plazo}). Mora estimada: {mora_estim}. Si ya pagaste, ignora este mensaje o envíanos el comprobante. FEGCON.'];
    $contacts=$db->query('SELECT id,first_name,last_name,phone,status FROM associates WHERE status="activo" ORDER BY last_name,first_name')->fetchAll();
    $consents=$db->query('SELECT associate_id,status,consented_at,updated_at FROM whatsapp_collection_consents')->fetchAll();
    $logs=$db->query('SELECT l.*,a.first_name,a.last_name,u.full_name AS opened_by FROM whatsapp_collection_log l JOIN associates a ON a.id=l.associate_id JOIN internal_users u ON u.id=l.created_by ORDER BY l.created_at DESC,l.id DESC LIMIT 100')->fetchAll();
    json_response(['settings'=>$settings,'associates'=>$contacts,'consents'=>$consents,'logs'=>$logs]);
}
if ($action === 'whatsapp-collections' && $method === 'POST') {
    $current=require_user(['superadmin','operador']);verify_csrf();$v=body();$kind=clean($v['kind']??'');
    if($kind==='settings'){
        $before=(int)($v['days_before']??-1);$overdue=(int)($v['days_overdue']??-1);$limit=(int)($v['max_per_day']??0);$time=clean($v['send_time']??'');$template=trim((string)($v['template']??''));
        if($before<0||$before>30||$overdue<0||$overdue>90||$limit<1||$limit>500||!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/',$time)||strlen($template)<20||strlen($template)>1500)json_response(['error'=>'Revisa los días de aviso, el límite diario, la hora de revisión y el mensaje (20 a 1.500 caracteres).'],422);
        $settings=['days_before'=>$before,'days_overdue'=>$overdue,'send_time'=>$time,'max_per_day'=>$limit,'template'=>$template];
        $q=$db->prepare('INSERT INTO app_settings(setting_key,setting_value,updated_by) VALUES("whatsapp_collection_settings",?,?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value),updated_by=VALUES(updated_by)');$q->execute([json_encode($settings,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),$current['id']]);audit($db,$current['id'],'whatsapp',0,'configurar','Criterios y plantilla de seguimiento');json_response(['ok'=>true,'settings'=>$settings,'message'=>'Criterios y mensaje guardados. Los enlaces wa.me requieren revisión y envío manual.']);
    }
    if($kind==='log'){
        $associate=(int)($v['associate_id']??0);$obligation=(int)($v['obligation_id']??0);$type=clean($v['obligation_type']??'receivable');
        if(!$associate||!$obligation||!in_array($type,['receivable','installment'],true))json_response(['error'=>'No se pudo registrar la apertura del enlace.'],422);
        $sql=$type==='installment'?'SELECT a.phone FROM associates a JOIN whatsapp_collection_consents c ON c.associate_id=a.id AND c.status="autorizado" JOIN credit_applications ca ON ca.associate_id=a.id JOIN credit_installments i ON i.credit_application_id=ca.id WHERE a.id=? AND i.id=? AND i.status="pendiente" AND i.total_amount>i.paid_amount LIMIT 1':'SELECT a.phone FROM associates a JOIN whatsapp_collection_consents c ON c.associate_id=a.id AND c.status="autorizado" JOIN receivables r ON r.associate_id=a.id WHERE a.id=? AND r.id=? AND r.status IN ("por_vencer","vencida") LIMIT 1';$q=$db->prepare($sql);$q->execute([$associate,$obligation]);$phone=$q->fetchColumn();
        if(!$phone)json_response(['error'=>'No hay autorización vigente o la obligación ya no está abierta.'],409);
        if(normalize_whatsapp_phone((string)$phone)===''||normalize_whatsapp_phone((string)($v['phone']??''))!==normalize_whatsapp_phone((string)$phone))json_response(['error'=>'El teléfono cambió o no es un celular colombiano válido. Actualiza la ficha antes de continuar.'],409);
        $duplicate=$db->prepare('SELECT COUNT(*) FROM whatsapp_collection_log WHERE obligation_type=? AND obligation_id=? AND created_at>=CURRENT_DATE()');$duplicate->execute([$type,$obligation]);if((int)$duplicate->fetchColumn()>0)json_response(['error'=>'Ya se abrió el enlace de esta obligación hoy.'],409);
        $q=$db->prepare('INSERT INTO whatsapp_collection_log(associate_id,obligation_type,obligation_id,phone,created_by) VALUES(?,?,?,?,?)');$q->execute([$associate,$type,$obligation,$phone,$current['id']]);$id=(int)$db->lastInsertId();audit($db,$current['id'],'whatsapp',$id,'abrir_wa_me','Enlace abierto; envío no confirmado');json_response(['ok'=>true,'id'=>$id,'message'=>'Enlace abierto. El operador debe revisar el contenido y pulsar Enviar en WhatsApp.'],201);
    }
    json_response(['error'=>'Tipo de operación inválido.'],422);
}
if ($action === 'whatsapp-collections' && $method === 'PATCH') {
    $current=require_user(['superadmin','operador']);verify_csrf();$v=body();$associate=(int)($v['associate_id']??0);$status=clean($v['status']??'');
    if(!$associate||!in_array($status,['autorizado','revocado'],true))json_response(['error'=>'Selecciona asociado y estado de autorización.'],422);
    $check=$db->prepare('SELECT phone FROM associates WHERE id=? AND status="activo"');$check->execute([$associate]);$phone=$check->fetchColumn();if(!$phone||normalize_whatsapp_phone((string)$phone)==='')json_response(['error'=>'El asociado debe estar activo y tener un celular colombiano válido.'],422);
    $q=$db->prepare('INSERT INTO whatsapp_collection_consents(associate_id,status,consented_at,updated_by) VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE status=VALUES(status),consented_at=VALUES(consented_at),updated_by=VALUES(updated_by)');$q->execute([$associate,$status,$status==='autorizado'?date('Y-m-d H:i:s'):null,$current['id']]);audit($db,$current['id'],'whatsapp',$associate,'consentimiento_'.$status,'Autorización para enlace WhatsApp');json_response(['ok'=>true,'message'=>$status==='autorizado'?'Autorización registrada.':'Autorización revocada.']);
}
if ($action === 'receivables' && $method === 'POST') { $u=require_user(['superadmin','operador']);verify_csrf();$v=body();$a=(int)($v['associate_id']??0);$amount=(float)($v['amount']??0);$ref=substr(clean($v['reference']??''),0,100);$date=clean($v['due_date']??'');if(!$a||!$ref||$amount<=0||!$date)json_response(['error'=>'Completa asociado, referencia, vencimiento y valor.'],422);queue_operator_change($db,$u,'receivable_create','Registrar obligación ' . $ref,$v);$q=$db->prepare('INSERT INTO receivables(associate_id,reference,due_date,amount,created_by)VALUES(?,?,?,?,?)');$q->execute([$a,$ref,$date,$amount,$u['id']]);audit($db,$u['id'],'cartera',(int)$db->lastInsertId(),'crear',$ref);json_response(['ok'=>true],201); }
json_response(['error' => 'Ruta no encontrada.'], 404);
