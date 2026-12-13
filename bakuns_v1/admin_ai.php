<?php
require_once __DIR__ . '/lib_ai.php';
mfs_require_login();

$config = mfs_get_config();
$personas = mfs_get_effective_personas($config);
$notice = '';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!mfs_verify_csrf_token($_POST['csrf_token'] ?? '')) {
        $error = '画面の有効期限が切れました。再読み込みしてやり直してください。';
    } else {
        $action = (string)($_POST['action'] ?? '');
        $saved = mfs_read_json(MFS_DATA_DIR . '/config.php', []);

        if ($action === 'save_ai_settings') {
            $saved['gemini_api_key'] = trim((string)($_POST['gemini_api_key'] ?? ''));
            $model = trim((string)($_POST['gemini_model'] ?? ''));
            $saved['gemini_model'] = $model !== '' ? $model : 'gemini-2.5-flash';
            $saved['author_reply_enabled'] = !empty($_POST['author_reply_enabled']);
            mfs_write_json(MFS_DATA_DIR . '/config.php', $saved);
            $config = mfs_get_config();
            $notice = 'Gemini API・感想動作設定を保存しました！';
        } elseif ($action === 'save_personas') {
            $decoded = json_decode((string)($_POST['personas_json'] ?? '[]'), true);
            if (is_array($decoded) && !empty($decoded)) {
                $clean = [];
                $idx = 1;
                foreach ($decoded as $p) {
                    $pid = mfs_sanitize_id($p['id'] ?? '');
                    if ($pid === '') {
                        $pid = 'p_custom_' . time() . '_' . $idx;
                    }
                    $name = trim((string)($p['name'] ?? ''));
                    if ($name === '') $name = '読者' . $idx;
                    $handle = trim((string)($p['handle'] ?? ''));
                    if ($handle === '') $handle = '@reader_' . $idx;
                    if (strpos($handle, '@') !== 0) $handle = '@' . $handle;

                    $clean[] = [
                        'id'         => $pid,
                        'name'       => $name,
                        'handle'     => $handle,
                        'type_label' => trim((string)($p['type_label'] ?? '読者')),
                        'enabled'    => !empty($p['enabled']),
                        'prompt'     => trim((string)($p['prompt'] ?? '')),
                    ];
                    $idx++;
                }
                $saved['personas'] = $clean;
                mfs_write_json(MFS_DATA_DIR . '/config.php', $saved);
                $config = mfs_get_config();
                $personas = mfs_get_effective_personas($config);
                $notice = 'AI読者ペルソナ設定（' . count($clean) . '人）を保存しました！';
            } else {
                $error = '読者ペルソナは最低1人必要です。';
            }
        } elseif ($action === 'reset_personas') {
            $saved['personas'] = mfs_get_default_personas();
            mfs_write_json(MFS_DATA_DIR . '/config.php', $saved);
            $config = mfs_get_config();
            $personas = mfs_get_effective_personas($config);
            $notice = 'デフォルトの5人の読者ペルソナに戻しました。';
        } elseif ($action === 'regen_termux_token') {
            $saved['termux_api_token'] = bin2hex(random_bytes(20));
            mfs_write_json(MFS_DATA_DIR . '/config.php', $saved);
            $config = mfs_get_config();
            $notice = '新しいスマホ（Termux）連携用の秘密トークンを発行しました！';
        }
    }
}

