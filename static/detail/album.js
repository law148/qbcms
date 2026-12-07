// ===== 相册模型前端脚本：照片墙 + 大图模式（灯箱）+ 列表张数/封面兜底 =====
// 说明：照片与说明存于图集字段 JSON（data-items），兼容旧的「逗号图集 + 换行说明」按序配对。
//      详情页点击任意照片进入大图模式：图内左右箭头、键盘 ←/→ 浏览，Esc 关闭，触屏可左右滑。
(function () {
    function esc(v) {
        return String(v === null || v === undefined ? '' : v)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    }

    function splitPhotos(raw) {
        return String(raw || '').split(',').map(function (s) { return s.trim(); })
            .filter(function (s) { return s && s !== 'null'; });
    }

    function splitCaptions(raw) {
        return String(raw || '').replace(/\r/g, '').split('\n').map(function (s) { return s.trim(); });
    }

    // 优先读 data-items（每图一项的 JSON），否则回退旧的「逗号图集 + 换行说明」按序配对
    function parseItems(el) {
        var raw = el.getAttribute('data-items');
        if (raw) {
            try {
                var arr = JSON.parse(raw);
                if (Array.isArray(arr)) {
                    return arr.map(function (it) {
                        return {
                            image: String((it && it.image) || '').trim(),
                            caption: String((it && it.caption) || '')
                        };
                    }).filter(function (it) { return it.image !== ''; });
                }
            } catch (e) { /* 旧格式或损坏时回退 */ }
        }
        var photos = splitPhotos(el.getAttribute('data-gallery'));
        var caps = splitCaptions(el.getAttribute('data-captions'));
        return photos.map(function (u, i) { return { image: u, caption: caps[i] || '' }; });
    }

    // ===== 大图模式（灯箱）=====
    var lb = null;          // 灯箱根节点
    var lbItems = [];       // 当前相册的图片项
    var lbIndex = 0;        // 当前序号
    var lastFocus = null;   // 关闭后恢复焦点

    function ensureLightbox() {
        if (lb) { return lb; }
        lb = document.createElement('div');
        lb.id = 'albumLightbox';
        lb.className = 'album-lightbox';
        lb.setAttribute('role', 'dialog');
        lb.setAttribute('aria-modal', 'true');
        lb.setAttribute('aria-label', '相册大图浏览');
        lb.innerHTML =
            '<button type="button" class="al-btn al-close" aria-label="关闭">&times;</button>' +
            '<button type="button" class="al-btn al-prev" aria-label="上一张">&lsaquo;</button>' +
            '<div class="al-stage"><img class="al-img" alt=""></div>' +
            '<button type="button" class="al-btn al-next" aria-label="下一张">&rsaquo;</button>' +
            '<div class="al-bar"><span class="al-count"></span><span class="al-caption"></span></div>';
        document.body.appendChild(lb);

        lb.querySelector('.al-close').addEventListener('click', closeLightbox);
        lb.querySelector('.al-prev').addEventListener('click', function () { goLightbox(lbIndex - 1); });
        lb.querySelector('.al-next').addEventListener('click', function () { goLightbox(lbIndex + 1); });
        // 点击空白处（遮罩/舞台）关闭，点图片本身不关闭
        lb.addEventListener('click', function (e) {
            if (e.target === lb || (e.target.classList && e.target.classList.contains('al-stage'))) {
                closeLightbox();
            }
        });
        // 触屏左右滑
        var touchX = null;
        lb.addEventListener('touchstart', function (e) {
            if (e.touches && e.touches.length === 1) { touchX = e.touches[0].clientX; }
        }, { passive: true });
        lb.addEventListener('touchend', function (e) {
            if (touchX === null || !e.changedTouches || !e.changedTouches.length) { return; }
            var dx = e.changedTouches[0].clientX - touchX;
            touchX = null;
            if (Math.abs(dx) > 40) { goLightbox(lbIndex + (dx < 0 ? 1 : -1)); }
        }, { passive: true });
        // 键盘：←/→ 浏览，Esc 关闭
        document.addEventListener('keydown', function (e) {
            if (!lb || !lb.classList.contains('is-open')) { return; }
            if (e.key === 'Escape') { closeLightbox(); }
            else if (e.key === 'ArrowLeft') { goLightbox(lbIndex - 1); }
            else if (e.key === 'ArrowRight') { goLightbox(lbIndex + 1); }
        });
        return lb;
    }

    function renderLightbox() {
        if (!lb || !lbItems.length) { return; }
        var it = lbItems[lbIndex];
        var img = lb.querySelector('.al-img');
        img.src = it.image;
        img.alt = it.caption || '相册照片';
        lb.querySelector('.al-count').textContent = (lbIndex + 1) + ' / ' + lbItems.length;
        var cap = lb.querySelector('.al-caption');
        cap.textContent = it.caption || '';
        cap.style.display = it.caption ? '' : 'none';
        // 预加载相邻两张，切换更顺
        [-1, 1].forEach(function (d) {
            var j = (lbIndex + d + lbItems.length) % lbItems.length;
            if (lbItems[j] && lbItems[j].image && j !== lbIndex) {
                var pre = new Image();
                pre.src = lbItems[j].image;
            }
        });
    }

    function goLightbox(i) {
        if (!lbItems.length) { return; }
        lbIndex = (i + lbItems.length) % lbItems.length;
        renderLightbox();
    }

    function openLightbox(items, index) {
        if (!items || !items.length) { return; }
        lbItems = items;
        lbIndex = Math.max(0, Math.min(index || 0, items.length - 1));
        lastFocus = document.activeElement;
        ensureLightbox();
        renderLightbox();
        lb.classList.add('is-open');
        document.documentElement.style.overflow = 'hidden';
        var closeBtn = lb.querySelector('.al-close');
        if (closeBtn && closeBtn.focus) { closeBtn.focus(); }
    }

    function closeLightbox() {
        if (!lb) { return; }
        lb.classList.remove('is-open');
        document.documentElement.style.overflow = '';
        if (lastFocus && lastFocus.focus) { lastFocus.focus(); }
    }

    // 供其它主题的内联相册脚本调用：window.qbAlbumLightbox.open(items, index)
    window.qbAlbumLightbox = { open: openLightbox, close: closeLightbox };

    // ---- 详情页：照片墙 + 每图说明 + 点击进入大图 ----
    var box = document.getElementById('albumPhotos');
    if (box) {
        var items = parseItems(box);
        var html = '';
        for (var i = 0; i < items.length; i++) {
            var url = items[i].image;
            var cap = items[i].caption || '';
            html += '<figure class="album-figure">'
                + '<a class="album-figure-link" href="' + esc(url) + '" data-index="' + i + '" target="_blank" rel="noopener">'
                + '<img src="' + esc(url) + '" alt="' + esc(cap || '相册照片') + '" loading="lazy">'
                + '</a>'
                + '<figcaption class="album-caption' + (cap ? '' : ' album-caption-empty') + '">'
                + (cap ? esc(cap) : '（未填写说明）')
                + '</figcaption>'
                + '</figure>';
        }
        box.innerHTML = html;

        // 点击照片：打开大图（保留 href，无脚本时仍可直链查看原图）
        box.addEventListener('click', function (e) {
            var a = e.target.closest ? e.target.closest('.album-figure-link') : null;
            if (!a) { return; }
            var idx = parseInt(a.getAttribute('data-index'), 10);
            if (isNaN(idx)) { return; }
            e.preventDefault();
            openLightbox(items, idx);
        });

        var emptyEl = document.getElementById('albumEmpty');
        if (emptyEl) { emptyEl.style.display = items.length ? 'none' : 'block'; }
        var countEl = document.getElementById('albumCount');
        if (countEl) { countEl.textContent = String(items.length); }
    }

    // ---- 列表页：张数徽标 + 未设封面时用第一张照片兜底 ----
    var cards = document.querySelectorAll('.album-card');
    for (var c = 0; c < cards.length; c++) {
        var card = cards[c];
        var cardItems = parseItems(card);
        var badge = card.querySelector('.album-card-count');
        if (badge) { badge.textContent = cardItems.length + ' 张'; }

        var cover = card.querySelector('.album-card-cover');
        if (cover && !cover.querySelector('img') && cardItems.length) {
            var img = document.createElement('img');
            img.src = cardItems[0].image;
            img.alt = '';
            img.loading = 'lazy';
            cover.insertBefore(img, cover.firstChild);
        }
    }
})();