<?php
require_once __DIR__ . '/lib_core.php';

function mfs_do_logout() {
    $_SESSION = [];

    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(
            session_name(),
            '',
            time() - 42000,
            $params['path'],
            $params['domain'],
            $params['secure'],
            $params['httponly']
        );
    }

    session_destroy();
    header('Location: login.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (mfs_verify_csrf_token($_POST['csrf_token'] ?? '')) {
        mfs_do_logout();
    }
}

// URL直打ち等で開かれた場合は未ログインならログインへ、ログイン中なら確認ボタンを表示
if (!mfs_is_logged_in()) {
    header('Location: login.php');
    exit;
}
?>
<!DOCTYPE html>
<html lang="ja">
<head>
  <?php mfs_render_head_meta('ログアウト確認'); ?>
</head>
<body>
  <div class="login-wrap">
    <div class="login-box">
      <h1 class="card-title">ログアウトしますか？</h1>
      <p class="muted" style="margin-bottom: 18px;">下のボタンを押すと鍵を閉めてログイン画面に戻ります。</p>
      <form method="post" action="logout.php">
        <input type="hidden" name="csrf_token" value="<?php echo mfs_h(mfs_get_csrf_token()); ?>">
        <button class="btn btn-primary" type="submit" style="width: 100%; margin-bottom: 10px;">ログアウトする</button>
      </form>
      <a href="index.php" class="btn" style="width: 100%;">トップへ戻る</a>
    </div>
  </div>
</body>
</html>