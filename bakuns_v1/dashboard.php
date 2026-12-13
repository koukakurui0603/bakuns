<?php
require_once __DIR__ . '/lib_ai.php';
mfs_require_login();

$config = mfs_get_config();
$allSeries = mfs_get_all_series();
$notice = '';

// 再ブースト操作
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'boost_chapter') {
    if (mfs_verify_csrf_token($_POST['csrf_token'] ?? '')) {
        $cid = mfs_sanitize_id($_POST['chapter_id'] ?? '');
        $ch = mfs_get_chapter($cid);
        if ($ch) {
            mfs_trigger_chapter_boost($ch, 72);
            mfs_save_chapter($ch);
            $notice = '🔥 再ブーストを発動しました！閲覧数・いいね・ブクマが跳ね上がり、今後72時間ふたたび勢いよく成長します。';
        }
    }
}

$totalViews = 0;
$totalLikes = 0;
$totalBookmarks = 0;
$totalParaHearts = 0;
$totalParaStamps = 0;

$seriesSummaries = [];
foreach ($allSeries as $sid => $s) {
    $sorted = mfs_get_sorted_chapters($s);
    $chList = [];
    foreach ($sorted as $meta) {
        $chData = mfs_get_chapter($meta['id'] ?? '');
        if (!$chData) continue;

        $m = $chData['metrics'] ?? [];
        $totalViews += (int)($m['views'] ?? 0);
        $totalLikes += (int)($m['likes'] ?? 0);
        $totalBookmarks += (int)($m['bookmarks'] ?? 0);

        $chHearts = 0;
        $chStamps = 0;
        foreach (($chData['reactions'] ?? []) as $pr) {
            $chHearts += (int)($pr['heart'] ?? 0);
            foreach (($pr['stamps'] ?? []) as $sc) $chStamps += (int)$sc;
        }
        foreach (($chData['ai_reactions'] ?? []) as $ar) {
            $chHearts += (int)($ar['heart'] ?? 0);
            foreach (($ar['stamps'] ?? []) as $sc) $chStamps += (int)$sc;
        }
        $totalParaHearts += $chHearts;
        $totalParaStamps += $chStamps;

        $chList[] = [
            'id'          => $chData['id'],
            'chapter_num' => (int)($chData['chapter_num'] ?? 1),
            'title'       => (string)($chData['title'] ?? ''),
            'views'       => (int)($m['views'] ?? 1),
            'likes'       => (int)($m['likes'] ?? 0),
            'bookmarks'   => (int)($m['bookmarks'] ?? 0),
            'para_hearts' => $chHearts,
            'para_stamps' => $chStamps,
        ];
    }
    $seriesSummaries[$sid] = [
        'series'   => $s,
        'chapters' => $chList,
    ];
}

$selectedChapterId = mfs_sanitize_id($_GET['c'] ?? ($_POST['chapter_id'] ?? ''));
$selectedChapter = $selectedChapterId !== '' ? mfs_get_chapter($selectedChapterId) : null;
$selectedSeries = $selectedChapter ? ($allSeries[$selectedChapter['series_id'] ?? ''] ?? null) : null;

$viewMode = ($_GET['mode'] ?? 'list') === 'heatmap' ? 'heatmap' : 'list';
$sortMode = ($_GET['sort'] ?? 'score') === 'order' ? 'order' : 'score';

