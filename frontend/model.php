<?php
$pageTitle = 'Model performance';
$activePage = 'model';
require __DIR__ . '/includes/auth.php';

$modelResults = [
    'pancancer' => [
        'name' => 'Pan-cancer',
        'positive_label' => 'Cancer',
        'auc' => 0.9984,
        'tn' => 158,
        'fp' => 5,
        'fn' => 2,
        'tp' => 199,
        'roc' => 'roc-Pancancer.jpg',
        'note' => 'Two of 201 cancer cases were missed, and five of 163 healthy controls were flagged.',
    ],
    'Breast' => [
        'name' => 'Breast',
        'positive_label' => 'Breast cancer',
        'auc' => 1.0000,
        'tn' => 163,
        'fp' => 0,
        'fn' => 1,
        'tp' => 41,
        'roc' => 'roc-Breast.jpg',
        'note' => 'One of 42 cancer cases was missed, and no healthy controls were flagged.',
    ],
    'Colorectum' => [
        'name' => 'Colorectum',
        'positive_label' => 'Colorectum cancer',
        'auc' => 0.9967,
        'tn' => 157,
        'fp' => 5,
        'fn' => 3,
        'tp' => 75,
        'roc' => 'roc-Colorectum.jpg',
        'note' => '3 of 78 cancer cases were missed, while five of 162 healthy controls were flagged.',
    ],
    'Esophagus' => [
        'name' => 'Esophagus',
        'positive_label' => 'Esophagus cancer',
        'auc' => 0.9918,
        'tn' => 163,
        'fp' => 0,
        'fn' => 6,
        'tp' => 3,
        'roc' => 'roc-Esophagus.jpg',
        'note' => 'No healthy controls were flagged, but six of 9 cancer cases were missed. The 100% precision is based on only nine cancer predictions.',
    ],
    'Liver' => [
        'name' => 'Liver',
        'positive_label' => 'Liver cancer',
        'auc' => 0.9993,
        'tn' => 163,
        'fp' => 0,
        'fn' => 1,
        'tp' => 8,
        'roc' => 'roc-Liver.jpg',
        'note' => 'No healthy controls were flagged; one of 9 cancer cases was missed.',
    ],
    'Lung' => [
        'name' => 'Lung',
        'positive_label' => 'Lung cancer',
        'auc' => 1.0000,
        'tn' => 163,
        'fp' => 0,
        'fn' => 1,
        'tp' => 20,
        'roc' => 'roc-Lung.jpg',
        'note' => 'One of 21 cancer cases were missed, and no healthy controls were flagged.',
    ],
    'Ovary' => [
        'name' => 'Ovary',
        'positive_label' => 'Ovary cancer',
        'auc' => 0.9967,
        'tn' => 163,
        'fp' => 0,
        'fn' => 2,
        'tp' => 9,
        'roc' => 'roc-Ovary.jpg',
        'note' => 'Two of 11 cancer cases were missed, and all 163 healthy controls were classified correctly; the cancer group is small.',
    ],
    'Pancreas' => [
        'name' => 'Pancreas',
        'positive_label' => 'Pancreas cancer',
        'auc' => 0.9893,
        'tn' => 160,
        'fp' => 2,
        'fn' => 2,
        'tp' => 17,
        'roc' => 'roc-Pancreas.jpg',
        'note' => 'Two of 19 cancer cases were missed, and two of 162 healthy controls were flagged.',
    ],
    'Stomach' => [
        'name' => 'Stomach',
        'positive_label' => 'Stomach cancer',
        'auc' => 0.9744,
        'tn' => 162,
        'fp' => 0,
        'fn' => 7,
        'tp' => 7,
        'roc' => 'roc-Stomach.jpg',
        'note' => 'No healthy controls were flagged, but seven of 14 cancer cases were missed.',
    ],
];

