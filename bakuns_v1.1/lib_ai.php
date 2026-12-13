<?php
/**
 * Mad Fandom System (MFS) - AI感想・仮想TL・リアル数字成長エンジン
 * PHP 7.4 / 8.x 両対応 / 複数モデル自動フォールバック搭載
 */

require_once __DIR__ . '/lib_parser.php';

// --------------------------------------------------
// 1. デフォルトの5人のオタク読者ペルソナ
// --------------------------------------------------
function mfs_get_default_personas() {
    return [
        [
            'id'         => 'p_long',
            'name'       => '深海（しんかい）',
            'handle'     => '@shinkai_read',
            'type_label' => '長文感想オタク',
            'enabled'    => true,
            'prompt'     => '各話を頭から最後まで余すところなく丁寧に読み、構成・感情の動き・心理描写を細かく拾って、作者への深い愛と感謝を込めた温かい長文感想（350〜600字程度）を書く読者。',
        ],
        [
            'id'         => 'p_midnight',
            'name'       => '深夜の限界オタク',
            'handle'     => '@genkai_03am',
            'type_label' => '深夜の限界オタク',
            'enabled'    => true,
            'prompt'     => '深夜3時に布団の中で読んで語彙力が溶けた勢いで、特に刺さったセリフやシーンを引用しながら感情爆発させて叫ぶオタク（150〜300字程度、感嘆符や「無理」「しんどい」「ありがとう」など熱量高め）。',
        ],
        [
            'id'         => 'p_lore',
            'name'       => '栞（しおり）＠考察メモ',
            'handle'     => '@shiori_note',
            'type_label' => '考察オタク',
            'enabled'    => true,
            'prompt'     => '作中の描写、言葉選び、モチーフ、伏線、キャラクターの視線や間の取り方をロジカルに深読みし、「あの描写はこういう意味なのでは…！？」と目を輝かせて考察するオタク（250〜400字程度）。',
        ],
        [
            'id'         => 'p_real',
            'name'       => '実地検証マン',
            'handle'     => '@real_check_k',
            'type_label' => 'リアリティ比較オタク',
            'enabled'    => true,
            'prompt'     => '作中に登場する風土・季節感・乗り物・建物・小道具・物理描写や生活のディテールと現実とのリアリティの噛み合い方に大興奮し、「この質感の描き方がリアルで最高に没入した」と語るオタク（180〜320字程度）。',
        ],
        [
            'id'         => 'p_silent',
            'name'       => '通りすがりの常連',
            'handle'     => '@quiet_fav',
            'type_label' => '無言ブクマ＋一言常連',
            'enabled'    => true,
            'prompt'     => '普段は静かにブクマして見守っている常連読者。あまり長文は書かないが、心に刺さった回にだけ控えめながらも確かな愛が伝わる短い一言（40〜90字程度）をそっと残す。',
        ],
    ];
}

function mfs_get_effective_personas($config = null) {
    if ($config === null) {
        $config = mfs_get_config();
    }
    if (!empty($config['personas']) && is_array($config['personas'])) {
        return $config['personas'];
    }
    return mfs_get_default_personas();
}

