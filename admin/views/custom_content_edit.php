<?php
/**
 * 自定义内容（内容片段）编辑视图 · v1.9.1 条目 5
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

<div class="page-header">
    <div class="page-header-left">
        <h2><?php echo $isEdit ? '编辑自定义内容' : '新建自定义内容'; ?></h2>
        <p class="page-desc">内容片段不绑定数据源，后台保存的 HTML 会原样输出到前台，适合广告位、公告、页脚介绍、活动说明等需要随时修改的固定内容。</p>
    </div>
    <div class="page-header-right">
        <a href="<?php echo admin_url('CustomTag', 'index'); ?>" class="btn btn-default">返回列表</a>
    </div>
</div>

<?php if (!empty($error)): ?>
<div class="alert alert-error"><strong><?php echo e($error); ?></strong></div>
<?php endif; ?>

<form method="post" action="<?php echo admin_url('CustomTag', 'store'); ?>" id="customContentForm">
    <input type="hidden" name="id" value="<?php echo (int)($tag['id'] ?? 0); ?>">
    <input type="hidden" name="data_source" value="html">

    <div class="panel">
        <div class="panel-header"><h3>基础信息</h3></div>
        <div class="panel-body">
            <div class="form-row">
                <label class="form-label">内容标识 <span style="color:#ff4d4f;">*</span></label>
                <input type="text" name="tag_name" value="<?php echo e($name); ?>"
                       placeholder="小写英文字母/数字/下划线，如 footer_intro、home_notice"
                       style="<?php echo $tag ? 'background:#f5f5f5;' : ''; ?>">
                <div class="form-hint">前后台唯一，保存后作为前台引用标识，不建议再改。当前调用代码：<code><?php echo e($callCode); ?></code></div>
            </div>
            <div class="form-row">
                <label class="form-label">说明</label>
                <input type="text" name="tag_desc" value="<?php echo e($tag['tag_desc'] ?? ''); ?>" placeholder="一句话说明这段内容用在哪里">
            </div>
        </div>
    </div>

    <div class="panel">
        <div class="panel-header"><h3>内容</h3></div>
        <div class="panel-body">
            <div class="form-row">
                <label class="form-label">内容 HTML</label>
                <textarea name="tpl_content" id="contentBox" rows="18" style="font-family:Consolas,Monaco,monospace;"
                          placeholder="&lt;div class=&quot;notice&quot;&gt;这里写要显示的内容，可含 HTML&lt;/div&gt;"
                          ><?php echo e($tag['tpl_content'] ?? ''); ?></textarea>
                <div class="form-hint">
                    直接写 HTML 即可，保存后前台原样输出。可用站点变量 <code>{qbcms:site_name}</code>、<code>{qbcms:contact_phone}</code>、<code>{qbcms:site_email}</code> 等；
                    需要接数据时请改用「自定义标签」。本版不支持在片段内嵌套 {qbcms:...} 块标签。
                </div>
            </div>
        </div>
    </div>

    <!-- 预览结果：默认隐藏，点底部「预览」后展开，看完整效果合适再保存 -->
    <div class="panel" id="previewPanel" style="display:none;">
        <div class="panel-header" style="display:flex;justify-content:space-between;align-items:center;">
            <h3>预览效果</h3>
            <span id="previewState" class="preview-state">未预览</span>
        </div>
        <div class="panel-body" style="padding:0;">
            <iframe id="previewFrame" sandbox="" title="内容预览"></iframe>
            <div class="preview-hint">预览即片段内容本身的渲染结果，与保存后前台输出一致；预览环境不含栏目与文章数据。</div>
        </div>
    </div>

    <div class="panel">
        <div class="panel-header"><h3>缓存与状态</h3></div>
        <div class="panel-body">
            <div style="display:flex;gap:20px;flex-wrap:wrap;align-items:flex-end;">
                <div class="form-group-box">
                    <label class="form-label">缓存时间（秒）</label>
                    <input type="number" name="cache_time" class="form-control" value="<?php echo $cacheTime; ?>" min="0" max="86400" style="width:120px;">
                    <div class="form-hint">0 = 不缓存；建议 0~600。修改内容保存时会自动清除该片段缓存。</div>
                </div>
                <div class="form-group-box">
                    <label class="form-label">状态</label>
                    <select name="status" class="form-control" style="max-width:120px;">
                        <option value="1" <?php echo $status === 1 ? 'selected' : ''; ?>>启用</option>
                        <option value="0" <?php echo $status === 0 ? 'selected' : ''; ?>>停用</option>
                    </select>
                </div>
                <div style="flex:1;"></div>
                <div style="display:flex;gap:8px;">
                    <button type="button" class="btn btn-default" id="btnPreview">预览</button>
                    <button type="submit" class="btn btn-primary">保存</button>
                </div>
            </div>
        </div>
    </div>
</form>

<style>
.page-header { display:flex;justify-content:space-between;align-items:center;margin-bottom:20px; }
.page-header h2 { font-size:20px;color:#333;margin-bottom:4px; }
.page-header .page-desc { font-size:13px;color:#999;max-width:720px;line-height:1.7; }
.page-header-right { display:flex;gap:8px; }

.alert { padding:12px 16px;border-radius:4px;margin-bottom:20px;font-size:14px; }
.alert-error { background:#fff2f0;border:1px solid #ffccc7;color:#cf1322; }

.panel { background:#fff;border:1px solid #e8e8e8;border-radius:6px;margin-bottom:20px;overflow:hidden; }
.panel-header { padding:12px 20px;background:#fafafa;border-bottom:1px solid #e8e8e8; }
.panel-header h3 { font-size:15px;color:#333;margin:0; }
.panel-body { padding:20px; }

.form-row { margin-bottom:16px; }
.form-label { display:block;margin-bottom:6px;font-size:13px;color:#555;font-weight:500; }
.form-row input[type="text"], .form-row input[type="number"], .form-row select,
.form-row textarea {
    width:100%;padding:8px 12px;border:1px solid #ddd;border-radius:4px;font-size:14px;background:#fff;
}
.form-row textarea { line-height:1.7; }
.form-hint { font-size:12px;color:#999;margin-top:4px;line-height:1.6; }

.form-control {
    padding:6px 10px;border:1px solid #d9d9d9;border-radius:4px;font-size:14px;background:#fff;color:#333;
}
.form-control:focus { outline:none;border-color:#4A6CF7;box-shadow:0 0 0 2px rgba(74,108,247,0.15); }
.form-group-box { border:1px solid #e8e8e8;border-radius:6px;padding:14px 16px;background:#fafbfc; }
.form-group-box .form-label { margin-top:0; }
.form-group-box .form-control { background:#fff; }

.btn { padding:8px 16px;font-size:14px;border-radius:4px;cursor:pointer;text-decoration:none;display:inline-block;border:1px solid transparent; }
.btn-primary { background:#4A6CF7;border-color:#4A6CF7;color:#fff; }
.btn-primary:hover { background:#3B5AEC; }
.btn-default { background:#fff;border-color:#ddd;color:#555; }
.btn-default:hover { border-color:#4A6CF7;color:#4A6CF7; }

/* ===== 预览 ===== */
.preview-state { font-size:12px;color:#999; }
.preview-state.is-error { color:#cf1322; }
#previewFrame { display:block;width:100%;height:460px;border:0;background:#fff; }
.preview-hint { padding:8px 20px 14px;font-size:12px;color:#999;line-height:1.6;border-top:1px solid #f0f0f0; }
</style>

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

    // 只有点「预览」才渲染：写完内容 → 看完整效果 → 合适再点保存
    var btnPreview = document.getElementById('btnPreview');
    var panel = document.getElementById('previewPanel');
    if (btnPreview && panel) {
        btnPreview.addEventListener('click', function () {
            panel.style.display = 'block';
            render(true);
            if (typeof panel.scrollIntoView === 'function') {
                panel.scrollIntoView({behavior: 'smooth', block: 'start'});
            }
        });
    }
})();
</script>