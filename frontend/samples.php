<?php
$pageTitle = 'Samples';
$activePage = 'samples';
require __DIR__ . '/includes/auth.php';
require __DIR__ . '/includes/db.php';
require __DIR__ . '/includes/audit.php';

date_default_timezone_set('Australia/Sydney');

function h($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function parseBiomarkerCsv(array $file, array $biomarkers): array
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        throw new RuntimeException('The uploaded CSV could not be read. Please try again.');
    }
    if (($file['size'] ?? 0) > 1024 * 1024) {
        throw new RuntimeException('The CSV file must be no larger than 1 MB.');
    }
    if (!is_uploaded_file($file['tmp_name'] ?? '')) {
        throw new RuntimeException('The uploaded CSV could not be read. Please try again.');
    }

    $handle = fopen($file['tmp_name'], 'rb');
    if ($handle === false) {
        throw new RuntimeException('The uploaded CSV could not be opened.');
    }

    try {
        $headers = fgetcsv($handle, null, ',', '"', '');
        if ($headers === false) {
            throw new RuntimeException('The CSV file is empty.');
        }
        $headers = array_map(static fn($header): string => trim((string) $header), $headers);
        $headers[0] = preg_replace('/^\xEF\xBB\xBF/', '', $headers[0]);

        $aliases = [];
        foreach ($biomarkers as $biomarker) {
            $name = (string) $biomarker['Name'];
            $unit = trim((string) $biomarker['Unit']);
            $aliases[$name] = $name;
            if ($unit !== '') {
                $aliases[$name . ' (' . $unit . ')'] = $name;
            }
        }
        $headers = array_map(static fn($header): string => $aliases[$header] ?? $header, $headers);
        $expectedNames = array_column($biomarkers, 'Name');
        if (count($expectedNames) !== 39
            || array_map('intval', array_column($biomarkers, 'Biomarker_ID')) !== range(1, 39)) {
            throw new RuntimeException('The database biomarker list is incomplete or out of order.');
        }
        // New layout: two columns (Biomarker, Value), one biomarker per row
        if (strcasecmp($headers[0], 'Biomarker') === 0) {
            if (count($headers) < 2 || strcasecmp($headers[1], 'Value') !== 0) {
                throw new RuntimeException('The CSV must have two columns: Biomarker and Value.');
            }
            $byName = [];
            while (($line = fgetcsv($handle, null, ',', '"', '')) !== false) {
                $label = trim((string) ($line[0] ?? ''));
                if ($label === '' && trim((string) ($line[1] ?? '')) === '') {
                    continue;                       // skip blank lines
                }
                $label = $aliases[$label] ?? $label;   // accept "AFP (pg/ml)" or "AFP"
                if (isset($byName[$label])) {
                    throw new RuntimeException('The biomarker "' . $label . '" appears more than once in the CSV.');
                }
                $byName[$label] = trim((string) ($line[1] ?? ''));
            }
            if (array_diff($expectedNames, array_keys($byName)) || array_diff(array_keys($byName), $expectedNames)) {
                throw new RuntimeException('The CSV must list each of the 39 biomarkers from the template exactly once.');
            }
            $values = [];
            foreach ($biomarkers as $biomarker) {
                $rawValue = $byName[(string) $biomarker['Name']];
                if ($rawValue === '' || !is_numeric($rawValue)) {
                    throw new RuntimeException('Enter a numeric value for every biomarker in the CSV.');
                }
                $value = (float) $rawValue;
                if (!is_finite($value) || $value < 0) {
                    throw new RuntimeException('Biomarker values must be finite numbers greater than or equal to zero.');
                }
                $values[(int) $biomarker['Biomarker_ID']] = $value;
            }
            return $values;
        }

        if (count($headers) !== 39
            || count(array_unique($headers)) !== 39
            || array_diff($expectedNames, $headers)
            || array_diff($headers, $expectedNames)) {
            throw new RuntimeException('The CSV header must contain each of the 39 biomarker names from the template exactly once.');
        }

        $headerIndexes = array_flip($headers);
        $row = null;
        while (($nextRow = fgetcsv($handle, null, ',', '"', '')) !== false) {
            if (!array_filter($nextRow, static fn($value): bool => trim((string) $value) !== '')) {
                continue;
            }
            if ($row !== null) {
                throw new RuntimeException('The CSV must contain exactly one non-empty sample row.');
            }
            $row = $nextRow;
        }
        if ($row === null || count($row) !== 39) {
            throw new RuntimeException('The CSV must contain one row with a value for every biomarker.');
        }

        $values = [];
        foreach ($biomarkers as $biomarker) {
            $name = (string) $biomarker['Name'];
            $rawValue = trim((string) ($row[$headerIndexes[$name]] ?? ''));
            if ($rawValue === '' || !is_numeric($rawValue)) {
                throw new RuntimeException('Enter a numeric value for every biomarker in the CSV.');
            }
            $value = (float) $rawValue;
            if (!is_finite($value) || $value < 0) {
                throw new RuntimeException('Biomarker values must be finite numbers greater than or equal to zero.');
            }
            $values[(int) $biomarker['Biomarker_ID']] = $value;
        }

        return $values;
    } finally {
        fclose($handle);
    }
}

