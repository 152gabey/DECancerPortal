<?php
$pageTitle = 'Predictions';
$activePage = 'predict';
require __DIR__ . '/includes/auth.php';
require __DIR__ . '/includes/db.php';
require __DIR__ . '/includes/audit.php';

date_default_timezone_set('Australia/Sydney');

// Escape dynamic values before inserting them into HTML.
function h($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

// Send a saved Sample_ID to the model API and return its decoded prediction.
function requestPrediction(int $sampleId): array
{
    if (!function_exists('curl_init')) {
        throw new RuntimeException('PHP cURL is required to contact the prediction service.');
    }

    $apiBase = rtrim(getenv('PREDICTION_API_URL') ?: 'http://127.0.0.1:8000', '/');
    $curl = curl_init($apiBase . '/api/predict/sample/' . $sampleId);
    if ($curl === false) {
        throw new RuntimeException('Could not initialize a connection to the prediction service.');
    }

    curl_setopt_array($curl, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 60,
    ]);
    $response = curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
    $curlError = curl_error($curl);
    if ($response === false) {
        throw new RuntimeException('Could not reach the prediction service: ' . $curlError);
    }

    $decoded = json_decode($response, true);
    if ($status < 200 || $status >= 300 || !is_array($decoded)) {
        $detail = is_array($decoded) ? ($decoded['detail'] ?? 'Unexpected API response') : 'Invalid API response';
        throw new RuntimeException('Prediction failed: ' . (is_string($detail) ? $detail : 'The API rejected the request.'));
    }

    return $decoded;
}

// Load the allowed cancer IDs once so feedback cannot submit an arbitrary ID.
$db = getDb();
$cancerOptions = $db->query(
    'SELECT Cancer_ID, Cancer_Name FROM Cancer_Types ORDER BY Cancer_ID'
)->fetchAll();

if (($_GET['new'] ?? '') === '1') {
    // Clear the previous result and notices before starting a new prediction.
    unset(
        $_SESSION['current_prediction'],
        $_SESSION['prediction_flash'],
        $_SESSION['sample_saved_flash'],
        $_SESSION['feedback_flash']
    );
}

if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}

$old = [
    'sample_id' => ($_GET['new'] ?? '') === '1'
        ? ''
        : (is_string($_GET['sample_id'] ?? null) ? trim($_GET['sample_id']) : ''),
    'feedback_type' => '',
    'suggested_cancer_id' => '',
    'feedback_comment' => '',
];

// POST handlers redirect back here, so restore their one-time result/message from the session.
$errors = [];
$sampleSavedNotice = $_SESSION['sample_saved_flash'] ?? null;
$predictionResult = $_SESSION['prediction_flash'] ?? null;
if ($predictionResult !== null) {
    $_SESSION['current_prediction'] = $predictionResult;
} else {
    $currentPrediction = $_SESSION['current_prediction'] ?? null;
    $requestedPredictionId = filter_var(
        $_GET['prediction_id'] ?? $_POST['prediction_id'] ?? false,
        FILTER_VALIDATE_INT
    );
    if (is_array($currentPrediction)
        && $requestedPredictionId !== false
        && (int) ($currentPrediction['prediction_id'] ?? 0) === $requestedPredictionId) {
        $predictionResult = $currentPrediction;
    }
}
$feedbackNotice = $_SESSION['feedback_flash'] ?? null;
unset($_SESSION['prediction_flash'], $_SESSION['sample_saved_flash'], $_SESSION['feedback_flash']);

