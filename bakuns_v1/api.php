<?php
/**
 * Mad Fandom System (MFS) - 共通API窓口（フェーズ3完全版）
 * リアクション保存 / Gemini感想生成 / 仮想TL生成 / JSONインポート / Termux連携 / 作者返信
 */

require_once __DIR__ . '/lib_ai.php';

header('Content-Type: application/json; charset=utf-8');

$rawBody = file_get_contents('php://input');
$input = json_decode($rawBody ?: '{}', true);
if (!is_array($input)) {
    $input = [];
}

$action = (string)($input['action'] ?? ($_POST['action'] ?? ''));

// --------------------------------------------------
// 0. 文字列長ヘルパー（PHP 7.4/mbstring有無どちらでも安全）
// --------------------------------------------------
function mfs_str_len($str) {
    return function_exists('mb_strlen') ? mb_strlen((string)$str, 'UTF-8') : strlen((string)$str);
}

// --------------------------------------------------
// 0.5. インポートJSONをチャプターに安全にマージする共通処理
// --------------------------------------------------
function mfs_merge_ai_payload_into_chapter(&$chapter, $payload, $config) {
    $validPids = [];
    foreach (($chapter['blocks'] ?? []) as $b) {
        if (($b['type'] ?? '') === 'paragraph' && !empty($b['id'])) {
            $validPids[$b['id']] = true;
        }
    }

    $addedComments = 0;
    $addedReactions = 0;
    $addedTl = 0;

    // 1) 記憶メモの保存
    if (!empty($payload['story_memory']) && is_string($payload['story_memory'])) {
        $chapter['story_memory'] = trim($payload['story_memory']);
    }

    // 2) 段落ごとのピンポイント反応＆引用吹き出し
    if (!empty($payload['paragraph_reactions']) && is_array($payload['paragraph_reactions'])) {
        if (!isset($chapter['ai_reactions']) || !is_array($chapter['ai_reactions'])) {
            $chapter['ai_reactions'] = [];
        }
        $allowedStamps = array_filter(array_map('trim', $config['stamps'] ?? []));

        foreach ($payload['paragraph_reactions'] as $pr) {
            if (!is_array($pr)) continue;
            $pid = mfs_sanitize_id(trim((string)($pr['paragraph_id'] ?? ''), "[] \t\n\r"));
            if ($pid === '' || !isset($validPids[$pid])) continue;

            if (!isset($chapter['ai_reactions'][$pid])) {
                $chapter['ai_reactions'][$pid] = ['heart' => 0, 'stamps' => [], 'quotes' => []];
            }

            $hearts = max(0, min(20, (int)($pr['hearts'] ?? 1)));
            $chapter['ai_reactions'][$pid]['heart'] = (int)($chapter['ai_reactions'][$pid]['heart'] ?? 0) + $hearts;

            $st = trim((string)($pr['stamp'] ?? ''));
            if ($st !== '' && strtolower($st) !== 'heart') {
                // 設定スタンプ名と一致すれば優先、それ以外も20文字以内なら許可
                if (mfs_str_len($st) <= 20) {
                    $chapter['ai_reactions'][$pid]['stamps'][$st] = (int)($chapter['ai_reactions'][$pid]['stamps'][$st] ?? 0) + 1;
                }
            }

            $qText = trim((string)($pr['quote_comment'] ?? ''));
            $qName = trim((string)($pr['persona_name'] ?? '読者'));
            if ($qText !== '') {
                $chapter['ai_reactions'][$pid]['quotes'][] = [
                    'persona_name' => $qName,
                    'comment'      => $qText,
                ];
            }
            $addedReactions++;
        }
    }

    // 3) 読者コメント
    if (!empty($payload['comments']) && is_array($payload['comments'])) {
        if (!isset($chapter['comments']) || !is_array($chapter['comments'])) {
            $chapter['comments'] = [];
        }
        foreach ($payload['comments'] as $c) {
            if (!is_array($c)) continue;
            $body = trim((string)($c['body'] ?? ($c['comment'] ?? '')));
            if ($body === '') continue;

            $chapter['comments'][] = [
                'id'           => 'cmt_' . date('YmdHis') . '_' . bin2hex(random_bytes(3)),
                'persona_id'   => mfs_sanitize_id($c['persona_id'] ?? 'custom'),
                'persona_name' => trim((string)($c['persona_name'] ?? '読者')),
                'handle'       => trim((string)($c['handle'] ?? '@reader')),
                'body'         => $body,
                'posted_label' => trim((string)($c['posted_label'] ?? '少し前')),
                'created_at'   => date('c'),
                'author_reply' => null,
            ];
            $addedComments++;
        }
    }

    // 4) 仮想タイムライン投稿（posts または virtual_tl キーに対応）
    $tlSource = $payload['posts'] ?? ($payload['virtual_tl'] ?? null);
    if (!empty($tlSource) && is_array($tlSource)) {
        if (!isset($chapter['virtual_tl']) || !is_array($chapter['virtual_tl'])) {
            $chapter['virtual_tl'] = [];
        }
        foreach ($tlSource as $post) {
            if (!is_array($post)) continue;
            $text = trim((string)($post['text'] ?? ''));
            if ($text === '') continue;

            $chapter['virtual_tl'][] = [
                'id'           => 'tl_' . date('YmdHis') . '_' . bin2hex(random_bytes(3)),
                'display_name' => trim((string)($post['display_name'] ?? '通りすがりのオタク')),
                'handle'       => trim((string)($post['handle'] ?? '@fandom_otaku')),
                'text'         => $text,
                'reply_to'     => trim((string)($post['reply_to'] ?? '')),
                'time_label'   => trim((string)($post['time_label'] ?? 'たった今')),
                'likes'        => max(0, (int)($post['likes'] ?? mt_rand(3, 45))),
                'reposts'      => max(0, (int)($post['reposts'] ?? mt_rand(0, 12))),
            ];
            $addedTl++;
        }
    }

    // 生成・付与に合わせて作品メトリクスも自然に少し増加
    if ($addedComments > 0 || $addedTl > 0) {
        if (!isset($chapter['metrics'])) {
            $chapter['metrics'] = ['views' => 1, 'likes' => 0, 'bookmarks' => 0, 'last_growth_at' => date('c'), 'boost_until' => date('c', time() + 86400 * 7)];
        }
        $chapter['metrics']['views'] = (int)($chapter['metrics']['views'] ?? 1) + mt_rand(12, 35);
        $chapter['metrics']['likes'] = (int)($chapter['metrics']['likes'] ?? 0) + mt_rand(3, 10);
        $chapter['metrics']['bookmarks'] = (int)($chapter['metrics']['bookmarks'] ?? 0) + mt_rand(1, 4);
    }

    return [
        'comments'  => $addedComments,
        'reactions' => $addedReactions,
        'tl'        => $addedTl,
    ];
}

