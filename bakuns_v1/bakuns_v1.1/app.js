/**
 * Mad Fandom System (MFS) - 閲覧リーダー＆MLS連打＆オンデマンドAI感想エンジン
 */
(function () {
  // --------------------------------------------------
  // 1. リーダー快適設定（ライト/ダーク・書体・文字サイズ・行間・反応表示切替）
  // --------------------------------------------------
  var novelBody = document.getElementById('novelBody');
  var novelArticle = document.getElementById('novelArticle');
  var themeBtn = document.getElementById('themeToggle');
  var fontBtn = document.getElementById('fontToggle');
  var sizeSelect = document.getElementById('sizeSelect');
  var lineSelect = document.getElementById('lineSelect');
  var reactionBtn = document.getElementById('reactionToggle');

  function syncThemeLabel() {
    if (!themeBtn) return;
    var isDark = document.documentElement.getAttribute('data-theme') === 'dark';
    themeBtn.textContent = isDark ? '☀️ ライト' : '🌙 ダーク';
  }

  function applyReaderPrefs() {
    if (!novelBody) return;
    var font = localStorage.getItem('mfs_font') || 'mincho';
    var size = localStorage.getItem('mfs_size') || '16';
    var line = localStorage.getItem('mfs_line') || '1.9';

    novelBody.setAttribute('data-font', font);
    novelBody.style.setProperty('--reader-size', size + 'px');
    novelBody.style.setProperty('--reader-line', line);

    if (fontBtn) fontBtn.textContent = font === 'mincho' ? '🔤 明朝体' : '🔤 ゴシック';
    if (sizeSelect) sizeSelect.value = size;
    if (lineSelect) lineSelect.value = line;
  }

  syncThemeLabel();
  applyReaderPrefs();

  if (themeBtn) {
    themeBtn.addEventListener('click', function () {
      var isDark = document.documentElement.getAttribute('data-theme') === 'dark';
      if (isDark) {
        document.documentElement.removeAttribute('data-theme');
        localStorage.setItem('mfs_theme', 'light');
      } else {
        document.documentElement.setAttribute('data-theme', 'dark');
        localStorage.setItem('mfs_theme', 'dark');
      }
      syncThemeLabel();
    });
  }

  if (fontBtn) {
    fontBtn.addEventListener('click', function () {
      var cur = localStorage.getItem('mfs_font') || 'mincho';
      localStorage.setItem('mfs_font', cur === 'mincho' ? 'gothic' : 'mincho');
      applyReaderPrefs();
    });
  }
  if (sizeSelect) {
    sizeSelect.addEventListener('change', function () {
      localStorage.setItem('mfs_size', this.value);
      applyReaderPrefs();
    });
  }
  if (lineSelect) {
    lineSelect.addEventListener('change', function () {
      localStorage.setItem('mfs_line', this.value);
      applyReaderPrefs();
    });
  }
  if (novelArticle && reactionBtn) {
    reactionBtn.addEventListener('click', function () {
      var isHidden = novelArticle.classList.toggle('hide-reactions');
      reactionBtn.textContent = isHidden ? '🔥 反応: OFF' : '🔥 反応: ON';
    });
  }

  // --------------------------------------------------
  // 2. 本家MLS式：1文タップでハート乱舞＆5連打スタンプパレット
  // --------------------------------------------------
  var cfg = window.MFS_READER_CONFIG;
  if (!cfg || !novelBody) return;

  var stamps = (Array.isArray(cfg.stamps) && cfg.stamps.length > 0)
    ? cfg.stamps
    : ['尊い', '神', '滾る', 'しんどい', '泣'];

  var currentPalette = null;
  var pendingClicks = {};
  var comboTimers = {};

  var userReactions = cfg.initialUserReactions || {};
  var aiReactions = cfg.initialAiReactions || {};
  var commentsData = Array.isArray(cfg.initialComments) ? cfg.initialComments : [];
  var tlData = Array.isArray(cfg.initialTl) ? cfg.initialTl : [];

  function escHtml(str) {
    return String(str || '').replace(/[&<>"']/g, function (m) {
      return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m];
    });
  }

  function createHeart(x, y) {
    var heart = document.createElement('div');
    heart.className = 'particle-heart';
    heart.textContent = '♥';
    heart.style.left = (x + (Math.random() - 0.5) * 28 - 7) + 'px';
    heart.style.top = (y - 8) + 'px';
    document.body.appendChild(heart);
    setTimeout(function () { heart.remove(); }, 800);
  }

  function createStampPopup(x, y, text) {
    var stamp = document.createElement('div');
    stamp.className = 'stamp-popup';
    stamp.textContent = text;
    stamp.style.left = x + 'px';
    stamp.style.top = y + 'px';
    document.body.appendChild(stamp);
    setTimeout(function () { stamp.remove(); }, 1000);
  }

  function removePalette() {
    if (currentPalette) {
      currentPalette.remove();
      currentPalette = null;
    }
  }

  function updateParagraphBadges(pid, totalHeart, stampsMap, quotes) {
    var box = document.getElementById('badges-' + pid);
    var para = document.getElementById('para-' + pid);
    if (box) {
      var html = '';
      if (totalHeart > 0) {
        html += '<span class="r-badge r-badge-heart">♥ ' + totalHeart + '</span>';
      }
      var hasAnyStamp = false;
      if (stampsMap && typeof stampsMap === 'object') {
        Object.keys(stampsMap).forEach(function (key) {
          var cnt = stampsMap[key];
          if (cnt > 0) {
            hasAnyStamp = true;
            html += '<span class="r-badge r-badge-stamp">' + escHtml(key) + ' ' + cnt + '</span>';
          }
        });
      }
      box.innerHTML = html;
      if (para && (totalHeart > 0 || hasAnyStamp || (quotes && quotes.length > 0))) {
        para.classList.add('has-reaction');
      }
    }

    if (Array.isArray(quotes)) {
      var qWrap = document.getElementById('quotes-' + pid);
      if (qWrap) {
        qWrap.innerHTML = quotes.map(function (q) {
          return '<div class="ai-quote-chip"><strong>' + escHtml(q.persona_name || '読者') + '：</strong>' + escHtml(q.comment || '') + '</div>';
        }).join('');
      }
    }
  }

  function syncAiReactionsToBody(newAiReactions) {
    aiReactions = newAiReactions || {};
    var allPids = {};
    Object.keys(userReactions).forEach(function (k) { allPids[k] = true; });
    Object.keys(aiReactions).forEach(function (k) { allPids[k] = true; });

    Object.keys(allPids).forEach(function (pid) {
      var u = userReactions[pid] || {};
      var a = aiReactions[pid] || {};
      var h = (parseInt(u.heart || 0, 10) || 0) + (parseInt(a.heart || 0, 10) || 0);
      var mergedStamps = {};
      if (u.stamps) Object.keys(u.stamps).forEach(function (k) { mergedStamps[k] = (mergedStamps[k] || 0) + parseInt(u.stamps[k] || 0, 10); });
      if (a.stamps) Object.keys(a.stamps).forEach(function (k) { mergedStamps[k] = (mergedStamps[k] || 0) + parseInt(a.stamps[k] || 0, 10); });
      updateParagraphBadges(pid, h, mergedStamps, a.quotes || []);
    });
  }

  async function sendReaction(pid, reactionType, amount) {
    try {
      var res = await fetch(cfg.apiUrl, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          action: 'add_reaction',
          csrf_token: cfg.csrfToken,
          chapter_id: cfg.chapterId,
          paragraph_id: pid,
          reaction_type: reactionType,
          amount: amount
        })
      });
      var json = await res.json();
      if (json.ok) {
        if (!userReactions[pid]) userReactions[pid] = { heart: 0, stamps: {} };
        if (reactionType === 'heart') userReactions[pid].heart = (userReactions[pid].heart || 0) + amount;
        else userReactions[pid].stamps[reactionType] = (userReactions[pid].stamps[reactionType] || 0) + amount;

        var quotes = (aiReactions[pid] && aiReactions[pid].quotes) ? aiReactions[pid].quotes : null;
        updateParagraphBadges(pid, json.heart, json.stamps, quotes);
      }
    } catch (e) {
      console.error('Reaction save error:', e);
    }
  }

  function showStampPalette(x, y, pid) {
    removePalette();
    var palette = document.createElement('div');
    palette.className = 'stamp-palette';
    palette.style.left = Math.max(10, Math.min(x - 100, window.innerWidth - 305)) + 'px';
    palette.style.top = Math.max(10, y - (stamps.length > 5 ? 98 : 62)) + 'px';

    stamps.forEach(function (stampText) {
      var btn = document.createElement('button');
      btn.type = 'button';
      btn.className = 'stamp-btn';
      btn.textContent = stampText;
      btn.addEventListener('click', function (e) {
        e.stopPropagation();
        createStampPopup(e.clientX, e.clientY, stampText);
        sendReaction(pid, stampText, 1);
        removePalette();
      });
      palette.appendChild(btn);
    });

    document.body.appendChild(palette);
    currentPalette = palette;
  }

  document.addEventListener('click', function (e) {
    var sentence = e.target.closest ? e.target.closest('.sentence') : null;
    if (!sentence || !novelBody.contains(sentence)) {
      if (!e.target.closest || !e.target.closest('.stamp-palette')) {
        removePalette();
      }
      return;
    }

    var pid = sentence.getAttribute('data-pid');
    if (!pid) return;

    sentence.classList.add('clicked');
    setTimeout(function () { sentence.classList.remove('clicked'); }, 55);
    createHeart(e.clientX, e.clientY);

    pendingClicks[pid] = (pendingClicks[pid] || 0) + 1;
    if (pendingClicks[pid] % 5 === 0) {
      showStampPalette(e.clientX, e.clientY, pid);
    }

    clearTimeout(comboTimers[pid]);
    comboTimers[pid] = setTimeout(function () {
      var amount = pendingClicks[pid] || 0;
      pendingClicks[pid] = 0;
      if (amount > 0) {
        sendReaction(pid, 'heart', amount);
      }
    }, 1000);
  });

  // --------------------------------------------------
  // 3. オンデマンドAI感想 ＆ 仮想タイムライン ＆ インポート制御
  // --------------------------------------------------
  var fbDetails = document.getElementById('feedbackDetails');
  var fbSummary = document.getElementById('feedbackSummary');
  var aiStatusBox = document.getElementById('aiStatusBox');
  var btnGenComments = document.getElementById('btnGenComments');
  var btnGenTl = document.getElementById('btnGenTl');
  var commentsContainer = document.getElementById('commentsContainer');
  var tlContainer = document.getElementById('tlContainer');
  var countComments = document.getElementById('countComments');
  var countTl = document.getElementById('countTl');
  var importDetails = document.getElementById('importDetails');
  var btnImportJson = document.getElementById('btnImportJson');
  var importJsonInput = document.getElementById('importJsonInput');
  var importStatusText = document.getElementById('importStatusText');

  function updateMetricsUI(metrics) {
    if (!metrics) return;
    var v = document.getElementById('metricViews');
    var l = document.getElementById('metricLikes');
    var b = document.getElementById('metricBookmarks');
    if (v && metrics.views !== undefined) v.textContent = Number(metrics.views).toLocaleString();
    if (l && metrics.likes !== undefined) l.textContent = Number(metrics.likes).toLocaleString();
    if (b && metrics.bookmarks !== undefined) b.textContent = Number(metrics.bookmarks).toLocaleString();
  }

  function setStatus(type, htmlMsg) {
    if (!aiStatusBox) return;
    if (!htmlMsg) {
      aiStatusBox.style.display = 'none';
      aiStatusBox.innerHTML = '';
      return;
    }
    var cls = 'alert ';
    if (type === 'error') cls += 'alert-error';
    else if (type === 'warning') cls += 'alert-warning';
    else cls += 'alert-success';
    aiStatusBox.className = cls;
    aiStatusBox.innerHTML = htmlMsg;
    aiStatusBox.style.display = 'block';
  }

  function avatarColor(seed) {
    var palette = ['#5c7399', '#8a688d', '#548679', '#a66d6d', '#7a7554', '#5f7d95', '#876d80'];
    var hash = 0;
    var str = String(seed || '');
    for (var i = 0; i < str.length; i++) hash = (hash * 31 + str.charCodeAt(i)) | 0;
    return palette[Math.abs(hash) % palette.length];
  }

  function updateSummaryAndCounts() {
    if (countComments) countComments.textContent = String(commentsData.length);
    if (countTl) countTl.textContent = String(tlData.length);
    if (btnGenComments) {
      btnGenComments.textContent = commentsData.length === 0 ? '✨ 5人の読者感想を生成' : '➕ おかわり感想＆再ブースト';
    }
    if (btnGenTl) {
      btnGenTl.textContent = tlData.length === 0 ? '🐦 仮想TLを生成' : '🐦 仮想TLをもっとざわつかせる';
    }
    if (fbSummary) {
      var labelSpan = fbSummary.querySelector('span');
      if (labelSpan) {
        labelSpan.textContent = (commentsData.length > 0 || tlData.length > 0)
          ? ('💬 コメント・仮想TLを見る（感想 ' + commentsData.length + '件 / TL ' + tlData.length + '件）')
          : '💬 コメントを見る（感想を開く／生成）';
      }
    }
  }

  function renderComments() {
    if (!commentsContainer) return;
    if (commentsData.length === 0) {
      commentsContainer.innerHTML = '<p class="muted">まだ読者からの感想はありません。</p>';
      return;
    }
    commentsContainer.innerHTML = commentsData.map(function (c) {
      var replyHtml = '';
      if (c.author_reply && c.author_reply.body) {
        replyHtml = '<div class="author-reply-box"><strong>✍ ' + escHtml(c.author_reply.author_name || '作者') + 'からの返信：</strong><div style="margin-top:4px; white-space:pre-wrap;">' + escHtml(c.author_reply.body) + '</div></div>';
      } else if (cfg.authorReplyEnabled) {
        replyHtml =
          '<div style="margin-top:8px;">' +
            '<button type="button" class="btn btn-sm btn-open-reply" data-cmt-id="' + escHtml(c.id) + '">💬 返信する</button>' +
            '<div class="reply-form-box" id="reply-box-' + escHtml(c.id) + '" style="display:none; margin-top:8px;">' +
              '<textarea class="form-input" rows="2" id="reply-text-' + escHtml(c.id) + '" placeholder="読者への返信を書く..."></textarea>' +
              '<button type="button" class="btn btn-primary btn-sm btn-send-reply" data-cmt-id="' + escHtml(c.id) + '" style="margin-top:6px;">返信を送信</button>' +
            '</div>' +
          '</div>';
      }
      return '<div class="comment-card">' +
        '<div class="comment-head">' +
          '<div class="comment-user">' +
            '<strong>' + escHtml(c.persona_name || '読者') + '</strong>' +
            '<span class="muted" style="font-size:0.82rem;">' + escHtml(c.handle || '') + '</span>' +
          '</div>' +
          '<span class="muted" style="font-size:0.8rem;">' + escHtml(c.posted_label || '') + '</span>' +
        '</div>' +
        '<div class="comment-body">' + escHtml(c.body || '') + '</div>' +
        replyHtml +
      '</div>';
    }).join('');
  }

  function renderTl() {
    if (!tlContainer) return;
    if (tlData.length === 0) {
      tlContainer.innerHTML = '<p class="muted">まだ仮想タイムラインは生成されていません。</p>';
      return;
    }
    tlContainer.innerHTML = '<div class="tl-feed">' + tlData.map(function (p) {
      var dName = String(p.display_name || 'オタク');
      var handle = String(p.handle || '@fan');
      var firstChar = dName.charAt(0) || '?';
      var replyLine = p.reply_to ? ('<div class="tl-reply-to">返信先: ' + escHtml(p.reply_to) + '</div>') : '';
      return '<div class="tl-card">' +
        '<div class="tl-avatar" style="background-color:' + avatarColor(handle) + ';">' + escHtml(firstChar) + '</div>' +
        '<div class="tl-main">' +
          '<div class="tl-header">' +
            '<span class="tl-name">' + escHtml(dName) + '</span>' +
            '<span class="tl-handle">' + escHtml(handle) + '</span>' +
            '<span class="tl-time">・' + escHtml(p.time_label || '') + '</span>' +
          '</div>' +
          replyLine +
          '<div class="tl-text">' + escHtml(p.text || '') + '</div>' +
          '<div class="tl-footer"><span>🔁 ' + Number(p.reposts || 0) + '</span><span>♥ ' + Number(p.likes || 0) + '</span></div>' +
        '</div>' +
      '</div>';
    }).join('') + '</div>';
  }

  function switchFbTab(tab) {
    document.querySelectorAll('[data-fb-tab]').forEach(function (b) {
      b.classList.toggle('active', b.getAttribute('data-fb-tab') === tab);
    });
    var pCom = document.getElementById('fbPanelComments');
    var pTl = document.getElementById('fbPanelTl');
    if (pCom) pCom.classList.toggle('active', tab === 'comments');
    if (pTl) pTl.classList.toggle('active', tab === 'tl');
  }

  document.querySelectorAll('[data-fb-tab]').forEach(function (b) {
    b.addEventListener('click', function () {
      switchFbTab(b.getAttribute('data-fb-tab'));
    });
  });

  // 作者返信イベント委譲
  if (commentsContainer) {
    commentsContainer.addEventListener('click', async function (e) {
      var openBtn = e.target.closest ? e.target.closest('.btn-open-reply') : null;
      if (openBtn) {
        var cid = openBtn.getAttribute('data-cmt-id');
        var box = document.getElementById('reply-box-' + cid);
        if (box) box.style.display = box.style.display === 'none' ? 'block' : 'none';
        return;
      }
      var sendBtn = e.target.closest ? e.target.closest('.btn-send-reply') : null;
      if (sendBtn) {
        var cmtId = sendBtn.getAttribute('data-cmt-id');
        var txtEl = document.getElementById('reply-text-' + cmtId);
        var replyText = txtEl ? txtEl.value.trim() : '';
        if (!replyText) return;
        sendBtn.disabled = true;
        try {
          var res = await fetch(cfg.apiUrl, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
              action: 'add_author_reply',
              csrf_token: cfg.csrfToken,
              chapter_id: cfg.chapterId,
              comment_id: cmtId,
              reply_text: replyText
            })
          });
          var json = await res.json();
          if (json.ok) {
            commentsData = json.comments || [];
            renderComments();
          } else {
            alert(json.error || '返信に失敗しました。');
            sendBtn.disabled = false;
          }
        } catch (err) {
          alert('通信エラーが発生しました。');
          sendBtn.disabled = false;
        }
      }
    });
  }

  var isGenerating = false;

  async function callGenerateComments(mode) {
    setStatus('success', '⏳ ① AI読者たちが感想と刺さったシーンを選んでいます…（10〜20秒ほどお待ちください）');
    var res = await fetch(cfg.apiUrl, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        action: 'generate_comments',
        csrf_token: cfg.csrfToken,
        chapter_id: cfg.chapterId,
        mode: mode
      })
    });
    var json = await res.json();
    if (!json.ok) {
      if (json.blocked) {
        setStatus('warning', '🛡️ <strong>安全フィルターにより生成を見送りました：</strong>' + escHtml(json.error) + '<br>きわどい描写がある回は、下の「📥 PC側ローカルLLM / JSON手動インポート」から感想を取り込めます！');
        if (importDetails) importDetails.open = true;
      } else {
        setStatus('error', '❌ ' + escHtml(json.error || '感想の生成に失敗しました。'));
      }
      return false;
    }
    commentsData = json.comments || [];
    syncAiReactionsToBody(json.ai_reactions || {});
    updateMetricsUI(json.metrics);
    renderComments();
    updateSummaryAndCounts();
    return true;
  }

  async function callGenerateTl(mode) {
    setStatus('success', '⏳ ② 界隈のタイムラインがざわつき始めました…');
    var res = await fetch(cfg.apiUrl, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        action: 'generate_tl',
        csrf_token: cfg.csrfToken,
        chapter_id: cfg.chapterId,
        mode: mode
      })
    });
    var json = await res.json();
    if (!json.ok) {
      if (json.blocked) {
        setStatus('warning', '🛡️ <strong>仮想タイムラインが安全フィルターにより見送られました：</strong>' + escHtml(json.error));
        if (importDetails) importDetails.open = true;
      } else {
        setStatus('error', '❌ ' + escHtml(json.error || '仮想TLの生成に失敗しました。'));
      }
      return false;
    }
    tlData = json.virtual_tl || [];
    updateMetricsUI(json.metrics);
    renderTl();
    updateSummaryAndCounts();
    return true;
  }

  async function runFullGenerationSequence() {
    if (isGenerating) return;
    if (!cfg.hasGeminiKey) {
      setStatus('warning', '🔑 Gemini APIキーがまだ設定されていません。<a href="admin_ai.php">🤖 AI設定</a> からキーを登録するか、下のローカルLLMインポート枠をご利用ください！');
      if (importDetails) importDetails.open = true;
      return;
    }
    isGenerating = true;
    if (btnGenComments) btnGenComments.disabled = true;
    if (btnGenTl) btnGenTl.disabled = true;

    try {
      var ok1 = true;
      if (commentsData.length === 0) {
        ok1 = await callGenerateComments('initial');
      }
      if (ok1 && tlData.length === 0) {
        var ok2 = await callGenerateTl('initial');
        if (ok2) {
          setStatus('success', '🎉 5人の読者感想と界隈タイムラインが届きました！（上の「🔥 反応: OFF」をONにすると刺さった行へのAIスタンプも見られます）');
        }
      } else if (ok1) {
        setStatus('success', '🎉 読者感想が届きました！');
      }
    } catch (e) {
      setStatus('error', '❌ 通信エラーが発生しました。');
    }

    isGenerating = false;
    if (btnGenComments) btnGenComments.disabled = false;
    if (btnGenTl) btnGenTl.disabled = false;
  }

  var autoTriggeredOnce = false;
  if (fbDetails) {
    fbDetails.addEventListener('toggle', function () {
      if (fbDetails.open && !autoTriggeredOnce && commentsData.length === 0 && tlData.length === 0) {
        autoTriggeredOnce = true;
        runFullGenerationSequence();
      }
    });
  }

  if (btnGenComments) {
    btnGenComments.addEventListener('click', async function () {
      if (isGenerating) return;
      if (!cfg.hasGeminiKey) {
        setStatus('warning', '🔑 Gemini APIキーが未設定です。<a href="admin_ai.php">🤖 AI設定</a> から登録してください。');
        return;
      }
      isGenerating = true;
      btnGenComments.disabled = true;
      var mode = commentsData.length === 0 ? 'initial' : 'append';
      try {
        var ok = await callGenerateComments(mode);
        if (ok) {
          setStatus('success', mode === 'initial' ? '🎉 読者感想を生成しました！' : '🔥 おかわり感想＆数字ブーストを追加しました！');
          switchFbTab('comments');
        }
      } catch (e) {
        setStatus('error', '❌ 通信エラーが発生しました。');
      }
      isGenerating = false;
      btnGenComments.disabled = false;
    });
  }

  if (btnGenTl) {
    btnGenTl.addEventListener('click', async function () {
      if (isGenerating) return;
      if (!cfg.hasGeminiKey) {
        setStatus('warning', '🔑 Gemini APIキーが未設定です。<a href="admin_ai.php">🤖 AI設定</a> から登録してください。');
        return;
      }
      isGenerating = true;
      btnGenTl.disabled = true;
      var mode = tlData.length === 0 ? 'initial' : 'append';
      try {
        var ok = await callGenerateTl(mode);
        if (ok) {
          setStatus('success', '🐦 仮想タイムラインを更新しました！');
          switchFbTab('tl');
        }
      } catch (e) {
        setStatus('error', '❌ 通信エラーが発生しました。');
      }
      isGenerating = false;
      btnGenTl.disabled = false;
    });
  }

  if (btnImportJson) {
    btnImportJson.addEventListener('click', async function () {
      var jsonText = importJsonInput ? importJsonInput.value.trim() : '';
      if (!jsonText) {
        if (importStatusText) importStatusText.textContent = 'JSONを貼り付けてください。';
        return;
      }
      btnImportJson.disabled = true;
      if (importStatusText) importStatusText.textContent = '取り込み中…';
      try {
        var res = await fetch(cfg.apiUrl, {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({
            action: 'import_ai_json',
            csrf_token: cfg.csrfToken,
            chapter_id: cfg.chapterId,
            json_text: jsonText
          })
        });
        var json = await res.json();
        if (json.ok) {
          commentsData = json.comments || [];
          tlData = json.virtual_tl || [];
          syncAiReactionsToBody(json.ai_reactions || {});
          updateMetricsUI(json.metrics);
          renderComments();
          renderTl();
          updateSummaryAndCounts();
          if (importJsonInput) importJsonInput.value = '';
          if (importStatusText) importStatusText.textContent = '✅ 取り込み完了！';
          setStatus('success', '📥 インポートデータを作品へ反映しました！');
        } else {
          if (importStatusText) importStatusText.textContent = '❌ ' + (json.error || '失敗しました');
        }
      } catch (err) {
        if (importStatusText) importStatusText.textContent = '❌ 通信エラー';
      }
      btnImportJson.disabled = false;
    });
  }

  // 初期描画
  renderComments();
  renderTl();
  updateSummaryAndCounts();
})();