// --------------------------------------------------
// 2. 「気持ちいい数字」リアル推移ロジック（外部cron不要）
// --------------------------------------------------
function mfs_apply_metric_growth(&$chapter, $forceViewBump = true) {
    if (!isset($chapter['metrics']) || !is_array($chapter['metrics'])) {
        $nowStr = date('c');
        $chapter['metrics'] = [
            'views'          => 1,
            'likes'          => 0,
            'bookmarks'      => 0,
            'last_growth_at' => $nowStr,
            'boost_until'    => date('c', time() + 86400 * 7),
        ];
        return true;
    }

    $now = time();
    $last = strtotime((string)($chapter['metrics']['last_growth_at'] ?? '')) ?: $now;
    $elapsedSec = max(0, $now - $last);

    if ($elapsedSec < 120) {
        return false;
    }

    $hours = min(168.0, $elapsedSec / 3600.0);
    $created = strtotime((string)($chapter['created_at'] ?? '')) ?: $now;
    $boostUntil = strtotime((string)($chapter['metrics']['boost_until'] ?? '')) ?: ($created + 86400 * 7);
    $isHotPhase = ($now <= $boostUntil) || (($now - $created) <= 86400 * 7);

    if ($isHotPhase) {
        $ratePerHour = mt_rand(80, 200) / 10.0;
        $rawViews = $hours * $ratePerHour;
        $addViews = (int)floor($rawViews);
        if ($addViews === 0 && $hours >= 0.05 && mt_rand(1, 100) <= (int)($rawViews * 100)) {
            $addViews = 1;
        }
        if ($forceViewBump && $addViews === 0) {
            $addViews = 1;
        }
        $addLikes = (int)round($addViews * (mt_rand(14, 22) / 100.0));
        $addBookmarks = (int)round($addViews * (mt_rand(4, 9) / 100.0));
    } else {
        $ratePerHour = mt_rand(5, 16) / 10.0;
        $rawViews = $hours * $ratePerHour;
        $addViews = (int)floor($rawViews);
        if ($addViews === 0 && mt_rand(1, 100) <= (int)min(90, $rawViews * 100)) {
            $addViews = 1;
        }
        $addLikes = ($addViews > 0 && mt_rand(1, 100) <= 18) ? max(1, (int)round($addViews * 0.14)) : 0;
        $addBookmarks = ($addViews > 0 && mt_rand(1, 100) <= 7) ? max(1, (int)round($addViews * 0.05)) : 0;
    }

    $chapter['metrics']['views'] = (int)($chapter['metrics']['views'] ?? 1) + $addViews;
    $chapter['metrics']['likes'] = (int)($chapter['metrics']['likes'] ?? 0) + $addLikes;
    $chapter['metrics']['bookmarks'] = (int)($chapter['metrics']['bookmarks'] ?? 0) + $addBookmarks;
    $chapter['metrics']['last_growth_at'] = date('c', $now);

    return true;
}

function mfs_trigger_chapter_boost(&$chapter, $boostHours = 72) {
    if (!isset($chapter['metrics']) || !is_array($chapter['metrics'])) {
        $chapter['metrics'] = ['views' => 1, 'likes' => 0, 'bookmarks' => 0];
    }
    $addViews = mt_rand(38, 85);
    $addLikes = mt_rand(7, 18);
    $addBookmarks = mt_rand(2, 8);

    $chapter['metrics']['views'] = (int)($chapter['metrics']['views'] ?? 1) + $addViews;
    $chapter['metrics']['likes'] = (int)($chapter['metrics']['likes'] ?? 0) + $addLikes;
    $chapter['metrics']['bookmarks'] = (int)($chapter['metrics']['bookmarks'] ?? 0) + $addBookmarks;
    $chapter['metrics']['last_growth_at'] = date('c');
    $chapter['metrics']['boost_until'] = date('c', time() + (3600 * (int)$boostHours));
}

// --------------------------------------------------
// 3. 前話までの記憶（story_memory）を取得
// --------------------------------------------------
function mfs_get_previous_story_memory($series, $currentChapter) {
    $sorted = mfs_get_sorted_chapters($series);
    $curNum = (int)($currentChapter['chapter_num'] ?? 1);
    $curId = (string)($currentChapter['id'] ?? '');

    $memories = [];
    foreach ($sorted as $meta) {
        $mid = (string)($meta['id'] ?? '');
        if ($mid === $curId) break;
        if ((int)($meta['chapter_num'] ?? 0) > $curNum) continue;
        $prevData = mfs_get_chapter($mid);
        if ($prevData && !empty($prevData['story_memory'])) {
            $memories[] = '【第' . (int)$prevData['chapter_num'] . '話】' . trim((string)$prevData['story_memory']);
        }
    }

    if (count($memories) > 3) {
        $memories = array_slice($memories, -3);
    }
    return implode("\n", $memories);
}

// --------------------------------------------------
// 4. 本文ブロックを [p001] 形式のAI読み取り用テキストへ変換
// --------------------------------------------------
function mfs_build_prompt_body_text($chapter) {
    $lines = [];
    foreach (($chapter['blocks'] ?? []) as $block) {
        $type = $block['type'] ?? '';
        if ($type === 'heading') {
            $lines[] = "\n" . ($block['text'] ?? '');
        } elseif ($type === 'separator') {
            $lines[] = '***';
        } elseif ($type === 'paragraph') {
            $pid = $block['id'] ?? '';
            $txt = $block['text'] ?? '';
            $lines[] = "[{$pid}] {$txt}";
        }
    }
    return trim(implode("\n", $lines));
}