// ==================================================
// ルートA：トークン認証API（Termuxスマホ連携 / PC側ローカルLLM自動送信）
// ==================================================
if ($action === 'termux_upload' || $action === 'token_import_ai') {
    $config = mfs_get_config();
    $savedToken = trim((string)($config['termux_api_token'] ?? ''));
    $reqToken = trim((string)($input['token'] ?? ($_POST['token'] ?? '')));

    if ($savedToken === '' || $reqToken === '' || !hash_equals($savedToken, $reqToken)) {
        sleep(1);
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'APIトークンが無効、または未設定です。'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // A-1) Termux からの .txt コピー自動投稿
    if ($action === 'termux_upload') {
        $filename = (string)($_POST['filename'] ?? '');
        $rawText = (string)($_POST['raw_text'] ?? '');

        if (isset($_FILES['file']) && $_FILES['file']['error'] === UPLOAD_ERR_OK) {
            if ($filename === '') {
                $filename = (string)($_FILES['file']['name'] ?? 'upload.txt');
            }
            $rawText = (string)@file_get_contents($_FILES['file']['tmp_name']);
        }

        if (trim($rawText) === '') {
            echo json_encode(['ok' => false, 'error' => '本文データが空です。'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $parsedName = mfs_parse_filename($filename ?: '01.txt');
        // 実物ファイル名フォーマット（日付_『作品名』～部～_01.txt）のシリーズ名救済
        $baseNoExt = preg_replace('/\.txt$/i', '', basename($filename ?: '01.txt'));
        $work = trim($baseNoExt);
        if (preg_match('/^(?:20\d{2}[-_]?\d{2}[-_]?\d{2})[-_\s]+(.+)$/u', $work, $dm)) {
            $work = trim($dm[1]);
        }
        $work = trim(preg_replace('/[-_\s]+\d{1,4}$/u', '', $work));
        $seriesGuess = $parsedName['series_guess'];
        if (preg_match('/[『「]([^』」]+)[』」]/u', $work)) {
            $seriesGuess = trim(str_replace(['『', '』', '「', '」'], '', $work), "_- 　");
        }

        $allSeries = mfs_get_all_series();
        $targetSid = mfs_sanitize_id($_POST['series_id'] ?? '');

        // series_id 指定がなければタイトル一致で探すか新規シリーズを自動作成
        if ($targetSid === '' || !isset($allSeries[$targetSid])) {
            $targetSid = '';
            if ($seriesGuess !== '') {
                foreach ($allSeries as $sid => $s) {
                    if (trim((string)($s['title'] ?? '')) === $seriesGuess) {
                        $targetSid = $sid;
                        break;
                    }
                }
            }
            if ($targetSid === '') {
                $cats = (!empty($config['categories']) && is_array($config['categories'])) ? $config['categories'] : [['id' => 'cat01']];
                $catId = mfs_sanitize_id($_POST['category_id'] ?? '') ?: $cats[0]['id'];
                $newTitle = trim((string)($_POST['series_title'] ?? '')) ?: ($seriesGuess !== '' ? $seriesGuess : 'スマホ送信作品');
                $newAuthor = trim((string)($_POST['author_name'] ?? '')) ?: '名無しの神大手';

                $targetSid = mfs_generate_id('ser');
                $now = date('c');
                $allSeries[$targetSid] = [
                    'id'          => $targetSid,
                    'category_id' => $catId,
                    'title'       => $newTitle,
                    'author_name' => $newAuthor,
                    'synopsis'    => '',
                    'tags'        => [],
                    'status'      => '連載中',
                    'chapters'    => [],
                    'created_at'  => $now,
                    'updated_at'  => $now,
                ];
                mfs_save_all_series($allSeries);
            }
        }

        $chNum = !empty($_POST['chapter_num']) ? (int)$_POST['chapter_num'] : (int)$parsedName['chapter_num'];
        $chTitle = trim((string)($_POST['title'] ?? ''));
        if ($chTitle === '') {
            $chTitle = '第' . $chNum . '話';
        }
        $isDraft = !empty($_POST['is_draft']) && (string)$_POST['is_draft'] === '1';

        $res = mfs_register_chapter_to_series($targetSid, $chNum, $chTitle, $rawText, $isDraft);
        echo json_encode($res, JSON_UNESCAPED_UNICODE);
        exit;
    }

    // A-2) PC側ローカルLLMツールからの自動インポート
    if ($action === 'token_import_ai') {
        $cid = mfs_sanitize_id($input['chapter_id'] ?? '');
        $payload = $input['payload'] ?? $input;
        $chapter = mfs_get_chapter($cid);
        if (!$chapter) {
            echo json_encode(['ok' => false, 'error' => '指定されたチャプターが見つかりません。'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        $counts = mfs_merge_ai_payload_into_chapter($chapter, $payload, $config);
        if (!mfs_save_chapter($chapter)) {
            echo json_encode(['ok' => false, 'error' => '保存に失敗しました。'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        echo json_encode(['ok' => true, 'imported' => $counts], JSON_UNESCAPED_UNICODE);
        exit;
    }
}

// ==================================================
// ルートB：ブラウザログイン済み専用API（セッション＋CSRF必須）
// ==================================================
mfs_require_login_api();

$csrf = (string)($input['csrf_token'] ?? ($_POST['csrf_token'] ?? ''));
if (!mfs_verify_csrf_token($csrf)) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => '有効期限切れです。ページを再読み込みしてください。'], JSON_UNESCAPED_UNICODE);
    exit;
}

$config = mfs_get_config();

// --------------------------------------------------
// 1. 段落・文へのMLS式リアクション（♡・スタンプ）保存
// --------------------------------------------------
if ($action === 'add_reaction') {
    $chapterId = mfs_sanitize_id($input['chapter_id'] ?? '');
    $paraId = mfs_sanitize_id($input['paragraph_id'] ?? '');
    $reactionType = trim((string)($input['reaction_type'] ?? 'heart'));
    $amount = (int)($input['amount'] ?? 1);

    if ($chapterId === '' || $paraId === '') {
        echo json_encode(['ok' => false, 'error' => '対象IDが不正です。'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if ($reactionType === '' || mfs_str_len($reactionType) > 30) {
        echo json_encode(['ok' => false, 'error' => 'スタンプ名が不正です。'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if ($amount < 1) $amount = 1;
    if ($amount > 50) $amount = 50;

    $chapter = mfs_get_chapter($chapterId);
    if (!$chapter) {
        echo json_encode(['ok' => false, 'error' => 'チャプターが見つかりません。'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if (!isset($chapter['reactions']) || !is_array($chapter['reactions'])) {
        $chapter['reactions'] = [];
    }
    if (!isset($chapter['reactions'][$paraId]) || !is_array($chapter['reactions'][$paraId])) {
        $chapter['reactions'][$paraId] = ['heart' => 0, 'stamps' => []];
    }

    if ($reactionType === 'heart') {
        $chapter['reactions'][$paraId]['heart'] = (int)($chapter['reactions'][$paraId]['heart'] ?? 0) + $amount;
    } else {
        if (!isset($chapter['reactions'][$paraId]['stamps']) || !is_array($chapter['reactions'][$paraId]['stamps'])) {
            $chapter['reactions'][$paraId]['stamps'] = [];
        }
        $chapter['reactions'][$paraId]['stamps'][$reactionType] = (int)($chapter['reactions'][$paraId]['stamps'][$reactionType] ?? 0) + $amount;
    }

    if (!mfs_save_chapter($chapter)) {
        echo json_encode(['ok' => false, 'error' => '保存に失敗しました。'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $userR = $chapter['reactions'][$paraId];
    $aiR = $chapter['ai_reactions'][$paraId] ?? ['heart' => 0, 'stamps' => []];
    $totalHeart = (int)($userR['heart'] ?? 0) + (int)($aiR['heart'] ?? 0);
    $totalStamps = [];
    foreach (($userR['stamps'] ?? []) as $k => $v) {
        $totalStamps[$k] = ($totalStamps[$k] ?? 0) + (int)$v;
    }
    foreach (($aiR['stamps'] ?? []) as $k => $v) {
        $totalStamps[$k] = ($totalStamps[$k] ?? 0) + (int)$v;
    }

    echo json_encode([
        'ok'           => true,
        'paragraph_id' => $paraId,
        'heart'        => $totalHeart,
        'stamps'       => $totalStamps,
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// --------------------------------------------------
// 2. ① オンデマンドAI感想＋段落反応＋記憶引き継ぎ生成
// --------------------------------------------------
if ($action === 'generate_comments') {
    $chapterId = mfs_sanitize_id($input['chapter_id'] ?? '');
    $mode = (string)($input['mode'] ?? 'initial'); // initial または append（追加ペルソナ・再ブースト）

    $chapter = mfs_get_chapter($chapterId);
    if (!$chapter) {
        echo json_encode(['ok' => false, 'error' => 'チャプターが見つかりません。'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $series = mfs_get_series($chapter['series_id'] ?? '');
    if (!$series) {
        echo json_encode(['ok' => false, 'error' => 'シリーズが見つかりません。'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $targetPersonaIds = [];
    if ($mode === 'append') {
        // まだコメントしていない有効ペルソナを優先して選ぶ
        $alreadyIds = [];
        foreach (($chapter['comments'] ?? []) as $ec) {
            if (!empty($ec['persona_id'])) {
                $alreadyIds[$ec['persona_id']] = true;
            }
        }
        $allPersonas = mfs_get_effective_personas($config);
        foreach ($allPersonas as $p) {
            if (!empty($p['enabled']) && empty($alreadyIds[$p['id']])) {
                $targetPersonaIds[] = $p['id'];
            }
        }
        // 全員すでに書いていたら再読・おかわり感想として有効な先頭3人までを選ぶ
        if (empty($targetPersonaIds)) {
            foreach ($allPersonas as $p) {
                if (!empty($p['enabled'])) {
                    $targetPersonaIds[] = $p['id'];
                }
                if (count($targetPersonaIds) >= 3) break;
            }
        }
    }

    $aiRes = mfs_generate_chapter_comments($series, $chapter, $config, $targetPersonaIds);
    if (empty($aiRes['ok'])) {
        echo json_encode([
            'ok'      => false,
            'blocked' => !empty($aiRes['blocked']),
            'error'   => $aiRes['error'] ?? '生成に失敗しました。',
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    mfs_merge_ai_payload_into_chapter($chapter, $aiRes['data'] ?? [], $config);
    if ($mode === 'append') {
        mfs_trigger_chapter_boost($chapter, 72);
    }

    if (!mfs_save_chapter($chapter)) {
        echo json_encode(['ok' => false, 'error' => '感想の保存に失敗しました。'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    echo json_encode([
        'ok'           => true,
        'comments'     => $chapter['comments'] ?? [],
        'ai_reactions' => $chapter['ai_reactions'] ?? [],
        'metrics'      => $chapter['metrics'] ?? [],
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// --------------------------------------------------
// 3. ② 仮想タイムライン生成（タイムアウト対策の別窓口）
// --------------------------------------------------
if ($action === 'generate_tl') {
    $chapterId = mfs_sanitize_id($input['chapter_id'] ?? '');
    $mode = (string)($input['mode'] ?? 'initial');

    $chapter = mfs_get_chapter($chapterId);
    if (!$chapter) {
        echo json_encode(['ok' => false, 'error' => 'チャプターが見つかりません。'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $series = mfs_get_series($chapter['series_id'] ?? '');
    if (!$series) {
        echo json_encode(['ok' => false, 'error' => 'シリーズが見つかりません。'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $aiRes = mfs_generate_virtual_tl($series, $chapter, $config);
    if (empty($aiRes['ok'])) {
        echo json_encode([
            'ok'      => false,
            'blocked' => !empty($aiRes['blocked']),
            'error'   => $aiRes['error'] ?? '仮想TLの生成に失敗しました。',
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    mfs_merge_ai_payload_into_chapter($chapter, $aiRes['data'] ?? [], $config);
    if ($mode === 'append') {
        mfs_trigger_chapter_boost($chapter, 72);
    }

    if (!mfs_save_chapter($chapter)) {
        echo json_encode(['ok' => false, 'error' => '仮想TLの保存に失敗しました。'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    echo json_encode([
        'ok'         => true,
        'virtual_tl' => $chapter['virtual_tl'] ?? [],
        'metrics'    => $chapter['metrics'] ?? [],
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// --------------------------------------------------
// 4. ローカルLLM等のJSON手動インポート（画面貼り付け用）
// --------------------------------------------------
if ($action === 'import_ai_json') {
    $chapterId = mfs_sanitize_id($input['chapter_id'] ?? '');
    $jsonText = (string)($input['json_text'] ?? '');

    $chapter = mfs_get_chapter($chapterId);
    if (!$chapter) {
        echo json_encode(['ok' => false, 'error' => 'チャプターが見つかりません。'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $cleanText = preg_replace('/^```(?:json)?\s*|\s*```$/im', '', trim($jsonText));
    $decoded = json_decode((string)$cleanText, true);
    if (!is_array($decoded)) {
        echo json_encode(['ok' => false, 'error' => 'JSONの形式が正しくありません。カッコの閉じ忘れ等がないか確認してください。'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $counts = mfs_merge_ai_payload_into_chapter($chapter, $decoded, $config);
    if (($counts['comments'] + $counts['reactions'] + $counts['tl']) === 0 && empty($decoded['story_memory'])) {
        echo json_encode(['ok' => false, 'error' => '有効な感想・段落反応・仮想TLデータが見つかりませんでした。'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if (!mfs_save_chapter($chapter)) {
        echo json_encode(['ok' => false, 'error' => 'インポートデータの保存に失敗しました。'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    echo json_encode([
        'ok'           => true,
        'imported'     => $counts,
        'comments'     => $chapter['comments'] ?? [],
        'virtual_tl'   => $chapter['virtual_tl'] ?? [],
        'ai_reactions' => $chapter['ai_reactions'] ?? [],
        'metrics'      => $chapter['metrics'] ?? [],
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// --------------------------------------------------
// 5. 作者返信（設定でONの時のみ有効）
// --------------------------------------------------
if ($action === 'add_author_reply') {
    if (empty($config['author_reply_enabled'])) {
        echo json_encode(['ok' => false, 'error' => '作者返信機能は現在OFFになっています（AI・連携設定から変更できます）。'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $chapterId = mfs_sanitize_id($input['chapter_id'] ?? '');
    $commentId = mfs_sanitize_id($input['comment_id'] ?? '');
    $replyText = trim((string)($input['reply_text'] ?? ''));

    if ($replyText === '') {
        echo json_encode(['ok' => false, 'error' => '返信内容が空です。'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $chapter = mfs_get_chapter($chapterId);
    if (!$chapter) {
        echo json_encode(['ok' => false, 'error' => 'チャプターが見つかりません。'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $series = mfs_get_series($chapter['series_id'] ?? '');
    $authorName = $series['author_name'] ?? '作者';

    $found = false;
    foreach ($chapter['comments'] as &$c) {
        if (($c['id'] ?? '') === $commentId) {
            $c['author_reply'] = [
                'author_name' => $authorName,
                'body'        => $replyText,
                'created_at'  => date('c'),
            ];
            $found = true;
            break;
        }
    }
    unset($c);

    if (!$found) {
        echo json_encode(['ok' => false, 'error' => '対象のコメントが見つかりません。'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    mfs_save_chapter($chapter);
    echo json_encode(['ok' => true, 'comments' => $chapter['comments']], JSON_UNESCAPED_UNICODE);
    exit;
}

echo json_encode(['ok' => false, 'error' => '未対応のアクションです。'], JSON_UNESCAPED_UNICODE);