// Both forms post here. Validate the session token before processing either action.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    foreach ($old as $key => $unused) {
        if (isset($_POST[$key]) && is_string($_POST[$key])) {
            $old[$key] = trim($_POST[$key]);
        }
    }

    if (!hash_equals($_SESSION['csrf'], (string) ($_POST['csrf'] ?? ''))) {
        $errors[] = 'Your session has expired. Please try again.';
    } elseif (($_POST['action'] ?? '') === 'run_saved') {
        // The API loads feature values from MySQL; this form submits only a saved Sample_ID.
        $sampleId = filter_var($old['sample_id'], FILTER_VALIDATE_INT);
        if ($sampleId === false || $sampleId < 1) {
            $errors[] = 'Enter a valid positive Sample_ID.';
        } else {
            try {
                // Redirect after prediction (POST/Redirect/GET) to avoid resubmitting when the result page is refreshed.
                $predictionResult = requestPrediction($sampleId);
                $predictionId = filter_var($predictionResult['prediction_id'] ?? false, FILTER_VALIDATE_INT);
                if ($predictionId === false || $predictionId < 1) {
                    throw new RuntimeException('The prediction service returned no valid Prediction_ID.');
                }
                audit_log($db, 'run_prediction', 'prediction', $predictionId);
                $_SESSION['prediction_flash'] = $predictionResult;
                header('Location: predict.php?sample_id=' . $sampleId . '&prediction_id=' . $predictionId);
                exit;
            } catch (RuntimeException $error) {
                audit_log($db, 'run_prediction', 'sample', $sampleId, 'failure');
                $errors[] = $error->getMessage();
            }
        }
    } elseif (($_POST['action'] ?? '') === 'submit_feedback') {
        // Feedback must refer to the prediction currently restored for this session.
        $predictionId = filter_var($_POST['prediction_id'] ?? false, FILTER_VALIDATE_INT);
        $feedbackType = $old['feedback_type'];
        $suggestedCancerId = $old['suggested_cancer_id'] === ''
            ? null
            : filter_var($old['suggested_cancer_id'], FILTER_VALIDATE_INT);
        $comment = $old['feedback_comment'];

        if ($predictionId === false || $predictionId < 1
            || $predictionResult === null
            || (int) ($predictionResult['prediction_id'] ?? 0) !== $predictionId) {
            $errors[] = 'This prediction is no longer available. Run it again before submitting feedback.';
        }
        if (!in_array($feedbackType, ['correct', 'incorrect', 'unsure'], true)) {
            $errors[] = 'Choose a feedback option.';
        }
        if ($suggestedCancerId === false) {
            $errors[] = 'Choose a valid suggested cancer or leave that field empty.';
        } elseif ($suggestedCancerId !== null) {
            $validCancerIds = array_map('intval', array_column($cancerOptions, 'Cancer_ID'));
            if (!in_array($suggestedCancerId, $validCancerIds, true)) {
                $errors[] = 'Choose a valid suggested cancer or leave that field empty.';
            }
        }
        if (mb_strlen($comment) > 2000) {
            $errors[] = 'Feedback comments must be 2000 characters or fewer.';
        }

        // The database unique key is the final guard against duplicate feedback, including concurrent requests.
        if (!$errors) {
            $existingFeedback = $db->prepare(
                'SELECT Feedback_ID FROM Prediction_Feedback WHERE Prediction_ID = ? AND User_ID = ?'
            );
            $existingFeedback->execute([$predictionId, (int) $_SESSION['user_id']]);
            if ($existingFeedback->fetchColumn()) {
                $errors[] = 'You have already submitted feedback for this prediction.';
            } else {
                try {
                    // Store blank optional feedback as NULL.
                    $insertFeedback = $db->prepare(
                        'INSERT INTO Prediction_Feedback
                            (Prediction_ID, User_ID, Feedback_Type, Suggested_Cancer_ID, Feedback_Comment)
                         VALUES (?, ?, ?, ?, ?)'
                    );
                    $insertFeedback->execute([
                        $predictionId,
                        (int) $_SESSION['user_id'],
                        $feedbackType,
                        $suggestedCancerId,
                        $comment !== '' ? $comment : null,
                    ]);
                    audit_log($db, 'submit_feedback', 'prediction', $predictionId);
                    $_SESSION['feedback_flash'] = 'Thank you. Your feedback has been saved.';
                    // Redirect after saving so a page refresh does not resubmit the feedback.
                    header('Location: predict.php?sample_id=' . (int) $predictionResult['sample_id']
                        . '&prediction_id=' . $predictionId);
                    exit;
                } catch (PDOException $error) {
                    if ($error->getCode() === '23000') {
                        $errors[] = 'You have already submitted feedback for this prediction.';
                    } else {
                        error_log('Prediction feedback failed: ' . $error->getMessage());
                        $errors[] = 'Your feedback could not be saved. Check the PHP error log for details.';
                    }
                }
            }
        }
    } else {
        $errors[] = 'Choose a valid prediction action and try again.';
    }
}

$selectedSample = null;
$selectedSampleId = filter_var($old['sample_id'], FILTER_VALIDATE_INT);
if ($selectedSampleId !== false && $selectedSampleId > 0) {
    // Show the exact sample and its biomarker count before requesting a prediction.
    $sampleQuery = $db->prepare(
        'SELECT s.Sample_ID, s.Sample_Code, s.Collection_Date, p.Patient_ID,
                p.FirstName, p.LastName, COUNT(m.Biomarker_ID) AS Biomarker_Count
         FROM Samples s
         JOIN Patients p ON p.Patient_ID = s.Patient_ID
         LEFT JOIN Biomarker_Measurements m ON m.Sample_ID = s.Sample_ID
         WHERE s.Sample_ID = ?
         GROUP BY s.Sample_ID, s.Sample_Code, s.Collection_Date, p.Patient_ID,
                  p.FirstName, p.LastName'
    );
    $sampleQuery->execute([$selectedSampleId]);
    $selectedSample = $sampleQuery->fetch();
}

