<?php
// Add a diagnosis to an existing patient (and optionally link it to some of their samples).
$pageTitle  = 'Add a diagnosis';
$activePage = 'patients';
require __DIR__ . '/includes/auth.php';
require __DIR__ . '/includes/db.php';
require __DIR__ . '/includes/audit.php';

date_default_timezone_set('Australia/Sydney');

function h($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES);
}

$db = getDb();

// ---- Which patient? ----
$patientId = (int) ($_GET['patient'] ?? $_POST['patient'] ?? 0);
$stmt = $db->prepare('SELECT Patient_ID, FirstName, LastName, Date_of_Birth FROM Patients WHERE Patient_ID = ?');
$stmt->execute([$patientId]);
$patient = $stmt->fetch();

// ---- Choices for the form, all read from the database ----
$cancerTypes  = $db->query('SELECT Cancer_ID, Cancer_Name FROM Cancer_Types ORDER BY is_cancer_free DESC, Cancer_Name')->fetchAll(PDO::FETCH_KEY_PAIR);
$stageOptions = $db->query('SELECT DISTINCT Cancer_Stage FROM Diagnosis WHERE Cancer_Stage IS NOT NULL ORDER BY Cancer_Stage')->fetchAll(PDO::FETCH_COLUMN);
$statuses     = ['confirmed' => 'Confirmed', 'suspected' => 'Suspected', 'ruled_out' => 'Ruled out'];

$samples = [];
if ($patient) {
    $stmt = $db->prepare('SELECT Sample_ID, Sample_Code, Collection_Date FROM Samples WHERE Patient_ID = ? ORDER BY Collection_Date DESC, Sample_ID DESC');
    $stmt->execute([$patientId]);
    $samples = $stmt->fetchAll();
}

if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}

$errors = [];
$old = ['cancer_id' => '', 'stage' => '', 'date' => '', 'status' => 'confirmed', 'histopathology' => '', 'treatment' => '', 'samples' => []];

if ($patient && $_SERVER['REQUEST_METHOD'] === 'POST') {
    foreach (['cancer_id', 'stage', 'date', 'status', 'histopathology', 'treatment'] as $key) {
        $value = $_POST[$key] ?? '';
        $old[$key] = is_string($value) ? trim($value) : '';
    }
    $chosen = $_POST['samples'] ?? [];
    $old['samples'] = is_array($chosen) ? array_map('intval', $chosen) : [];

    // ---- Check everything ----
    if (!hash_equals($_SESSION['csrf'], (string) ($_POST['csrf'] ?? ''))) {
        $errors[] = 'Your session has expired. Please try again.';
    }
    if (!isset($cancerTypes[(int) $old['cancer_id']])) {
        $errors[] = 'Choose a cancer type from the list.';
    }
    if ($old['stage'] !== '' && !in_array($old['stage'], $stageOptions, true)) {
        $errors[] = 'Choose a stage from the list, or leave it blank.';
    }
    if (!isset($statuses[$old['status']])) {
        $errors[] = 'Choose a diagnosis status from the list.';
    }
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $old['date']);
    if (!$d || $d->format('Y-m-d') !== $old['date']) {
        $errors[] = 'Enter a valid diagnosis date.';
    } elseif ($d > new DateTimeImmutable('today')) {
        $errors[] = 'The diagnosis date cannot be in the future.';
    } elseif ($old['date'] < $patient['Date_of_Birth']) {
        $errors[] = "The diagnosis date cannot be before the patient's date of birth.";
    }
    if (mb_strlen($old['histopathology']) > 255 || mb_strlen($old['treatment']) > 255) {
        $errors[] = 'Histopathology and treatment must each be 255 characters or fewer.';
    }
    // Only this patient's own samples may be linked
    $ownSampleIds = array_map('intval', array_column($samples, 'Sample_ID'));
    foreach ($old['samples'] as $sid) {
        if (!in_array($sid, $ownSampleIds, true)) {
            $errors[] = 'One of the chosen samples does not belong to this patient.';
            break;
        }
    }

    // ---- Save the diagnosis and its sample links together ----
    if (!$errors) {
        try {
            $db->beginTransaction();
            $stmt = $db->prepare('INSERT INTO Diagnosis (Patient_ID, Cancer_ID, Diagnosis_Date, Cancer_Stage, Histopathology, Treatment, Diagnosis_Status)
                VALUES (?, ?, ?, ?, ?, ?, ?)');
            $stmt->execute([
                $patientId,
                (int) $old['cancer_id'],
                $old['date'],
                $old['stage'] !== '' ? $old['stage'] : null,
                $old['histopathology'] !== '' ? $old['histopathology'] : null,
                $old['treatment'] !== '' ? $old['treatment'] : null,
                $old['status'],
            ]);
            $diagnosisId = (int) $db->lastInsertId();

            $link = $db->prepare('INSERT INTO Diagnosis_Samples (Diagnosis_ID, Sample_ID) VALUES (?, ?)');
            foreach (array_unique($old['samples']) as $sid) {
                $link->execute([$diagnosisId, $sid]);
            }
            $db->commit();

            audit_log($db, 'add_diagnosis', 'diagnosis', $diagnosisId);
            header('Location: patient.php?id=' . $patientId);
            exit;
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            audit_log($db, 'add_diagnosis', 'patient', $patientId, 'failure');
            $errors[] = 'The database refused the diagnosis, so nothing was saved. (' . $e->getMessage() . ')';
        }
    }
}