// --------------------------------------------------
// 5. Gemini API 通信処理（複数モデル優先順フォールバック搭載）
// --------------------------------------------------
function mfs_parse_model_list($rawModels) {
    $parts = preg_split('/[\r\n,、\s]+/u', trim((string)$rawModels), -1, PREG_SPLIT_NO_EMPTY);
    $models = [];
    foreach ($parts as $p) {
        $m = preg_replace('/[^a-zA-Z0-9._-]/', '', trim($p));
        if ($m !== '' && !in_array($m, $models, true)) {
            $models[] = $m;
        }
    }
    if (empty($models)) {
        $models = ['gemini-2.5-flash'];
    }
    return $models;
}

function mfs_call_single_gemini_model($apiKey, $model, $payload, $timeoutSec) {
    $url = 'https://generativelanguage.googleapis.com/v1beta/models/' . $model . ':generateContent?key=' . urlencode($apiKey);
    $jsonBody = json_encode($payload, JSON_UNESCAPED_UNICODE);

    $httpCode = 0;
    $rawRes = '';
    $netErr = '';

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $jsonBody,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json; charset=utf-8'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => $timeoutSec,
            CURLOPT_CONNECTTIMEOUT => 8,
        ]);
        $rawRes = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if ($rawRes === false) {
            $netErr = curl_error($ch);
        }
        curl_close($ch);
    } else {
        $ctx = stream_context_create([
            'http' => [
                'method'        => 'POST',
                'header'        => "Content-Type: application/json; charset=utf-8\r\n",
                'content'       => $jsonBody,
                'timeout'       => $timeoutSec,
                'ignore_errors' => true,
            ],
        ]);
        $rawRes = @file_get_contents($url, false, $ctx);
        if ($rawRes === false) {
            $netErr = 'HTTP通信タイムアウトまたは接続失敗';
        } elseif (!empty($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $hm)) {
            $httpCode = (int)$hm[1];
        }
    }

    if ($netErr !== '') {
        return ['ok' => false, 'retryable' => true, 'blocked' => false, 'error' => '[' . $model . '] 通信エラー：' . $netErr];
    }

    $resData = json_decode((string)$rawRes, true);
    if (!is_array($resData)) {
        $retry = ($httpCode >= 429 || $httpCode === 0 || $httpCode === 404);
        return ['ok' => false, 'retryable' => $retry, 'blocked' => false, 'error' => '[' . $model . '] HTTP ' . $httpCode];
    }

    if (!empty($resData['error']['message'])) {
        $msg = (string)$resData['error']['message'];
        $lower = strtolower($msg);
        // APIキー自体のエラーはモデルを変えても無駄なので即停止
        $isKeyError = (strpos($lower, 'api key not valid') !== false || strpos($lower, 'api_key_invalid') !== false);
        $retry = !$isKeyError && (
            in_array($httpCode, [404, 429, 500, 502, 503, 504], true) ||
            strpos($lower, 'demand') !== false ||
            strpos($lower, 'overload') !== false ||
            strpos($lower, 'quota') !== false ||
            strpos($lower, 'rate') !== false ||
            strpos($lower, 'exhausted') !== false ||
            strpos($lower, 'unavailable') !== false ||
            strpos($lower, 'not found') !== false ||
            strpos($lower, 'try again') !== false
        );
        return ['ok' => false, 'retryable' => $retry, 'blocked' => false, 'error' => '[' . $model . '] ' . $msg];
    }

    // 安全フィルター判定（リトライ対象外）
    if (!empty($resData['promptFeedback']['blockReason'])) {
        return [
            'ok'        => false,
            'retryable' => false,
            'blocked'   => true,
            'error'     => '安全フィルター（' . $resData['promptFeedback']['blockReason'] . '）により生成が見送られました。きわどい回はPC側のローカルLLMインポートをご利用ください。',
        ];
    }

    $candidate = $resData['candidates'][0] ?? null;
    $finishReason = (string)($candidate['finishReason'] ?? '');
    if (in_array($finishReason, ['SAFETY', 'PROHIBITED_CONTENT', 'RECITATION', 'BLOCKLIST', 'SPII'], true)) {
        return [
            'ok'        => false,
            'retryable' => false,
            'blocked'   => true,
            'error'     => '安全フィルター（' . $finishReason . '）により生成が見送られました。きわどい回はPC側のローカルLLMインポートをご利用ください。',
        ];
    }

    $text = (string)($candidate['content']['parts'][0]['text'] ?? '');
    if (trim($text) === '') {
        return [
            'ok'        => false,
            'retryable' => true,
            'blocked'   => false,
            'error'     => '[' . $model . '] 応答が空でした。',
        ];
    }

    return ['ok' => true, 'text' => $text];
}