$db = getDb();
$biomarkers = $db->query('SELECT Biomarker_ID, Name, Unit FROM Biomarkers ORDER BY Biomarker_ID')->fetchAll();
$biomarkersById = [];
foreach ($biomarkers as $biomarker) {
    $biomarkersById[(int) $biomarker['Biomarker_ID']] = $biomarker;
}

// Suggestions for the mutation boxes, taken from what is already in the database
$geneSuggestions = $db->query('SELECT DISTINCT Mutation_Gene FROM Samples WHERE Mutation_Gene IS NOT NULL ORDER BY Mutation_Gene')->fetchAll(PDO::FETCH_COLUMN);
$typeSuggestions = $db->query('SELECT DISTINCT Mutation_Type FROM Samples WHERE Mutation_Type IS NOT NULL ORDER BY Mutation_Type')->fetchAll(PDO::FETCH_COLUMN);
$biomarkerFields = [
    1 => 'afp', 2 => 'angiopoietin_2', 3 => 'axl', 4 => 'ca_125', 5 => 'ca_15_3',
    6 => 'ca19_9', 7 => 'cd44', 8 => 'cea', 9 => 'cyfra_21_1', 10 => 'dkk1',
    11 => 'endoglin', 12 => 'fgf2', 13 => 'follistatin', 14 => 'galectin_3',
    15 => 'g_csf', 16 => 'gdf15', 17 => 'he4', 18 => 'hgf', 19 => 'il_6',
    20 => 'il_8', 21 => 'kallikrein_6', 22 => 'leptin', 23 => 'mesothelin',
    24 => 'midkine', 25 => 'myeloperoxidase', 26 => 'nse', 27 => 'opg',
    28 => 'opn', 29 => 'par', 30 => 'prolactin', 31 => 'segfr', 32 => 'sfas',
    33 => 'shbg', 34 => 'sher2_segfr2_serbb2', 35 => 'specam_1', 36 => 'tgfa',
    37 => 'thrombospondin_2', 38 => 'timp_1', 39 => 'timp_2',
];
$biomarkerGroups = [
    'Cancer antigens' => [1, 4, 5, 6, 8, 9, 17, 21, 23, 26, 30],
    'Cytokines and growth factors' => [2, 10, 12, 13, 15, 16, 18, 19, 20, 22, 24, 36],
    'Receptors, adhesion and matrix' => [3, 7, 11, 14, 27, 28, 31, 32, 34, 35, 37, 38, 39],
    'Other proteins' => [25, 29, 33],
];

if (isset($_GET['download_template'])) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="biomarker_sample_template.csv"');
    $output = fopen('php://output', 'wb');
    
    // One biomarker per row: a name column and an empty Value column to fill in
    fputcsv($output, ['Biomarker', 'Value'], ',', '"', '');
    foreach ($biomarkers as $biomarker) {
        $unit  = trim((string) $biomarker['Unit']);
        $label = $unit === '' ? (string) $biomarker['Name'] : $biomarker['Name'] . ' (' . $unit . ')';
        fputcsv($output, [$label, ''], ',', '"', '');
    }
    fclose($output);
    exit;
}

if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}

$old = [
    'patient_id' => is_string($_GET['patient'] ?? null) ? trim($_GET['patient']) : '',
    'sample_code' => '',
    'collection_date' => '',
    'sample_type' => 'Plasma',
    'omega_score' => '',
    'mutation_gene' => '',
    'mutation_type' => '',
    'protein_change' => '',
    'coding_change' => '',
    'genomic_change' => '',
    'chromosome' => '',
    'mutant_allele_frequency' => '',
];
foreach ($biomarkerFields as $field) {
    $old[$field] = '';
}

