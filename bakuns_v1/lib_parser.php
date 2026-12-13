<?php
/**
 * Mad Fandom System (MFS) - テキスト解析・作品データ管理エンジン
 * PHP 7.4 / 8.x 両対応
 */

require_once __DIR__ . '/lib_core.php';

// --------------------------------------------------
// 1. ユニークID生成（シリーズ用・チャプター用）
// --------------------------------------------------
function mfs_generate_id($prefix = 'id') {
    return $prefix . '_' . date('YmdHis') . '_' . bin2hex(random_bytes(4));
}

// --------------------------------------------------
// 2. テキストの文字コード正規化（BOM除去＆UTF-8変換）
// --------------------------------------------------
function mfs_normalize_text_encoding($raw) {
    $text = (string)$raw;

    if (strpos($text, "\xEF\xBB\xBF") === 0) {
        $text = substr($text, 3);
    }

    if (function_exists('mb_detect_encoding') && function_exists('mb_convert_encoding')) {
        $enc = mb_detect_encoding($text, ['UTF-8', 'SJIS-win', 'CP932', 'EUC-JP', 'ASCII'], true);
        if ($enc !== false && $enc !== 'UTF-8') {
            $text = mb_convert_encoding($text, 'UTF-8', $enc);
        }
    }

    $text = str_replace(["\r\n", "\r"], "\n", $text);
    return $text;
}

// --------------------------------------------------
// 3. ファイル名から「作品名候補・話数・タイトル」を推測
// --------------------------------------------------
function mfs_parse_filename($filename) {
    $base = preg_replace('/\.txt$/i', '', basename((string)$filename));
    $work = trim($base);

    $seriesGuess = '';
    $chapterNum = 1;
    $titleGuess = '';

    if (preg_match('/^(?:20\d{2}[-_]?\d{2}[-_]?\d{2})[-_\s]+(.+)$/u', $work, $m)) {
        $work = trim($m[1]);
    }

    if (preg_match('/[『「]([^』」]+)[』」]/u', $work, $m)) {
        $seriesGuess = trim($m[1]);
        $work = trim(str_replace($m[0], '', $work));
        $work = trim($work, "_- 　");
    }

    if (preg_match('/第\s*(\d{1,4})\s*話/u', $work, $m)) {
        $chapterNum = (int)$m[1];
    } elseif (preg_match('/(?:^|[-_\s])(?:ch|ep|chapter|episode)[-_ ]?(\d{1,4})(?:[-_\s]|$)/i', $work, $m)) {
        $chapterNum = (int)$m[1];
    } elseif (preg_match('/^(\d{1,4})$/', $work, $m)) {
        $chapterNum = (int)$m[1];
        $work = '';
    } elseif (preg_match('/[-_\s](\d{1,4})$/u', $work, $m)) {
        $chapterNum = (int)$m[1];
        $work = trim(preg_replace('/[-_\s]\d{1,4}$/u', '', $work));
    } elseif (preg_match('/^(\d{1,4})[-_\s]+(.+)$/u', $work, $m)) {
        $chapterNum = (int)$m[1];
        $work = trim($m[2]);
    }

    $work = trim($work, "_- 　");
    if ($work !== '') {
        $titleGuess = $work;
    } else {
        $titleGuess = '第' . $chapterNum . '話';
    }

    return [
        'series_guess' => $seriesGuess,
        'chapter_num'  => $chapterNum > 0 ? $chapterNum : 1,
        'title_guess'  => $titleGuess,
    ];
}

