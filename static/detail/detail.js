// ===== 详情页公共交互：点赞/收藏/分享/评论（多态 target=article|model） =====
(function() {
    var root = document.getElementById('articleActions');
    if (!root) return;
    var targetId  = parseInt(root.getAttribute('data-article-id')) || 0;
    var target    = root.getAttribute('data-target') || 'article';
    var modelName = root.getAttribute('data-model') || '';
    if (!targetId) return;

    // 通用查询串：id + 可选 target/name
    var query = 'id=' + targetId
        + (target !== 'article' ? '&target=' + encodeURIComponent(target) : '')
        + (modelName ? '&name=' + encodeURIComponent(modelName) : '');

    // 消息提示
    function toast(msg, type) {
        type = type || 'success';
        var el = document.createElement('div');
        el.className = 'action-toast ' + type;
        el.textContent = msg;
        document.body.appendChild(el);
        setTimeout(function() { el.classList.add('show'); }, 10);
        setTimeout(function() {
            el.classList.remove('show');
            setTimeout(function() { el.remove(); }, 300);
        }, 2500);
    }

    // 刷新当前访客会话的 CSRF 令牌（静态页烘焙的是生成期令牌，访客会话与之不同）
    function refreshCsrf(cb) {
        var xhr = new XMLHttpRequest();
        xhr.open('GET', '/index.php?c=Api&a=csrf', true);
        xhr.onreadystatechange = function() {
            if (xhr.readyState === 4) {
                try {
                    var d = JSON.parse(xhr.responseText);
                    if (d && d.token) window.QBCMS_CSRF = d.token;
                } catch (e) { /* 静默：沿用既有令牌 */ }
                if (cb) cb();
            }
        };
        xhr.send();
    }

    function doPost(url, data, cb) {
        var xhr = new XMLHttpRequest();
        xhr.open('POST', url, true);
        xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');
        xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
        xhr.onreadystatechange = function() {
            if (xhr.readyState === 4) {
                var res;
                try { res = JSON.parse(xhr.responseText); }
                catch (e) { res = {success: false, message: '网络错误，请稍后重试'}; }
                cb(res, xhr.status);
            }
        };
        var params = [];
        for (var k in data) {
            if (Object.prototype.hasOwnProperty.call(data, k)) {
                params.push(encodeURIComponent(k) + '=' + encodeURIComponent(data[k]));
            }
        }
        xhr.send(params.join('&'));
    }

    // 统一 POST：先取新鲜令牌；若仍 403（令牌过期）则刷新后重试一次
    function post(url, data, cb) {
        refreshCsrf(function() {
            doPost(url, data, function(res, status) {
                if (status === 403 || (res && res.code === 403)) {
                    refreshCsrf(function() { doPost(url, data, cb); });
                    return;
                }
                cb(res, status);
            });
        });
    }

    // 点赞
    window.articleLike = function() {
        var btn = document.getElementById('likeBtn');
        var label = document.getElementById('likeLabel');
        var countEl = document.getElementById('likeCount');
        var action = btn.classList.contains('liked-active') ? 'unlike' : 'like';
        post('/index.php?c=Article&a=like',
            {id: targetId, action: action, target: target, name: modelName},
            function(res) {
                if (res.success) {
                    if (action === 'like') {
                        btn.classList.add('liked-active');
                        label.textContent = '已点赞';
                    } else {
                        btn.classList.remove('liked-active');
                        label.textContent = '点赞';
                    }
                    if (res.count !== undefined) countEl.textContent = res.count;
                    toast(res.message || '操作成功', 'success');
                } else {
                    toast(res.message || '操作失败', 'warn');
                }
            });
    };

    // 收藏
    window.articleFavorite = function() {
        var btn = document.getElementById('favBtn');
        var label = document.getElementById('favLabel');
        var iconEl = document.getElementById('favIcon');
        var countEl = document.getElementById('favCount');
        var action = btn.classList.contains('fav-active') ? 'unfavorite' : 'favorite';
        post('/index.php?c=Article&a=favorite',
            {id: targetId, action: action, target: target, name: modelName},
            function(res) {
                if (res.success) {
                    if (action === 'favorite') {
                        btn.classList.add('fav-active');
                        label.textContent = '已收藏';
                        iconEl.innerHTML = '\u2605';
                    } else {
                        btn.classList.remove('fav-active');
                        label.textContent = '收藏';
                        iconEl.innerHTML = '\u2606';
                    }
                    if (res.count !== undefined) countEl.textContent = res.count;
                    toast(res.message || '操作成功', 'success');
                } else {
                    if (res.code === 401 && res.login_url) {
                        toast('请先登录后再收藏', 'warn');
                        setTimeout(function() { window.location.href = res.login_url; }, 1200);
                        return;
                    }
                    if (res.code === 403) {
                        toast(res.message || '您所在的用户组没有收藏权限', 'error');
                        return;
                    }
                    toast(res.message || '操作失败', 'warn');
                }
            });
    };

    // 分享
    window.articleShare = function() {
        var dialog = document.getElementById('shareDialog');
        var input = document.getElementById('shareLinkInput');
        var qrcodeEl = document.getElementById('shareQrcode');
        input.value = window.location.href;
        var qrUrl = 'https://api.qrserver.com/v1/create-qr-code/?size=160x160&data=' + encodeURIComponent(window.location.href);
        qrcodeEl.innerHTML = '<img src="' + qrUrl + '" alt="二维码" onerror="this.parentNode.innerHTML=\'\'">';
        dialog.style.display = 'block';
    };

    window.closeShare = function() {
        document.getElementById('shareDialog').style.display = 'none';
    };

    window.copyShareLink = function() {
        var input = document.getElementById('shareLinkInput');
        input.select();
        input.setSelectionRange(0, 99999);
        try {
            document.execCommand('copy');
            toast('链接已复制到剪贴板', 'success');
        } catch (e) {
            toast('复制失败，请手动选择复制', 'warn');
        }
    };

    window.shareWechat = function() {
        toast('请复制链接到微信中分享', 'success');
    };

    window.shareWeibo = function() {
        var url = 'https://service.weibo.com/share/share.php?url=' + encodeURIComponent(window.location.href) + '&title=' + encodeURIComponent(document.title);
        window.open(url, '_blank', 'width=615,height=505');
    };

    window.shareQQ = function() {
        var url = 'https://connect.qq.com/widget/shareqq/index.html?url=' + encodeURIComponent(window.location.href) + '&title=' + encodeURIComponent(document.title);
        window.open(url, '_blank', 'width=600,height=400');
    };

    window.refreshCaptcha = function() {
        var img = document.getElementById('commentCaptcha');
        if (img) img.src = '/captcha.php?name=comment&t=' + Date.now();
    };

    // 评论提交（拦截原生表单，改走 JSON 接口，避免向静态 .html POST）
    var form = document.getElementById('commentForm');
    if (form) {
        form.addEventListener('submit', function(e) {
            e.preventDefault();
            var data = {};
            var fd = new FormData(form);
            fd.forEach(function(v, k) { data[k] = v; });
            post('/index.php?c=Article&a=comment', data, function(res) {
                if (res.success) {
                    toast(res.message || '评论已提交', 'success');
                    form.reset();
                    window.refreshCaptcha();
                } else {
                    toast(res.message || '提交失败', 'error');
                    window.refreshCaptcha();
                }
            });
        });
    }

    // 点赞/收藏数 + 当前用户状态
    fetch('/index.php?c=Api&a=counts&' + query)
        .then(function(r) { return r.json(); })
        .then(function(data) {
            if (data.error) return;
            var likeCount = document.getElementById('likeCount');
            var favCount  = document.getElementById('favCount');
            var likeBtn   = document.getElementById('likeBtn');
            var favBtn    = document.getElementById('favBtn');
            var likeLabel = document.getElementById('likeLabel');
            var favLabel  = document.getElementById('favLabel');
            var favIcon   = document.getElementById('favIcon');
            if (likeCount) likeCount.textContent = data.likes;
            if (favCount)  favCount.textContent  = data.favorites;
            if (data.isLiked && likeBtn) {
                likeBtn.classList.add('liked-active');
                if (likeLabel) likeLabel.textContent = '已点赞';
            }
            if (data.isFavorited && favBtn) {
                favBtn.classList.add('fav-active');
                if (favLabel) favLabel.textContent = '已收藏';
                if (favIcon)  favIcon.innerHTML   = '\u2605';
            }
        })
        .catch(function() { /* 静默失败，保留骨架 */ });

    // 评论列表（静态页刷新最新评论）
    var commentBox = document.getElementById('commentList');
    if (commentBox) {
        fetch('/index.php?c=Api&a=comments&' + query + '&pageSize=50')
            .then(function(r) { return r.json(); })
            .then(function(data) {
                if (!data.error && data.html) {
                    commentBox.innerHTML = data.html;
                }
            })
            .catch(function() { /* 静默失败，保留骨架 */ });
    }
})();