$errors = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    foreach ($old as $key => $unused) {
        if (isset($_POST[$key]) && is_string($_POST[$key])) {
            $old[$key] = trim($_POST[$key]);
        }
    }

    if (!hash_equals($_SESSION['csrf'], (string) ($_POST['csrf'] ?? ''))) {
        $errors[] = 'Your session has expired. Please try again.';
    }

    $patientId = filter_var($old['patient_id'], FILTER_VALIDATE_INT);
    if ($patientId === false || $patientId < 1) {
        $errors[] = 'Enter a valid existing Patient_ID.';
    }
    if (mb_strlen($old['sample_code']) > 30) {
        $errors[] = 'Sample code must be 30 characters or fewer.';
    }
    if (mb_strlen($old['sample_type']) > 50) {
        $errors[] = 'Sample type must be 50 characters or fewer.';
    }
    if ($old['omega_score'] === '' || !is_numeric($old['omega_score'])
        || !is_finite((float) $old['omega_score'])) {
        $errors[] = 'Enter a valid numeric omega score.';
    }
    
    // Optional mutation details: if any are filled in, the gene is required
    $mutationLimits = ['mutation_gene' => 30, 'mutation_type' => 50, 'protein_change' => 50,
                       'coding_change' => 50, 'genomic_change' => 100, 'chromosome' => 5];
    foreach ($mutationLimits as $field => $limit) {
        if (mb_strlen($old[$field]) > $limit) {
            $errors[] = 'Each mutation field must be ' . $limit . ' characters or fewer (' . str_replace('_', ' ', $field) . ').';
        }
    }
    if ($old['mutant_allele_frequency'] !== ''
        && (!is_numeric($old['mutant_allele_frequency']) || (float) $old['mutant_allele_frequency'] < 0 || (float) $old['mutant_allele_frequency'] > 100)) {
        $errors[] = 'Mutant allele frequency must be a percentage between 0 and 100.';
    }
    $mutationEntered = false;
    foreach (['mutation_type', 'protein_change', 'coding_change', 'genomic_change', 'chromosome', 'mutant_allele_frequency'] as $field) {
        if ($old[$field] !== '') { $mutationEntered = true; }
    }
    if ($mutationEntered && $old['mutation_gene'] === '') {
        $errors[] = 'Enter the mutated gene, or clear the other mutation fields.';
    }
    $collectionDate = null;
    if ($old['collection_date'] === '') {
        $errors[] = 'Enter a collection date.';
    } else {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $old['collection_date']);
        if (!$date || $date->format('Y-m-d') !== $old['collection_date']) {
            $errors[] = 'Enter a valid collection date.';
        } elseif ($date > new DateTimeImmutable('today')) {
            $errors[] = 'Collection date cannot be in the future.';
        } else {
            $collectionDate = $old['collection_date'];
        }
    }

    $measurements = null;
    $uploadError = $_FILES['biomarker_file']['error'] ?? UPLOAD_ERR_NO_FILE;
    if (!$errors && $uploadError !== UPLOAD_ERR_NO_FILE) {
        try {
            $measurements = parseBiomarkerCsv($_FILES['biomarker_file'], $biomarkers);
        } catch (RuntimeException $error) {
            $errors[] = $error->getMessage();
        }
    } elseif (!$errors) {
        $measurements = [];
        foreach ($biomarkers as $biomarker) {
            $biomarkerId = (int) $biomarker['Biomarker_ID'];
            $field = $biomarkerFields[$biomarkerId] ?? null;
            if ($field === null || !isset($_POST[$field]) || !is_string($_POST[$field])
                || trim($_POST[$field]) === '') {
                $errors[] = 'Enter all 39 biomarker values or upload a CSV file.';
                break;
            }
            $rawValue = trim($_POST[$field]);
            if (!is_numeric($rawValue)) {
                $errors[] = 'Biomarker values must be numeric.';
                break;
            }
            $value = (float) $rawValue;
            if (!is_finite($value) || $value < 0) {
                $errors[] = 'Biomarker values must be finite numbers greater than or equal to zero.';
                break;
            }
            $measurements[$biomarkerId] = $value;
        }
    }

    if (!$errors) {
        $patientQuery = $db->prepare(
            'SELECT p.Date_of_Birth, st.Sex_Name, rt.Race_Name
             FROM Patients p
             JOIN Sex_Types st ON st.Sex_Type_ID = p.Sex_Type_ID
             JOIN Race_Types rt ON rt.Race_Type_ID = p.Race_Type_ID
             WHERE p.Patient_ID = ?'
        );
        $patientQuery->execute([$patientId]);
        $patient = $patientQuery->fetch();
        if (!$patient) {
            $errors[] = 'That Patient_ID was not found. Find an existing patient in the Patients section.';
        } elseif ($collectionDate < $patient['Date_of_Birth']) {
            $errors[] = 'Collection date cannot be before the patient\'s date of birth.';
        } elseif (!in_array($patient['Sex_Name'], ['Female', 'Male'], true)
            || !in_array($patient['Race_Name'], [
                'Asian', 'Black', 'Black/Hispanic', 'Caucasian',
                'Caucasian/Hispanic', 'Hispanic', 'Other', 'Unknown',
            ], true)) {
            $errors[] = 'This patient has demographic values that are not supported by the prediction model.';
        }
    }

    if (!$errors) {
        try {
            $db->beginTransaction();
            $insertSample = $db->prepare(
                'INSERT INTO Samples
                    (Sample_Code, Patient_ID, Uploaded_By, Collection_Date, Sample_Type, Omega_Score, 
                    Mutation_Gene, Mutation_Type, Protein_Change, Coding_Change, Genomic_Change, Chromosome, Mutant_Allele_Frequency)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $insertSample->execute([
                $old['sample_code'] !== '' ? $old['sample_code'] : null,
                $patientId,
                (int) $_SESSION['user_id'],
                $collectionDate,
                $old['sample_type'] !== '' ? $old['sample_type'] : null,
                (float) $old['omega_score'],
                $old['mutation_gene'] !== '' ? $old['mutation_gene'] : null,
                $old['mutation_type'] !== '' ? $old['mutation_type'] : null,
                $old['protein_change'] !== '' ? $old['protein_change'] : null,
                $old['coding_change'] !== '' ? $old['coding_change'] : null,
                $old['genomic_change'] !== '' ? $old['genomic_change'] : null,
                $old['chromosome'] !== '' ? $old['chromosome'] : null,
                $old['mutant_allele_frequency'] !== '' ? (float) $old['mutant_allele_frequency'] : null,
            ]);
            $sampleId = (int) $db->lastInsertId();

            $insertMeasurement = $db->prepare(
                'INSERT INTO Biomarker_Measurements (Sample_ID, Biomarker_ID, Value) VALUES (?, ?, ?)'
            );
            foreach ($measurements as $biomarkerId => $value) {
                $insertMeasurement->execute([$sampleId, $biomarkerId, $value]);
            }
            $db->commit();
            audit_log($db, 'add_sample', 'sample', $sampleId);
            $_SESSION['sample_saved_flash'] = 'Sample saved successfully as Sample_ID ' . $sampleId . '.';
            header('Location: predict.php?sample_id=' . $sampleId);
            exit;
        } catch (PDOException $error) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            error_log('Sample upload failed: ' . $error->getMessage());
            $errors[] = $error->getCode() === '23000'
                ? 'That sample code is already in use or the submitted records violate a database constraint.'
                : 'The sample could not be saved. Check the PHP error log for details.';
        }
    }
}

