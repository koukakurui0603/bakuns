<?php
require_once __DIR__ . '/lib_ai.php';
mfs_require_login();

$config = mfs_get_config();
$categories = (!empty($config['categories']) && is_array($config['categories']))
    ? $config['categories']
    : [['id' => 'cat01', 'name' => 'メインカテゴリー', 'desc' => '']];

$allSeries = mfs_get_all_series();
uasort($allSeries, function ($a, $b) {
    return strcmp((string)($b['updated_at'] ?? ''), (string)($a['updated_at'] ?? ''));
});

$allTags = [];
$seriesMetrics = [];
$tlGroups = [];

foreach ($allSeries as $sid => $s) {
    foreach (($s['tags'] ?? []) as $t) {
        $t = trim((string)$t);
        if ($t !== '') {
            $allTags[$t] = ($allTags[$t] ?? 0) + 1;
        }
    }

    $sViews = 0;
    $sLikes = 0;
    $sBookmarks = 0;
    $chapters = mfs_get_sorted_chapters($s);

    foreach ($chapters as $meta) {
        if (!empty($meta['is_draft'])) continue;
        $chData = mfs_get_chapter($meta['id'] ?? '');
        if (!$chData) continue;

        if (mfs_apply_metric_growth($chData, false)) {
            mfs_save_chapter($chData);
        }

        $m = $chData['metrics'] ?? [];
        $sViews += (int)($m['views'] ?? 1);
        $sLikes += (int)($m['likes'] ?? 0);
        $sBookmarks += (int)($m['bookmarks'] ?? 0);

        if (!empty($chData['virtual_tl']) && is_array($chData['virtual_tl'])) {
            $tlGroups[] = [
                'sort_time'    => (string)($chData['updated_at'] ?? $chData['created_at'] ?? ''),
                'series_id'    => $sid,
                'series_title' => (string)($s['title'] ?? ''),
                'chapter_id'   => $chData['id'],
                'chapter_num'  => (int)($chData['chapter_num'] ?? 1),
                'posts'        => $chData['virtual_tl'],
            ];
        }
    }

    $seriesMetrics[$sid] = [
        'views'     => $sViews,
        'likes'     => $sLikes,
        'bookmarks' => $sBookmarks,
    ];
}

usort($tlGroups, function ($a, $b) {
    return strcmp($b['sort_time'], $a['sort_time']);
});

$totalTlPosts = 0;
foreach ($tlGroups as $tg) {
    $totalTlPosts += count($tg['posts']);
}

$filterTag = trim((string)($_GET['tag'] ?? ''));
$activeHomeTab = ($_GET['view'] ?? 'works') === 'tl' ? 'tl' : 'works';

$validCatIds = [];
foreach ($categories as $cat) {
    $validCatIds[$cat['id']] = true;
}
$firstCatId = $categories[0]['id'];

$groupedSeries = [];
foreach ($categories as $cat) {
    $groupedSeries[$cat['id']] = [];
}
foreach ($allSeries as $sid => $s) {
    if ($filterTag !== '' && !in_array($filterTag, $s['tags'] ?? [], true)) {
        continue;
    }
    $cid = $s['category_id'] ?? '';
    if ($cid === '' || !isset($validCatIds[$cid])) {
        $cid = $firstCatId;
    }
    $groupedSeries[$cid][$sid] = $s;
}

function mfs_avatar_color($seed) {
    $palette = ['#5c7399', '#8a688d', '#548679', '#a66d6d', '#7a7554', '#5f7d95', '#876d80'];
    $idx = abs(crc32((string)$seed)) % count($palette);
    return $palette[$idx];
}
function mfs_avatar_char($name) {
    $name = trim((string)$name);
    if ($name === '') return '?';
    return function_exists('mb_substr') ? mb_substr($name, 0, 1, 'UTF-8') : substr($name, 0, 1);
}
?>
<!DOCTYPE html>
<html lang="ja">
<head>
  <?php mfs_render_head_meta('ホーム'); ?>
  <script>
    (function () {
      var saved = localStorage.getItem('mfs_theme') || 'light';
      if (saved === 'dark') {
        document.documentElement.setAttribute('data-theme', 'dark');
      }
    })();
  </script>