function mfs_call_gemini_api($apiKey, $modelListRaw, $systemPrompt, $userPrompt, $expectJson = true) {
    @set_time_limit(90);

    $apiKey = trim((string)$apiKey);
    if ($apiKey === '') {
        return ['ok' => false, 'blocked' => false, 'error' => 'Gemini APIキーが未設定です。管理画面の「🤖 AI・連携設定」から登録してください。'];
    }

    $models = mfs_parse_model_list($modelListRaw);
    $timeoutPerModel = count($models) > 1 ? 18 : 26;

    $payload = [
        'systemInstruction' => ['parts' => [['text' => $systemPrompt]]],
        'contents'          => [['role' => 'user', 'parts' => [['text' => $userPrompt]]]],
        'generationConfig'  => ['temperature' => 0.9],
        'safetySettings'    => [
            ['category' => 'HARM_CATEGORY_HARASSMENT', 'threshold' => 'BLOCK_ONLY_HIGH'],
            ['category' => 'HARM_CATEGORY_HATE_SPEECH', 'threshold' => 'BLOCK_ONLY_HIGH'],
            ['category' => 'HARM_CATEGORY_SEXUALLY_EXPLICIT', 'threshold' => 'BLOCK_ONLY_HIGH'],
            ['category' => 'HARM_CATEGORY_DANGEROUS_CONTENT', 'threshold' => 'BLOCK_ONLY_HIGH'],
        ],
    ];
    if ($expectJson) {
        $payload['generationConfig']['responseMimeType'] = 'application/json';
    }

    $errors = [];
    foreach ($models as $model) {
        $res = mfs_call_single_gemini_model($apiKey, $model, $payload, $timeoutPerModel);

        if (!empty($res['ok'])) {
            $text = $res['text'];
            if (!$expectJson) {
                return ['ok' => true, 'text' => $text, 'used_model' => $model];
            }
            $cleanJson = preg_replace('/^```(?:json)?\s*|\s*```$/im', '', trim($text));
            $parsed = json_decode((string)$cleanJson, true);
            if (is_array($parsed)) {
                return ['ok' => true, 'data' => $parsed, 'used_model' => $model];
            }
            $errors[] = '[' . $model . '] JSON読み取り失敗';
            continue;
        }

        if (!empty($res['blocked']) || empty($res['retryable'])) {
            return ['ok' => false, 'blocked' => !empty($res['blocked']), 'error' => $res['error']];
        }
        $errors[] = $res['error'];
    }

    return [
        'ok'      => false,
        'blocked' => false,
        'error'   => '設定されたモデルがすべて混雑・応答失敗しました → ' . implode(' / ', $errors),
    ];
}

