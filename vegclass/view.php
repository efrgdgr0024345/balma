<?php
$id = preg_replace('/[^a-f0-9]/', '', $_GET['id'] ?? '');
$file = __DIR__ . '/projects/' . $id . '.json';
if (!$id || !is_file($file)) {
    http_response_code(404);
    echo 'Project not found';
    exit;
}
$proj = json_decode(file_get_contents($file), true);
?><!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<title>Vegclass Project <?= htmlspecialchars($id) ?></title>
<style>
body { font-family: system-ui, sans-serif; background:#1a1a1a; color:#eee; margin:16px; }
.card { background:#222; border:1px solid #444; border-radius:8px; padding:12px; margin:12px 0; }
img { max-width:100%; border:1px solid #555; }
.meta { color:#aaa; font-size:0.85rem; }
.good { color:#6f6; } .bad { color:#f88; }
pre { background:#111; padding:8px; overflow:auto; font-size:0.8rem; }
</style>
</head>
<body>
<h1>Project <?= htmlspecialchars($id) ?></h1>
<p class="meta">Created <?= htmlspecialchars($proj['created'] ?? '') ?></p>
<?php if (!empty($proj['notes'])): ?>
<p><?= nl2br(htmlspecialchars($proj['notes'])) ?></p>
<?php endif; ?>

<h2>Samples (<?= count($proj['samples'] ?? []) ?>)</h2>
<?php foreach ($proj['samples'] ?? [] as $s): ?>
<div class="card">
  <strong><?= htmlspecialchars($s['type'] ?? '') ?></strong>
  <div class="meta">window <?= (int)($s['size'] ?? 0) ?>px at (<?= (int)($s['x'] ?? 0) ?>, <?= (int)($s['y'] ?? 0) ?>)</div>
</div>
<?php endforeach; ?>

<h2>Experiments (<?= count($proj['catalogue'] ?? []) ?>)</h2>
<?php foreach ($proj['catalogue'] ?? [] as $e): ?>
<div class="card">
  <strong><?= htmlspecialchars($e['name'] ?? '') ?></strong>
  <span class="<?= ($e['separation'] ?? 0) > 0 ? 'good' : 'bad' ?>"><?= htmlspecialchars($e['separation'] ?? '') ?></span>
  <div class="meta"><?= htmlspecialchars($e['approach'] ?? '') ?></div>
  <?php if (!empty($e['resultImage'])): ?>
  <img src="<?= htmlspecialchars($e['resultImage']) ?>" alt="result">
  <?php endif; ?>
  <div class="meta"><?= nl2br(htmlspecialchars($e['notes'] ?? '')) ?></div>
  <pre><?= htmlspecialchars($e['formula'] ?? '') ?></pre>
</div>
<?php endforeach; ?>
</body>
</html>
