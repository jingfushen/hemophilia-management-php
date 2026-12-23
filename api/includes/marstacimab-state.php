<?php

const MARSTACIMAB_PROTECTION_HOURS = 168;

function marstacimabPatientIdentifiers(PDO $db, $patientId) {
    $patientId = trim((string)$patientId);
    if ($patientId === '') {
        throw new InvalidArgumentException('患者ID不能为空');
    }

    $stmt = $db->prepare('SELECT id, phone FROM patients WHERE id = ? OR phone = ? LIMIT 1');
    $stmt->execute([$patientId, $patientId]);
    $patient = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$patient) {
        throw new InvalidArgumentException('患者不存在');
    }

    return array_values(array_unique(array_filter([
        (string)$patient['id'],
        (string)($patient['phone'] ?? ''),
        $patientId,
    ], function ($value) {
        return $value !== '';
    })));
}

function marstacimabCanonicalPatientId(PDO $db, $patientId) {
    $identifiers = marstacimabPatientIdentifiers($db, $patientId);
    $stmt = $db->prepare('SELECT id FROM patients WHERE id = ? OR phone = ? LIMIT 1');
    $stmt->execute([(string)$patientId, (string)$patientId]);
    $resolved = $stmt->fetchColumn();
    return $resolved !== false && $resolved !== null && $resolved !== ''
        ? (string)$resolved
        : $identifiers[0];
}

function marstacimabNormalizeInjectionTime($value) {
    $value = trim((string)$value);
    if ($value === '') {
        throw new InvalidArgumentException('请选择注射时间');
    }

    $formats = ['Y-m-d H:i:s', 'Y-m-d H:i', 'Y-m-d\TH:i:s', 'Y-m-d\TH:i'];
    $parsed = null;
    foreach ($formats as $format) {
        $candidate = DateTime::createFromFormat('!' . $format, $value);
        $errors = DateTime::getLastErrors();
        $hasErrors = is_array($errors) && (($errors['warning_count'] ?? 0) > 0 || ($errors['error_count'] ?? 0) > 0);
        if ($candidate && !$hasErrors && $candidate->format($format) === $value) {
            $parsed = $candidate;
            break;
        }
    }

    if (!$parsed) {
        throw new InvalidArgumentException('注射时间格式无效');
    }
    if ($parsed->getTimestamp() > time() + 300) {
        throw new InvalidArgumentException('注射时间不能晚于当前时间');
    }

    return $parsed->format('Y-m-d H:i:s');
}

function marstacimabProtectionState($injectionTime, $now = null) {
    $injectionTs = strtotime((string)$injectionTime);
    $now = $now === null ? time() : (int)$now;
    if ($injectionTs === false || $injectionTs > $now + 300) {
        return ['is_protected' => false, 'remaining_hours' => 0.0, 'elapsed_hours' => null];
    }

    $elapsed = max(0.0, ($now - $injectionTs) / 3600);
    $remaining = max(0.0, min((float)MARSTACIMAB_PROTECTION_HOURS, MARSTACIMAB_PROTECTION_HOURS - $elapsed));
    return [
        'is_protected' => $elapsed < MARSTACIMAB_PROTECTION_HOURS,
        'remaining_hours' => round($remaining, 1),
        'elapsed_hours' => round($elapsed, 1),
    ];
}
