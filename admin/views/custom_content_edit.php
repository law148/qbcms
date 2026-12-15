<?php
/**
 * 自定义内容（内容片段）编辑视图 · v1.9.1 条目 5；v1.10.1 重排为「主编辑区 + 右侧固定栏」
 *
 * 与「自定义标签」并列的独立入口：不绑定数据源，后台只维护一段可随时修改的
 * HTML / 模板片段，前台用 {qbcms:custom name="标识"} 一行调用。
 *
 * 接收变量：
 * @var array|null $tag    标签数据（新增为 null）；失败回显时为数组
 * @var bool       $isEdit 是否编辑模式（兼容旧视图约定）
 * @var string     $error  错误信息
 * @var array      $admin  管理员信息
 */

$tag = $tag ?? null;
$isEdit = $isEdit ?? false;
$name = $tag['tag_name'] ?? '';
$cacheTime = (int)($tag['cache_time'] ?? 0);
$status = (int)($tag['status'] ?? 1);
$callCode = '{qbcms:custom name="' . ($name !== '' ? $name : '标识') . '"}';
?>

<style>
.cc-page { max-width: 1560px; }
.cc-head { display:flex;justify-content:space-between;align-items:flex-start;gap:24px;margin-bottom:18px;flex-wrap:wrap; }
.cc-head h2 { font-size:20px;color:#333;margin:0 0 6px;display:flex;align-items:center;gap:8px; }
.cc-head .cc-desc { font-size:13px;color:#8c8c8c;line-height:1.7;margin:0;max-width:860px; }
.cc-callcode { display:inline-flex;align-items:center;gap:8px;margin-top:10px;font-size:12px;color:#8c8c8c; }
.cc-callcode code { padding:3px 8px;background:#f5f7fa;border:1px solid #e6e8eb;border-radius:4px;color:#4A6CF7;font-family:Consolas,Monaco,monospace; }
.cc-callcode button { border:1px solid #ddd;background:#fff;border-radius:4px;padding:2px 8px;font-size:12px;color:#595959;cursor:pointer; }
.cc-callcode button:hover { border-color:#4A6CF7;color:#4A6CF7; }
.cc-actions { display:flex;gap:8px;flex-shrink:0;align-items:center;margin-left:auto; }

.cc-grid { display:grid;grid-template-columns:minmax(0,1fr) 520px;gap:20px;align-items:start; }
.cc-main, .cc-side { min-width:0; }
.cc-side { position:sticky;top:16px; }

.panel { background:#fff;border:1px solid #e8e8e8;border-radius:6px;margin-bottom:20px;overflow:hidden; }
.panel-header { padding:12px 20px;background:#fafafa;border-bottom:1px solid #e8e8e8;display:flex;justify-content:space-between;align-items:center;gap:12px; }
.panel-header h3 { font-size:15px;color:#333;margin:0; }
.panel-header .panel-tip { font-size:12px;color:#a6a6a6; }
.panel-body { padding:20px; }

.form-row { margin-bottom:16px; }
.form-row:last-child { margin-bottom:0; }
.form-label { display:block;margin-bottom:6px;font-size:13px;color:#555;font-weight:500; }
.form-row input[type="text"], .form-row input[type="number"], .form-row select, .form-row textarea {
    width:100%;padding:8px 12px;border:1px solid #ddd;border-radius:4px;font-size:14px;background:#fff;box-sizing:border-box;
}
.form-row input[readonly] { background:#f5f5f5;color:#8c8c8c; }
.form-hint { font-size:12px;color:#999;margin-top:4px;line-height:1.6; }
.form-hint code { color:#4A6CF7; }

#contentBox { font-family:Consolas,Monaco,monospace;font-size:13px;line-height:1.75;min-height:440px;resize:vertical;tab-size:4; }

.cc-tag-grid { display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px 18px;font-size:13px;line-height:1.7; }
.cc-tag-grid code { color:#4A6CF7;font-family:Consolas,Monaco,monospace; }
.cc-tag-grid .form-hint { margin-top:2px; }

.alert { padding:12px 16px;border-radius:4px;margin-bottom:18px;font-size:14px; }
.alert-error { background:#fff2f0;border:1px solid #ffccc7;color:#cf1322; }

.btn { padding:8px 16px;font-size:14px;border-radius:4px;cursor:pointer;text-decoration:none;display:inline-block;border:1px solid transparent;line-height:1.4; }
.btn-sm { padding:5px 12px;font-size:13px; }
.btn-primary { background:#4A6CF7;border-color:#4A6CF7;color:#fff; }
.btn-primary:hover { background:#3B5AEC; }
.btn-default { background:#fff;border-color:#ddd;color:#555; }
.btn-default:hover { border-color:#4A6CF7;color:#4A6CF7; }

/* 预览 */
.preview-state { font-size:12px;color:#999; }
.preview-state.is-error { color:#cf1322; }
#previewFrame { display:block;width:100%;height:400px;border:0;background:#fff;border-top:1px solid #f0f0f0; }
.preview-hint { padding:8px 16px 12px;font-size:12px;color:#999;line-height:1.6;border-top:1px solid #f0f0f0; }
.preview-toolbar { display:flex;gap:8px;align-items:center;padding:10px 16px;background:#fafafa;border-bottom:1px solid #f0f0f0; }
.preview-toolbar .cc-spacer { flex:1; }

.cc-pub-row { display:flex;gap:16px;align-items:flex-end;flex-wrap:wrap; }
.cc-pub-row .form-label { margin-bottom:4px; }

@media (max-width: 1100px) {
    .cc-grid { grid-template-columns: minmax(0,1fr); }
    .cc-side { position:static; }
    .cc-tag-grid { grid-template-columns: minmax(0,1fr); }
}
</style>

<div class="cc-page">
    <div class="cc-head">
        <div>
            <h2><?php echo $isEdit ? '编辑自定义内容' : '新建自定义内容'; ?></h2>
            <p class="cc-desc">片段不绑定数据源，保存的 HTML 直接输出到前台，适合广告位、公告、页脚介绍、活动说明等需要随时改的内容；片段内可直接写系统标签拼装效果组合（如「轮播＋栏目导航＋最新文章」）。</p>
            <div class="cc-callcode">
                前台调用：<code id="ccCallCode"><?php echo e($callCode); ?></code>
                <button type="button" id="btnCopyCall">复制</button>
            </div>
        </div>
        <div class="cc-actions">
            <a href="<?php echo admin_url('CustomTag', 'index'); ?>" class="btn btn-default btn-sm">返回列表</a>
            <button type="button" class="btn btn-default btn-sm" id="btnPreview">预览</button>
            <button type="submit" form="customContentForm" class="btn btn-primary btn-sm">保存</button>
        </div>
    </div>

    <?php if (!empty($error)): ?>
    <div class="alert alert-error"><strong><?php echo e($error); ?></strong></div>
    <?php endif; ?>

    <form method="post" action="<?php echo admin_url('CustomTag', 'store'); ?>" id="customContentForm">
        <input type="hidden" name="id" value="<?php echo (int)($tag['id'] ?? 0); ?>">
        <input type="hidden" name="data_source" value="html">

        <div class="cc-grid">
            <!-- 左：主编辑区 -->
            <div class="cc-main">
                <div class="panel">
                    <div class="panel-header"><h3>基础信息</h3></div>
                    <div class="panel-body">
                        <div class="form-row">
                            <label class="form-label">内容标识 <span style="color:#ff4d4f;">*</span></label>
                            <input type="text" name="tag_name" value="<?php echo e($name); ?>"
                                   placeholder="小写英文字母/数字/下划线，如 footer_intro、home_notice"
                                   <?php echo $tag ? 'readonly' : ''; ?>>
                            <div class="form-hint">前后台唯一，保存后作为前台引用标识，不建议再改。<?php echo $tag ? '' : '可参考：<code>footer_intro</code>、<code>home_notice</code>'; ?></div>
                        </div>
                        <div class="form-row">
                            <label class="form-label">说明</label>
                            <input type="text" name="tag_desc" value="<?php echo e($tag['tag_desc'] ?? ''); ?>" placeholder="一句话说明这段内容用在哪里，方便以后辨认">
                        </div>
                    </div>
                </div>

                <div class="panel">
                    <div class="panel-header">
                        <h3>内容 HTML</h3>
                        <span class="panel-tip">支持系统标签，保存后按标签规则渲染</span>
                    </div>
                    <div class="panel-body">
                        <div class="form-row">
                            <textarea name="tpl_content" id="contentBox"
                                      placeholder="&lt;div class=&quot;notice&quot;&gt;这里写要显示的内容，可含 HTML 与 {qbcms:...} 标签&lt;/div&gt;"
                                      ><?php echo e($tag['tpl_content'] ?? ''); ?></textarea>
                            <div class="form-hint">
                                可直接写 HTML；<strong style="color:#555;">片段内支持系统标签</strong>（<code>{qbcms:arclist}</code>、<code>{qbcms:catlist}</code>、<code>{qbcms:slider}</code>、站点变量 <code>{qbcms:site_name}</code> 等）。<br>
                                <code>{include:...}</code>、<code>{if}</code>、<code>{foreach}</code> 不能写进片段（保存时会提示）；片段互相嵌套最多 5 层，引用自身会被忽略。
                            </div>
                        </div>
                    </div>
                </div>

                <div class="panel">
                    <div class="panel-header">
                        <h3>标签速查</h3>
                        <span class="panel-tip">完整参数见 <a href="<?php echo admin_url('TagGuide', 'index'); ?>" target="_blank" style="color:#4A6CF7;">标签手册</a></span>
                    </div>
                    <div class="panel-body">
                        <div class="cc-tag-grid">
                            <div><code>{qbcms:arclist num="6" cid="1"}…{/qbcms:arclist}</code><div class="form-hint">文章列表，循环体内用 [field:title]/[field:image]/[field:url]</div></div>
                            <div><code>{qbcms:catlist pid="0"}…{/qbcms:catlist}</code><div class="form-hint">栏目列表，循环体内用 [field:name]/[field:url]</div></div>
                            <div><code>{qbcms:slider name="首页" id="1"}…{/qbcms:slider}</code><div class="form-hint">轮播，成对或单形式；循环体内用 [field:image]/[field:title]/[field:link]</div></div>
                            <div><code>{qbcms:linklist gid="1"}…{/qbcms:linklist}</code><div class="form-hint">友情链接，循环体内用 [field:name]/[field:url]</div></div>
                            <div><code>{qbcms:site_name}</code>、<code>{qbcms:contact_phone}</code><div class="form-hint">站点变量（单标签，无需闭合）</div></div>
                            <div><code>{qbcms:custom name="其他片段"}</code><div class="form-hint">引用其他片段（最多嵌套 5 层，不能引用自身）</div></div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- 右：预览 + 发布设置（滚动时保持可见） -->
            <aside class="cc-side">
                <div class="panel">
                    <div class="panel-header">
                        <h3>预览效果</h3>
                        <span id="previewState" class="preview-state">未预览</span>
                    </div>
                    <div class="panel-body" style="padding:0;">
                        <div class="preview-toolbar">
                            <button type="button" class="btn btn-default btn-sm" id="btnPreviewSide">刷新预览</button>
                            <span class="cc-spacer"></span>
                            <span style="font-size:12px;color:#a6a6a6;">沙箱预览</span>
                        </div>
                        <iframe id="previewFrame" sandbox="" title="内容预览"></iframe>
                        <div class="preview-hint">预览与保存后前台输出一致；预览环境不含栏目与文章数据，依赖数据的标签可能为空。</div>
                    </div>
                </div>

                <div class="panel">
                    <div class="panel-header"><h3>发布设置</h3></div>
                    <div class="panel-body">
                        <div class="cc-pub-row">
                            <div>
                                <label class="form-label">缓存时间（秒）</label>
                                <input type="number" name="cache_time" class="form-control" value="<?php echo $cacheTime; ?>" min="0" max="86400" style="width:120px;padding:6px 10px;border:1px solid #d9d9d9;border-radius:4px;">
                            </div>
                            <div>
                                <label class="form-label">状态</label>
                                <select name="status" class="form-control" style="width:120px;padding:6px 10px;border:1px solid #d9d9d9;border-radius:4px;background:#fff;">
                                    <option value="1" <?php echo $status === 1 ? 'selected' : ''; ?>>启用</option>
                                    <option value="0" <?php echo $status === 0 ? 'selected' : ''; ?>>停用</option>
                                </select>
                            </div>
                        </div>
                        <div class="form-hint" style="margin-top:10px;">0 = 不缓存；建议 0~600。保存会自动清除该片段与页面输出缓存；开启静态化时一并清空静态页，需到「HTML 静态页」重建。</div>
                        <div style="display:flex;gap:8px;margin-top:14px;">
                            <button type="submit" class="btn btn-primary" style="flex:1;">保存修改</button>
                            <button type="button" class="btn btn-default" id="btnPreviewBottom">预览</button>
                        </div>
                    </div>
                </div>

                <div class="panel">
                    <div class="panel-header"><h3>调用方式</h3></div>
                    <div class="panel-body">
                        <div class="form-hint" style="margin:0 0 8px;">在主题模板里写一行即可输出这一段内容：</div>
                        <code id="ccCallCodeBlock" style="display:block;padding:8px 10px;background:#f5f7fa;border:1px solid #e6e8eb;border-radius:4px;color:#4A6CF7;font-family:Consolas,Monaco,monospace;font-size:12px;word-break:break-all;"><?php echo e($callCode); ?></code>
                        <div class="form-hint">成对写法 <code>{qbcms:custom name="标识"}默认内容{/qbcms:custom}</code> 亦可用：片段有内容时以片段为准。</div>
                    </div>
                </div>
            </aside>
        </div>
    </form>
</div>

<script>
(function () {
    var box = document.getElementById('contentBox');
    var frame = document.getElementById('previewFrame');
    var state = document.getElementById('previewState');
    if (!box || !frame) { return; }

    var previewUrl = '<?php echo admin_url('TagGenerator', 'apiPreview'); ?>';
    var baseHref = '<?php echo e(SITE_URL !== '' ? SITE_URL : '/'); ?>';
    var lastKey = '';
    var seq = 0;

    function esc(s) {
        return String(s).replace(/[&<>"']/g, function (c) {
            return {'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c];
        });
    }
    function setState(text, isError) {
        if (!state) { return; }
        state.textContent = text;
        state.className = 'preview-state' + (isError ? ' is-error' : '');
    }
    function docWrap(inner) {
        return '<!doctype html><html><head><meta charset="utf-8">'
            + '<base href="' + baseHref + '">'
            + '<style>body{margin:14px;font:14px/1.7 system-ui,"Microsoft YaHei",sans-serif;color:#333}'
            + 'img{max-width:100%;height:auto}a{color:#4A6CF7}table{border-collapse:collapse}'
            + 'td,th{border:1px solid #ddd;padding:4px 8px}<\/style><\/head><body>'
            + inner + '<\/body><\/html>';
    }
    function keyOf(code) {
        var h = 0;
        for (var i = 0; i < code.length; i++) { h = (h * 31 + code.charCodeAt(i)) | 0; }
        return h + ':' + code.length;
    }
    function nowText() {
        var t = new Date();
        function p(n) { return ('0' + n).slice(-2); }
        return p(t.getHours()) + ':' + p(t.getMinutes()) + ':' + p(t.getSeconds());
    }

    function render(force) {
        var code = box.value || '';
        if (code.trim() === '') {
            frame.srcdoc = docWrap('<p style="color:#999">内容为空</p>');
            setState('内容为空');
            lastKey = '';
            return;
        }
        var key = keyOf(code);
        if (!force && key === lastKey) { return; }
        lastKey = key;
        var my = ++seq;
        setState('渲染中…');

        fetch(previewUrl, {
            method: 'POST',
            headers: {'Content-Type': 'application/x-www-form-urlencoded'},
            body: 'c=TagGenerator&a=apiPreview&code=' + encodeURIComponent(code)
        }).then(function (res) {
            return res.json();
        }).then(function (data) {
            if (my !== seq) { return; }   // 只采用最后一次请求的结果，避免乱序覆盖
            if (data && data.error) {
                frame.srcdoc = docWrap('<p style="color:#cf1322">' + esc(data.error) + '</p>');
                setState('渲染失败', true);
                return;
            }
            frame.srcdoc = docWrap((data && data.html) ? data.html : '<p style="color:#999">无输出内容</p>');
            setState('已渲染 ' + nowText());
        }).catch(function () {
            if (my !== seq) { return; }
            frame.srcdoc = docWrap('<p style="color:#cf1322">预览请求失败，请刷新页面后重试</p>');
            setState('请求失败', true);
        });
    }

    ['btnPreview', 'btnPreviewSide', 'btnPreviewBottom'].forEach(function (id) {
        var b = document.getElementById(id);
        if (b) { b.addEventListener('click', function () { render(true); }); }
    });

    // 编辑已有内容时先渲染一次，打开页面即可看到当前效果
    if (box.value.trim() !== '') { render(true); }

    // Tab 键插入 4 个空格，便于缩进片段代码
    box.addEventListener('keydown', function (e) {
        if (e.key === 'Tab') {
            e.preventDefault();
            var s = box.selectionStart, en = box.selectionEnd;
            box.value = box.value.slice(0, s) + '    ' + box.value.slice(en);
            box.selectionStart = box.selectionEnd = s + 4;
        }
    });

// 调用代码跟随「内容标识」实时变化：输入什么标识，两处代码就显示什么
    var callCode = document.getElementById('ccCallCode');
    var callCodeBlock = document.getElementById('ccCallCodeBlock');
    var nameInput = document.querySelector('input[name="tag_name"]');
    function syncCallCode() {
        var n = nameInput ? (nameInput.value || '').trim() : '';
        var code = '{qbcms:custom name="' + (n !== '' ? n : '标识') + '"}';
        if (callCode) { callCode.textContent = code; }
        if (callCodeBlock) { callCodeBlock.textContent = code; }
    }
    if (nameInput) {
        nameInput.addEventListener('input', syncCallCode);
    }
    syncCallCode();

    // 复制调用代码
    var copyBtn = document.getElementById('btnCopyCall');
    if (copyBtn && callCode) {
        copyBtn.addEventListener('click', function () {
            var text = callCode.textContent;
            function done() { copyBtn.textContent = '已复制'; setTimeout(function () { copyBtn.textContent = '复制'; }, 1500); }
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(text).then(done);
            } else {
                var ta = document.createElement('textarea');
                ta.value = text; document.body.appendChild(ta); ta.select();
                try { document.execCommand('copy'); done(); } catch (err) {}
                document.body.removeChild(ta);
            }
        });
    }
})();
</script>