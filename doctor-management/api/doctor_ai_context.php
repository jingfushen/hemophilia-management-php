<?php
/**
 * Doctor AI Context Data API
 * GET /doctor-management/api/doctor_ai_context.php
 *
 * Returns de-identified data for AI context injection.
 * Supports: single patient query, patient search, department overview.
 *
 * Parameters:
 *   action = patient_data  → patient_id required
 *   action = search_patients → q (name/phone/id search)
 *   action = dept_overview → no extra params
 *   action = patient_bleeding_stats → patient_id, months(default 6)
 */

require_once __DIR__ . '/config.php';

// CORS 由 config.php 处理
header('Content-Type: application/json; charset=utf-8');

$action = $_GET['action'] ?? '';

$auth = getCurrentAuthContext();
$loginType = $auth['login_type'] ?? '';
$requestedDoctorId = trim((string)($_SERVER['HTTP_X_DOCTOR_ID'] ?? $_GET['doctor_id'] ?? ''));
$doctorId = $loginType === 'doctor' ? trim((string)($auth['user_id'] ?? '')) : $requestedDoctorId;
if ($loginType === 'doctor' && $requestedDoctorId !== '' && $requestedDoctorId !== $doctorId) {
    jsonResponse(false, null, 'Cannot act as another doctor');
    exit;
}

try {
    $db = getDBConnection();

    switch ($action) {
        case 'patient_data':
            getPatientData($db);
            break;
        case 'search_patients':
            searchPatients($db);
            break;
        case 'dept_overview':
            getDeptOverview($db);
            break;
        case 'patient_bleeding_stats':
            getPatientBleedingStats($db);
            break;
        default:
            jsonResponse(false, null, 'Unknown action: ' . $action);
    }
} catch (Exception $e) {
    error_log('doctor_ai_context error: ' . $e->getMessage());
    jsonResponse(false, null, 'Internal error');
}

/**
 * Get de-identified patient clinical data for AI context.
 * Excludes: name, phone, id_card, address, email
 */