</head>
<body id="top">
  <header class="site-header">
    <div class="header-inner">
      <a href="index.php" class="site-brand" style="text-decoration: none;">
        <span><?php echo mfs_h($config['site_name']); ?></span>
        <span class="badge-lock">🔒 鍵付き</span>
      </a>
      <nav class="header-nav">
        <button type="button" id="themeToggle" class="btn btn-sm">🌙 ダーク</button>
        <a href="admin.php" class="btn btn-primary btn-sm">📝 投稿・管理</a>
        <a href="dashboard.php" class="btn btn-sm">📊 分析</a>
        <a href="admin_ai.php" class="btn btn-sm">🤖 AI設定</a>
        <form method="post" action="logout.php" style="margin: 0;">
          <input type="hidden" name="csrf_token" value="<?php echo mfs_h(mfs_get_csrf_token()); ?>">
          <button type="submit" class="btn btn-logout-quiet">ログアウト</button>
        </form>
      </nav>
    </div>
  </header>

  <main class="container">
    <section class="card">
      <h1 class="card-title" style="margin-bottom: 4px;"><?php echo mfs_h($config['site_name']); ?></h1>
      <p class="muted" style="margin: 0;"><?php echo mfs_h($config['site_desc']); ?></p>

      <div class="tabs home-switch-tabs" style="margin-top: 14px; margin-bottom: 12px;">
        <a href="index.php?view=works" class="tab-btn <?php echo $activeHomeTab === 'works' ? 'active' : ''; ?>" style="text-decoration: none;">
          📚 作品一覧 (<?php echo count($allSeries); ?>)
        </a>
        <a href="index.php?view=tl" class="tab-btn <?php echo $activeHomeTab === 'tl' ? 'active' : ''; ?>" style="text-decoration: none;">
          🐦 界隈タイムライン (<?php echo (int)$totalTlPosts; ?>)
        </a>
      </div>

      <?php if ($activeHomeTab === 'works'): ?>
        <nav class="category-nav" style="border-top: none; padding-top: 0; margin-top: 4px;">
          <?php foreach ($categories as $cat): ?>
            <a href="#cat-<?php echo mfs_h($cat['id']); ?>">
              📁 <?php echo mfs_h($cat['name']); ?> (<?php echo count($groupedSeries[$cat['id']] ?? []); ?>)
            </a>
          <?php endforeach; ?>
        </nav>

        <?php if (!empty($allTags)): ?>
          <div class="tag-list" style="margin-top: 12px;">
            <a href="index.php" class="tag-chip <?php echo $filterTag === '' ? 'active' : ''; ?>">すべて</a>
            <?php foreach ($allTags as $tagName => $cnt): ?>
              <a href="index.php?tag=<?php echo urlencode($tagName); ?>"
                 class="tag-chip <?php echo $filterTag === $tagName ? 'active' : ''; ?>">
                #<?php echo mfs_h($tagName); ?> (<?php echo (int)$cnt; ?>)
              </a>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      <?php endif; ?>
    </section>

    <?php if ($activeHomeTab === 'tl'): ?>
      <?php if (empty($tlGroups)): ?>
        <section class="card" style="text-align: center; padding: 36px 20px;">
          <h2 class="card-title">まだ界隈のタイムラインは静かです</h2>
          <p class="muted">
            いずれかの作品ページを開いて、下の「💬 コメントを見る（感想を開く／生成）」から仮想タイムラインを生成すると、ここに界隈のオタクたちのざわつきが集まってきます！
          </p>
        </section>
      <?php else: ?>
        <div class="tl-feed">
          <?php foreach ($tlGroups as $tg): ?>
            <?php foreach ($tg['posts'] as $post): ?>
              <?php
              $dispName = (string)($post['display_name'] ?? 'オタク');
              $handle = (string)($post['handle'] ?? '@fan');
              ?>
              <article class="tl-card">
                <div class="tl-avatar" style="background-color: <?php echo mfs_avatar_color($handle); ?>;">
                  <?php echo mfs_h(mfs_avatar_char($dispName)); ?>
                </div>
                <div class="tl-main">
                  <div class="tl-header">
                    <span class="tl-name"><?php echo mfs_h($dispName); ?></span>
                    <span class="tl-handle"><?php echo mfs_h($handle); ?></span>
                    <span class="tl-time">・<?php echo mfs_h($post['time_label'] ?? ''); ?></span>
                  </div>
                  <?php if (!empty($post['reply_to'])): ?>
                    <div class="tl-reply-to">返信先: <?php echo mfs_h($post['reply_to']); ?></div>
                  <?php endif; ?>
                  <div class="tl-text"><?php echo mfs_h($post['text'] ?? ''); ?></div>
                  <div class="tl-footer">
                    <span>🔁 <?php echo number_format((int)($post['reposts'] ?? 0)); ?></span>
                    <span>♥ <?php echo number_format((int)($post['likes'] ?? 0)); ?></span>
                    <a href="read.php?s=<?php echo urlencode($tg['series_id']); ?>&c=<?php echo urlencode($tg['chapter_id']); ?>" class="tl-work-ref">
                      📖 <?php echo mfs_h($tg['series_title']); ?> 第<?php echo (int)$tg['chapter_num']; ?>話 →
                    </a>
                  </div>
                </div>
              </article>
            <?php endforeach; ?>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>

    <?php else: ?>
      <?php if (empty($allSeries)): ?>
        <section class="card" style="text-align: center; padding: 36px 20px;">
          <h2 class="card-title">まだ作品が投稿されていません</h2>
          <p class="muted">右上のメニューから「📝 投稿・管理」を開いて作品を投稿してみましょう！</p>
          <a href="admin.php" class="btn btn-primary" style="margin-top: 10px;">📝 管理画面を開く</a>
        </section>
      <?php else: ?>
        <?php foreach ($categories as $cat): ?>
          <?php
          $list = $groupedSeries[$cat['id']] ?? [];
          if ($filterTag !== '' && empty($list)) continue;
          ?>
          <section id="cat-<?php echo mfs_h($cat['id']); ?>" class="category-section">
            <div class="category-heading">
              <div>
                <h2>📁 <?php echo mfs_h($cat['name']); ?></h2>
                <?php if (!empty($cat['desc'])): ?>
                  <div class="muted" style="font-size: 0.85rem; margin-top: 2px;"><?php echo mfs_h($cat['desc']); ?></div>
                <?php endif; ?>
              </div>
              <a href="admin.php?cat=<?php echo urlencode($cat['id']); ?>" class="btn btn-sm">+ このカテゴリーに投稿</a>
            </div>

            <?php if (empty($list)): ?>
              <div class="card muted" style="padding: 14px 18px;">このカテゴリーにはまだ作品がありません。</div>
            <?php else: ?>
              <?php foreach ($list as $sid => $series): ?>
                <?php
                $tags = $series['tags'] ?? [];
                $chapters = mfs_get_sorted_chapters($series);
                $publicChapters = array_values(array_filter($chapters, function ($c) {
                    return empty($c['is_draft']);
                }));
                $sm = $seriesMetrics[$sid] ?? ['views' => 0, 'likes' => 0, 'bookmarks' => 0];
                ?>
                <article class="card series-card">
                  <div style="display: flex; justify-content: space-between; align-items: flex-start; gap: 10px; flex-wrap: wrap;">
                    <h3 class="card-title" style="margin: 0;">
                      <a href="read.php?s=<?php echo urlencode($series['id']); ?>">
                        <?php echo mfs_h($series['title']); ?>
                      </a>
                    </h3>
                    <span class="status-pill"><?php echo mfs_h($series['status'] ?? '連載中'); ?></span>
                  </div>

                  <div class="series-meta" style="margin-top: 6px;">
                    <span class="author-badge">✍ <?php echo mfs_h($series['author_name'] ?? '名無しの創作者'); ?></span>
                    <span>全 <?php echo count($publicChapters); ?> 話</span>
                    <span class="metric-row">
                      <span>👁 <?php echo number_format($sm['views']); ?></span>
                      <span>♥ <?php echo number_format($sm['likes']); ?></span>
                      <span>🔖 <?php echo number_format($sm['bookmarks']); ?></span>
                    </span>
                  </div>

                  <?php if (!empty($series['synopsis'])): ?>
                    <p class="synopsis-text"><?php echo mfs_h($series['synopsis']); ?></p>
                  <?php endif; ?>

                  <?php if (!empty($tags)): ?>
                    <div class="tag-list">
                      <?php foreach ($tags as $tagName): ?>
                        <a href="index.php?tag=<?php echo urlencode($tagName); ?>" class="tag-chip">
                          #<?php echo mfs_h($tagName); ?>
                        </a>
                      <?php endforeach; ?>
                    </div>
                  <?php endif; ?>

                  <?php if (!empty($publicChapters)): ?>
                    <div class="chapter-chip-list">
                      <?php
                      $previewList = array_slice($publicChapters, 0, 5);
                      foreach ($previewList as $ch):
                          $chNum = (int)$ch['chapter_num'];
                      ?>
                        <a href="read.php?s=<?php echo urlencode($series['id']); ?>&c=<?php echo urlencode($ch['id']); ?>" class="chapter-chip-btn">
                          第<?php echo $chNum; ?>話
                        </a>
                      <?php endforeach; ?>
                      <?php if (count($publicChapters) > 5): ?>
                        <a href="read.php?s=<?php echo urlencode($series['id']); ?>" style="font-size: 0.85rem; margin-left: auto; white-space: nowrap;">
                          📚 全 <?php echo count($publicChapters); ?> 話の目次を見る →
                        </a>
                      <?php endif; ?>
                    </div>
                  <?php endif; ?>
                </article>
              <?php endforeach; ?>
            <?php endif; ?>
          </section>
        <?php endforeach; ?>
      <?php endif; ?>
    <?php endif; ?>
  </main>

  <script>
    (function () {
      var btn = document.getElementById('themeToggle');
      function syncLabel() {
        var isDark = document.documentElement.getAttribute('data-theme') === 'dark';
        btn.textContent = isDark ? '☀️ ライト' : '🌙 ダーク';
      }
      syncLabel();
      btn.addEventListener('click', function () {
        var isDark = document.documentElement.getAttribute('data-theme') === 'dark';
        if (isDark) {
          document.documentElement.removeAttribute('data-theme');
          localStorage.setItem('mfs_theme', 'light');
        } else {
          document.documentElement.setAttribute('data-theme', 'dark');
          localStorage.setItem('mfs_theme', 'dark');
        }
        syncLabel();
      });
    })();
  </script>
</body>
</html>