// 現在のサイトのapi.php絶対URLを組み立てる
$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$host = $_SERVER['HTTP_HOST'] ?? 'example.com';
$basePath = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '')), '/');
$apiFullUrl = $scheme . '://' . $host . $basePath . '/api.php';
$termuxToken = (string)($config['termux_api_token'] ?? '');
?>
<!DOCTYPE html>
<html lang="ja">
<head>
  <?php mfs_render_head_meta('AI・連携設定'); ?>
  <style>
    .persona-card { border: 1px solid var(--border-color); border-radius: 10px; padding: 14px; background: var(--bg-page); margin-bottom: 12px; }
    .code-box { background: var(--bg-subtle); padding: 12px; border-radius: 8px; font-family: Consolas, monospace; font-size: 0.82rem; overflow-x: auto; white-space: pre-wrap; word-break: break-all; border: 1px solid var(--border-color); }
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
        <span class="badge-admin">🤖 管理：AI・連携設定</span>
      </a>
      <nav class="header-nav">
        <a href="index.php" class="btn btn-primary btn-sm">📖 作品閲覧画面に戻る</a>
        <a href="admin.php" class="btn btn-sm">📝 投稿・管理</a>
        <a href="dashboard.php" class="btn btn-sm">📊 反応分析</a>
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

    <!-- 1. Gemini API ＆ 感想動作設定 -->
    <section class="card">
      <h1 class="card-title">🔑 Gemini API ＆ 感想設定</h1>
      <p class="muted">
        感想や仮想タイムラインの生成に使用します。キーや設定は `data/config.php`（PHP隠蔽金庫）に安全に保存されます。
      </p>

      <form method="post" action="admin_ai.php">
        <input type="hidden" name="csrf_token" value="<?php echo mfs_h(mfs_get_csrf_token()); ?>">
        <input type="hidden" name="action" value="save_ai_settings">

        <div class="form-group">
          <label class="form-label">Gemini API キー</label>
          <div style="display: flex; gap: 8px;">
            <input class="form-input" type="password" id="geminiKeyInput" name="gemini_api_key"
                   value="<?php echo mfs_h($config['gemini_api_key'] ?? ''); ?>" placeholder="AIzaSy...">
            <button type="button" class="btn btn-sm" onclick="toggleKeyVis()">👁 表示</button>
          </div>
        </div>

        <div class="form-group">
          <label class="form-label">使用モデル優先順リスト（1行に1モデル・上から順番に試行し、混雑・時間切れ時は自動で下位へ移動します）</label>
          <textarea class="form-input" id="geminiModelInput" name="gemini_model" rows="4"
                    style="font-family: Consolas, monospace; font-size: 0.9rem;"><?php echo mfs_h(str_replace(',', "\n", (string)($config['gemini_model'] ?? 'gemini-4-hydrogen'))); ?></textarea>
          <div style="margin-top: 6px; display: flex; gap: 6px; flex-wrap: wrap;">
            <button type="button" class="btn btn-sm"
                    onclick="document.getElementById('geminiModelInput').value='gemini-4-hydrogen\ngemini-3.8-flash\ngemini-3.6-flash'">
              ⚡ おすすめセット（4-hydrogen → 3.8-flash → 3.6-flash）
            </button>
            <button type="button" class="btn btn-sm"
                    onclick="document.getElementById('geminiModelInput').value='gemini-2.5-flash\ngemini-2.0-flash'">
              安定セット（2.5-flash → 2.0-flash）
            </button>
          </div>
        </div>

        <div class="form-group">
          <label style="display: inline-flex; align-items: center; gap: 8px; cursor: pointer; font-weight: 700;">
            <input type="checkbox" name="author_reply_enabled" value="1" <?php echo !empty($config['author_reply_enabled']) ? 'checked' : ''; ?>>
            💬 コメント欄で「作者からの返信入力欄」を有効にする
          </label>
          <p class="muted" style="font-size: 0.82rem; margin: 4px 0 0;">
            ※自分を一人の読者・消費者として没入して楽しみたい場合は OFF（初期設定）のままでOKです。
          </p>
        </div>

        <button type="submit" class="btn btn-primary">API・動作設定を保存</button>
      </form>
    </section>

    <!-- 2. 読者ペルソナ5種＋カスタム管理 -->
    <section class="card">
      <div style="display: flex; justify-content: space-between; align-items: center; gap: 10px; flex-wrap: wrap; margin-bottom: 10px;">
        <h2 class="card-title" style="margin: 0;">👥 AI読者ペルソナ設定（編集・追加・ON/OFF）</h2>
        <form method="post" action="admin_ai.php" onsubmit="return confirm('デフォルトの5人にリセットしますか？');" style="margin: 0;">
          <input type="hidden" name="csrf_token" value="<?php echo mfs_h(mfs_get_csrf_token()); ?>">
          <input type="hidden" name="action" value="reset_personas">
          <button type="submit" class="btn btn-sm">↺ 初期の5人に戻す</button>
        </form>
      </div>
      <p class="muted">
        ※全読者に「批判・お説教・上から目線の添削は絶対禁止」ルールが自動適用されます。
      </p>

      <div id="personasList"></div>

      <div style="display: flex; gap: 10px; flex-wrap: wrap; margin-top: 12px;">
        <button type="button" class="btn btn-sm" onclick="addPersonaCard()">➕ 新しい読者ペルソナを追加</button>
        <form method="post" action="admin_ai.php" style="margin: 0;">
          <input type="hidden" name="csrf_token" value="<?php echo mfs_h(mfs_get_csrf_token()); ?>">
          <input type="hidden" name="action" value="save_personas">
          <input type="hidden" name="personas_json" id="personasJsonInput" value="">
          <button type="submit" class="btn btn-primary" onclick="preparePersonasSave()">💾 読者ペルソナを保存する</button>
        </form>
      </div>
    </section>

    <!-- 3. スマホ Termux 自動連携 API -->
    <section class="card">
      <h2 class="card-title">📱 スマホ（Termux）自動連携 API</h2>
      <p class="muted">
        スマホ内の元 `.txt` ファイルを残したまま、コピーをこのサーバーへ送信して自動登録するための秘密鍵です。
      </p>

      <form method="post" action="admin_ai.php" style="margin-bottom: 14px;">
        <input type="hidden" name="csrf_token" value="<?php echo mfs_h(mfs_get_csrf_token()); ?>">
        <input type="hidden" name="action" value="regen_termux_token">
        <button type="submit" class="btn btn-sm">🔑 秘密APIトークンを発行／再生成する</button>
      </form>

      <?php if ($termuxToken !== ''): ?>
        <div class="form-group">
          <label class="form-label">現在の秘密トークン（誰にも教えないでください）</label>
          <input type="text" class="form-input" readonly value="<?php echo mfs_h($termuxToken); ?>" onclick="this.select();">
        </div>
        <div class="form-group">
          <label class="form-label">Termux からの送信コマンド例（元ファイルは移動・削除されません）</label>
          <div class="code-box">curl -X POST "<?php echo mfs_h($apiFullUrl); ?>" \
  -F "action=termux_upload" \
  -F "token=<?php echo mfs_h($termuxToken); ?>" \
  -F "series_id=シリーズID(空欄ならファイル名から自動作成)" \
  -F "is_draft=0" \
  -F "file=@./20261213_『作品名』_01.txt"</div>
        </div>
      <?php else: ?>
        <p class="muted">上のボタンを押すと、スマホ連携用の秘密トークンとコマンド例が表示されます。</p>
      <?php endif; ?>
    </section>
  </main>

  <script>
    function toggleKeyVis() {
      var inp = document.getElementById('geminiKeyInput');
      inp.type = inp.type === 'password' ? 'text' : 'password';
    }

    var personaList = <?php echo json_encode(array_values($personas), JSON_UNESCAPED_UNICODE); ?>;
    function escAttr(s) {
      return String(s || '').replace(/[&<>"']/g, function (m) {
        return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m];
      });
    }

    function renderPersonas() {
      var wrap = document.getElementById('personasList');
      wrap.innerHTML = personaList.map(function (p, idx) {
        return '<div class="persona-card">' +
          '<div style="display:flex; justify-content:space-between; align-items:center; gap:8px; flex-wrap:wrap; margin-bottom:10px;">' +
            '<label style="display:inline-flex; align-items:center; gap:6px; font-weight:700; cursor:pointer;">' +
              '<input type="checkbox" ' + (p.enabled ? 'checked' : '') + ' onchange="personaList[' + idx + '].enabled=this.checked"> 有効にする' +
            '</label>' +
            '<button type="button" class="btn btn-sm btn-danger" onclick="removePersona(' + idx + ')">削除</button>' +
          '</div>' +
          '<div style="display:flex; gap:10px; flex-wrap:wrap; margin-bottom:10px;">' +
            '<div style="flex:1; min-width:150px;"><label class="form-label">読者名</label><input class="form-input" type="text" value="' + escAttr(p.name) + '" oninput="personaList[' + idx + '].name=this.value"></div>' +
            '<div style="flex:1; min-width:130px;"><label class="form-label">@ID</label><input class="form-input" type="text" value="' + escAttr(p.handle) + '" oninput="personaList[' + idx + '].handle=this.value"></div>' +
            '<div style="flex:1; min-width:140px;"><label class="form-label">肩書き・タイプ</label><input class="form-input" type="text" value="' + escAttr(p.type_label || '') + '" oninput="personaList[' + idx + '].type_label=this.value"></div>' +
          '</div>' +
          '<div><label class="form-label">性格・感想の書き方プロンプト</label><textarea class="form-input" rows="2" oninput="personaList[' + idx + '].prompt=this.value">' + escAttr(p.prompt || '') + '</textarea></div>' +
        '</div>';
      }).join('');
    }

    window.addPersonaCard = function () {
      personaList.push({
        id: '',
        name: '新入りオタク',
        handle: '@new_fan_' + (personaList.length + 1),
        type_label: '追加読者',
        enabled: true,
        prompt: '作品を読んで素直に感動した点や好きなセリフを温かく語るファン読者。'
      });
      renderPersonas();
    };

    window.removePersona = function (idx) {
      if (personaList.length <= 1) { alert('最低1人は必要です。'); return; }
      if (confirm('「' + personaList[idx].name + '」を削除しますか？')) {
        personaList.splice(idx, 1);
        renderPersonas();
      }
    };

    window.preparePersonasSave = function () {
      document.getElementById('personasJsonInput').value = JSON.stringify(personaList);
    };

    renderPersonas();
  </script>
</body>
</html>