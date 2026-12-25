<?php
/**
 * Shared display + clinical helpers.
 */

/** "Farhana Rahman" and "Dr. Farhana Rahman" both become "Dr. Farhana Rahman". */
function mc_dr(?string $name): string {
    $clean = trim((string)preg_replace('/^(\s*Dr\.?\s+)+/i', '', trim((string)$name)));
    if ($clean === '') {
        return 'Doctor';
    }
    return preg_match('/^(Prof|Assoc|Asst)\b/i', $clean) ? $clean : 'Dr. ' . $clean;
}

/** Link to a stored medical file through the access-controlled download endpoint. */
function mc_file_url(string $kind, int $id): string {
    return APP_URL . '/download.php?' . http_build_query([$kind => $id]);
}

/**
 * Copy the medicines of a new prescription into the patient's active medicine list,
 * so "My medicines", the dashboard and the doctor's summary all show them.
 */
function mc_sync_patient_medication(PDO $db, array $rx, array $med): void {
    $find = $db->prepare("SELECT id FROM medications WHERE LOWER(generic_name) = LOWER(?) OR LOWER(brand_name) = LOWER(?) ORDER BY id ASC LIMIT 1");
    $find->execute([$med['name'], $med['name']]);
    $medicationId = (int)$find->fetchColumn();
    $find->closeCursor();

    if ($medicationId === 0) {
        $form = strtoupper($med['form']);
        $forms = ['TABLET', 'CAPSULE', 'SYRUP', 'INJECTION', 'INHALER', 'CREAM', 'DROP', 'SUPPOSITORY'];
        $form = rtrim($form, 'S') === 'DROP' ? 'DROP' : $form;
        $db->prepare("INSERT INTO medications (generic_name, strength, dosage_form) VALUES (?, ?, ?)")
            ->execute([$med['name'], $med['strength'] ?: null, in_array($form, $forms, true) ? $form : 'OTHER']);
        $medicationId = (int)$db->lastInsertId();
    }

    // A repeat prescription replaces the earlier active entry instead of duplicating it
    $db->prepare("UPDATE patient_medications SET status = 'COMPLETED', ended_at = ? WHERE patient_id = ? AND medication_id = ? AND status = 'ACTIVE'")
        ->execute([date('Y-m-d'), $rx['patient_id'], $medicationId]);
    $db->prepare("
        INSERT INTO patient_medications
            (patient_id, medication_id, dosage, frequency, started_at, status, prescribed_by, prescription_id)
        VALUES (?, ?, ?, ?, ?, 'ACTIVE', ?, ?)
    ")->execute([
        $rx['patient_id'], $medicationId, $med['dosage'], $med['frequency'],
        date('Y-m-d'), $rx['doctor_id'], $rx['prescription_id'],
    ]);
}

/**
 * Check one uploaded document. Returns null when it can be stored, otherwise a message for the user.
 */
function mc_upload_problem(string $name, int $error, int $size): ?string {
    if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE || $size > MAX_UPLOAD_SIZE_MB * 1024 * 1024) {
        return $name . ' is too large. The limit is ' . MAX_UPLOAD_SIZE_MB . ' MB.';
    }
    if ($error !== UPLOAD_ERR_OK) {
        return $name . ' did not upload completely. Please try again.';
    }
    if (!in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), ALLOWED_DOC_EXTENSIONS, true)) {
        return $name . ' is not a supported file type. Use ' . strtoupper(implode(', ', ALLOWED_DOC_EXTENSIONS)) . '.';
    }
    return null;
}

/**
 * Next free public number for a new record, such as DR-000128. It follows the highest number in
 * use: row ids and public numbers can differ, and a number taken from the row id could be in use.
 */
function mc_next_uid(PDO $db, string $table, string $column, string $prefix): string {
    $start = strlen($prefix) + 1;
    $max = (int)$db->query("SELECT MAX(CAST(SUBSTR({$column}, {$start}) AS UNSIGNED)) FROM {$table} WHERE {$column} LIKE '{$prefix}%'")->fetchColumn();
    return sprintf('%s%06d', $prefix, $max + 1);
}

/**
 * All 64 districts of Bangladesh (sorted alphabetically), optionally merged with
 * any additional district/city names present in the database.
 */
function mc_bd_districts(array $extra = []): array {
    $districts = [
        'Bagerhat', 'Bandarban', 'Barguna', 'Barishal', 'Bhola', 'Bogura',
        'Brahmanbaria', 'Chandpur', 'Chapainawabganj', 'Chattogram', 'Chuadanga',
        'Cox\'s Bazar', 'Cumilla', 'Dhaka', 'Dinajpur', 'Faridpur', 'Feni',
        'Gaibandha', 'Gazipur', 'Gopalganj', 'Habiganj', 'Jamalpur', 'Jashore',
        'Jhalokati', 'Jhenaidah', 'Joypurhat', 'Khagrachhari', 'Khulna',
        'Kishoreganj', 'Kurigram', 'Kushtia', 'Lakshmipur', 'Lalmonirhat',
        'Madaripur', 'Magura', 'Manikganj', 'Meherpur', 'Moulvibazar',
        'Munshiganj', 'Mymensingh', 'Naogaon', 'Narail', 'Narayanganj',
        'Narsingdi', 'Natore', 'Netrokona', 'Nilphamari', 'Noakhali', 'Pabna',
        'Panchagarh', 'Patuakhali', 'Pirojpur', 'Rajbari', 'Rajshahi',
        'Rangamati', 'Rangpur', 'Satkhira', 'Shariatpur', 'Sherpur',
        'Sirajganj', 'Sunamganj', 'Sylhet', 'Tangail', 'Thakurgaon',
    ];

    $seen = [];
    foreach ($districts as $d) {
        $seen[strtolower($d)] = $d;
    }
    foreach ($extra as $item) {
        $val = trim((string)$item);
        if ($val !== '' && !isset($seen[strtolower($val)])) {
            $seen[strtolower($val)] = $val;
        }
    }

    $result = array_values($seen);
    natcasesort($result);
    return array_values($result);
}