$feedbackSubmitted = false;
$predictionPatientId = null;
if ($predictionResult !== null) {
    // Link to the patient for this sample and hide feedback when this user already responded.
    $samplePatient = $db->prepare('SELECT Patient_ID FROM Samples WHERE Sample_ID = ?');
    $samplePatient->execute([(int) $predictionResult['sample_id']]);
    $patientId = $samplePatient->fetchColumn();
    if ($patientId !== false) {
        $predictionPatientId = (int) $patientId;
    }

    $feedbackCheck = $db->prepare(
        'SELECT Feedback_ID FROM Prediction_Feedback WHERE Prediction_ID = ? AND User_ID = ?'
    );
    $feedbackCheck->execute([
        (int) $predictionResult['prediction_id'],
        (int) $_SESSION['user_id'],
    ]);
    $feedbackSubmitted = (bool) $feedbackCheck->fetchColumn();
}

include __DIR__ . '/includes/header.php';
?>
<section class="card prediction-intro">
  <div>
    <span class="badge">PREDICTION WORKFLOW</span>
    <h2>Run a prediction</h2>
    <p>Choose a saved sample, run the model, then review its pancancer and cancer-specific scores.</p>
  </div>
  <div class="prediction-intro-aside">
    <?php if ($selectedSample): ?>
      <strong>Sample <?= (int) $old['sample_id'] ?></strong>
      <span><?= (int) $selectedSample['Biomarker_Count'] ?> of 39 biomarkers loaded</span>
    <?php else: ?>
      <strong>No sample selected</strong>
      <span>Select a saved sample ID to get started.</span>
    <?php endif; ?>
  </div>
</section>