function getPatientData($db) {
    $patientId = trim($_GET['patient_id'] ?? '');
    if (empty($patientId)) {
        jsonResponse(false, null, 'patient_id required');
        return;
    }

    // Try by primary key first, then by phone
    $stmt = $db->prepare("
        SELECT id, weight, hemophilia_type, half_life, baseline_activity,
               recovery_rate, inhibitor, created_at
        FROM patients WHERE id = ?
    ");
    $stmt->execute([$patientId]);
    $patient = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$patient) {
        $stmt2 = $db->prepare("
            SELECT id, weight, hemophilia_type, half_life, baseline_activity,
                   recovery_rate, inhibitor, created_at
            FROM patients WHERE phone = ? LIMIT 1
        ");
        $stmt2->execute([$patientId]);
        $patient = $stmt2->fetch(PDO::FETCH_ASSOC);
    }

    if (!$patient) {
        jsonResponse(false, null, 'Patient not found');
        return;
    }

    $resolvedId = $patient['id'];

    // Latest injection record
    $stmt3 = $db->prepare("
        SELECT injection_time, injection_dosage, factor_type, post_injection_activity,
               injection_site, injection_site, bleeding_site, bleeding_side, notes
        FROM injection_records
        WHERE patient_id = ?
        ORDER BY injection_time DESC LIMIT 1
    ");
    $stmt3->execute([$resolvedId]);
    $latestInjection = $stmt3->fetch(PDO::FETCH_ASSOC) ?: null;

    // Calculate current activity
    $currentActivity = null;
    $halfLife = $patient['half_life'] ? floatval($patient['half_life']) : null;
    $baseline = $patient['baseline_activity'] ? floatval($patient['baseline_activity']) : 0;

    if ($halfLife && $latestInjection && $latestInjection['post_injection_activity']) {
        $lastActivity = floatval($latestInjection['post_injection_activity']);
        $lastTime = new DateTime($latestInjection['injection_time']);
        $now = new DateTime();
        $hoursDiff = ($now->getTimestamp() - $lastTime->getTimestamp()) / 3600;
        $decayFactor = pow(2, $hoursDiff / $halfLife);
        $currentActivity = round($baseline + max(0, $lastActivity - $baseline) / $decayFactor, 2);
    } else {
        $currentActivity = $baseline;
    }

    // Recent bleeding stats
    $stmt4 = $db->prepare("
        SELECT COUNT(*) as count FROM injection_records
        WHERE patient_id = ? AND injection_site IN ('出血后治疗', 'bleeding_treatment')
          AND injection_time >= DATE_SUB(NOW(), INTERVAL 30 DAY)
    ");
    $stmt4->execute([$resolvedId]);
    $bleeding30d = intval($stmt4->fetch()['count']);

    $stmt5 = $db->prepare("
        SELECT COUNT(*) as count FROM injection_records
        WHERE patient_id = ? AND injection_site IN ('出血后治疗', 'bleeding_treatment')
          AND injection_time >= DATE_SUB(NOW(), INTERVAL 180 DAY)
    ");
    $stmt5->execute([$resolvedId]);
    $bleeding180d = intval($stmt5->fetch()['count']);

    // Target joints
    $stmt6 = $db->prepare("
        SELECT site_name, bleeding_count_6m, is_pseudotumor, created_at
        FROM target_joint_records
        WHERE patient_id = ? AND (bleeding_count_6m >= 3 OR is_pseudotumor = 1)
    ");
    $stmt6->execute([$resolvedId]);
    $targetJoints = $stmt6->fetchAll(PDO::FETCH_ASSOC);

    // Recovery rate normalization (>10 means percentage, convert to decimal)
    $rawRecovery = $patient['recovery_rate'] ? floatval($patient['recovery_rate']) : null;
    $recoveryRate = ($rawRecovery !== null && $rawRecovery > 10) ? round($rawRecovery / 100, 2) : $rawRecovery;

    $data = [
        'patient_id' => strval($resolvedId),
        'weight' => $patient['weight'] ? floatval($patient['weight']) : null,
        'hemophilia_type' => $patient['hemophilia_type'] ?: null,
        'half_life' => $halfLife,
        'baseline_activity' => $baseline,
        'recovery_rate' => $recoveryRate,
        'inhibitor' => intval($patient['inhibitor']),
        'current_activity' => $currentActivity,
        'bleeding_30d' => $bleeding30d,
        'bleeding_180d' => $bleeding180d,
        'target_joints' => $targetJoints,
        'created_at' => $patient['created_at'],
        'latest_injection' => $latestInjection ? [
            'injection_time' => $latestInjection['injection_time'],
            'dosage' => floatval($latestInjection['injection_dosage']),
            'factor_type' => $latestInjection['factor_type'],
            'post_activity' => floatval($latestInjection['post_injection_activity']),
            'injection_site' => $latestInjection['injection_site'],
            'injection_site' => $latestInjection['injection_site'],
            'bleeding_site' => $latestInjection['bleeding_site'],
            'bleeding_side' => $latestInjection['bleeding_side'],
        ] : null,
    ];

    jsonResponse(true, 'ok', $data);
}

/**
 * Search patients by name, phone, or ID.
 * Returns PII (name/phone) for doctor-facing search UI.
 * These fields are NOT passed to the AI — only used in the frontend.
 */
function searchPatients($db) {
    $q = trim($_GET['q'] ?? '');
    if (empty($q) || mb_strlen($q) < 1) {
        jsonResponse(false, null, 'Search query required');
        return;
    }

    // Search by ID exact match first
    if (is_numeric($q)) {
        $stmt = $db->prepare("
            SELECT id, name, phone, hemophilia_type, DATE(created_at) as reg_date
            FROM patients WHERE id = ? LIMIT 1
        ");
        $stmt->execute([intval($q)]);
        $result = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (!empty($result)) {
            jsonResponse(true, 'ok', $result);
            return;
        }
    }

    // Search by name or phone (fuzzy LIKE)
    $stmt = $db->prepare("
        SELECT id, name, phone, hemophilia_type, DATE(created_at) as reg_date
        FROM patients
        WHERE name LIKE ? OR phone LIKE ?
        ORDER BY id DESC LIMIT 20
    ");
    $like = '%' . $q . '%';
    $stmt->execute([$like, $like]);
    $results = $stmt->fetchAll(PDO::FETCH_ASSOC);

    jsonResponse(true, 'ok', $results ?: []);
}

/**
 * Get department-wide aggregated statistics
 */
function getDeptOverview($db) {
    // Total patients
    $totalPatients = intval($db->query("SELECT COUNT(*) FROM patients")->fetchColumn());

    // Type distribution
    $typeDist = $db->query("
        SELECT hemophilia_type, COUNT(*) as count
        FROM patients GROUP BY hemophilia_type
    ")->fetchAll(PDO::FETCH_ASSOC);

    // Patients with bleeding > 4 in last 30 days
    $highBleeders = intval($db->query("
        SELECT COUNT(DISTINCT patient_id) FROM (
            SELECT patient_id, COUNT(*) as cnt
            FROM injection_records
            WHERE injection_site IN ('出血后治疗', 'bleeding_treatment')
              AND injection_time >= DATE_SUB(NOW(), INTERVAL 30 DAY)
            GROUP BY patient_id HAVING cnt > 4
        ) t
    ")->fetchColumn());

    // Active target joints
    try {
        $targetJointCount = intval($db->query("
            SELECT COUNT(*) FROM target_joint_records WHERE status = 'active'
        ")->fetchColumn());
    } catch (Throwable $e) {
        $targetJointCount = intval($db->query("SELECT COUNT(*) FROM target_joint_records")->fetchColumn());
    }

    // Open alerts
    $openAlerts = intval($db->query("
        SELECT COUNT(*) FROM risk_alerts WHERE status = 'open'
    ")->fetchColumn());

    // Patients with inhibitor
    $inhibitorCount = intval($db->query("
        SELECT COUNT(*) FROM patients WHERE inhibitor = 1
    ")->fetchColumn());

    // Low compliance patients (no injection in 14 days)
    $lowCompliance = intval($db->query("
        SELECT COUNT(*) FROM patients p
        WHERE p.id NOT IN (
            SELECT DISTINCT patient_id FROM injection_records
            WHERE injection_time >= DATE_SUB(NOW(), INTERVAL 14 DAY)
        )
    ")->fetchColumn());

    jsonResponse(true, 'ok', [
        'total_patients' => $totalPatients,
        'type_distribution' => $typeDist,
        'high_bleeders_30d' => $highBleeders,
        'active_target_joints' => $targetJointCount,
        'open_alerts' => $openAlerts,
        'inhibitor_patients' => $inhibitorCount,
        'low_compliance_patients' => $lowCompliance,
    ]);
}

/**
 * Get bleeding stats by site for a specific patient
 */
function getPatientBleedingStats($db) {
    $patientId = trim($_GET['patient_id'] ?? '');
    $months = intval($_GET['months'] ?? 6);
    if (empty($patientId)) {
        jsonResponse(false, null, 'patient_id required');
        return;
    }

    // Monthly bleeding counts
    $stmt = $db->prepare("
        SELECT DATE_FORMAT(injection_time, '%Y-%m') as month, COUNT(*) as count
        FROM injection_records
        WHERE patient_id = ? AND injection_site IN ('出血后治疗', 'bleeding_treatment')
          AND injection_time >= DATE_SUB(NOW(), INTERVAL ? MONTH)
        GROUP BY DATE_FORMAT(injection_time, '%Y-%m')
        ORDER BY month
    ");
    $stmt->execute([$patientId, $months]);
    $monthlyStats = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Bleeding by site
    $stmt2 = $db->prepare("
        SELECT COALESCE(bleeding_site, 'unknown') as site,
               COALESCE(bleeding_side, '') as side,
               COUNT(*) as count
        FROM injection_records
        WHERE patient_id = ? AND injection_site IN ('出血后治疗', 'bleeding_treatment')
          AND injection_time >= DATE_SUB(NOW(), INTERVAL ? MONTH)
        GROUP BY bleeding_site, bleeding_side
        ORDER BY count DESC
    ");
    $stmt2->execute([$patientId, $months]);
    $siteStats = $stmt2->fetchAll(PDO::FETCH_ASSOC);

    jsonResponse(true, 'ok', [
        'monthly' => $monthlyStats,
        'by_site' => $siteStats,
        'period_months' => $months,
    ]);
}
