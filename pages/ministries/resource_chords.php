<?php
require_once __DIR__ . "/../../config/database.php";
require_once __DIR__ . "/../../includes/auth.php";
require_once __DIR__ . "/../../includes/chords.php";
auth_check();

$db    = db();
$resId = (int)($_GET['id'] ?? 0);

$stmt = $db->prepare("
    SELECT r.*, mn.name AS ministry_name
    FROM ministry_resources r
    JOIN ministries mn ON mn.id = r.ministry_id
    WHERE r.id = ?
");
$stmt->execute([$resId]);
$res = $stmt->fetch();
if (!$res || current_church_id() != $res['church_id']) { header('Location: /pages/ministries/index.php'); exit; }
if (!auth_member_in_ministry((int)$res['ministry_id'])) { header('Location: /dashboard.php?no_access=1'); exit; }
if (!$res['chord_sheet_text']) { header('Location: /pages/ministries/resources.php?ministry_id=' . $res['ministry_id']); exit; }

$voices = $db->prepare("SELECT voice_name, file_path FROM ministry_resource_voices WHERE resource_id = ? ORDER BY position, id");
$voices->execute([$resId]);
$voices = $voices->fetchAll();

$pageTitle  = 'Cifra · ' . $res['title'];
$activePage = 'ministries';
$extraScriptSrc = ['/public/js/chord-transpose.js', '/public/js/autoscroll.js', '/public/js/metronome.js', '/public/js/theme-toggle.js'];
require_once __DIR__ . '/../../includes/layout.php';
?>

<div style="margin-bottom:16px;display:flex;justify-content:space-between;align-items:center;gap:10px">
  <a href="/pages/ministries/resources.php?ministry_id=<?= $res['ministry_id'] ?>" style="font-size:13px;color:var(--text-muted);text-decoration:none">
    ← Materiais · <?= htmlspecialchars($res['ministry_name']) ?>
  </a>
  <button type="button" id="theme-toggle" class="theme-toggle-btn" title="Modo escuro">🌙</button>
</div>

<div class="card">
  <h1 style="font-size:18px;font-weight:600;margin-bottom:4px"><?= htmlspecialchars($res['title']) ?></h1>
  <div style="font-size:12px;color:var(--text-muted);margin-bottom:16px;display:flex;gap:8px;flex-wrap:wrap;align-items:center">
    <?php if ($res['capo']): ?><span class="badge badge-gray">Capo <?= (int)$res['capo'] ?></span><?php endif; ?>
    <?php if ($res['bpm']): ?><span class="badge badge-gray"><?= (int)$res['bpm'] ?> BPM</span><?php endif; ?>
    <?php if ($res['external_url']): ?>
      <a href="<?= htmlspecialchars($res['external_url']) ?>" target="_blank" rel="noopener"
         class="btn btn-secondary" style="font-size:12px;padding:5px 12px;display:inline-flex;align-items:center;gap:5px">
        <svg width="14" height="14" viewBox="0 0 24 24" aria-hidden="true"><path fill="#FF0000" d="M23.5 6.2a3 3 0 0 0-2.1-2.1C19.5 3.5 12 3.5 12 3.5s-7.5 0-9.4.6A3 3 0 0 0 .5 6.2 31 31 0 0 0 0 12a31 31 0 0 0 .5 5.8 3 3 0 0 0 2.1 2.1c1.9.6 9.4.6 9.4.6s7.5 0 9.4-.6a3 3 0 0 0 2.1-2.1A31 31 0 0 0 24 12a31 31 0 0 0-.5-5.8z"/><path fill="#fff" d="M9.6 15.6V8.4L15.8 12z"/></svg>
        Referência
      </a>
    <?php endif; ?>
    <?php if ($res['materials_url']): ?>
      <a href="<?= htmlspecialchars($res['materials_url']) ?>" target="_blank" rel="noopener"
         class="btn btn-secondary" style="font-size:12px;padding:5px 12px">📁 Materiais</a>
    <?php endif; ?>
  </div>
  <?php if ($res['theme_main'] || $res['theme_secondary'] || $res['central_message']): ?>
    <div style="background:var(--content-bg);border-radius:8px;padding:10px 12px;margin-bottom:14px;font-size:12px">
      <?php if ($res['theme_main']): ?>
        <div><strong>Tema:</strong> <?= htmlspecialchars($res['theme_main']) ?><?= $res['theme_secondary'] ? ' · ' . htmlspecialchars($res['theme_secondary']) : '' ?></div>
      <?php elseif ($res['theme_secondary']): ?>
        <div><strong>Temas:</strong> <?= htmlspecialchars($res['theme_secondary']) ?></div>
      <?php endif; ?>
      <?php if ($res['central_message']): ?>
        <div style="margin-top:4px;color:var(--text-muted);font-style:italic">"<?= htmlspecialchars($res['central_message']) ?>"</div>
      <?php endif; ?>
    </div>
  <?php endif; ?>

  <?php if ($capoLabel = capo_shape_label($res['key_tone'], $res['capo'])): ?>
    <div style="font-size:12px;color:var(--text-muted);margin-bottom:14px">
      🎸 <?= htmlspecialchars($capoLabel) ?> — selecione a casa no seletor de capotraste aqui embaixo pra ver.
    </div>
  <?php endif; ?>

  <div class="metronome-voices-row">
    <div class="metronome" data-metronome data-bpm="<?= (int)($res['bpm'] ?: 120) ?>">
      <div class="metronome-row">
        <button type="button" data-metronome-toggle title="Tocar/parar metrônomo">▶</button>
        <div class="metronome-pulses" data-metronome-pulses></div>
        <span class="metronome-beat-number" data-metronome-beat-number></span>
        <div class="metronome-bpm">
          <button type="button" data-metronome-bpm-down>−</button>
          <span class="metronome-bpm-value" data-metronome-bpm-value><?= (int)($res['bpm'] ?: 120) ?></span>
          <button type="button" data-metronome-bpm-up>+</button>
        </div>
        <span class="metronome-label">BPM<?= $res['bpm'] ? '' : ' (ajuste)' ?></span>
        <button type="button" class="metronome-double" data-metronome-double title="Dobrar o tempo do clique (útil em músicas muito lentas)">2x</button>
        <button type="button" class="metronome-tap" data-metronome-tap>Tap</button>
      </div>
      <div class="metronome-row metronome-row-secondary">
        <label class="metronome-field">
          Compasso
          <select data-metronome-beats><?= render_metronome_beats_options($res['time_signature']) ?></select>
        </label>
        <label class="metronome-field metronome-volume">
          Volume
          <input type="range" min="0" max="100" value="60" data-metronome-volume>
        </label>
        <label class="metronome-field metronome-checkbox">
          <input type="checkbox" data-metronome-countin checked>
          Entrada
        </label>
      </div>
    </div>

    <?php if ($voices): ?>
      <div class="voice-players">
        <?php foreach ($voices as $v): ?>
          <div class="voice-player">
            <span class="voice-player-name"><?= htmlspecialchars($v['voice_name']) ?></span>
            <audio controls preload="none" src="<?= htmlspecialchars($v['file_path']) ?>"></audio>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </div>

  <div data-chord-sheet data-offset="0">
    <div class="chord-controls">
      <button type="button" data-transpose-down title="Baixar um tom">−</button>
      <span>Tom: <strong data-current-key><?= htmlspecialchars($res['key_tone'] ?: '—') ?></strong></span>
      <button type="button" data-transpose-up title="Subir um tom">+</button>
      <button type="button" data-transpose-reset style="width:auto;padding:0 10px;font-size:12px" title="Voltar ao tom original">Original</button>
      <span style="width:1px;align-self:stretch;background:var(--border);margin:0 2px"></span>
      <button type="button" data-font-down title="Diminuir a letra" style="font-size:13px">A−</button>
      <button type="button" data-font-up title="Aumentar a letra" style="font-size:17px">A+</button>
      <span style="width:1px;align-self:stretch;background:var(--border);margin:0 2px"></span>
      <label style="display:flex;align-items:center;gap:6px;font-size:12px;color:var(--text-muted)">
        🎸
        <select data-capo-picker class="form-control" style="width:auto;padding:5px 8px;font-size:12px">
          <?= render_capo_picker_options() ?>
        </select>
      </label>
    </div>
    <?= render_chord_chart($res['chord_sheet_text']) ?>
  </div>
</div>

<div class="autoscroll-spacer"></div>
<div class="autoscroll-bar" id="autoscroll-bar">
  <button type="button" id="autoscroll-slower" title="Mais devagar">−</button>
  <span class="autoscroll-speed" id="autoscroll-speed-label">4</span>
  <button type="button" id="autoscroll-faster" title="Mais rápido">+</button>
  <button type="button" id="autoscroll-toggle">▶ Rolar sozinho</button>
</div>

<?php require_once __DIR__ . '/../../includes/layout-footer.php'; ?>