// --------------------------------------------------
// 6. ① 段落反応＋5人感想＋記憶引き継ぎの生成
// --------------------------------------------------
function mfs_generate_chapter_comments($series, $chapter, $config, $targetPersonaIds = []) {
    $allPersonas = mfs_get_effective_personas($config);
    $activePersonas = [];
    foreach ($allPersonas as $p) {
        if (empty($p['enabled'])) continue;
        if (!empty($targetPersonaIds) && !in_array($p['id'], $targetPersonaIds, true)) continue;
        $activePersonas[] = $p;
    }

    if (empty($activePersonas)) {
        return ['ok' => false, 'blocked' => false, 'error' => '有効な読者ペルソナが1人もいません。管理画面で1人以上ONにしてください。'];
    }

    $stamps = array_values(array_filter($config['stamps'] ?? ['尊い', '神', '滾る', 'しんどい', '泣'], function ($s) {
        return trim((string)$s) !== '';
    }));
    $stampsText = implode(' / ', $stamps);

    $prevMemory = mfs_get_previous_story_memory($series, $chapter);
    $bodyWithIds = mfs_build_prompt_body_text($chapter);

    $personaLines = [];
    foreach ($activePersonas as $p) {
        $personaLines[] = '- id="' . $p['id'] . '", 名前="' . $p['name'] . '", handle="' . $p['handle'] . '", タイプ="' . ($p['type_label'] ?? '') . '" : ' . ($p['prompt'] ?? '');
    }

    $systemPrompt = "あなたは小説投稿サイトに集う熱心なファン読者たちの集合知です。\n"
        . "以下の絶対ルールを厳守し、必ず指定のJSON形式のみで出力してください。\n"
        . "【絶対ルール】\n"
        . "1. 批判・ダメ出し・上から目線の添削・お説教（「こうした方が良くなる」「もっと〇〇すべき」等）は絶対禁止。純粋なファン・消費者として作品の魅力を全力で楽しんで感想を書くこと。\n"
        . "2. 読者ごとに文体・長さ・注目ポイント・絵文字や感嘆符の使い方をしっかり書き分けること。\n"
        . "3. 本文中の [p001] のような段落IDを参照し、読者たちが特に刺さった段落を3〜6個選んでハート数・スタンプ・短い引用一言を付けること。";

    $userPrompt = "【作品タイトル】" . ($series['title'] ?? '') . "\n"
        . "【作者ペンネーム】" . ($series['author_name'] ?? '') . "\n"
        . "【今回のチャプター】第" . (int)($chapter['chapter_num'] ?? 1) . "話「" . ($chapter['title'] ?? '') . "」\n";

    if ($prevMemory !== '') {
        $userPrompt .= "\n【前話までの流れメモ（連続性を踏まえて自然に言及してください）】\n" . $prevMemory . "\n";
    }

    $userPrompt .= "\n【今回の読者ペルソナ一覧（全員分生成してください）】\n" . implode("\n", $personaLines) . "\n"
        . "\n【使用可能なスタンプ名】" . $stampsText . "\n"
        . "\n【小説本文（段落IDつき）】\n" . $bodyWithIds . "\n\n"
        . "【出力JSON形式】\n"
        . "{\n"
        . '  "story_memory": "今回の出来事・感情の変化・重要伏線を含めた200〜300字の要約メモ（次話へ引き継ぐ用）",' . "\n"
        . '  "paragraph_reactions": [' . "\n"
        . '    { "paragraph_id": "p005", "hearts": 4, "stamp": "上記スタンプ名から1つ(空欄可)", "persona_name": "反応した読者名", "quote_comment": "刺さった理由の短い一言(20〜55字)" }' . "\n"
        . '  ],' . "\n"
        . '  "comments": [' . "\n"
        . '    { "persona_id": "p_long", "persona_name": "読者名", "handle": "@handle", "body": "感想本文", "posted_label": "公開2時間後" }' . "\n"
        . '  ]' . "\n"
        . "}";

    return mfs_call_gemini_api($config['gemini_api_key'] ?? '', $config['gemini_model'] ?? 'gemini-2.5-flash', $systemPrompt, $userPrompt, true);
}

// --------------------------------------------------
// 7. ② 仮想タイムライン（界隈の空リプ・ざわつき）の生成
// --------------------------------------------------
function mfs_generate_virtual_tl($series, $chapter, $config) {
    $bodyWithIds = mfs_build_prompt_body_text($chapter);
    $prevMemory = mfs_get_previous_story_memory($series, $chapter);

    $systemPrompt = "あなたは架空の創作ファンダム（界隈）のSNSタイムラインを生成するエンジンです。\n"
        . "更新されたばかりの小説を読んだオタクたちが、タイムライン上で勝手にざわついている様子（空リプ・感想連投・オタク同士の会話・語彙力喪失叫び）をリアルに生成してください。\n"
        . "【絶対ルール】作者へのダメ出し・批判・上から目線は禁止。全員その作品や作者（神大手）を愛しているファン界隈です。必ず指定JSONのみ出力してください。";

    $userPrompt = "【作品タイトル】" . ($series['title'] ?? '') . "\n"
        . "【作者ペンネーム】" . ($series['author_name'] ?? '') . "\n"
        . "【最新話】第" . (int)($chapter['chapter_num'] ?? 1) . "話「" . ($chapter['title'] ?? '') . "」\n";

    if ($prevMemory !== '') {
        $userPrompt .= "【これまでの流れ】" . $prevMemory . "\n";
    }

    $userPrompt .= "\n【本文】\n" . $bodyWithIds . "\n\n"
        . "【お願い】\n"
        . "9〜12件のSNS投稿を時系列っぽく作ってください（単発の空リプ叫び、同じオタクの2連投、他のアカウントの呟きに乗っかる会話などを織り交ぜる）。\n"
        . "【出力JSON形式】\n"
        . "{\n"
        . '  "posts": [' . "\n"
        . '    { "display_name": "表示名", "handle": "@id_name", "text": "ツイート本文(140字程度まで)", "reply_to": "会話の相手@id_name(空リプなら空文字)", "time_label": "12分前", "likes": 34, "reposts": 8 }' . "\n"
        . '  ]' . "\n"
        . "}";

    return mfs_call_gemini_api($config['gemini_api_key'] ?? '', $config['gemini_model'] ?? 'gemini-2.5-flash', $systemPrompt, $userPrompt, true);
}