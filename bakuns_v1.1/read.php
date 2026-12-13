<?php
require_once __DIR__ . '/lib_ai.php';
mfs_require_login();

$config = mfs_get_config();
$seriesId = mfs_sanitize_id($_GET['s'] ?? '');
$chapterId = mfs_sanitize_id($_GET['c'] ?? '');

$series = mfs_get_series($seriesId);

if (!$series) {
    ?>
    <!DOCTYPE html>
    <html lang="ja">
    <head><?php mfs_render_head_meta('作品が見つかりません'); ?></head>
    <body>
      <main class="container" style="margin-top: 60px;">
        <div class="card" style="text-align: center; padding: 36px;">
          <h1 class="card-title">作品が見つかりませんでした</h1>
          <p class="muted">URLが古いか、削除された可能性があります。</p>
          <a href="index.php" class="btn btn-primary">🏠 トップへ戻る</a>
        </div>
      </main>
    </body>
    </html>
    <?php
    exit;
}

$sortedChapters = mfs_get_sorted_chapters($series);
$publicChapters = array_values(array_filter($sortedChapters, function ($c) {
    return empty($c['is_draft']);
}));

function mfs_format_chapter_label($chMeta) {
    $num = (int)($chMeta['chapter_num'] ?? 1);
    $title = trim((string)($chMeta['title'] ?? ''));
    if ($title === '' || $title === (string)$num || $title === '第' . $num . '話') {
        return '第' . $num . '話';
    }
    return '第' . $num . '話：' . $title;
}

function mfs_split_sentences($text) {
    $text = (string)$text;
    if ($text === '') return [];
    if (preg_match_all('/[^。！？!?]+(?:[。！？!?]+[」』）\)\s]*|$)/u', $text, $m) && !empty($m[0])) {
        return $m[0];
    }
    return [$text];
}

function mfs_get_merged_para_reactions($chapterData, $pid) {
    $u = $chapterData['reactions'][$pid] ?? [];
    $a = $chapterData['ai_reactions'][$pid] ?? [];

    $heart = (int)($u['heart'] ?? 0) + (int)($a['heart'] ?? 0);
    $stamps = [];
    foreach (($u['stamps'] ?? []) as $k => $v) {
        $stamps[$k] = ($stamps[$k] ?? 0) + (int)$v;
    }
    foreach (($a['stamps'] ?? []) as $k => $v) {
        $stamps[$k] = ($stamps[$k] ?? 0) + (int)$v;
    }
    $quotes = isset($a['quotes']) && is_array($a['quotes']) ? $a['quotes'] : [];

    return ['heart' => $heart, 'stamps' => $stamps, 'quotes' => $quotes];
}

$chapter = $chapterId !== '' ? mfs_get_chapter($chapterId) : null;
if ($chapter && ($chapter['series_id'] ?? '') !== $seriesId) {
    $chapter = null;
}

if ($chapter && empty($chapter['is_draft'])) {
    if (mfs_apply_metric_growth($chapter, true)) {
        mfs_save_chapter($chapter);
    }
}

$prevChapter = null;
$nextChapter = null;
if ($chapter) {
    $navList = !empty($chapter['is_draft']) ? $sortedChapters : $publicChapters;
    $cnt = count($navList);
    for ($i = 0; $i < $cnt; $i++) {
        if (($navList[$i]['id'] ?? '') === $chapter['id']) {
            if ($i > 0) $prevChapter = $navList[$i - 1];
            if ($i < $cnt - 1) $nextChapter = $navList[$i + 1];
            break;
        }
    }
}

$pageTitle = $chapter
    ? (mfs_format_chapter_label($chapter) . ' - ' . $series['title'])
    : $series['title'];