include __DIR__ . '/includes/header.php';
?>
<section class="card form">
  <h2>Add one sample</h2>
  <p class="muted-text">Save the patient metadata and 39 biomarkers here. Once saved, the generated Sample_ID is available on the separate Predictions page.</p>

  <?php if ($errors): ?>
    <div class="alert" role="alert">
      <?php foreach ($errors as $error): ?><div><?= h($error) ?></div><?php endforeach; ?>
    </div>
  <?php endif; ?>

  <form action="samples.php" method="post" enctype="multipart/form-data">
    <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
    <input type="hidden" name="MAX_FILE_SIZE" value="1048576">
    <fieldset class="group-box">
      <legend>Patient and sample details</legend>
      <div class="fields">
        <div class="field">
          <label for="patient_id">Existing Patient_ID</label>
          <input id="patient_id" name="patient_id" type="number" min="1" step="1" value="<?= h($old['patient_id']) ?>" required>
          <small>Look up the patient in <a href="patients.php">Patients</a>.</small>
        </div>
        <div class="field"><label for="sample_code">Sample code (optional)</label><input id="sample_code" name="sample_code" type="text" maxlength="30" value="<?= h($old['sample_code']) ?>"></div>
        <div class="field"><label for="collection_date">Collection date</label><input id="collection_date" name="collection_date" type="date" max="<?= date('Y-m-d') ?>" value="<?= h($old['collection_date']) ?>" required></div>
        <div class="field"><label for="sample_type">Sample type</label><input id="sample_type" name="sample_type" type="text" maxlength="50" value="<?= h($old['sample_type']) ?>" placeholder="Plasma"></div>
        <div class="field"><label for="omega_score">&Omega; score</label><input id="omega_score" name="omega_score" type="number" step="any" value="<?= h($old['omega_score']) ?>" required></div>
      </div>
    </fieldset>

    <fieldset class="group-box">
      <legend>Mutation (optional)</legend>
      <div class="fields">
        <div class="field">
          <label for="mutation_gene">Mutation gene</label>
          <input id="mutation_gene" name="mutation_gene" type="text" maxlength="30" list="gene-list" value="<?= h($old['mutation_gene']) ?>" placeholder="TP53">
          <datalist id="gene-list"><?php foreach ($geneSuggestions as $g): ?><option value="<?= h($g) ?>"><?php endforeach; ?></datalist>
        </div>
        <div class="field">
          <label for="mutation_type">Mutation type</label>
          <input id="mutation_type" name="mutation_type" type="text" maxlength="50" list="type-list" value="<?= h($old['mutation_type']) ?>" placeholder="Missense">
          <datalist id="type-list"><?php foreach ($typeSuggestions as $t): ?><option value="<?= h($t) ?>"><?php endforeach; ?></datalist>
        </div>
        <div class="field"><label for="protein_change">Protein change</label><input id="protein_change" name="protein_change" type="text" maxlength="50" value="<?= h($old['protein_change']) ?>" placeholder="p.R175C"></div>
        <div class="field"><label for="coding_change">Coding change</label><input id="coding_change" name="coding_change" type="text" maxlength="50" value="<?= h($old['coding_change']) ?>" placeholder="c.523C>T"></div>
        <div class="field"><label for="genomic_change">Genomic change</label><input id="genomic_change" name="genomic_change" type="text" maxlength="100" value="<?= h($old['genomic_change']) ?>"></div>
        <div class="field"><label for="chromosome">Chromosome</label><input id="chromosome" name="chromosome" type="text" maxlength="5" value="<?= h($old['chromosome']) ?>" placeholder="17"></div>
        <div class="field"><label for="mutant_allele_frequency">Mutant allele frequency (%)</label><input id="mutant_allele_frequency" name="mutant_allele_frequency" type="number" step="any" min="0" max="100" value="<?= h($old['mutant_allele_frequency']) ?>"></div>
      </div>
    </fieldset>

    <div class="upload">
      <div>
        <strong>Optional single-sample CSV</strong>
        <small>Fill in the Value column for all 39 biomarkers, one per row. Sample metadata is entered above.</small>
        <a class="text-link" href="samples.php?download_template=1">Download CSV template</a>
      </div>
      <input type="file" name="biomarker_file" accept=".csv,text/csv" aria-label="Upload biomarker CSV">
    </div>

    <h2 class="form-title">Blood protein biomarkers</h2>
    <?php foreach ($biomarkerGroups as $groupName => $biomarkerIds): ?>
      <details class="group" open>
        <summary><?= h($groupName) ?><small><?= count($biomarkerIds) ?> proteins</small></summary>
        <div class="fields">
          <?php foreach ($biomarkerIds as $biomarkerId):
              $biomarker = $biomarkersById[$biomarkerId];
              $field = $biomarkerFields[$biomarkerId];
          ?>
            <div class="field">
              <label for="<?= h($field) ?>"><?= h($biomarker['Name']) ?></label>
              <div class="input-unit">
                <input id="<?= h($field) ?>" name="<?= h($field) ?>" type="number" step="any" min="0" inputmode="decimal" value="<?= h($old[$field]) ?>">
                <span><?= h($biomarker['Unit']) ?></span>
              </div>
            </div>
          <?php endforeach; ?>
        </div>
      </details>
    <?php endforeach; ?>

    <div class="form-actions">
      <button class="button" type="submit">Save sample</button>
      <button class="button ghost" type="reset">Clear form</button>
    </div>
  </form>
</section>

<?php include __DIR__ . '/includes/footer.php'; ?>
