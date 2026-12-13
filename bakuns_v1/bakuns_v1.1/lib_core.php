<?php
/**
 * Mad Fandom System (ばくんす) - 共通コア機能
 * セキュリティヘッダ、セッション認証、PHP隠蔽型データ読み書きを担当
 */

if (!headers_sent()) {
    header('X-Robots-Tag: noindex, nofollow, noarchive');
    header('X-Frame-Options: DENY');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: no-referrer');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
}

define('MFS_ROOT_DIR', __DIR__);
define('MFS_DATA_DIR', __DIR__ . '/data');
define('MFS_CHAPTERS_DIR', __DIR__ . '/data/chapters');

if (session_status() === PHP_SESSION_NONE) {
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (isset($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443);

    session_name('MFS_SESSID');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'secure'   => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

function mfs_init_storage() {
    $dirs = [MFS_DATA_DIR, MFS_CHAPTERS_DIR];

    foreach ($dirs as $dir) {
        if (!is_dir($dir)) {
            if (!@mkdir($dir, 0755, true)) {
                return false;
            }
        }
        $indexFile = $dir . '/index.php';
        if (!file_exists($indexFile)) {
            @file_put_contents($indexFile, "<?php exit; ?" . ">\n", LOCK_EX);
        }
    }
    return true;
}

function mfs_read_json($filepath, $default = []) {
    if (!file_exists($filepath) || !is_readable($filepath)) {
        return $default;
    }

    $raw = @file_get_contents($filepath);
    if ($raw === false || $raw === '') {
        return $default;
    }

    $json = preg_replace('/^<\?php\s+exit;\s*\?' . '>\r?\n?/i', '', $raw, 1);
    $decoded = json_decode((string)$json, true);

    if (!is_array($decoded)) {
        return $default;
    }
    return $decoded;
}

function mfs_write_json($filepath, $data) {
    if (!mfs_init_storage()) {
        return false;
    }

    $json = json_encode(
        $data,
        JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
    );

    if ($json === false) {
        return false;
    }

    $content = "<?php exit; ?" . ">\n" . $json;
    return @file_put_contents($filepath, $content, LOCK_EX) !== false;
}

function mfs_h($str) {
    return htmlspecialchars((string)$str, ENT_QUOTES, 'UTF-8');
}

function mfs_sanitize_id($id) {
    return preg_replace('/[^a-zA-Z0-9_-]/', '', (string)$id);
}

function mfs_is_initialized() {
    $auth = mfs_read_json(MFS_DATA_DIR . '/auth.php', []);
    return !empty($auth['user_id']) && !empty($auth['password_hash']);
}

function mfs_is_logged_in() {
    return !empty($_SESSION['mfs_logged_in']) && $_SESSION['mfs_logged_in'] === true;
}

function mfs_require_login() {
    if (!mfs_is_logged_in()) {
        header('Location: login.php');
        exit;
    }
}

function mfs_require_login_api() {
    if (!mfs_is_logged_in()) {
        http_response_code(401);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'error' => 'ログインが必要です']);
        exit;
    }
}

function mfs_get_csrf_token() {
    if (empty($_SESSION['mfs_csrf_token'])) {
        $_SESSION['mfs_csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['mfs_csrf_token'];
}

function mfs_verify_csrf_token($token) {
    $expected = $_SESSION['mfs_csrf_token'] ?? '';
    if ($expected === '' || !is_string($token)) {
        return false;
    }
    return hash_equals($expected, $token);
}

function mfs_get_config() {
    $saved = mfs_read_json(MFS_DATA_DIR . '/config.php', []);
    $defaults = [
        'site_name'            => '虚構型SNS『ばくんす』',
        'site_desc'            => 'この世に存在しない界隈を自分で作ろう！',
        'theme'                => 'light',
        'stamps'               => ['尊い', '神', '滾る', 'しんどい', '泣', '神がとう', '無理', '天才', 'ありがとう', '好き'],
        'author_reply_enabled' => false,
        'gemini_api_key'       => '',
        'gemini_model'         => "gemini-4-hydrogen\ngemini-3.8-flash\ngemini-3.6-flash",
        'termux_api_token'     => '',
        'personas'             => [],
    ];
    return array_merge($defaults, $saved);
}

function mfs_render_head_meta($pageTitle = '') {
    $config = mfs_get_config();
    $siteName = $config['site_name'] ?? '虚構型SNS『ばくんす』';
    $fullTitle = $pageTitle !== '' ? $pageTitle . ' | ' . $siteName : $siteName;
    ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow, noarchive">
    <title><?php echo mfs_h($fullTitle); ?></title>
    <link rel="stylesheet" href="style.css?v=5">
    <script>
      document.addEventListener('DOMContentLoaded', function () {
        var headerInner = document.querySelector('.site-header .header-inner');
        var nav = document.querySelector('.site-header .header-nav');
        if (!headerInner || !nav) return;

        var btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'hamburger-btn';
        btn.setAttribute('aria-label', 'メニューを開く');
        btn.setAttribute('aria-expanded', 'false');
        btn.textContent = '☰';
        headerInner.insertBefore(btn, nav);

        btn.addEventListener('click', function (e) {
          e.stopPropagation();
          var opened = nav.classList.toggle('is-open');
          btn.textContent = opened ? '✕' : '☰';
          btn.setAttribute('aria-expanded', opened ? 'true' : 'false');
        });

        document.addEventListener('click', function (e) {
          if (nav.classList.contains('is-open') && !headerInner.contains(e.target)) {
            nav.classList.remove('is-open');
            btn.textContent = '☰';
            btn.setAttribute('aria-expanded', 'false');
          }
        });
      });
    </script>
    <?php
}