include __DIR__ . '/includes/header.php';
?>
<?php if (!$patient): ?>
      <section class="card empty"><h2>Patient not found</h2><p><a class="text-link" href="patients.php">&larr; Back to all patients</a></p></section>
<?php else: ?>
      <p><a class="text-link" href="patient.php?id=<?= (int) $patientId ?>">&larr; Back to <?= h($patient['FirstName'] . ' ' . $patient['LastName']) ?></a></p>

      <form class="card form" action="add_diagnosis.php" method="post" novalidate>
        <h2>New diagnosis</h2>
        <p class="muted-text">Record a diagnosis for <?= h($patient['FirstName'] . ' ' . $patient['LastName']) ?>. The newest diagnosis is the one shown on their page.</p>

        <?php if ($errors): ?>
          <div class="alert" role="alert">
            <?php foreach ($errors as $error): ?><div><?= h($error) ?></div><?php endforeach; ?>
          </div>
        <?php endif; ?>

        <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
        <input type="hidden" name="patient" value="<?= (int) $patientId ?>">

        <div class="fields">
          <div class="field">
            <label for="cancer_id">Cancer type</label>
            <select id="cancer_id" name="cancer_id" required>
              <option value="">Select</option>
              <?php foreach ($cancerTypes as $cid => $cname): ?>
                <option value="<?= (int) $cid ?>"<?= (string) $cid === $old['cancer_id'] ? ' selected' : '' ?>><?= h($cname) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="field">
            <label for="stage">AJCC stage (optional)</label>
            <select id="stage" name="stage">
              <option value="">Not recorded</option>
              <?php foreach ($stageOptions as $opt): ?>
                <option<?= $old['stage'] === $opt ? ' selected' : '' ?>><?= h($opt) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="field"><label for="date">Diagnosis date</label><input id="date" name="date" type="date" max="<?= date('Y-m-d') ?>" value="<?= h($old['date']) ?>" required></div>
          <div class="field">
            <label for="status">Status</label>
            <select id="status" name="status" required>
              <?php foreach ($statuses as $value => $label): ?>
                <option value="<?= h($value) ?>"<?= $old['status'] === $value ? ' selected' : '' ?>><?= h($label) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="field"><label for="histopathology">Histopathology (optional)</label><input id="histopathology" name="histopathology" type="text" maxlength="255" value="<?= h($old['histopathology']) ?>"></div>
          <div class="field"><label for="treatment">Treatment (optional)</label><input id="treatment" name="treatment" type="text" maxlength="255" value="<?= h($old['treatment']) ?>"></div>
        </div>

        <?php if ($samples): ?>
          <p><strong>Link to samples (optional)</strong></p>
          <?php foreach ($samples as $s): ?>
            <p>
              <label>
                <input type="checkbox" name="samples[]" value="<?= (int) $s['Sample_ID'] ?>"<?= in_array((int) $s['Sample_ID'], $old['samples'], true) ? ' checked' : '' ?>>
                Sample <?= (int) $s['Sample_ID'] ?><?= $s['Sample_Code'] ? ' (' . h($s['Sample_Code']) . ')' : '' ?>, collected <?= $s['Collection_Date'] ? h(date('j M Y', strtotime($s['Collection_Date']))) : '–' ?>
              </label>
            </p>
          <?php endforeach; ?>
        <?php endif; ?>

        <div class="form-actions">
          <button class="button" type="submit">Save diagnosis</button>
          <a class="button ghost" href="patient.php?id=<?= (int) $patientId ?>">Cancel</a>
        </div>
      </form>
<?php endif; ?>

<?php include __DIR__ . '/includes/footer.php'; ?>
