/**
 * Mad Fandom System (ばくんす) - ローカルLLM連携ツール (Node.js v18+ / 外部パッケージ不要)
 */

import fs from 'node:fs';
import path from 'node:path';
import readline from 'node:readline';
import { fileURLToPath } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const CONFIG_PATH = path.join(__dirname, 'config.json');
const EXAMPLE_PATH = path.join(__dirname, 'config.example.json');
const OUTPUT_DIR = path.join(__dirname, 'output');

const rl = readline.createInterface({ input: process.stdin, output: process.stdout });
function ask(question) {
  return new Promise((resolve) => rl.question(question, (ans) => resolve(ans.trim())));
}

function stripQuotes(p) {
  return String(p || '').trim().replace(/^["']+|["']+$/g, '');
}

function loadConfig() {
  if (fs.existsSync(CONFIG_PATH)) {
    return JSON.parse(fs.readFileSync(CONFIG_PATH, 'utf8'));
  }
  if (fs.existsSync(EXAMPLE_PATH)) {
    return JSON.parse(fs.readFileSync(EXAMPLE_PATH, 'utf8'));
  }
  return {
    llm_endpoint: 'http://127.0.0.1:1235/v1/chat/completions',
    llm_model: '',
    mfs_api_url: '',
    api_token: '',
    stamps: ['尊い', '神', '滾る', 'しんどい', '泣'],
  };
}

function saveConfig(cfg) {
  fs.writeFileSync(CONFIG_PATH, JSON.stringify(cfg, null, 2), 'utf8');
}

// PHP側の lib_parser.php と100%同じルールで段落ID (p001...) を振る
function parseNovelForPrompt(rawText) {
  let text = String(rawText || '').replace(/^\uFEFF/, '').replace(/\r\n|\r/g, '\n');

  const jpMatch = /^={2,}\s*JAPANESE\s*={2,}\s*$/im.exec(text);
  if (jpMatch) {
    text = text.slice(jpMatch.index + jpMatch[0].length).replace(/^\n+/, '');
  }

  const lines = text.split('\n');
  const outLines = [];
  let pCounter = 0;

  for (const line of lines) {
    const trimmed = line.trim();
    if (trimmed === '') continue;

    if (
      /^(?:[\*\-\=＿―─・◇◆＊]{3,}|(?:\*\s+){2,}\*)$/u.test(trimmed) ||
      /^\[(?:SCENE|場面|シーン)[^\]]*\]$/i.test(trimmed)
    ) {
      outLines.push('***');
      continue;
    }

    if (
      /^\[(?:CHAPTER|EPISODE|ACT)[^\]]*\]$/i.test(trimmed) ||
      /^#{1,3}\s+(.+)$/u.test(trimmed)
    ) {
      outLines.push('\n' + trimmed);
      continue;
    }

    pCounter++;
    const pId = 'p' + String(pCounter).padStart(3, '0');
    outLines.push(`[${pId}] ${line.replace(/\s+$/, '')}`);
  }

  return { bodyWithIds: outLines.join('\n'), paragraphCount: pCounter };
}

function extractJsonObject(raw) {
  let s = String(raw || '').trim();
  s = s.replace(/^```(?:json)?\s*/i, '').replace(/\s*```$/i, '').trim();
  const first = s.indexOf('{');
  const last = s.lastIndexOf('}');
  if (first !== -1 && last !== -1 && last > first) {
    s = s.slice(first, last + 1);
  }
  return JSON.parse(s);
}

async function callLocalLlm(endpoint, model, systemPrompt, userPrompt) {
  const body = {
    messages: [
      { role: 'system', content: systemPrompt },
      { role: 'user', content: userPrompt },
    ],
    temperature: 0.85,
  };
  if (model && model.trim() !== '') {
    body.model = model.trim();
  }

  const res = await fetch(endpoint, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(body),
  });

  if (!res.ok) {
    const errText = await res.text();
    throw new Error(`ローカルLLMエラー (HTTP ${res.status}): ${errText.slice(0, 200)}`);
  }

  const json = await res.json();
  const content = json?.choices?.[0]?.message?.content || '';
  if (!content.trim()) {
    throw new Error('ローカルLLMからの応答が空でした。');
  }
  return extractJsonObject(content);
}