<div class="prediction-layout<?= $predictionResult !== null ? ' has-result' : '' ?>">
  <section class="card form prediction-form-card">
    <div class="prediction-section-heading">
      <span class="prediction-step">01 / SAMPLE</span>
      <h2>Choose a saved sample</h2>
      <p class="muted-text">Predictions require a saved sample. Add one on the <a class="text-link" href="samples.php">Samples page</a> first.</p>
    </div>

    <?php if ($sampleSavedNotice !== null): ?>
      <p class="note" role="status"><?= h($sampleSavedNotice) ?> Review the sample below, then run the prediction.</p>
    <?php endif; ?>
    <?php if ($errors && ($_POST['action'] ?? '') === 'run_saved'): ?>
      <div class="alert" role="alert">
        <?php foreach ($errors as $error): ?><div><?= h($error) ?></div><?php endforeach; ?>
      </div>
    <?php endif; ?>

    <form class="prediction-form" action="predict.php" method="post">
      <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
      <input type="hidden" name="action" value="run_saved">
      <div class="fields prediction-sample-fields">
        <div class="field">
          <label for="sample_id">Database Sample_ID</label>
          <input id="sample_id" name="sample_id" type="number" min="1" step="1" value="<?= h($old['sample_id']) ?>" required>
          <small>Open a patient record and use the Predict link beside a sample to fill this in automatically.</small>
        </div>
      </div>
      <?php if ($old['sample_id'] !== '' && !$selectedSample && $selectedSampleId !== false): ?>
        <p class="muted-text prediction-empty-state">No saved sample was found with this Sample_ID.</p>
      <?php elseif ($selectedSample): ?>
        <dl class="dl prediction-sample-details">
          <div><dt>Patient</dt><dd><a class="text-link" href="patient.php?id=<?= (int) $selectedSample['Patient_ID'] ?>"><?= h($selectedSample['FirstName'] . ' ' . $selectedSample['LastName']) ?></a></dd></div>
          <div><dt>Sample code</dt><dd><?= h($selectedSample['Sample_Code'] ?? '–') ?></dd></div>
          <div><dt>Collection date</dt><dd><?= h($selectedSample['Collection_Date']) ?></dd></div>
          <div><dt>Biomarker values</dt><dd><?= (int) $selectedSample['Biomarker_Count'] ?> / 39</dd></div>
        </dl>
      <?php endif; ?>
      <div class="form-actions">
        <?php if ($selectedSample): ?>
          <a class="button ghost" href="predict.php?new=1">Make a new prediction</a>
        <?php endif; ?>
        <button class="button" type="submit">Run prediction</button>
      </div>
    </form>
  </section>

  <?php if ($predictionResult !== null): ?>
    <section class="card results prediction-results" aria-live="polite">
      <div class="prediction-section-heading prediction-result-heading">
        <div>
          <span class="prediction-step">02 / RESULT</span>
          <h2>Prediction result</h2>
        </div>
        <div class="prediction-result-identifiers">
          <span class="badge">Sample <?= (int) $predictionResult['sample_id'] ?></span>
          <span class="prediction-id">Prediction ID <?= (int) $predictionResult['prediction_id'] ?></span>
        </div>
      </div>
      <?php if ($predictionPatientId !== null): ?>
        <p class="meta"><a class="text-link" href="patient.php?id=<?= $predictionPatientId ?>&amp;sample=<?= (int) $predictionResult['sample_id'] ?>">View patient and input details</a></p>
      <?php endif; ?>
      <div class="prediction-callout">
        <div class="prediction-callout-copy">
          <span class="prediction-step">MODEL CLASSIFICATION</span>
          <small>Based on the highest score among the pan-cancer and cancer-specific models.</small>
        </div>
        <span class="pill <?= $predictionResult['highest_result'] === 'cancer' ? 'high' : 'low' ?>"><?= h(ucfirst((string) $predictionResult['highest_result'])) ?></span>
      </div>
      <div class="result-top">
        <div class="result-score-card">
          <small>Pan-cancer model score</small>
          <strong><?= number_format((float) $predictionResult['pancancer_probability'] * 100, 1) ?>%</strong>
        </div>
        <div class="result-score-card">
          <small>Highest cancer-specific model score</small>
          <strong><?= number_format((float) $predictionResult['highest_probability'] * 100, 1) ?>%</strong>
          <span><?= h((string) $predictionResult['highest_cancer_type']) ?></span>
        </div>
      </div>
      <h3>Likelihood by cancer type</h3>
      <?php foreach ($predictionResult['cancer_scores'] as $cancerType => $score):
          $scorePercent = max(0, min(100, (float) $score * 100));
      ?>
        <div class="bar-row wide<?= $cancerType === $predictionResult['highest_cancer_type'] ? ' top' : '' ?>">
          <span class="bar-label"><?= h((string) $cancerType) ?></span>
          <div class="bar-track"><div class="bar-fill<?= $cancerType === $predictionResult['highest_cancer_type'] ? '' : ' muted' ?>" style="width: <?= $scorePercent ?>%"></div></div>
          <span class="bar-value"><?= number_format((float) $score, 3) ?></span>
        </div>
      <?php endforeach; ?>
    </section>

    <section class="card feedback-panel" aria-labelledby="feedback-title">
      <div class="prediction-section-heading">
        <span class="prediction-step">03 / FEEDBACK</span>
        <h2 id="feedback-title">Was this prediction right?</h2>
      </div>
      <?php if ($feedbackNotice !== null): ?>
        <p class="note" role="status"><?= h($feedbackNotice) ?></p>
      <?php endif; ?>
      <?php if ($errors && ($_POST['action'] ?? '') === 'submit_feedback'): ?>
        <div class="alert" role="alert">
          <?php foreach ($errors as $error): ?><div><?= h($error) ?></div><?php endforeach; ?>
        </div>
      <?php endif; ?>
      <?php if ($feedbackSubmitted): ?>
        <p class="muted-text">You have already submitted feedback for this prediction.</p>
      <?php else: ?>
        <form class="feedback" action="predict.php" method="post">
          <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
          <input type="hidden" name="action" value="submit_feedback">
          <input type="hidden" name="prediction_id" value="<?= (int) $predictionResult['prediction_id'] ?>">
          <div class="choice" role="radiogroup" aria-label="Feedback on this prediction">
              <?php foreach (['correct' => 'Correct', 'incorrect' => 'Incorrect', 'unsure' => 'Unsure'] as $value => $label): ?>
                <label><input type="radio" name="feedback_type" value="<?= h($value) ?>"<?= $old['feedback_type'] === $value ? ' checked' : '' ?> required><span><?= h($label) ?></span></label>
              <?php endforeach; ?>
          </div>
          <label for="suggested_cancer_id">If incorrect, what do you think it is?</label>
          <select id="suggested_cancer_id" name="suggested_cancer_id">
              <option value="">Select (optional)</option>
              <?php foreach ($cancerOptions as $cancer): ?>
                <option value="<?= (int) $cancer['Cancer_ID'] ?>"<?= (string) $cancer['Cancer_ID'] === $old['suggested_cancer_id'] ? ' selected' : '' ?>><?= h($cancer['Cancer_Name']) ?></option>
              <?php endforeach; ?>
          </select>
          <label for="feedback_comment">Comment (optional)</label>
          <textarea id="feedback_comment" name="feedback_comment" rows="3" maxlength="2000"><?= h($old['feedback_comment']) ?></textarea>
          <button class="button" type="submit">Send feedback</button>
        </form>
      <?php endif; ?>
    </section>
  <?php endif; ?>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