$paraItems = [];
$paraMap = [];
if ($selectedChapter) {
    $order = 0;
    foreach (($selectedChapter['blocks'] ?? []) as $b) {
        if (($b['type'] ?? '') !== 'paragraph') continue;
        $pid = (string)($b['id'] ?? '');
        $u = $selectedChapter['reactions'][$pid] ?? [];
        $a = $selectedChapter['ai_reactions'][$pid] ?? [];

        $hearts = (int)($u['heart'] ?? 0) + (int)($a['heart'] ?? 0);
        $stamps = [];
        $stampSum = 0;
        foreach (($u['stamps'] ?? []) as $k => $v) {
            $stamps[$k] = ($stamps[$k] ?? 0) + (int)$v;
            $stampSum += (int)$v;
        }
        foreach (($a['stamps'] ?? []) as $k => $v) {
            $stamps[$k] = ($stamps[$k] ?? 0) + (int)$v;
            $stampSum += (int)$v;
        }
        $quotes = isset($a['quotes']) && is_array($a['quotes']) ? $a['quotes'] : [];

        $info = [
            'pid'       => $pid,
            'text'      => (string)($b['text'] ?? ''),
            'hearts'    => $hearts,
            'stamps'    => $stamps,
            'stamp_sum' => $stampSum,
            'score'     => $hearts + $stampSum * 5,
            'quotes'    => $quotes,
            'order'     => $order++,
        ];
        $paraMap[$pid] = $info;
        if ($hearts > 0 || $stampSum > 0 || !empty($quotes)) {
            $paraItems[] = $info;
        }
    }

    if ($sortMode === 'score') {
        usort($paraItems, function ($x, $y) {
            if ($x['score'] !== $y['score']) return $y['score'] <=> $x['score'];
            return $x['order'] <=> $y['order'];
        });
    }
}
?>
<!DOCTYPE html>
<html lang="ja">
<head>
  <?php mfs_render_head_meta('反応ダッシュボード'); ?>
  <style>
    .kpi-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 10px; margin-bottom: 18px; }
    .kpi-card { background: var(--bg-page); border: 1px solid var(--border-color); border-radius: 10px; padding: 12px 14px; }
    .kpi-label { font-size: 0.8rem; color: var(--text-muted); }
    .kpi-val { font-size: 1.45rem; font-weight: 700; margin-top: 2px; }
    .dash-ch-btn { display: inline-flex; align-items: center; gap: 6px; padding: 6px 12px; border-radius: 999px; border: 1px solid var(--border-color); background: var(--bg-page); color: var(--text-main); font-size: 0.85rem; }
    .dash-ch-btn.active { background: var(--accent); color: #fff; border-color: var(--accent); font-weight: 700; }
    .dash-ch-btn:hover { text-decoration: none; border-color: var(--accent); }
    .rank-row { border: 1px solid var(--border-color); border-left: 4px solid var(--heart); background: var(--bg-page); border-radius: 10px; padding: 12px 14px; margin-bottom: 10px; }
    .heat-p { margin: 0 0 0.65em; padding: 3px 6px; border-radius: 6px; line-height: 1.85; }
  </style>
  <script>
    (function () {
      if ((localStorage.getItem('mfs_theme') || 'light') === 'dark') {
        document.documentElement.setAttribute('data-theme', 'dark');
      }
    })();
  </script>
</head>
<body>
  <header class="site-header">
    <div class="header-inner">
      <a href="index.php" class="site-brand" style="text-decoration: none;">
        <span><?php echo mfs_h($config['site_name']); ?></span>
        <span class="badge-admin">📊 管理：反応分析</span>
      </a>
      <nav class="header-nav">
        <a href="index.php" class="btn btn-primary btn-sm">📖 作品閲覧画面に戻る</a>
        <a href="admin.php" class="btn btn-sm">📝 投稿・管理</a>
        <a href="admin_ai.php" class="btn btn-sm">🤖 AI・連携設定</a>
      </nav>
    </div>
  </header>

  <main class="container">
    <?php if ($notice !== ''): ?>
      <div class="alert alert-success"><?php echo mfs_h($notice); ?></div>
    <?php endif; ?>

    <section class="card">
      <h1 class="card-title">📊 界隈リアクション集計ダッシュボード</h1>
      <div class="kpi-grid">
        <div class="kpi-card">
          <div class="kpi-label">累計閲覧数</div>
          <div class="kpi-val">👁 <?php echo number_format($totalViews); ?></div>
        </div>
        <div class="kpi-card">
          <div class="kpi-label">累計作品いいね</div>
          <div class="kpi-val">♥ <?php echo number_format($totalLikes); ?></div>
        </div>
        <div class="kpi-card">
          <div class="kpi-label">累計ブクマ数</div>
          <div class="kpi-val">🔖 <?php echo number_format($totalBookmarks); ?></div>
        </div>
        <div class="kpi-card">
          <div class="kpi-label">行ごと ♥＋スタンプ計</div>
          <div class="kpi-val" style="color: var(--heart);">✨ <?php echo number_format($totalParaHearts + $totalParaStamps); ?></div>
        </div>
      </div>

      <h2 style="font-size: 1rem; margin: 12px 0 8px;">🔍 分析したい話を選ぶ</h2>
      <?php if (empty($seriesSummaries)): ?>
        <p class="muted">まだ作品がありません。</p>
      <?php else: ?>
        <?php foreach ($seriesSummaries as $sid => $sum): ?>
          <div style="margin-bottom: 12px;">
            <div style="font-weight: 700; font-size: 0.92rem; margin-bottom: 6px;">
              📚 <?php echo mfs_h($sum['series']['title']); ?>
              <span class="muted" style="font-weight: normal;">（✍ <?php echo mfs_h($sum['series']['author_name']); ?>）</span>
            </div>
            <div style="display: flex; flex-wrap: wrap; gap: 6px;">
              <?php foreach ($sum['chapters'] as $chItem): ?>
                <?php
                $isActive = ($chItem['id'] === $selectedChapterId);
                $label = '第' . $chItem['chapter_num'] . '話';
                $rCount = $chItem['para_hearts'] + $chItem['para_stamps'];
                ?>
                <a href="dashboard.php?c=<?php echo urlencode($chItem['id']); ?>&mode=<?php echo mfs_h($viewMode); ?>&sort=<?php echo mfs_h($sortMode); ?>#detail"
                   class="dash-ch-btn <?php echo $isActive ? 'active' : ''; ?>">
                  <span><?php echo mfs_h($label); ?></span>
                  <?php if ($rCount > 0): ?>
                    <span style="font-size: 0.78rem; opacity: 0.85;">(♥<?php echo $chItem['para_hearts']; ?> / ✨<?php echo $chItem['para_stamps']; ?>)</span>
                  <?php endif; ?>
                </a>
              <?php endforeach; ?>
            </div>
          </div>
        <?php endforeach; ?>
      <?php endif; ?>
    </section>

    <?php if ($selectedChapter && $selectedSeries): ?>
      <?php $cm = $selectedChapter['metrics'] ?? ['views' => 1, 'likes' => 0, 'bookmarks' => 0]; ?>
      <section class="card" id="detail">
        <div style="display: flex; justify-content: space-between; align-items: flex-start; gap: 10px; flex-wrap: wrap; margin-bottom: 12px;">
          <div>
            <div class="muted" style="font-size: 0.85rem;"><?php echo mfs_h($selectedSeries['title']); ?></div>
            <h2 class="card-title" style="margin: 2px 0 6px;">
              第<?php echo (int)$selectedChapter['chapter_num']; ?>話：<?php echo mfs_h($selectedChapter['title']); ?>
            </h2>
            <div class="muted" style="font-size: 0.9rem;">
              👁 <?php echo number_format((int)($cm['views'] ?? 1)); ?> ／
              ♥ <?php echo number_format((int)($cm['likes'] ?? 0)); ?> ／
              🔖 <?php echo number_format((int)($cm['bookmarks'] ?? 0)); ?>
            </div>
          </div>

          <div style="display: flex; gap: 8px; flex-wrap: wrap;">
            <a href="read.php?s=<?php echo urlencode($selectedSeries['id']); ?>&c=<?php echo urlencode($selectedChapter['id']); ?>" class="btn btn-sm">📖 本文を開く</a>
            <form method="post" action="dashboard.php?c=<?php echo urlencode($selectedChapter['id']); ?>#detail" style="margin: 0;">
              <input type="hidden" name="csrf_token" value="<?php echo mfs_h(mfs_get_csrf_token()); ?>">
              <input type="hidden" name="action" value="boost_chapter">
              <input type="hidden" name="chapter_id" value="<?php echo mfs_h($selectedChapter['id']); ?>">
              <button type="submit" class="btn btn-primary btn-sm">🔥 この話を再ブーストする</button>
            </form>
          </div>
        </div>

        <div style="display: flex; gap: 8px; flex-wrap: wrap; margin-bottom: 16px; padding-bottom: 12px; border-bottom: 1px solid var(--border-color);">
          <a href="dashboard.php?c=<?php echo urlencode($selectedChapter['id']); ?>&mode=list&sort=<?php echo mfs_h($sortMode); ?>#detail"
             class="btn btn-sm <?php echo $viewMode === 'list' ? 'btn-primary' : ''; ?>">📝 反応があった段落一覧</a>
          <a href="dashboard.php?c=<?php echo urlencode($selectedChapter['id']); ?>&mode=heatmap#detail"
             class="btn btn-sm <?php echo $viewMode === 'heatmap' ? 'btn-primary' : ''; ?>">🔥 全文ヒートマップ表示</a>

          <?php if ($viewMode === 'list'): ?>
            <span style="margin-left: auto; display: flex; gap: 6px;">
              <a href="dashboard.php?c=<?php echo urlencode($selectedChapter['id']); ?>&mode=list&sort=score#detail"
                 class="btn btn-sm <?php echo $sortMode === 'score' ? 'btn-primary' : ''; ?>">人気順</a>
              <a href="dashboard.php?c=<?php echo urlencode($selectedChapter['id']); ?>&mode=list&sort=order#detail"
                 class="btn btn-sm <?php echo $sortMode === 'order' ? 'btn-primary' : ''; ?>">登場順</a>
            </span>
          <?php endif; ?>
        </div>

        <?php if ($viewMode === 'list'): ?>
          <?php if (empty($paraItems)): ?>
            <p class="muted">まだこの話の本文にはハートやスタンプが付いていません。</p>
          <?php else: ?>
            <?php foreach ($paraItems as $item): ?>
              <div class="rank-row">
                <div style="margin-bottom: 8px; line-height: 1.75;"><?php echo mfs_render_paragraph_html($item['text']); ?></div>
                <div style="display: flex; flex-wrap: wrap; gap: 6px; align-items: center;">
                  <?php if ($item['hearts'] > 0): ?>
                    <span class="r-badge r-badge-heart">♥ <?php echo (int)$item['hearts']; ?></span>
                  <?php endif; ?>
                  <?php foreach ($item['stamps'] as $stName => $stCnt): ?>
                    <?php if ($stCnt > 0): ?>
                      <span class="r-badge r-badge-stamp"><?php echo mfs_h($stName); ?> <?php echo (int)$stCnt; ?></span>
                    <?php endif; ?>
                  <?php endforeach; ?>
                </div>
                <?php foreach ($item['quotes'] as $q): ?>
                  <div class="ai-quote-chip" style="margin-top: 8px; margin-bottom: 0;">
                    <strong><?php echo mfs_h($q['persona_name'] ?? '読者'); ?>：</strong>
                    <?php echo mfs_h($q['comment'] ?? ''); ?>
                  </div>
                <?php endforeach; ?>
              </div>
            <?php endforeach; ?>
          <?php endif; ?>

        <?php else: ?>
          <div style="max-width: 700px; margin: 0 auto;">
            <?php foreach (($selectedChapter['blocks'] ?? []) as $b): ?>
              <?php $t = $b['type'] ?? ''; ?>
              <?php if ($t === 'spacer'): ?>
                <div style="height: 1em;"></div>
              <?php elseif ($t === 'separator' || ($t === 'heading' && preg_match('/^\[(?:SCENE|場面|シーン)[^\]]*\]$/i', trim((string)($b['text'] ?? ''))))): ?>
                <hr class="scene-hr">
              <?php elseif ($t === 'heading'): ?>
                <h3 class="scene-heading"><?php echo mfs_h($b['text'] ?? ''); ?></h3>
              <?php elseif ($t === 'paragraph'): ?>
                <?php
                $pid = (string)($b['id'] ?? '');
                $pInfo = $paraMap[$pid] ?? ['hearts' => 0, 'stamps' => [], 'score' => 0, 'quotes' => []];
                $alpha = min(0.42, $pInfo['score'] * 0.025);
                $bgStyle = $alpha > 0 ? ('background-color: rgba(201, 95, 107, ' . number_format($alpha, 3, '.', '') . ');') : '';
                ?>
                <p class="heat-p" style="<?php echo $bgStyle; ?>">
                  <?php echo mfs_render_paragraph_html($b['text'] ?? ''); ?>
                  <?php if ($pInfo['hearts'] > 0 || !empty($pInfo['stamps'])): ?>
                    <span class="para-badges">
                      <?php if ($pInfo['hearts'] > 0): ?>
                        <span class="r-badge r-badge-heart">♥ <?php echo (int)$pInfo['hearts']; ?></span>
                      <?php endif; ?>
                      <?php foreach ($pInfo['stamps'] as $stName => $stCnt): ?>
                        <?php if ($stCnt > 0): ?>
                          <span class="r-badge r-badge-stamp"><?php echo mfs_h($stName); ?> <?php echo (int)$stCnt; ?></span>
                        <?php endif; ?>
                      <?php endforeach; ?>
                    </span>
                  <?php endif; ?>
                </p>
              <?php endif; ?>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      </section>
    <?php endif; ?>
  </main>
</body>
</html>