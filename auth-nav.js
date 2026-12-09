(function () {
  function esc(value) {
    return String(value == null ? '' : value).replace(/[&<>"']/g, function (ch) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ch];
    });
  }

  var notices = {
    in: 'ログインしました。',
    out: 'ログアウトしました。',
    cancel: 'ログインをキャンセルしました。',
    failed: 'ログインできませんでした。もう一度お試しください。',
    state: 'ログインの有効期限が切れました。もう一度お試しください。',
    config: 'Googleログインの準備がまだです。管理者に連絡してください。'
  };

  function noticeText() {
    var code = '';
    try { code = new URLSearchParams(window.location.search).get('auth') || ''; } catch (e) { code = ''; }
    return notices[code] || '';
  }

  function pageName() {
    var name = 'index.html';
    try { name = window.location.pathname.split('/').pop() || 'index.html'; } catch (e) {}
    if (!/^[a-z0-9.-]+\.html$/i.test(name)) name = 'index.html';
    return name;
  }

  function slot() {
    var el = document.getElementById('auth-slot');
    if (el) return el;
    el = document.createElement('div');
    el.id = 'auth-slot';
    el.className = 'auth-slot';
    var nav = document.querySelector('.site-nav');
    if (nav) nav.appendChild(el);
    else {
      var box = document.querySelector('.container') || document.body;
      box.insertBefore(el, box.firstChild);
    }
    return el;
  }

  function render(data) {
    window.OliMealAuth = data || { user: null, csrf: '', lineLinked: false, loginReady: false, admin: false };
    document.dispatchEvent(new CustomEvent('olimeal-auth', { detail: window.OliMealAuth }));
    var root = slot();
    var note = noticeText();
    var html = note ? '<p class="auth-note">' + esc(note) + '</p>' : '';
    if (!data || !data.user) {
      root.innerHTML = html + '<a class="auth-login" href="api/auth/google-start.php?next=' + encodeURIComponent(pageName()) + '">Googleでログイン</a>';
      return;
    }
    var user = data.user;
    var photo = user.picture ? '<img class="auth-photo" src="' + esc(user.picture) + '" alt="">' : '';
    html += '<span class="auth-user">' + photo + '<span class="auth-name">' + esc(user.name || 'ログイン中') + '</span></span>';
    html += '<a href="mypage.html">マイページ</a>';
    html += '<a href="verification.html">予約確認</a>';
    html += '<span class="auth-line">' + (data.lineLinked ? 'LINE連携済み' : 'LINE未連携') + '</span>';
    html += '<button type="button" class="auth-logout" id="auth-logout">ログアウト</button>';
    root.innerHTML = html;
    var button = document.getElementById('auth-logout');
    if (button) {
      button.addEventListener('click', function () {
        button.disabled = true;
        button.textContent = 'ログアウトしています';
        fetch('api/auth/logout.php', {
          method: 'POST',
          credentials: 'same-origin',
          headers: { 'X-CSRF-Token': data.csrf || '' }
        }).finally(function () {
          window.location.href = 'index.html?auth=out';
        });
      });
    }
  }

  fetch('api/auth/me.php', { credentials: 'same-origin', cache: 'no-store' })
    .then(function (res) { return res.json(); })
    .then(render)
    .catch(function () {
      render({ user: null, csrf: '', lineLinked: false, loginReady: false });
    });
})();