// --------------------------------------------------
// 4. 本文テキストの自動解析（日英分離・見出し・区切り線・段落ID）
// --------------------------------------------------
function mfs_parse_novel_text($rawText) {
    $text = mfs_normalize_text_encoding($rawText);

    $englishRaw = '';
    $japaneseRaw = $text;

    if (preg_match('/^={2,}\s*JAPANESE\s*={2,}\s*$/im', $text, $jpMatch, PREG_OFFSET_CAPTURE)) {
        $jpMarkerPos = $jpMatch[0][1];
        $jpMarkerLen = strlen($jpMatch[0][0]);

        $beforeJp = substr($text, 0, $jpMarkerPos);
        $japaneseRaw = ltrim(substr($text, $jpMarkerPos + $jpMarkerLen), "\n");

        if (preg_match('/^={2,}\s*ENGLISH\s*={2,}\s*$/im', $beforeJp, $enMatch, PREG_OFFSET_CAPTURE)) {
            $enMarkerPos = $enMatch[0][1];
            $enMarkerLen = strlen($enMatch[0][0]);
            $englishRaw = trim(substr($beforeJp, $enMarkerPos + $enMarkerLen));
        }
    }

    $lines = explode("\n", $japaneseRaw);
    $blocks = [];
    $pCounter = 0;
    $lastWasSpacer = false;

    foreach ($lines as $line) {
        $trimmed = trim($line);

        if ($trimmed === '') {
            if (!empty($blocks) && !$lastWasSpacer) {
                $blocks[] = ['type' => 'spacer'];
                $lastWasSpacer = true;
            }
            continue;
        }
        $lastWasSpacer = false;

        // 区切り線判定（***, ---, [SCENE 1] など）
        if (
            preg_match('/^(?:[\*\-\=＿―─・◇◆＊]{3,}|(?:\*\s+){2,}\*)$/u', $trimmed) ||
            preg_match('/^\[(?:SCENE|場面|シーン)[^\]]*\]$/i', $trimmed)
        ) {
            $blocks[] = [
                'type' => 'separator',
                'text' => $trimmed,
            ];
            continue;
        }

        // 章見出し判定（[CHAPTER 2] / # 見出し 等）
        if (
            preg_match('/^\[(?:CHAPTER|EPISODE|ACT)[^\]]*\]$/i', $trimmed) ||
            preg_match('/^#{1,3}\s+(.+)$/u', $trimmed, $hm)
        ) {
            $headingText = isset($hm[1]) ? trim($hm[1]) : $trimmed;
            $blocks[] = [
                'type' => 'heading',
                'text' => $headingText,
            ];
            continue;
        }

        // 通常の段落（1行＝1段落としてユニークID p001, p002... を付与）
        $pCounter++;
        $pId = sprintf('p%03d', $pCounter);

        $cleanLine = rtrim($line);
        $blocks[] = [
            'type' => 'paragraph',
            'id'   => $pId,
            'text' => $cleanLine,
        ];
    }

    if (!empty($blocks) && end($blocks)['type'] === 'spacer') {
        array_pop($blocks);
    }

    return [
        'has_english'     => ($englishRaw !== ''),
        'english_raw'     => $englishRaw,
        'blocks'          => $blocks,
        'paragraph_count' => $pCounter,
    ];
}

// --------------------------------------------------
// 5. 段落テキストを安全なHTML（ルビ自動変換つき）へ整形
// --------------------------------------------------
function mfs_render_paragraph_html($text) {
    $escaped = mfs_h($text);

    // 1) pixiv形式：[[rb:漢字 > かんじ]]
    $escaped = preg_replace(
        '/\[\[rb:([^\]]+?)\s*&gt;\s*([^\]]+?)\]\]/u',
        '<ruby>$1<rt>$2</rt></ruby>',
        $escaped
    );

    // 2) 縦棒つき小説形式：｜漢字《かんじ》 または |漢字《かんじ》
    $escaped = preg_replace(
        '/[｜|]([^《\n]+?)《([^》\n]+?)》/u',
        '<ruby>$1<rt>$2</rt></ruby>',
        $escaped
    );

    // 3) 漢字＋二重山括弧：漢字《かんじ》
    $escaped = preg_replace(
        '/([一-龠々ヶ〆]+)《([^》\n]+?)》/u',
        '<ruby>$1<rt>$2</rt></ruby>',
        $escaped
    );

    // 4) MLS形式：漢字(かんじ) / 漢字（かんじ）
    $escaped = preg_replace(
        '/([一-龠々ヶ〆]+)[\(（]([ぁ-んァ-ヶー・\s]{1,20})[\)）]/u',
        '<ruby>$1<rt>$2</rt></ruby>',
        $escaped
    );

    return $escaped;
}

// --------------------------------------------------
// 6. シリーズ＆チャプターデータの読み書き
// --------------------------------------------------
function mfs_get_all_series() {
    $data = mfs_read_json(MFS_DATA_DIR . '/series.php', ['series_list' => []]);
    return isset($data['series_list']) && is_array($data['series_list']) ? $data['series_list'] : [];
}

