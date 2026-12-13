<?php
require_once __DIR__ . '/lib_parser.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax_action'])) {
    header('Content-Type: application/json; charset=utf-8');
    if (!mfs_is_logged_in()) {
        http_response_code(401);
        echo json_encode(['ok' => false, 'error' => 'ログイン期限が切れました。再ログインしてください。']);
        exit;
    }
    if (!mfs_verify_csrf_token($_POST['csrf_token'] ?? '')) {
        echo json_encode(['ok' => false, 'error' => '画面の有効期限切れです。ページを再読み込みしてください。']);
        exit;
    }

    $ajaxAction = (string)$_POST['ajax_action'];

    if ($ajaxAction === 'create_series_ajax') {
        $config = mfs_get_config();
        $categories = (!empty($config['categories']) && is_array($config['categories']))
            ? $config['categories']
            : [['id' => 'cat01', 'name' => 'メインカテゴリー', 'desc' => '']];
        $allSeries = mfs_get_all_series();

        $title = trim((string)($_POST['title'] ?? ''));
        $catId = mfs_sanitize_id($_POST['category_id'] ?? '') ?: $categories[0]['id'];
        $author = trim((string)($_POST['author_name'] ?? ''));
        $synopsis = trim((string)($_POST['synopsis'] ?? ''));
        $status = (string)($_POST['status'] ?? '連載中');

        $parts = preg_split('/[,、\s]+/u', trim((string)($_POST['tags'] ?? '')), -1, PREG_SPLIT_NO_EMPTY);
        $tags = [];
        foreach ($parts as $p) {
            $p = ltrim(trim($p), '#');
            if ($p !== '' && !in_array($p, $tags, true)) {
                $tags[] = $p;
            }
        }

        if ($title === '') {
            echo json_encode(['ok' => false, 'error' => '作品タイトルが空です。']);
            exit;
        }

        $sid = mfs_generate_id('ser');
        $now = date('c');
        $allSeries[$sid] = [
            'id'          => $sid,
            'category_id' => $catId,
            'title'       => $title,
            'author_name' => $author !== '' ? $author : '名無しの神大手',
            'synopsis'    => $synopsis,
            'tags'        => $tags,
            'status'      => $status,
            'chapters'    => [],
            'created_at'  => $now,
            'updated_at'  => $now,
        ];
        if (!mfs_save_all_series($allSeries)) {
            echo json_encode(['ok' => false, 'error' => '作品データの保存に失敗しました。']);
            exit;
        }
        echo json_encode(['ok' => true, 'series_id' => $sid, 'title' => $title], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($ajaxAction === 'upload_chapter') {
        $seriesId = mfs_sanitize_id($_POST['series_id'] ?? '');
        $chapterNum = (int)($_POST['chapter_num'] ?? 1);
        $title = trim((string)($_POST['title'] ?? ''));
        $isDraft = !empty($_POST['is_draft']) && $_POST['is_draft'] === '1';

        if (!isset($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
            echo json_encode(['ok' => false, 'error' => 'ファイルの受信に失敗しました。']);
            exit;
        }

        $rawText = @file_get_contents($_FILES['file']['tmp_name']);
        if ($rawText === false) {
            echo json_encode(['ok' => false, 'error' => 'ファイルの読み込みに失敗しました。']);
            exit;
        }

        $res = mfs_register_chapter_to_series($seriesId, $chapterNum, $title, $rawText, $isDraft);
        echo json_encode($res, JSON_UNESCAPED_UNICODE);
        exit;
    }

    echo json_encode(['ok' => false, 'error' => '不明な操作です。']);
    exit;
}

mfs_require_login();

$config = mfs_get_config();
$categories = (!empty($config['categories']) && is_array($config['categories']))
    ? $config['categories']
    : [['id' => 'cat01', 'name' => 'メインカテゴリー', 'desc' => '']];

$allSeries = mfs_get_all_series();
$notice = '';
$error = '';

function mfs_parse_tags_input($raw) {
    $parts = preg_split('/[,、\s]+/u', trim((string)$raw), -1, PREG_SPLIT_NO_EMPTY);
    $clean = [];
    foreach ($parts as $p) {
        $p = ltrim(trim($p), '#');
        if ($p !== '' && !in_array($p, $clean, true)) {
            $clean[] = $p;
        }
    }
    return $clean;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!mfs_verify_csrf_token($_POST['csrf_token'] ?? '')) {
        $error = '画面の有効期限が切れました。再読み込みしてやり直してください。';
    } else {
        $action = (string)($_POST['action'] ?? '');

        if ($action === 'save_categories') {
            $decoded = json_decode((string)($_POST['categories_json'] ?? '[]'), true);
            if (is_array($decoded) && !empty($decoded)) {
                $cleanCats = [];
                $usedIds = [];
                $idx = 1;
                foreach ($decoded as $c) {
                    $cid = mfs_sanitize_id($c['id'] ?? '');
                    if ($cid === '' || isset($usedIds[$cid])) {
                        while (isset($usedIds[sprintf('cat%02d', $idx)])) {
                            $idx++;
                        }
                        $cid = sprintf('cat%02d', $idx);
                    }
                    $usedIds[$cid] = true;
                    $cname = trim((string)($c['name'] ?? ''));
                    if ($cname === '') {
                        $cname = 'カテゴリー ' . $idx;
                    }
                    $cleanCats[] = [
                        'id'   => $cid,
                        'name' => $cname,
                        'desc' => trim((string)($c['desc'] ?? '')),
                    ];
                }
                $savedCfg = mfs_read_json(MFS_DATA_DIR . '/config.php', []);
                $savedCfg['categories'] = $cleanCats;
                mfs_write_json(MFS_DATA_DIR . '/config.php', $savedCfg);
                $config = mfs_get_config();
                $categories = $config['categories'];
                $notice = 'カテゴリー設定を保存しました！';
            } else {
                $error = '最低1つはカテゴリーが必要です。';
            }
        } elseif ($action === 'update_series') {
            $sid = mfs_sanitize_id($_POST['series_id'] ?? '');
            if (isset($allSeries[$sid])) {
                $title = trim((string)($_POST['title'] ?? ''));
                if ($title !== '') {
                    $allSeries[$sid]['category_id'] = mfs_sanitize_id($_POST['category_id'] ?? '') ?: $categories[0]['id'];
                    $allSeries[$sid]['title'] = $title;
                    $allSeries[$sid]['author_name'] = trim((string)($_POST['author_name'] ?? '')) ?: '名無しの神大手';
                    $allSeries[$sid]['synopsis'] = trim((string)($_POST['synopsis'] ?? ''));
                    $allSeries[$sid]['tags'] = mfs_parse_tags_input($_POST['tags'] ?? '');
                    $allSeries[$sid]['status'] = (string)($_POST['status'] ?? '連載中');
                    $allSeries[$sid]['updated_at'] = date('c');
                    mfs_save_all_series($allSeries);
                    $notice = '作品情報を更新しました。';
                }
            }
        } elseif ($action === 'delete_series') {
            $sid = mfs_sanitize_id($_POST['series_id'] ?? '');
            if (isset($allSeries[$sid])) {
                foreach (($allSeries[$sid]['chapters'] ?? []) as $ch) {
                    mfs_delete_chapter_file($ch['id'] ?? '');
                }
                unset($allSeries[$sid]);
                mfs_save_all_series($allSeries);
                $notice = '作品と収録チャプターをすべて削除しました。';
            }
        } elseif ($action === 'paste_chapter') {
            $sid = mfs_sanitize_id($_POST['series_id'] ?? '');
            $chNum = (int)($_POST['chapter_num'] ?? 1);
            $chTitle = trim((string)($_POST['title'] ?? ''));
            $rawText = (string)($_POST['raw_text'] ?? '');
            $isDraft = !empty($_POST['is_draft']);

            if ($rawText === '') {
                $error = '本文が空です。';
            } else {
                $res = mfs_register_chapter_to_series($sid, $chNum, $chTitle, $rawText, $isDraft);
                if (!empty($res['ok'])) {
                    $allSeries = mfs_get_all_series();
                    $notice = 'チャプター「' . ($chTitle ?: ('第' . $chNum . '話')) . '」を保存しました！';
                } else {
                    $error = $res['error'] ?? '保存に失敗しました。';
                }
            }
        } elseif ($action === 'update_chapter_meta') {
            $sid = mfs_sanitize_id($_POST['series_id'] ?? '');
            $cid = mfs_sanitize_id($_POST['chapter_id'] ?? '');
            $chNum = (int)($_POST['chapter_num'] ?? 1);
            $chTitle = trim((string)($_POST['title'] ?? ''));
            $isDraft = !empty($_POST['is_draft']);

            $chData = mfs_get_chapter($cid);
            if ($chData && isset($allSeries[$sid])) {
                $chData['chapter_num'] = $chNum > 0 ? $chNum : 1;
                $chData['title'] = $chTitle !== '' ? $chTitle : ('第' . $chData['chapter_num'] . '話');
                $chData['is_draft'] = $isDraft;
                $chData['updated_at'] = date('c');
                mfs_save_chapter($chData);

                foreach ($allSeries[$sid]['chapters'] as &$item) {
                    if (($item['id'] ?? '') === $cid) {
                        $item['chapter_num'] = $chData['chapter_num'];
                        $item['title'] = $chData['title'];
                        $item['is_draft'] = $chData['is_draft'];
                    }
                }
                unset($item);
                mfs_save_all_series($allSeries);
                $notice = 'チャプター情報を更新しました。';
            }
        } elseif ($action === 'delete_chapter') {
            $sid = mfs_sanitize_id($_POST['series_id'] ?? '');
            $cid = mfs_sanitize_id($_POST['chapter_id'] ?? '');
            if (isset($allSeries[$sid])) {
                mfs_delete_chapter_file($cid);
                $allSeries[$sid]['chapters'] = array_values(array_filter(
                    $allSeries[$sid]['chapters'] ?? [],
                    function ($item) use ($cid) {
                        return ($item['id'] ?? '') !== $cid;
                    }
                ));
                mfs_save_all_series($allSeries);
                $notice = 'チャプターを削除しました。';
            }
        } elseif ($action === 'save_basic_config') {
            $saved = mfs_read_json(MFS_DATA_DIR . '/config.php', []);
            $saved['site_name'] = trim((string)($_POST['site_name'] ?? '')) ?: '虚構型SNS『ばくんす』';
            $saved['site_desc'] = trim((string)($_POST['site_desc'] ?? ''));
            $stampsIn = $_POST['stamps'] ?? [];
            $cleanStamps = [];
            if (is_array($stampsIn)) {
                foreach ($stampsIn as $st) {
                    $st = trim((string)$st);
                    if ($st !== '' && strtolower($st) !== 'heart') {
                        $cleanStamps[] = $st;
                    }
                }
            }
            if (!empty($cleanStamps)) {
                $saved['stamps'] = array_slice($cleanStamps, 0, 10);
            }
            mfs_write_json(MFS_DATA_DIR . '/config.php', $saved);
            $config = mfs_get_config();
            $notice = 'サイト基本設定を保存しました！';
        }
    }
}

$catMap = [];
foreach ($categories as $c) {
    $catMap[$c['id']] = $c['name'];
}
$firstCatId = $categories[0]['id'];

$recentAuthors = [];
foreach ($allSeries as $s) {
    $au = trim((string)($s['author_name'] ?? ''));
    if ($au !== '' && !in_array($au, $recentAuthors, true)) {
        $recentAuthors[] = $au;
    }
}

$selectedCatId = mfs_sanitize_id($_GET['cat'] ?? '');
if ($selectedCatId === '' || !isset($catMap[$selectedCatId])) {
    $selectedCatId = $firstCatId;
}
$selectedSeriesId = mfs_sanitize_id($_GET['series'] ?? ($_POST['series_id'] ?? ''));
if ($selectedSeriesId === '' || !isset($allSeries[$selectedSeriesId])) {
    $keys = array_keys($allSeries);
    $selectedSeriesId = !empty($keys) ? $keys[0] : '';
}
$activeTab = (string)($_GET['tab'] ?? 'upload');
?>
<!DOCTYPE html>
<html lang="ja">
<head>
  <?php mfs_render_head_meta('投稿・管理'); ?>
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
        <span class="badge-admin">⚙ 管理画面</span>
      </a>
      <nav class="header-nav">
        <a href="index.php" class="btn btn-primary btn-sm">📖 作品閲覧画面に戻る</a>
        <a href="dashboard.php" class="btn btn-sm">📊 反応分析</a>
        <a href="admin_ai.php" class="btn btn-sm">🤖 AI・連携設定</a>
        <form method="post" action="logout.php" style="margin: 0;">
          <input type="hidden" name="csrf_token" value="<?php echo mfs_h(mfs_get_csrf_token()); ?>">
          <button type="submit" class="btn btn-logout-quiet">ログアウト</button>
        </form>
      </nav>
    </div>
  </header>

  <main class="container">
    <?php if ($notice !== ''): ?>
      <div class="alert alert-success"><?php echo mfs_h($notice); ?></div>
    <?php endif; ?>
    <?php if ($error !== ''): ?>
      <div class="alert alert-error"><?php echo mfs_h($error); ?></div>
    <?php endif; ?>

    <div class="tabs">
      <button type="button" class="tab-btn <?php echo $activeTab === 'upload' ? 'active' : ''; ?>" data-tab="upload">📤 .txt一括投稿</button>
      <button type="button" class="tab-btn <?php echo $activeTab === 'categories' ? 'active' : ''; ?>" data-tab="categories">🗂️ カテゴリー管理</button>
      <button type="button" class="tab-btn <?php echo $activeTab === 'series' ? 'active' : ''; ?>" data-tab="series">📚 作品・各話管理</button>
      <button type="button" class="tab-btn <?php echo $activeTab === 'settings' ? 'active' : ''; ?>" data-tab="settings">⚙ サイト・スタンプ設定</button>
    </div>

    <!-- タブ1：投稿専用画面 -->
    <div id="tab-upload" class="tab-panel <?php echo $activeTab === 'upload' ? 'active' : ''; ?>">
      <section class="card">
        <h2 class="card-title">📂 ① まずは `.txt` ファイルをまとめてドロップ！</h2>
        <p class="muted">
          <code>20261123_『作品タイトル』_01.txt</code> 等をドロップすると、<strong>ファイル名から作品タイトルと話数を自動で読み取ります</strong>。<br>
          そのあと下でカテゴリーや著者名を選んで「1発で作成＆保存」できます！
        </p>

        <div id="dropZone" class="drop-zone">
          <div style="font-size: 1.6rem; margin-bottom: 6px;">📄</div>
          <strong>ここに .txt ファイルをドラッグ＆ドロップ</strong><br>
          <span class="muted">またはクリックして複数ファイルを選択（スマホもOK）</span>
          <input type="file" id="fileInput" accept=".txt,text/plain" multiple style="display: none;">
        </div>

        <div id="uploadQueueWrap" style="display: none; margin-top: 20px; padding-top: 18px; border-top: 1px dashed var(--border-color);">
          <h3 class="card-title" style="font-size: 1rem;">✨ ② 登録先の作品情報・カテゴリーを決める</h3>

          <div style="display: flex; gap: 14px; flex-wrap: wrap; margin-bottom: 14px;">
            <label style="display: inline-flex; align-items: center; gap: 6px; cursor: pointer; font-weight: 700;">
              <input type="radio" name="target_mode" value="new" checked> ✨ 新しい作品として作って投稿
            </label>
            <?php if (!empty($allSeries)): ?>
              <label style="display: inline-flex; align-items: center; gap: 6px; cursor: pointer; font-weight: 700;">
                <input type="radio" name="target_mode" value="existing"> 📂 既存の作品に追加投稿
              </label>
            <?php endif; ?>
          </div>

          <div id="modeExistingBox" style="display: none; margin-bottom: 16px;">
            <label class="form-label">追加先の既存作品</label>
            <select id="existingSeriesSelect" class="form-input">
              <?php foreach ($allSeries as $sid => $s): ?>
                <?php $cName = $catMap[$s['category_id'] ?? ''] ?? ($categories[0]['name'] ?? ''); ?>
                <option value="<?php echo mfs_h($sid); ?>" <?php echo $sid === $selectedSeriesId ? 'selected' : ''; ?>>
                  [<?php echo mfs_h($cName); ?>] <?php echo mfs_h($s['title']); ?>（✍ <?php echo mfs_h($s['author_name']); ?>）
                </option>
              <?php endforeach; ?>
            </select>
          </div>

          <div id="modeNewBox" style="background: var(--bg-page); padding: 14px; border-radius: 12px; border: 1px solid var(--border-color); margin-bottom: 16px;">
            <div style="display: flex; gap: 12px; flex-wrap: wrap;">
              <div class="form-group" style="flex: 1.6; min-width: 220px;">
                <label class="form-label">作品タイトル（ファイル名から自動推測・修正OK）</label>
                <input type="text" id="newSeriesTitle" class="form-input" placeholder="例：特別講座：愛の交歓と筋力鍛錬">
              </div>
              <div class="form-group" style="flex: 1; min-width: 170px;">
                <label class="form-label">所属カテゴリー（ジャンル）</label>
                <select id="newSeriesCat" class="form-input">
                  <?php foreach ($categories as $c): ?>
                    <option value="<?php echo mfs_h($c['id']); ?>" <?php echo $c['id'] === $selectedCatId ? 'selected' : ''; ?>>
                      📁 <?php echo mfs_h($c['name']); ?>
                    </option>
                  <?php endforeach; ?>
                </select>
              </div>
            </div>

            <div style="display: flex; gap: 12px; flex-wrap: wrap;">
              <div class="form-group" style="flex: 1.2; min-width: 200px;">
                <label class="form-label">架空のペンネーム（著者名）</label>
                <input type="text" id="newSeriesAuthor" class="form-input" placeholder="例：わぬ">
                <?php if (!empty($recentAuthors)): ?>
                  <div style="margin-top: 6px; display: flex; gap: 6px; flex-wrap: wrap; align-items: center;">
                    <span class="muted" style="font-size: 0.78rem;">ワンクリック入力：</span>
                    <?php foreach ($recentAuthors as $au): ?>
                      <button type="button" class="btn btn-sm" style="padding: 2px 10px; font-size: 0.78rem;"
                              onclick="document.getElementById('newSeriesAuthor').value = <?php echo mfs_h(json_encode($au, JSON_UNESCAPED_UNICODE)); ?>;">
                        ✍ <?php echo mfs_h($au); ?>
                      </button>
                    <?php endforeach; ?>
                  </div>
                <?php endif; ?>
              </div>

              <div class="form-group" style="flex: 1; min-width: 180px;">
                <label class="form-label">タグ（任意・カンマ/スペース区切り）</label>
                <input type="text" id="newSeriesTags" class="form-input" placeholder="例：原作沿い, シリアス">
              </div>

              <div class="form-group" style="width: 130px;">
                <label class="form-label">連載状態</label>
                <select id="newSeriesStatus" class="form-input">
                  <option value="連載中">連載中</option>
                  <option value="完結済">完結済</option>
                  <option value="短編">短編</option>
                </select>
              </div>
            </div>

            <div class="form-group" style="margin-bottom: 0;">
              <label class="form-label">あらすじ（任意・空欄でもOK）</label>
              <textarea id="newSeriesSynopsis" class="form-input" rows="2" placeholder="作品の紹介やあらすじ..."></textarea>
            </div>
          </div>

          <div style="display: flex; justify-content: space-between; align-items: center; gap: 10px; flex-wrap: wrap; margin-bottom: 6px;">
            <h3 class="card-title" style="font-size: 1rem; margin: 0;">📑 読み込んだチャプター一覧</h3>
            <div style="display: flex; gap: 6px; flex-wrap: wrap;">
              <button type="button" id="normalizeTitlesBtn" class="btn btn-sm">🔢 チャプター名を「第〇話」に揃える</button>
              <button type="button" id="clearQueueBtn" class="btn btn-sm">🗑️ リストを空にする</button>
            </div>
          </div>
          <table class="upload-table">
            <thead>
              <tr>
                <th style="width: 75px;">話数</th>
                <th>チャプター名</th>
                <th style="width: 65px;">下書き</th>
                <th style="width: 105px;">状態</th>
                <th style="width: 55px;"></th>
              </tr>
            </thead>
            <tbody id="uploadQueueBody"></tbody>
          </table>

          <div style="margin-top: 16px; display: flex; gap: 10px; align-items: center; flex-wrap: wrap;">
            <button type="button" id="startUploadBtn" class="btn btn-primary">🚀 この内容で作品作成＆一括保存する</button>
            <span id="uploadProgressText" class="muted"></span>
          </div>
        </div>
      </section>

      <?php if (!empty($allSeries)): ?>
        <section class="card">
          <details>
            <summary style="cursor: pointer; font-weight: 700;">✍️ スマホ等からテキストを直接貼り付けて1話追加する</summary>
            <form method="post" action="admin.php" style="margin-top: 14px;">
              <input type="hidden" name="csrf_token" value="<?php echo mfs_h(mfs_get_csrf_token()); ?>">
              <input type="hidden" name="action" value="paste_chapter">

              <div class="form-group">
                <label class="form-label">追加先の作品</label>
                <select name="series_id" class="form-input">
                  <?php foreach ($allSeries as $sid => $s): ?>
                    <option value="<?php echo mfs_h($sid); ?>" <?php echo $sid === $selectedSeriesId ? 'selected' : ''; ?>>
                      <?php echo mfs_h($s['title']); ?>（✍ <?php echo mfs_h($s['author_name']); ?>）
                    </option>
                  <?php endforeach; ?>
                </select>
              </div>

              <div style="display: flex; gap: 12px; flex-wrap: wrap;">
                <div class="form-group" style="width: 110px;">
                  <label class="form-label">話数</label>
                  <input class="form-input" type="number" name="chapter_num" min="1" value="1">
                </div>
                <div class="form-group" style="flex: 1; min-width: 200px;">
                  <label class="form-label">チャプター名</label>
                  <input class="form-input" type="text" name="title" placeholder="空欄なら自動で「第〇話」になります">
                </div>
              </div>

              <div class="form-group">
                <label class="form-label">本文</label>
                <textarea class="form-input" name="raw_text" rows="8" required placeholder="ここに本文を貼り付け..."></textarea>
              </div>

              <label style="display: inline-flex; align-items: center; gap: 6px; margin-bottom: 14px; cursor: pointer;">
                <input type="checkbox" name="is_draft" value="1"> 下書きとして保存する
              </label><br>

              <button type="submit" class="btn btn-primary">この内容で保存する</button>
            </form>
          </details>
        </section>
      <?php endif; ?>
    </div>

    <!-- タブ2：カテゴリー管理 -->
    <div id="tab-categories" class="tab-panel <?php echo $activeTab === 'categories' ? 'active' : ''; ?>">
      <section class="card">
        <h2 class="card-title">🗂️ カテゴリー（ジャンル・CP棚）の管理</h2>
        <p class="muted">
          作品を分類する棚を自由に作れます。削除しても中の作品データは消えません（先頭の棚へ自動で移動します）。
        </p>

        <div style="margin-bottom: 12px;">
          <button type="button" class="btn btn-sm" onclick="addCategoryRow()">➕ 新しいカテゴリーを追加する</button>
        </div>

        <div id="catEditorList"></div>

        <form id="catSaveForm" method="post" action="admin.php?tab=categories" style="margin-top: 16px;">
          <input type="hidden" name="csrf_token" value="<?php echo mfs_h(mfs_get_csrf_token()); ?>">
          <input type="hidden" name="action" value="save_categories">
          <input type="hidden" name="categories_json" id="categoriesJsonInput" value="">
          <button type="submit" class="btn btn-primary" onclick="prepareCategorySave()">💾 カテゴリー設定を保存する</button>
        </form>
      </section>
    </div>

    <!-- タブ3：作品＆各話チャプター管理 -->
    <div id="tab-series" class="tab-panel <?php echo $activeTab === 'series' ? 'active' : ''; ?>">
      <section class="card">
        <h2 class="card-title">📚 登録済み作品・各話チャプター管理</h2>
        <p class="muted">作品タイトルをクリックすると、その作品の編集や収録チャプター（話数・タイトル・下書き・削除）をまとめて管理できます。</p>

        <?php if (empty($allSeries)): ?>
          <p class="muted">まだ作品がありません。</p>
        <?php else: ?>
          <?php foreach ($allSeries as $sid => $s): ?>
            <?php
            $curCat = $s['category_id'] ?? $firstCatId;
            if (!isset($catMap[$curCat])) $curCat = $firstCatId;
            $sortedChapters = mfs_get_sorted_chapters($s);
            $isOpen = ($selectedSeriesId === $sid && $activeTab === 'series');
            ?>
            <details <?php echo $isOpen ? 'open' : ''; ?>
                     style="margin-bottom: 14px; padding: 12px 14px; border: 1px solid var(--border-color); border-radius: 12px; background: var(--bg-card);">
              <summary style="cursor: pointer; font-weight: 700; font-size: 1rem;">
                [<?php echo mfs_h($catMap[$curCat]); ?>] <?php echo mfs_h($s['title']); ?>
                <span class="muted" style="font-weight: normal; font-size: 0.85rem;">
                  （✍ <?php echo mfs_h($s['author_name']); ?> ／ 全<?php echo count($sortedChapters); ?>話）
                </span>
              </summary>

              <div style="margin-top: 14px; padding-top: 14px; border-top: 1px dashed var(--border-color);">
                <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 10px; flex-wrap: wrap; gap: 8px;">
                  <strong>📝 作品情報の編集</strong>
                  <a href="read.php?s=<?php echo urlencode($sid); ?>" class="btn btn-sm">📖 目次ページを見る</a>
                </div>

                <form method="post" action="admin.php?tab=series&series=<?php echo urlencode($sid); ?>">
                  <input type="hidden" name="csrf_token" value="<?php echo mfs_h(mfs_get_csrf_token()); ?>">
                  <input type="hidden" name="action" value="update_series">
                  <input type="hidden" name="series_id" value="<?php echo mfs_h($sid); ?>">

                  <div style="display: flex; gap: 12px; flex-wrap: wrap;">
                    <div class="form-group" style="flex: 1.5; min-width: 200px;">
                      <label class="form-label">タイトル</label>
                      <input class="form-input" type="text" name="title" required value="<?php echo mfs_h($s['title']); ?>">
                    </div>
                    <div class="form-group" style="flex: 1; min-width: 160px;">
                      <label class="form-label">所属カテゴリー</label>
                      <select class="form-input" name="category_id">
                        <?php foreach ($categories as $c): ?>
                          <option value="<?php echo mfs_h($c['id']); ?>" <?php echo $curCat === $c['id'] ? 'selected' : ''; ?>>
                            <?php echo mfs_h($c['name']); ?>
                          </option>
                        <?php endforeach; ?>
                      </select>
                    </div>
                  </div>

                  <div style="display: flex; gap: 12px; flex-wrap: wrap;">
                    <div class="form-group" style="flex: 1; min-width: 160px;">
                      <label class="form-label">架空のペンネーム</label>
                      <input class="form-input" type="text" name="author_name" value="<?php echo mfs_h($s['author_name']); ?>">
                    </div>
                    <div class="form-group" style="flex: 1; min-width: 160px;">
                      <label class="form-label">タグ</label>
                      <input class="form-input" type="text" name="tags" value="<?php echo mfs_h(implode(', ', $s['tags'] ?? [])); ?>">
                    </div>
                    <div class="form-group" style="width: 140px;">
                      <label class="form-label">状態</label>
                      <select class="form-input" name="status">
                        <?php foreach (['連載中', '完結済', '短編'] as $st): ?>
                          <option value="<?php echo $st; ?>" <?php echo ($s['status'] ?? '') === $st ? 'selected' : ''; ?>><?php echo $st; ?></option>
                        <?php endforeach; ?>
                      </select>
                    </div>
                  </div>

                  <div class="form-group">
                    <label class="form-label">あらすじ</label>
                    <textarea class="form-input" name="synopsis" rows="2"><?php echo mfs_h($s['synopsis'] ?? ''); ?></textarea>
                  </div>

                  <button type="submit" class="btn btn-primary btn-sm">作品情報を保存</button>
                </form>

                <div style="margin-top: 20px; padding-top: 14px; border-top: 1px dashed var(--border-color);">
                  <strong style="display: block; margin-bottom: 10px;">📑 収録チャプター一覧（<?php echo count($sortedChapters); ?>話）</strong>
                  <?php if (empty($sortedChapters)): ?>
                    <p class="muted" style="font-size: 0.88rem;">まだチャプターがありません。</p>
                  <?php else: ?>
                    <div style="display: flex; flex-direction: column; gap: 8px;">
                      <?php foreach ($sortedChapters as $ch): ?>
                        <div style="padding: 8px 10px; border: 1px solid var(--border-color); border-radius: 10px; background: var(--bg-page); display: flex; justify-content: space-between; align-items: center; gap: 8px; flex-wrap: wrap;">
                          <form method="post" action="admin.php?tab=series&series=<?php echo urlencode($sid); ?>"
                                style="display: flex; gap: 8px; align-items: center; flex-wrap: wrap; flex: 1;">
                            <input type="hidden" name="csrf_token" value="<?php echo mfs_h(mfs_get_csrf_token()); ?>">
                            <input type="hidden" name="action" value="update_chapter_meta">
                            <input type="hidden" name="series_id" value="<?php echo mfs_h($sid); ?>">
                            <input type="hidden" name="chapter_id" value="<?php echo mfs_h($ch['id']); ?>">

                            <input type="number" name="chapter_num" value="<?php echo (int)$ch['chapter_num']; ?>" min="1"
                                   class="form-input" style="width: 68px; padding: 5px 8px;">
                            <input type="text" name="title" value="<?php echo mfs_h($ch['title']); ?>"
                                   class="form-input" style="flex: 1; min-width: 150px; padding: 5px 8px;">
                            <label style="font-size: 0.84rem; display: inline-flex; align-items: center; gap: 4px; cursor: pointer; white-space: nowrap;">
                              <input type="checkbox" name="is_draft" value="1" <?php echo !empty($ch['is_draft']) ? 'checked' : ''; ?>> 下書き
                            </label>
                            <button type="submit" class="btn btn-sm">更新</button>
                            <a href="read.php?s=<?php echo urlencode($sid); ?>&c=<?php echo urlencode($ch['id']); ?>" class="btn btn-sm">読む</a>
                          </form>

                          <form method="post" action="admin.php?tab=series&series=<?php echo urlencode($sid); ?>"
                                onsubmit="return confirm('「<?php echo mfs_h($ch['title']); ?>」を削除しますか？');" style="margin: 0;">
                            <input type="hidden" name="csrf_token" value="<?php echo mfs_h(mfs_get_csrf_token()); ?>">
                            <input type="hidden" name="action" value="delete_chapter">
                            <input type="hidden" name="series_id" value="<?php echo mfs_h($sid); ?>">
                            <input type="hidden" name="chapter_id" value="<?php echo mfs_h($ch['id']); ?>">
                            <button type="submit" class="btn btn-sm btn-danger">削除</button>
                          </form>
                        </div>
                      <?php endforeach; ?>
                    </div>
                  <?php endif; ?>
                </div>

                <form method="post" action="admin.php?tab=series"
                      onsubmit="return confirm('作品「<?php echo mfs_h($s['title']); ?>」と中の全話を削除しますか？');"
                      style="margin-top: 16px; text-align: right;">
                  <input type="hidden" name="csrf_token" value="<?php echo mfs_h(mfs_get_csrf_token()); ?>">
                  <input type="hidden" name="action" value="delete_series">
                  <input type="hidden" name="series_id" value="<?php echo mfs_h($sid); ?>">
                  <button type="submit" class="btn btn-sm btn-danger">この作品をまるごと削除</button>
                </form>
              </div>
            </details>
          <?php endforeach; ?>
        <?php endif; ?>
      </section>
    </div>

    <!-- タブ4：サイト＆スタンプ設定（全10個） -->
    <div id="tab-settings" class="tab-panel <?php echo $activeTab === 'settings' ? 'active' : ''; ?>">
      <section class="card">
        <h2 class="card-title">⚙ サイト・スタンプ基本設定</h2>
        <form method="post" action="admin.php?tab=settings">
          <input type="hidden" name="csrf_token" value="<?php echo mfs_h(mfs_get_csrf_token()); ?>">
          <input type="hidden" name="action" value="save_basic_config">

          <div class="form-group">
            <label class="form-label">サイト名（ご自身の好きな架空界隈名など）</label>
            <input class="form-input" type="text" name="site_name" value="<?php echo mfs_h($config['site_name']); ?>">
          </div>

          <div class="form-group">
            <label class="form-label">サイトのキャッチフレーズ・説明</label>
            <input class="form-input" type="text" name="site_desc" value="<?php echo mfs_h($config['site_desc']); ?>">
          </div>

          <div class="form-group">
            <label class="form-label">🏷️ スタンプ設定（5回連打で選べるスタンプ・最大10個）</label>
            <p class="muted" style="font-size: 0.82rem; margin: 0 0 8px;">
              ※空欄の枠は無視されます（「heart」という文字だけはシステム予約語のため使えません）。
            </p>
            <div class="stamps-grid">
              <?php
              $stamps = $config['stamps'] ?? [];
              for ($i = 0; $i < 10; $i++):
              ?>
                <div class="stamp-item-box">
                  <span><?php echo $i + 1; ?>.</span>
                  <input class="form-input" type="text" name="stamps[]" maxlength="20"
                         value="<?php echo mfs_h($stamps[$i] ?? ''); ?>" placeholder="スタンプ<?php echo $i + 1; ?>">
                </div>
              <?php endfor; ?>
            </div>
          </div>

          <button type="submit" class="btn btn-primary" style="margin-top: 8px;">設定を保存する</button>
        </form>
      </section>
    </div>
  </main>

  <script>
    function switchTab(tabName) {
      document.querySelectorAll('.tab-btn').forEach(function (b) {
        b.classList.toggle('active', b.getAttribute('data-tab') === tabName);
      });
      document.querySelectorAll('.tab-panel').forEach(function (p) {
        p.classList.toggle('active', p.id === 'tab-' + tabName);
      });
    }
    document.querySelectorAll('.tab-btn').forEach(function (btn) {
      btn.addEventListener('click', function () {
        switchTab(btn.getAttribute('data-tab'));
      });
    });

    var catList = <?php echo json_encode(array_values($categories), JSON_UNESCAPED_UNICODE); ?>;
    function escAttr(s) {
      return String(s || '').replace(/[&<>"']/g, function (m) {
        return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m];
      });
    }
    function renderCategoryEditor() {
      var wrap = document.getElementById('catEditorList');
      if (!wrap) return;
      wrap.innerHTML = catList.map(function (c, idx) {
        return '<div class="cat-edit-row">' +
          '<button type="button" class="btn btn-sm" onclick="moveCat(' + idx + ', -1)">↑</button>' +
          '<button type="button" class="btn btn-sm" onclick="moveCat(' + idx + ', 1)">↓</button>' +
          '<input type="text" class="form-input" style="flex:1; min-width:160px;" value="' + escAttr(c.name) + '" placeholder="カテゴリー名" oninput="catList[' + idx + '].name=this.value">' +
          '<input type="text" class="form-input" style="flex:1.4; min-width:180px;" value="' + escAttr(c.desc || '') + '" placeholder="説明（空欄OK）" oninput="catList[' + idx + '].desc=this.value">' +
          '<button type="button" class="btn btn-sm btn-danger" onclick="removeCat(' + idx + ')">削除</button>' +
        '</div>';
      }).join('');
    }
    window.addCategoryRow = function () {
      catList.push({ id: '', name: '新しいカテゴリー ' + (catList.length + 1), desc: '' });
      renderCategoryEditor();
    };
    window.moveCat = function (idx, dir) {
      if (idx + dir >= 0 && idx + dir < catList.length) {
        var tmp = catList[idx]; catList[idx] = catList[idx + dir]; catList[idx + dir] = tmp;
        renderCategoryEditor();
      }
    };
    window.removeCat = function (idx) {
      if (catList.length <= 1) { alert('最低1つはカテゴリーが必要です！'); return; }
      if (confirm('カテゴリー「' + catList[idx].name + '」を削除しますか？（中の作品は先頭カテゴリーに移動します）')) {
        catList.splice(idx, 1);
        renderCategoryEditor();
      }
    };
    window.prepareCategorySave = function () {
      document.getElementById('categoriesJsonInput').value = JSON.stringify(catList);
    };
    renderCategoryEditor();

    (function () {
      var dropZone = document.getElementById('dropZone');
      var fileInput = document.getElementById('fileInput');
      var queueWrap = document.getElementById('uploadQueueWrap');
      var queueBody = document.getElementById('uploadQueueBody');
      var startBtn = document.getElementById('startUploadBtn');
      var clearBtn = document.getElementById('clearQueueBtn');
      var normalizeTitlesBtn = document.getElementById('normalizeTitlesBtn');
      var progressText = document.getElementById('uploadProgressText');

      var existingBox = document.getElementById('modeExistingBox');
      var newBox = document.getElementById('modeNewBox');
      var existingSelect = document.getElementById('existingSeriesSelect');
      var newTitleInput = document.getElementById('newSeriesTitle');
      var newCatSelect = document.getElementById('newSeriesCat');
      var newAuthorInput = document.getElementById('newSeriesAuthor');
      var newTagsInput = document.getElementById('newSeriesTags');
      var newStatusSelect = document.getElementById('newSeriesStatus');
      var newSynopsisInput = document.getElementById('newSeriesSynopsis');

      var existingSeriesMeta = <?php
        $metaList = [];
        foreach ($allSeries as $sid => $s) {
            $metaList[] = ['id' => $sid, 'title' => $s['title']];
        }
        echo json_encode($metaList, JSON_UNESCAPED_UNICODE);
      ?>;
      var csrfToken = <?php echo json_encode(mfs_get_csrf_token()); ?>;
      var queue = [];

      function getTargetMode() {
        var checked = document.querySelector('input[name="target_mode"]:checked');
        return checked ? checked.value : 'new';
      }

      function syncModeUI() {
        var mode = getTargetMode();
        if (mode === 'existing' && existingBox) {
          existingBox.style.display = 'block';
          newBox.style.display = 'none';
          startBtn.textContent = '🚀 選んだ既存作品に追加保存する';
        } else {
          if (existingBox) existingBox.style.display = 'none';
          newBox.style.display = 'block';
          startBtn.textContent = '🚀 この内容で作品作成＆一括保存する';
        }
      }

      document.querySelectorAll('input[name="target_mode"]').forEach(function (r) {
        r.addEventListener('change', syncModeUI);
      });

      function guessFromFilename(filename) {
        var work = filename.replace(/\.txt$/i, '').trim();
        var chapterNum = 1;
        var seriesGuess = '';

        var dm = work.match(/^(?:20\d{2}[-_]?\d{2}[-_]?\d{2})[-_\s]+(.+)$/);
        if (dm) work = dm[1].trim();

        var m;
        if ((m = work.match(/^(.*?)[-_\s]+(\d{1,4})$/))) {
          chapterNum = parseInt(m[2], 10);
          work = m[1].trim();
        } else if ((m = work.match(/^(.*?)[-_\s]*第\s*(\d{1,4})\s*話(.*)$/))) {
          chapterNum = parseInt(m[2], 10);
          work = (m[1] + ' ' + m[3]).trim();
        } else if ((m = work.match(/^(\d{1,4})$/))) {
          chapterNum = parseInt(m[1], 10);
          work = '';
        } else if ((m = work.match(/^(\d{1,4})[-_\s]+(.+)$/))) {
          chapterNum = parseInt(m[1], 10);
          work = m[2].trim();
        }

        var chapterTitle = '第' + chapterNum + '話';

        if (/[『「]([^』」]+)[』」]/.test(work)) {
          seriesGuess = work.replace(/[『「』」]/g, '').replace(/^[-_\s　]+|[-_\s　]+$/g, '');
        } else if (work !== '' && !/^\d+$/.test(work)) {
          chapterTitle = work.replace(/^[-_\s　]+|[-_\s　]+$/g, '');
        }

        return {
          seriesGuess: seriesGuess,
          chapterNum: chapterNum > 0 ? chapterNum : 1,
          title: chapterTitle
        };
      }

      function applySeriesGuessIfFound(guessName, isFreshDrop) {
        if (!guessName) return;
        var matched = existingSeriesMeta.find(function (s) { return s.title === guessName; });
        if (matched && existingSelect) {
          var exRadio = document.querySelector('input[name="target_mode"][value="existing"]');
          if (exRadio) {
            exRadio.checked = true;
            existingSelect.value = matched.id;
            syncModeUI();
            return;
          }
        }
        var newRadio = document.querySelector('input[name="target_mode"][value="new"]');
        if (newRadio) newRadio.checked = true;
        if (isFreshDrop || newTitleInput.value.trim() === '' || newTitleInput.dataset.autoFilled === '1') {
          newTitleInput.value = guessName;
          newTitleInput.dataset.autoFilled = '1';
        }
        syncModeUI();
      }

      newTitleInput.addEventListener('input', function () {
        newTitleInput.dataset.autoFilled = '0';
      });

      function renderQueue() {
        queueBody.innerHTML = '';
        if (queue.length === 0) {
          queueWrap.style.display = 'none';
          return;
        }
        queueWrap.style.display = 'block';

        queue.forEach(function (item, idx) {
          var tr = document.createElement('tr');
          tr.innerHTML =
            '<td><input type="number" min="1" value="' + item.chapterNum + '" style="width: 68px;"></td>' +
            '<td><input type="text" value="' + escAttr(item.title) + '" style="width: 100%;"></td>' +
            '<td style="text-align: center;"><input type="checkbox" ' + (item.isDraft ? 'checked' : '') + '></td>' +
            '<td class="muted">' + item.statusText + '</td>' +
            '<td><button type="button" class="btn btn-sm">外す</button></td>';

          tr.querySelector('input[type="number"]').addEventListener('change', function () { item.chapterNum = parseInt(this.value, 10) || 1; });
          tr.querySelector('input[type="text"]').addEventListener('input', function () { item.title = this.value; });
          tr.querySelector('input[type="checkbox"]').addEventListener('change', function () { item.isDraft = this.checked; });
          tr.querySelector('button').addEventListener('click', function () {
            queue.splice(idx, 1);
            renderQueue();
          });
          queueBody.appendChild(tr);
        });
      }

      function addFiles(fileList) {
        var isFreshDrop = (queue.length === 0);
        var firstSeriesGuess = '';
        var titleFreq = {};

        Array.prototype.forEach.call(fileList, function (file) {
          if (!/\.txt$/i.test(file.name)) return;
          var g = guessFromFilename(file.name);
          if (!firstSeriesGuess && g.seriesGuess) {
            firstSeriesGuess = g.seriesGuess;
          }
          if (g.title && !/^第\d+話$/.test(g.title)) {
            titleFreq[g.title] = (titleFreq[g.title] || 0) + 1;
          }
          queue.push({
            file: file,
            chapterNum: g.chapterNum,
            title: g.title,
            isDraft: false,
            done: false,
            statusText: '待機中'
          });
        });

        // 『』が無い複数ファイルで同じ文字列が繰り返されていれば作品タイトルとして扱う
        if (!firstSeriesGuess) {
          Object.keys(titleFreq).forEach(function (t) {
            if (!firstSeriesGuess && titleFreq[t] >= 2) {
              firstSeriesGuess = t;
            }
          });
        }

        queue.sort(function (a, b) { return a.chapterNum - b.chapterNum; });
        applySeriesGuessIfFound(firstSeriesGuess, isFreshDrop);

        // チャプター名が推測された作品タイトルと同じなら自動で「第〇話」に整える
        var activeTitle = firstSeriesGuess || newTitleInput.value.trim();
        if (activeTitle) {
          queue.forEach(function (item) {
            if (!item.done && item.title === activeTitle) {
              item.title = '第' + item.chapterNum + '話';
            }
          });
        }

        renderQueue();
      }

      dropZone.addEventListener('click', function () { fileInput.click(); });
      fileInput.addEventListener('change', function () {
        addFiles(this.files);
        this.value = '';
      });
      dropZone.addEventListener('dragover', function (e) { e.preventDefault(); dropZone.classList.add('dragover'); });
      dropZone.addEventListener('dragleave', function () { dropZone.classList.remove('dragover'); });
      dropZone.addEventListener('drop', function (e) {
        e.preventDefault();
        dropZone.classList.remove('dragover');
        addFiles(e.dataTransfer.files);
      });

      if (normalizeTitlesBtn) {
        normalizeTitlesBtn.addEventListener('click', function () {
          if (queue.length === 0) return;
          var seenNums = {};
          var hasDup = false;
          queue.forEach(function (item) {
            var n = parseInt(item.chapterNum, 10) || 1;
            if (seenNums[n]) hasDup = true;
            seenNums[n] = true;
          });
          queue.forEach(function (item, idx) {
            if (hasDup) {
              item.chapterNum = idx + 1;
            }
            item.title = '第' + item.chapterNum + '話';
          });
          renderQueue();
        });
      }

      clearBtn.addEventListener('click', function () {
        queue = [];
        progressText.textContent = '';
        newTitleInput.value = '';
        newTitleInput.dataset.autoFilled = '1';
        renderQueue();
      });

      startBtn.addEventListener('click', async function () {
        if (queue.length === 0) return;

        var mode = getTargetMode();
        var targetSeriesId = '';

        if (mode === 'existing' && existingSelect && existingSelect.value) {
          targetSeriesId = existingSelect.value;
        } else {
          var sTitle = newTitleInput.value.trim();
          if (sTitle === '') {
            alert('作品タイトルを入力してください！');
            newTitleInput.focus();
            return;
          }
        }

        startBtn.disabled = true;

        try {
          if (!targetSeriesId) {
            progressText.textContent = '✨ 新しい作品を作成中…';
            var sFd = new FormData();
            sFd.append('csrf_token', csrfToken);
            sFd.append('ajax_action', 'create_series_ajax');
            sFd.append('title', newTitleInput.value.trim());
            sFd.append('category_id', newCatSelect.value);
            sFd.append('author_name', newAuthorInput.value.trim());
            sFd.append('tags', newTagsInput.value.trim());
            sFd.append('status', newStatusSelect.value);
            sFd.append('synopsis', newSynopsisInput.value.trim());

            var sRes = await fetch('admin.php', { method: 'POST', body: sFd });
            var sJson = await sRes.json();
            if (!sJson.ok) {
              alert('作品作成エラー: ' + (sJson.error || '失敗しました'));
              startBtn.disabled = false;
              return;
            }
            targetSeriesId = sJson.series_id;

            if (existingSelect) {
              var opt = document.createElement('option');
              opt.value = targetSeriesId;
              opt.textContent = sJson.title;
              existingSelect.appendChild(opt);
              existingSelect.value = targetSeriesId;
            }
          }

          var successCount = 0;
          for (var i = 0; i < queue.length; i++) {
            var item = queue[i];
            if (item.done) { successCount++; continue; }

            item.statusText = '保存中…';
            renderQueue();
            progressText.textContent = (i + 1) + ' / ' + queue.length + ' 話を保存中…';

            var fd = new FormData();
            fd.append('csrf_token', csrfToken);
            fd.append('ajax_action', 'upload_chapter');
            fd.append('series_id', targetSeriesId);
            fd.append('chapter_num', String(item.chapterNum));
            fd.append('title', item.title);
            fd.append('is_draft', item.isDraft ? '1' : '0');
            fd.append('file', item.file);

            var res = await fetch('admin.php', { method: 'POST', body: fd });
            var json = await res.json();
            if (json.ok) {
              item.done = true;
              item.statusText = '✅ 完了';
              successCount++;
            } else {
              item.statusText = '❌ ' + (json.error || '失敗');
            }
            renderQueue();
          }

          progressText.innerHTML =
            '<strong>🎉 ' + successCount + ' 話の保存が完了しました！</strong> ' +
            '<a href="index.php">トップページで確認する</a> ／ ' +
            '<a href="admin.php?tab=series&series=' + encodeURIComponent(targetSeriesId) + '">作品管理タブで確認</a>';
        } catch (err) {
          alert('通信エラーが発生しました。');
        }

        startBtn.disabled = false;
      });

      syncModeUI();
    })();
  </script>
</body>
</html>