function modelHtml(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

function modelPercentage(int $numerator, int $denominator): string
{
    return $denominator > 0
        ? number_format(($numerator / $denominator) * 100, 1) . '%'
        : '—';
}

function modelMetrics(array $result): array
{
    $trueNegatives = $result['tn'];
    $falsePositives = $result['fp'];
    $falseNegatives = $result['fn'];
    $truePositives = $result['tp'];
    $total = $trueNegatives + $falsePositives + $falseNegatives + $truePositives;

    return [
        'precision' => modelPercentage($truePositives, $truePositives + $falsePositives),
        'recall' => modelPercentage($truePositives, $truePositives + $falseNegatives),
        'accuracy' => modelPercentage($truePositives + $trueNegatives, $total),
        'f1' => modelPercentage(
            2 * $truePositives,
            (2 * $truePositives) + $falsePositives + $falseNegatives
        ),
    ];
}

$requestedModel = $_GET['model'] ?? 'pancancer';
$selectionError = !is_string($requestedModel) || !array_key_exists($requestedModel, $modelResults);
if ($selectionError && array_key_exists('model', $_GET)) {
    http_response_code(400);
}
$selectedKey = $selectionError ? 'pancancer' : $requestedModel;
$selected = $modelResults[$selectedKey];
$selectedMetrics = modelMetrics($selected);

include __DIR__ . '/includes/header.php';
?>
      <section class="card model-intro">
        <div>
          <span class="badge">MODEL EVALUATION</span>
          <h2>Random Forest model evaluation</h2>
        </div>
        <p>The CancerSEEK dataset contains 1,817 records. 80% were used for training and 20% were held out for testing. The results below are test-set results only.</p>
        <p class="muted-text">Inputs: 39 protein biomarkers, age, sex, race and the &Omega; score. This is exploratory research output, not a clinical diagnostic tool.</p>
      </section>

      <?php if ($selectionError): ?>
        <div class="alert" role="alert">That model selection is not available. Showing the pan-cancer test results instead.</div>
      <?php endif; ?>

      <section class="card model-selector">
        <div>
          <h2>Results by cancer type</h2>
          <p class="muted-text">Choose a cancer type to update its ROC curve and confusion matrix.</p>
        </div>
        <form action="model.php" method="get" class="model-selector-form">
          <label for="model-select">Cancer type
            <select id="model-select" name="model" aria-label="Select cancer type">
              <?php foreach ($modelResults as $key => $result): ?>
                <option value="<?= modelHtml($key) ?>"<?= $key === $selectedKey ? ' selected' : '' ?>><?= modelHtml($result['name']) ?></option>
              <?php endforeach; ?>
            </select>
          </label>
          <noscript><button class="button" type="submit">Show results</button></noscript>
        </form>
      </section>

      <section class="model-metrics" aria-label="<?= modelHtml($selected['name']) ?> test metrics">
        <div class="model-metric">
          <span>ROC AUC</span>
          <strong><?= number_format($selected['auc'], 4) ?></strong>
          <small>How well the model separates cancer from cancer-free across thresholds.</small>
        </div>
        <div class="model-metric">
          <span>Accuracy</span>
          <strong><?= $selectedMetrics['accuracy'] ?></strong>
          <small>Share of all predictions that were correct.</small>
        </div>
        <div class="model-metric">
          <span>Precision</span>
          <strong><?= $selectedMetrics['precision'] ?></strong>
          <small>Of cancer predictions, this share was correct.</small>
        </div>
        <div class="model-metric">
          <span>Recall</span>
          <strong><?= $selectedMetrics['recall'] ?></strong>
          <small>Of cancer cases, this share was detected.</small>
        </div>
        <div class="model-metric">
          <span>F1 score</span>
          <strong><?= $selectedMetrics['f1'] ?></strong>
          <small>Balance between precision and recall.</small>
        </div>
      </section>

      <section class="model-visuals" aria-label="<?= modelHtml($selected['name']) ?> test visualizations">
        <figure class="card model-figure">
          <div class="model-figure-heading">
            <div><span class="model-kicker">01 / DISCRIMINATION</span><h2>Receiver operating characteristic</h2></div>
            <span class="badge">AUC <?= number_format($selected['auc'], 4) ?></span>
          </div>
          <img src="model_results/<?= modelHtml($selected['roc']) ?>" alt="<?= modelHtml($selected['name']) ?> test-set ROC curve">
          <figcaption class="muted-text">The ROC curve shows sensitivity against 1 − specificity as the classification threshold changes.</figcaption>
        </figure>

        <figure class="card model-figure">
          <div class="model-figure-heading">
            <div><span class="model-kicker">02 / CLASSIFICATION</span><h2>Confusion matrix</h2></div>
            <span class="badge">TEST SET</span>
          </div>
          <p class="model-matrix-note">Rows are actual classes; columns are model predictions. Cancer is the positive class.</p>
          <div class="table-wrap">
            <table class="model-matrix">
              <caption class="sr-only"><?= modelHtml($selected['name']) ?> test-set confusion matrix</caption>
              <thead>
                <tr>
                  <th scope="col">Actual / predicted</th>
                  <th scope="col">Cancer-free</th>
                  <th scope="col"><?= modelHtml($selected['positive_label']) ?></th>
                </tr>
              </thead>
              <tbody>
                <tr>
                  <th scope="row">Cancer-free</th>
                  <td class="matrix-tn"><strong><?= $selected['tn'] ?></strong><small>True negative</small></td>
                  <td class="matrix-fp"><strong><?= $selected['fp'] ?></strong><small>False positive</small></td>
                </tr>
                <tr>
                  <th scope="row"><?= modelHtml($selected['positive_label']) ?></th>
                  <td class="matrix-fn"><strong><?= $selected['fn'] ?></strong><small>False negative</small></td>
                  <td class="matrix-tp"><strong><?= $selected['tp'] ?></strong><small>True positive</small></td>
                </tr>
              </tbody>
            </table>
          </div>
          <figcaption class="muted-text"><?= modelHtml($selected['note']) ?></figcaption>
          <section class="model-matrix-guide" aria-labelledby="matrix-guide-title">
            <h3 id="matrix-guide-title">Matrix key</h3>
            <table class="model-key-table">
              <caption class="sr-only">Confusion matrix terms</caption>
              <tbody>
                <tr><th scope="row">TN · True negative</th><td>Healthy correctly classified</td></tr>
                <tr><th scope="row">FP · False positive</th><td>Healthy classified as cancer</td></tr>
                <tr><th scope="row">FN · False negative</th><td>Cancer missed by the model</td></tr>
                <tr><th scope="row">TP · True positive</th><td>Cancer correctly detected</td></tr>
              </tbody>
            </table>
            <h3 class="model-formula-heading">Metric formulas</h3>
            <dl class="model-formulas">
              <div><dt>Precision</dt><dd><code>TP / (TP + FP)</code></dd></div>
              <div><dt>Recall</dt><dd><code>TP / (TP + FN)</code></dd></div>
              <div><dt>Accuracy</dt><dd><code>(TP + TN) / total</code></dd></div>
              <div><dt>F1 score</dt><dd><code>2 * precision * recall / (precision + recall)</code></dd></div>
            </dl>
          </section>
        </figure>
      </section>

      <section class="card model-comparison">
        <div class="section-head">
          <div>
            <h2>Test metrics across all models</h2>
            <p class="muted-text">Choose a model name to inspect its plots and confusion matrix.</p>
          </div>
        </div>
        <div class="table-wrap">
          <table>
            <thead>
              <tr>
                <th scope="col">Model</th>
                <th scope="col">AUC</th>
                <th scope="col">TN</th>
                <th scope="col">FP</th>
                <th scope="col">FN</th>
                <th scope="col">TP</th>
                <th scope="col">Precision</th>
                <th scope="col">Recall</th>
                <th scope="col">Accuracy</th>
                <th scope="col">F1 score</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($modelResults as $key => $result): ?>
                <?php $metrics = modelMetrics($result); ?>
                <tr<?= $key === $selectedKey ? ' class="selected-model"' : '' ?>>
                  <th scope="row"><a href="model.php?model=<?= rawurlencode($key) ?>"<?= $key === $selectedKey ? ' aria-current="page"' : '' ?>><?= modelHtml($result['name']) ?></a></th>
                  <td><?= number_format($result['auc'], 4) ?></td>
                  <td><?= $result['tn'] ?></td>
                  <td><?= $result['fp'] ?></td>
                  <td><?= $result['fn'] ?></td>
                  <td><?= $result['tp'] ?></td>
                  <td><?= $metrics['precision'] ?></td>
                  <td><?= $metrics['recall'] ?></td>
                  <td><?= $metrics['accuracy'] ?></td>
                  <td><?= $metrics['f1'] ?></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </section>

<script>
  document.getElementById('model-select').addEventListener('change', function () {
    this.form.requestSubmit();
  });
</script>
<?php include __DIR__ . '/includes/footer.php'; ?>