function mfs_save_all_series($seriesList) {
    return mfs_write_json(MFS_DATA_DIR . '/series.php', ['series_list' => $seriesList]);
}

function mfs_get_series($seriesId) {
    $sid = mfs_sanitize_id($seriesId);
    if ($sid === '') {
        return null;
    }
    $all = mfs_get_all_series();
    return $all[$sid] ?? null;
}

function mfs_get_sorted_chapters($series) {
    $chapters = isset($series['chapters']) && is_array($series['chapters']) ? $series['chapters'] : [];
    usort($chapters, function ($a, $b) {
        $numA = (int)($a['chapter_num'] ?? 0);
        $numB = (int)($b['chapter_num'] ?? 0);
        if ($numA !== $numB) {
            return $numA <=> $numB;
        }
        return strcmp((string)($a['created_at'] ?? ''), (string)($b['created_at'] ?? ''));
    });
    return $chapters;
}

function mfs_get_chapter($chapterId) {
    $cid = mfs_sanitize_id($chapterId);
    if ($cid === '') {
        return null;
    }
    $path = MFS_CHAPTERS_DIR . '/' . $cid . '.php';
    $data = mfs_read_json($path, []);
    return !empty($data['id']) ? $data : null;
}

function mfs_save_chapter($chapterData) {
    $cid = mfs_sanitize_id($chapterData['id'] ?? '');
    if ($cid === '') {
        return false;
    }
    $path = MFS_CHAPTERS_DIR . '/' . $cid . '.php';
    return mfs_write_json($path, $chapterData);
}

function mfs_delete_chapter_file($chapterId) {
    $cid = mfs_sanitize_id($chapterId);
    if ($cid === '') {
        return false;
    }
    $path = MFS_CHAPTERS_DIR . '/' . $cid . '.php';
    if (file_exists($path)) {
        return @unlink($path);
    }
    return true;
}

// --------------------------------------------------
// 7. チャプターの新規登録ヘルパー（解析して0.5秒で即保存）
// --------------------------------------------------
function mfs_register_chapter_to_series($seriesId, $chapterNum, $title, $rawText, $isDraft = false) {
    $sid = mfs_sanitize_id($seriesId);
    $allSeries = mfs_get_all_series();
    if ($sid === '' || !isset($allSeries[$sid])) {
        return ['ok' => false, 'error' => '指定されたシリーズが見つかりません。'];
    }

    $parsed = mfs_parse_novel_text($rawText);
    $now = date('c');
    $cid = mfs_generate_id('ch');

    $chapterData = [
        'id'           => $cid,
        'series_id'    => $sid,
        'chapter_num'  => (int)$chapterNum > 0 ? (int)$chapterNum : 1,
        'title'        => trim((string)$title) !== '' ? trim((string)$title) : '無題',
        'is_draft'     => (bool)$isDraft,
        'has_english'  => $parsed['has_english'],
        'english_raw'  => $parsed['english_raw'],
        'blocks'       => $parsed['blocks'],
        'reactions'    => [],
        'ai_reactions' => [],
        'comments'     => [],
        'virtual_tl'   => [],
        'story_memory' => '',
        'metrics'      => [
            'views'          => 1,
            'likes'          => 0,
            'bookmarks'      => 0,
            'last_growth_at' => $now,
            'boost_until'    => date('c', time() + 86400 * 7),
        ],
        'created_at'   => $now,
        'updated_at'   => $now,
    ];

    if (!mfs_save_chapter($chapterData)) {
        return ['ok' => false, 'error' => 'チャプターファイルの保存に失敗しました。'];
    }

    $allSeries[$sid]['chapters'][] = [
        'id'          => $cid,
        'chapter_num' => $chapterData['chapter_num'],
        'title'       => $chapterData['title'],
        'is_draft'    => $chapterData['is_draft'],
        'created_at'  => $now,
    ];
    $allSeries[$sid]['updated_at'] = $now;
    mfs_save_all_series($allSeries);

    return ['ok' => true, 'chapter_id' => $cid, 'chapter' => $chapterData];
}