async function main() {
  console.log('====================================================');
  console.log(' 🌙 ばくんす (MFS) ローカルLLM感想＆仮想TL生成ツール ');
  console.log('====================================================\n');

  const cfg = loadConfig();

  // 1. 接続設定（初回または変更したい時）
  console.log(`現在のローカルLLM URL : ${cfg.llm_endpoint}`);
  console.log(`現在のばくんす API URL: ${cfg.mfs_api_url || '(未設定：手動保存モード)'}`);
  const editCfg = await ask('接続先設定を変更・確認しますか？ (y / Enterでスキップ): ');
  if (editCfg.toLowerCase() === 'y') {
    const ep = await ask(`ローカルLLM URL [${cfg.llm_endpoint}]: `);
    if (ep) cfg.llm_endpoint = ep;
    const md = await ask(`モデル名（空欄ならLM Studio等の選択中モデル） [${cfg.llm_model || ''}]: `);
    cfg.llm_model = md !== '' ? md : cfg.llm_model;
    const mfsUrl = await ask(`ばくんす api.php のURL [${cfg.mfs_api_url || ''}]: `);
    if (mfsUrl) cfg.mfs_api_url = mfsUrl;
    const tok = await ask(`APIトークン（AI設定画面で発行したもの） [${cfg.api_token ? '設定済' : ''}]: `);
    if (tok) cfg.api_token = tok;
    saveConfig(cfg);
    console.log('✅ 設定を local_tools/config.json に保存しました。\n');
  }

  // 2. 対象小説 .txt の読み込み
  const filePathInput = await ask('小説 .txt ファイルをここにドラッグ＆ドロップ（またはパス入力）: ');
  const filePath = stripQuotes(filePathInput);
  if (!filePath || !fs.existsSync(filePath)) {
    console.error('❌ ファイルが見つかりませんでした:', filePath);
    rl.close();
    return;
  }

  const rawText = fs.readFileSync(filePath, 'utf8');
  const { bodyWithIds, paragraphCount } = parseNovelForPrompt(rawText);
  console.log(`📖 読み込み完了（全 ${paragraphCount} 段落）\n`);

  const workTitle = (await ask('作品タイトル（例：海賊と北極星の航路）: ')) || path.basename(filePath, '.txt');
  const prevMemory = await ask('前話までの簡単な流れメモ（第1話ならそのままEnter）: ');
  const chapterId = await ask('送信先チャプターID（手動インポートのみなら空欄EnterでOK）: ');

  const stampsText = (cfg.stamps || ['尊い', '神', '滾る', 'しんどい', '泣']).join(' / ');

  const sysComments = `あなたは成人向け・深夜創作界隈にも理解のある熱心なファン読者5人です。
以下の絶対ルールを守り、必ず純粋なJSONオブジェクトのみを出力してください。
【絶対ルール】
1. 批判・お説教・上から目線の添削は絶対禁止。純粋なファンとして興奮と愛を語ること。
2. 5人（長文感想オタク / 深夜の限界オタク / 考察オタク / リアリティ比較オタク / 無言ブクマ＋一言常連）それぞれの文体で感想を書くこと。
3. 本文中の [p001] のような段落IDを参照し、特に刺さった段落を3〜5個選んでリアクションを付けること。`;

  const usrComments = `【作品】${workTitle}
${prevMemory ? `【前話までの流れ】${prevMemory}\n` : ''}【使えるスタンプ名】${stampsText}
【小説本文（段落IDつき）】
${bodyWithIds}

【出力JSON形式（このJSON構造のまま出力してください）】
{
  "story_memory": "今回の出来事・重要展開・感情の変化を含めた200〜300字の要約メモ",
  "paragraph_reactions": [
    { "paragraph_id": "p005", "hearts": 5, "stamp": "上記スタンプ名から1つ", "persona_name": "読者名", "quote_comment": "刺さった一言(20〜50字)" }
  ],
  "comments": [
    { "persona_id": "p_long", "persona_name": "深海（しんかい）", "handle": "@shinkai_read", "body": "長文感想...", "posted_label": "公開2時間後" },
    { "persona_id": "p_midnight", "persona_name": "深夜の限界オタク", "handle": "@genkai_03am", "body": "感情爆発感想...", "posted_label": "公開2時間後" },
    { "persona_id": "p_lore", "persona_name": "栞（しおり）＠考察メモ", "handle": "@shiori_note", "body": "考察感想...", "posted_label": "公開3時間後" },
    { "persona_id": "p_real", "persona_name": "実地検証マン", "handle": "@real_check_k", "body": "リアリティ感想...", "posted_label": "公開4時間後" },
    { "persona_id": "p_silent", "persona_name": "通りすがりの常連", "handle": "@quiet_fav", "body": "短い一言...", "posted_label": "公開5時間後" }
  ]
}`;

  const sysTl = `あなたは架空の創作界隈のSNSタイムライン生成エンジンです。
作品を読んだオタクたちの空リプ・連投・会話を、批判ゼロ・愛100%で生成し、純粋なJSONのみを出力してください。`;

  const usrTl = `【作品】${workTitle}
【小説本文】
${bodyWithIds}

【出力JSON形式】
{
  "posts": [
    { "display_name": "表示名", "handle": "@id_name", "text": "ツイート本文", "reply_to": "", "time_label": "15分前", "likes": 42, "reposts": 9 }
  ]
}
（※8〜10件ほど出力してください）`;

  let mergedPayload = {};

  try {
    console.log('\n⏳ ① ローカルLLMで5人の読者感想＆段落反応を生成中…');
    const cRes = await callLocalLlm(cfg.llm_endpoint, cfg.llm_model, sysComments, usrComments);
    mergedPayload = { ...cRes };
    console.log(`✅ 感想 ${(cRes.comments || []).length}件・段落反応 ${(cRes.paragraph_reactions || []).length}件 を生成しました！`);
  } catch (e) {
    console.error('❌ 感想生成に失敗:', e.message);
  }

  try {
    console.log('⏳ ② ローカルLLMで仮想タイムラインを生成中…');
    const tRes = await callLocalLlm(cfg.llm_endpoint, cfg.llm_model, sysTl, usrTl);
    mergedPayload.posts = tRes.posts || tRes.virtual_tl || [];
    console.log(`✅ 仮想TL ${mergedPayload.posts.length}件 を生成しました！`);
  } catch (e) {
    console.error('❌ 仮想TL生成に失敗:', e.message);
  }

  if (!fs.existsSync(OUTPUT_DIR)) fs.mkdirSync(OUTPUT_DIR, { recursive: true });
  const outFile = path.join(OUTPUT_DIR, `import_${Date.now()}.json`);
  fs.writeFileSync(outFile, JSON.stringify(mergedPayload, null, 2), 'utf8');
  console.log(`\n💾 生成したJSONを保存しました: ${outFile}`);

  if (chapterId && cfg.mfs_api_url && cfg.api_token) {
    console.log('🚀 ばくんすサーバーへ自動送信中…');
    try {
      const upRes = await fetch(cfg.mfs_api_url, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          action: 'token_import_ai',
          token: cfg.api_token,
          chapter_id: chapterId,
          payload: mergedPayload,
        }),
      });
      const upJson = await upRes.json();
      if (upJson.ok) {
        console.log('🎉 サーバーへの自動反映が完了しました！ブラウザを再読み込みして楽しんでください！');
      } else {
        console.error('⚠️ 自動送信エラー:', upJson.error);
        console.log('👉 代わりに上記の保存されたJSONファイルの中身を、画面のインポート枠へ貼り付けてください。');
      }
    } catch (err) {
      console.error('⚠️ サーバー通信に失敗しました:', err.message);
      console.log('👉 代わりに上記の保存されたJSONファイルの中身を、画面のインポート枠へ貼り付けてください。');
    }
  } else {
    console.log('\n📋 【手動インポート手順】');
    console.log('保存されたJSONファイルの中身をコピーして、ばくんす閲覧ページの');
    console.log('「📥 PC側ローカルLLM / JSON手動インポート」枠に貼り付けてください！');
  }

  rl.close();
}

main();