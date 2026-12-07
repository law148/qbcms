// ===== 文章详情页专有脚本：静态页正文注入 + 浏览量刷新 =====
// 点赞/收藏/分享/评论等公共交互由 /static/detail/detail.js 承担
(function() {
    var articleId = parseInt(document.getElementById('articleActions')?.getAttribute('data-article-id')) || 0;
    if (!articleId) return;

    // 文章正文（含会员权限校验）与浏览量刷新
    var contentEl = document.getElementById('articleContent');
    if (contentEl && contentEl.dataset.memberOnly === '1') {
        fetch('/index.php?c=Api&a=articleContent&id=' + articleId)
            .then(function(r) { return r.json(); })
            .then(function(data) {
                if (data.error) {
                    if (data.need_login) {
                        contentEl.innerHTML = '<div class="member-tip">'
                            + '<p>本文仅向指定会员开放：请先 <a href="/member/login">登录</a>；若已登录仍无法查看，说明当前账号角色不在允许范围内，请联系管理员。</p>'
                            + '</div>';
                    } else if (data.need_role) {
                        contentEl.innerHTML = '<div class="member-tip">'
                            + '<p>当前会员角色暂不可查看本文，如需查看请联系管理员。</p>'
                            + '</div>';
                    } else {
                        contentEl.innerHTML = '<p>' + (data.error || '加载失败') + '</p>';
                    }
                    return;
                }
                contentEl.innerHTML = data.content;
                // 同步更新浏览量
                var hitEl = document.getElementById('articleHits');
                if (hitEl && data.hits) hitEl.textContent = data.hits;
            })
            .catch(function() {
                contentEl.innerHTML = '<p>网络错误，请刷新页面重试</p>';
            });
    } else {
        // 公开文章：只需更新浏览量
        fetch('/index.php?c=Api&a=hit&id=' + articleId)
            .then(function(r) { return r.json(); })
            .then(function(data) {
                var hitEl = document.getElementById('articleHits');
                if (hitEl && data.hits) hitEl.textContent = data.hits;
            });
    }
})();
