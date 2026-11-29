<?php
$pageTitle = 'Trends';
$activePage = 'trends';
require __DIR__ . '/includes/auth.php';
requireRole('researcher', 'admin');
require __DIR__ . '/includes/db.php';
require __DIR__ . '/includes/audit.php';

$db = getDb();

function h($value): string            // makes text safe to print inside HTML
{
    return htmlspecialchars((string) $value, ENT_QUOTES);
}

// Prints rows of "label ---- bar ---- number". $rows is [label => number].
function barRows(array $rows, string $fillClass = ''): string
{
    $max = $rows ? max($rows) : 0;
    $out = '';
    foreach ($rows as $label => $n) {
        $width = $max > 0 ? round($n / $max * 100) : 0;
        $out .= '<div class="bar-row"><span class="bar-label">' . h($label) . '</span>'
              . '<div class="bar-track"><div class="bar-fill ' . $fillClass . '" style="width: ' . $width . '%"></div></div>'
              . '<span class="bar-value">' . number_format($n) . '</span></div>';
    }
    return $out;
}

// 1. Every gene that has a mutation recorded, most common first
$allGenes = $db->query('SELECT Mutation_Gene, COUNT(*) AS n FROM Samples
    WHERE Mutation_Gene IS NOT NULL GROUP BY Mutation_Gene ORDER BY n DESC, Mutation_Gene')->fetchAll(PDO::FETCH_KEY_PAIR);

// 2. Which genes did the researcher tick? Keep only real gene names; if none, show the 5 most common
$ticked = $_GET['genes'] ?? [];
$selected = [];
if (is_array($ticked)) {
    foreach ($ticked as $g) {
        if (is_string($g) && isset($allGenes[$g]) && !in_array($g, $selected, true)) {
            $selected[] = $g;
        }
    }
}
if (!$selected) {
    $selected = array_slice(array_keys($allGenes), 0, 5);
}

$totals = [];      // gene => number of samples with a mutation in it
$byCancer = [];    // gene => [cancer name => number of samples]
$cancerNames = []; // columns for the table
if ($selected) {
    $in = implode(',', array_fill(0, count($selected), '?'));

    $stmt = $db->prepare("SELECT Mutation_Gene, COUNT(*) FROM Samples WHERE Mutation_Gene IN ($in) GROUP BY Mutation_Gene");
    $stmt->execute($selected);
    $found = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
    foreach ($selected as $g) {
        $totals[$g] = (int) ($found[$g] ?? 0);
    }

    // Split each gene's samples by the cancer type diagnosed for that sample
    $stmt = $db->prepare("SELECT s.Mutation_Gene AS gene, COALESCE(ct.Cancer_Name, 'No diagnosis') AS cancer,
            COUNT(DISTINCT s.Sample_ID) AS n
        FROM Samples s
        LEFT JOIN Diagnosis_Samples ds ON ds.Sample_ID = s.Sample_ID
        LEFT JOIN Diagnosis d ON d.Diagnosis_ID = ds.Diagnosis_ID
        LEFT JOIN Cancer_Types ct ON ct.Cancer_ID = d.Cancer_ID
        WHERE s.Mutation_Gene IN ($in)
        GROUP BY s.Mutation_Gene, cancer");
    $stmt->execute($selected);
    foreach ($stmt->fetchAll() as $r) {
        $byCancer[$r['gene']][$r['cancer']] = (int) $r['n'];
        $cancerNames[$r['cancer']] = true;
    }
}

// Table columns: the cancer-free group first, then the cancer types in alphabetical order
$order = $db->query('SELECT Cancer_Name FROM Cancer_Types ORDER BY is_cancer_free DESC, Cancer_Name')->fetchAll(PDO::FETCH_COLUMN);
$columns = array_values(array_filter($order, fn($name) => isset($cancerNames[$name])));
if (isset($cancerNames['No diagnosis'])) {
    $columns[] = 'No diagnosis';
}

audit_log($db, 'view_trends', 'page');

include __DIR__ . '/includes/header.php';
?>
      <section class="card prose">
        <h2>Mutations by gene</h2>
        <p>Choose genes to see how many samples carry a mutation in each, and which diagnosis those samples belong to. Each sample counts once, towards the gene it carries a mutation in (a sample with a <em>TP53</em> mutation adds one to <em>TP53</em>).</p>
      </section>

      <form class="card form" action="trends.php" method="get">
        <h2>Choose genes</h2>
        <div class="gene-picks">
          <?php foreach ($allGenes as $gene => $n): ?>
            <label>
              <input type="checkbox" name="genes[]" value="<?= h($gene) ?>"<?= in_array($gene, $selected, true) ? ' checked' : '' ?>>
              <?= h($gene) ?> <small>(<?= number_format((int) $n) ?>)</small>
            </label>
          <?php endforeach; ?>
        </div>
        <div class="form-actions">
          <button class="button" type="submit">Update chart</button>
          <a class="button ghost" href="trends.php">Reset</a>
        </div>
      </form>

      <section class="card">
        <div class="card-head"><h2>Samples with a mutation, by gene</h2><span class="badge"><?= count($selected) ?> gene<?= count($selected) === 1 ? '' : 's' ?></span></div>
        <?= $totals ? barRows($totals) : '<p class="muted-text">No mutation data found.</p>' ?>
      </section>

      <section>
        <div class="section-head"><h2>By diagnosis</h2><span class="muted-text">Number of samples</span></div>
        <div class="table-wrap">
          <table>
            <thead>
              <tr>
                <th>Gene</th>
                <?php foreach ($columns as $c): ?><th><?= h($c) ?></th><?php endforeach; ?>
                <th>Total</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($selected as $gene): ?>
                <tr>
                  <td><strong><?= h($gene) ?></strong></td>
                  <?php foreach ($columns as $c): ?>
                    <?php $n = $byCancer[$gene][$c] ?? 0; ?>
                    <td><?= $n > 0 ? number_format($n) : '–' ?></td>
                  <?php endforeach; ?>
                  <td><strong><?= number_format($totals[$gene] ?? 0) ?></strong></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </section>

<?php include __DIR__ . '/includes/footer.php'; ?>
