<?php
require_once __DIR__ . '/lib_core.php';

// すでにログイン済みならトップページへ移動
if (mfs_is_logged_in()) {
    header('Location: index.php');
    exit;
}

$isInitialized = mfs_is_initialized();
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrf = $_POST['csrf_token'] ?? '';
    if (!mfs_verify_csrf_token($csrf)) {
        $error = '画面の有効期限が切れました。再読み込みしてやり直してください。';
    } else {
        $userId = trim((string)($_POST['user_id'] ?? ''));
        $password = (string)($_POST['password'] ?? '');

        if (!$isInitialized) {
            // --- 初回オーナー登録処理 ---
            $passwordConfirm = (string)($_POST['password_confirm'] ?? '');

            if ($userId === '') {
                $error = '管理用IDを入力してください。';
            } elseif (strlen($password) < 4) {
                $error = 'パスワードは4文字以上で設定してください。';
            } elseif ($password !== $passwordConfirm) {
                $error = '確認用のパスワードが一致していません。';
            } else {
                $authData = [
                    'user_id'       => $userId,
                    'password_hash' => password_hash($password, PASSWORD_DEFAULT),
                    'created_at'    => date('c'),
                ];
                if (mfs_write_json(MFS_DATA_DIR . '/auth.php', $authData)) {
                    // 初回設定後、そのままログイン状態にしてトップへ
                    session_regenerate_id(true);
                    $_SESSION['mfs_logged_in'] = true;
                    $_SESSION['mfs_user_id'] = $userId;
                    header('Location: index.php');
                    exit;
                } else {
                    $error = 'data フォルダを作成・保存できませんでした。サーバー上で「data」フォルダを手動作成してください。';
                }
            }
        } else {
            // --- 通常ログイン処理 ---
            $auth = mfs_read_json(MFS_DATA_DIR . '/auth.php', []);
            $savedId = (string)($auth['user_id'] ?? '');
            $savedHash = (string)($auth['password_hash'] ?? '');

            if ($userId !== '' && hash_equals($savedId, $userId) && password_verify($password, $savedHash)) {
                session_regenerate_id(true);
                $_SESSION['mfs_logged_in'] = true;
                $_SESSION['mfs_user_id'] = $savedId;
                header('Location: index.php');
                exit;
            } else {
                // 総当たり攻撃を防ぐための小さな待機時間
                sleep(1);
                $error = 'IDまたはパスワードが正しくありません。';
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="ja">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="robots" content="noindex, nofollow, noarchive">
  <!-- 身バレ防止のため、ログイン前のタイトルはあえて無個性な表記に固定 -->
  <title>Private Login</title>
  <link rel="stylesheet" href="style.css?v=1">
</head>
<body>
  <div class="login-wrap">
    <div class="login-box">
      <?php if (!$isInitialized): ?>
        <h1 class="card-title">初回オーナー登録</h1>
        <p class="muted" style="margin-bottom: 18px;">
          ようこそ！まずはこの空間に入るための管理IDとパスワードを設定してください。<br>
          （後から <code>data/auth.php</code> を削除すれば再設定できます）
        </p>
      <?php else: ?>
        <h1 class="card-title">Private Access</h1>
        <p class="muted" style="margin-bottom: 18px;">
          鍵付きエリアです。IDとパスワードを入力してください。
        </p>
      <?php endif; ?>

      <?php if ($error !== ''): ?>
        <div class="alert alert-error"><?php echo mfs_h($error); ?></div>
      <?php endif; ?>

      <form method="post" action="login.php" autocomplete="off">
        <input type="hidden" name="csrf_token" value="<?php echo mfs_h(mfs_get_csrf_token()); ?>">

        <div class="form-group">
          <label class="form-label" for="user_id">ID</label>
          <input class="form-input" type="text" id="user_id" name="user_id" required
                 value="<?php echo mfs_h($_POST['user_id'] ?? ''); ?>"
                 placeholder="お好きな半角英数字など">
        </div>

        <div class="form-group">
          <label class="form-label" for="password">パスワード</label>
          <input class="form-input" type="password" id="password" name="password" required
                 placeholder="<?php echo !$isInitialized ? '4文字以上' : 'パスワードを入力'; ?>">
        </div>

        <?php if (!$isInitialized): ?>
          <div class="form-group">
            <label class="form-label" for="password_confirm">パスワード（確認用）</label>
            <input class="form-input" type="password" id="password_confirm" name="password_confirm" required
                   placeholder="もう一度入力してください">
          </div>
        <?php endif; ?>

        <button class="btn btn-primary" type="submit" style="width: 100%; margin-top: 6px;">
          <?php echo !$isInitialized ? 'この内容で開始する' : 'ログインする'; ?>
        </button>
      </form>
    </div>
  </div>
</body>
</html>