$activeStamps = array_values(array_filter($config['stamps'] ?? [], function ($s) {
    return trim((string)$s) !== '';
}));
?>
<!DOCTYPE html>
<html lang="ja">
<head>
  <?php mfs_render_head_meta($pageTitle); ?>
  <style>
    .sentence { touch-action: manipulation; }
  </style>
  <script>
    (function () {
      var saved = localStorage.getItem('mfs_theme') || 'light';
      if (saved === 'dark') {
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
      </a>
      <nav class="header-nav">
        <a href="index.php" class="btn btn-sm">🏠 ホーム</a>
        <a href="read.php?s=<?php echo urlencode($seriesId); ?>" class="btn btn-sm">📚 目次</a>
        <a href="dashboard.php<?php echo $chapter ? ('?c=' . urlencode($chapter['id'])) : ''; ?>" class="btn btn-sm">📊 分析</a>
        <button type="button" id="themeToggle" class="btn btn-sm">🌙 ダーク</button>
      </nav>
    </div>
  </header>

  <main class="container">
    <?php if (!$chapter): ?>
      <section class="card novel-article">
        <div style="display: flex; justify-content: space-between; align-items: flex-start; gap: 10px; flex-wrap: wrap;">
          <h1 style="margin: 0; font-size: 1.45rem;"><?php echo mfs_h($series['title']); ?></h1>
          <span class="status-pill"><?php echo mfs_h($series['status'] ?? '連載中'); ?></span>
        </div>

        <div class="series-meta" style="margin-top: 8px;">
          <span class="author-badge">✍ <?php echo mfs_h($series['author_name'] ?? '名無しの神大手'); ?></span>
          <span>公開全 <?php echo count($publicChapters); ?> 話</span>
        </div>

        <?php if (!empty($series['synopsis'])): ?>
          <p class="synopsis-text" style="background: var(--bg-page); padding: 14px; border-radius: 12px; border: 1px solid var(--border-color);">
            <?php echo mfs_h($series['synopsis']); ?>
          </p>
        <?php endif; ?>

        <?php if (!empty($series['tags'])): ?>
          <div class="tag-list">
            <?php foreach ($series['tags'] as $t): ?>
              <a href="index.php?tag=<?php echo urlencode($t); ?>" class="tag-chip">#<?php echo mfs_h($t); ?></a>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>

        <?php if (!empty($publicChapters)): ?>
          <div style="margin-top: 18px;">
            <a href="read.php?s=<?php echo urlencode($seriesId); ?>&c=<?php echo urlencode($publicChapters[0]['id']); ?>" class="btn btn-primary">
              📖 第1話から読む
            </a>
          </div>
        <?php endif; ?>

        <div style="margin-top: 24px; padding-top: 16px; border-top: 1px dashed var(--border-color);">
          <h2 class="card-title">📑 チャプター一覧</h2>
          <?php if (empty($sortedChapters)): ?>
            <p class="muted">まだチャプターが投稿されていません。</p>
          <?php else: ?>
            <div style="display: flex; flex-direction: column; gap: 8px;">
              <?php foreach ($sortedChapters as $ch): ?>
                <a href="read.php?s=<?php echo urlencode($seriesId); ?>&c=<?php echo urlencode($ch['id']); ?>" class="chapter-link-row">
                  <span>
                    <?php echo mfs_h(mfs_format_chapter_label($ch)); ?>
                    <?php if (!empty($ch['is_draft'])): ?>
                      <span class="status-pill" style="margin-left: 6px;">下書き</span>
                    <?php endif; ?>
                  </span>
                  <span class="muted" style="font-size: 0.82rem;">読む ▶</span>
                </a>
              <?php endforeach; ?>
            </div>
          <?php endif; ?>
        </div>
      </section>

    <?php else: ?>
      <article class="card novel-article hide-reactions" id="novelArticle">
        <div class="muted" style="font-size: 0.85rem; margin-bottom: 10px;">
          <a href="index.php">ホーム</a> &gt;
          <a href="read.php?s=<?php echo urlencode($seriesId); ?>"><?php echo mfs_h($series['title']); ?></a>
        </div>

        <h1 style="margin: 0 0 8px; font-size: 1.4rem;">
          <?php echo mfs_h(mfs_format_chapter_label($chapter)); ?>
          <?php if (!empty($chapter['is_draft'])): ?>
            <span class="status-pill" style="vertical-align: middle; margin-left: 6px;">📝 下書き</span>
          <?php endif; ?>
        </h1>

        <div class="series-meta" style="margin-bottom: 16px;">
          <span class="author-badge">✍ <?php echo mfs_h($series['author_name'] ?? '名無しの神大手'); ?></span>
          <?php $metrics = $chapter['metrics'] ?? ['views' => 1, 'likes' => 0, 'bookmarks' => 0]; ?>
          <span>👁 <span id="metricViews"><?php echo number_format((int)($metrics['views'] ?? 1)); ?></span></span>
          <span>♥ <span id="metricLikes"><?php echo number_format((int)($metrics['likes'] ?? 0)); ?></span></span>
          <span>🔖 <span id="metricBookmarks"><?php echo number_format((int)($metrics['bookmarks'] ?? 0)); ?></span></span>
        </div>

        <div class="reader-toolbar">
          <div class="reader-toolbar-group">
            <button type="button" id="fontToggle" class="btn btn-sm">🔤 明朝体</button>
          </div>
          <div class="reader-toolbar-group">
            <span>文字：</span>
            <select id="sizeSelect" class="form-input" style="width: auto; padding: 4px 8px; font-size: 0.84rem;">
              <option value="14">小 (14px)</option>
              <option value="16" selected>標準 (16px)</option>
              <option value="18">大 (18px)</option>
              <option value="20">特大 (20px)</option>
            </select>
          </div>
          <div class="reader-toolbar-group">
            <span>行間：</span>
            <select id="lineSelect" class="form-input" style="width: auto; padding: 4px 8px; font-size: 0.84rem;">
              <option value="1.75">少し狭め</option>
              <option value="1.9" selected>標準</option>
              <option value="2.2">ゆったり</option>
            </select>
          </div>
          <div class="reader-toolbar-group">
            <button type="button" id="reactionToggle" class="btn btn-sm" title="他の人の反応や自分の押した数を表示">🔥 反応: OFF</button>
          </div>
          <span class="muted" style="font-size: 0.78rem; margin-left: auto;">
            💡 文タップで♥・5連打でスタンプ
          </span>
        </div>

        <?php if (!empty($chapter['has_english']) && !empty($chapter['english_raw'])): ?>
          <details class="english-box">
            <summary>🌐 原文（英語）を見る</summary>
            <div class="english-raw-text"><?php echo mfs_h($chapter['english_raw']); ?></div>
          </details>
        <?php endif; ?>

        <div id="novelBody" class="novel-body" data-font="mincho">
          <?php $lastRenderedHr = false; ?>
          <?php foreach (($chapter['blocks'] ?? []) as $block): ?>
            <?php $type = $block['type'] ?? ''; ?>
            <?php $isHrBlock = ($type === 'separator' || ($type === 'heading' && preg_match('/^\[(?:SCENE|場面|シーン)[^\]]*\]$/i', trim((string)($block['text'] ?? ''))))); ?>

            <?php if ($type === 'spacer'): ?>
              <?php if (!$lastRenderedHr): ?>
                <div class="novel-spacer"></div>
              <?php endif; ?>
            <?php elseif ($isHrBlock): ?>
              <?php if (!$lastRenderedHr): ?>
                <hr class="scene-hr">
                <?php $lastRenderedHr = true; ?>
              <?php endif; ?>
            <?php elseif ($type === 'heading'): ?>
              <?php $lastRenderedHr = false; ?>
              <h2 class="scene-heading"><?php echo mfs_h($block['text'] ?? ''); ?></h2>
            <?php elseif ($type === 'paragraph'): ?>
              <?php
              $lastRenderedHr = false;
              $pid = (string)($block['id'] ?? '');
              $sentences = mfs_split_sentences($block['text'] ?? '');
              $merged = mfs_get_merged_para_reactions($chapter, $pid);
              $hasReaction = ($merged['heart'] > 0 || !empty($merged['stamps']) || !empty($merged['quotes']));
              ?>
              <p class="novel-paragraph <?php echo $hasReaction ? 'has-reaction' : ''; ?>" id="para-<?php echo mfs_h($pid); ?>" data-pid="<?php echo mfs_h($pid); ?>">
                <?php foreach ($sentences as $sent): ?>
                  <span class="sentence" data-pid="<?php echo mfs_h($pid); ?>"><?php echo mfs_render_paragraph_html($sent); ?></span>
                <?php endforeach; ?>
                <span class="para-badges" id="badges-<?php echo mfs_h($pid); ?>">
                  <?php if ($merged['heart'] > 0): ?>
                    <span class="r-badge r-badge-heart">♥ <?php echo (int)$merged['heart']; ?></span>
                  <?php endif; ?>
                  <?php foreach ($merged['stamps'] as $stName => $stCnt): ?>
                    <?php if ($stCnt > 0): ?>
                      <span class="r-badge r-badge-stamp"><?php echo mfs_h($stName); ?> <?php echo (int)$stCnt; ?></span>
                    <?php endif; ?>
                  <?php endforeach; ?>
                </span>
              </p>
              <div class="ai-quotes-wrap" id="quotes-<?php echo mfs_h($pid); ?>">
                <?php foreach ($merged['quotes'] as $q): ?>
                  <div class="ai-quote-chip">
                    <strong><?php echo mfs_h($q['persona_name'] ?? '読者'); ?>：</strong>
                    <?php echo mfs_h($q['comment'] ?? ''); ?>
                  </div>
                <?php endforeach; ?>
              </div>
            <?php endif; ?>
          <?php endforeach; ?>
        </div>

        <nav class="chapter-nav">
          <div>
            <?php if ($prevChapter): ?>
              <a href="read.php?s=<?php echo urlencode($seriesId); ?>&c=<?php echo urlencode($prevChapter['id']); ?>" class="btn btn-sm">
                ◀ 前の話（<?php echo mfs_h(mfs_format_chapter_label($prevChapter)); ?>）
              </a>
            <?php else: ?>
              <span class="muted" style="font-size: 0.85rem;">（最初の話です）</span>
            <?php endif; ?>
          </div>

          <a href="read.php?s=<?php echo urlencode($seriesId); ?>" class="btn btn-sm">📚 シリーズ目次</a>

          <div>
            <?php if ($nextChapter): ?>
              <a href="read.php?s=<?php echo urlencode($seriesId); ?>&c=<?php echo urlencode($nextChapter['id']); ?>" class="btn btn-primary btn-sm">
                次の話（<?php echo mfs_h(mfs_format_chapter_label($nextChapter)); ?>） ▶
              </a>
            <?php else: ?>
              <span class="muted" style="font-size: 0.85rem;">（最新話まで到達）</span>
            <?php endif; ?>
          </div>
        </nav>
      </article>

      <?php
      $initComments = $chapter['comments'] ?? [];
      $initTl = $chapter['virtual_tl'] ?? [];
      $hasSavedFeedback = !empty($initComments) || !empty($initTl);
      ?>
      <section class="card novel-article" id="feedbackSection">
        <details id="feedbackDetails">
          <summary class="feedback-summary-btn" id="feedbackSummary">
            <span>
              <?php if ($hasSavedFeedback): ?>
                💬 コメント・仮想TLを見る（感想 <?php echo count($initComments); ?>件 / TL <?php echo count($initTl); ?>件）
              <?php else: ?>
                💬 コメントを見る（感想を開く／生成）
              <?php endif; ?>
            </span>
            <span class="btn btn-sm">開く ▼</span>
          </summary>

          <div id="feedbackBody" style="margin-top: 16px; padding-top: 14px; border-top: 1px dashed var(--border-color);">
            <div id="aiStatusBox" style="display: none; margin-bottom: 14px;"></div>

            <div id="aiActionBar" style="display: flex; gap: 8px; flex-wrap: wrap; margin-bottom: 14px;">
              <button type="button" id="btnGenComments" class="btn btn-primary btn-sm">
                <?php echo empty($initComments) ? '✨ 5人の読者感想を生成' : '➕ おかわり感想＆再ブースト'; ?>
              </button>
              <button type="button" id="btnGenTl" class="btn btn-sm">
                <?php echo empty($initTl) ? '🐦 仮想TLを生成' : '🐦 仮想TLをもっとざわつかせる'; ?>
              </button>
            </div>

            <div class="tabs" style="margin-bottom: 14px;">
              <button type="button" class="tab-btn active" data-fb-tab="comments" id="fbTabBtnComments">
                💌 読者感想 (<span id="countComments"><?php echo count($initComments); ?></span>)
              </button>
              <button type="button" class="tab-btn" data-fb-tab="tl" id="fbTabBtnTl">
                🐦 仮想タイムライン (<span id="countTl"><?php echo count($initTl); ?></span>)
              </button>
            </div>

            <div id="fbPanelComments" class="tab-panel active">
              <div id="commentsContainer"></div>
            </div>

            <div id="fbPanelTl" class="tab-panel">
              <div id="tlContainer"></div>
            </div>

            <details id="importDetails" style="margin-top: 18px; padding: 12px; border: 1px solid var(--border-color); border-radius: 12px; background: var(--bg-page);">
              <summary style="cursor: pointer; font-weight: 700; font-size: 0.9rem;">
                📥 PC側ローカルLLM / JSON手動インポート（安全フィルター回避用）
              </summary>
              <div style="margin-top: 10px;">
                <p class="muted" style="font-size: 0.82rem; margin: 0 0 8px;">
                  きわどい回でGeminiが停止した場合や、PC側のローカルLLM（LM Studio等）で生成したJSONを貼り付けて直接取り込めます。<br>
                  この話のチャプターID：<code><?php echo mfs_h($chapter['id']); ?></code>
                </p>
                <textarea id="importJsonInput" class="form-input" rows="5" placeholder='{"comments": [...], "posts": [...]} 形式のJSONを貼り付け...'></textarea>
                <div style="margin-top: 8px; display: flex; gap: 10px; align-items: center;">
                  <button type="button" id="btnImportJson" class="btn btn-sm btn-primary">📥 このJSONを取り込む</button>
                  <span id="importStatusText" class="muted" style="font-size: 0.85rem;"></span>
                </div>
              </div>
            </details>
          </div>
        </details>
      </section>

      <script>
        window.MFS_READER_CONFIG = <?php echo json_encode([
            'chapterId'            => $chapter['id'],
            'seriesTitle'          => $series['title'] ?? '',
            'chapterLabel'         => mfs_format_chapter_label($chapter),
            'csrfToken'            => mfs_get_csrf_token(),
            'stamps'               => $activeStamps,
            'apiUrl'               => 'api.php',
            'hasGeminiKey'         => (trim((string)($config['gemini_api_key'] ?? '')) !== ''),
            'authorReplyEnabled'   => !empty($config['author_reply_enabled']),
            'initialComments'      => $initComments,
            'initialTl'            => $initTl,
            'initialUserReactions' => $chapter['reactions'] ?? [],
            'initialAiReactions'   => $chapter['ai_reactions'] ?? [],
        ], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
      </script>
    <?php endif; ?>
  </main>

  <script src="app.js?v=4"></script>
</body>
</html>