<?php
/**
 * @var array  $files          页面/元数据缓存文件列表（含域名、大小、时间）
 * @var int    $totalCount     页面 + 元数据缓存文件数
 * @var string $totalSize      页面 + 元数据缓存总大小
 * @var array  $domains        分域统计（tpl/slider/tag/registry）
 * @var array  $staticSummary  静态页面产物概览（count/size）
 * @var string $cacheDir
 * @var array  $admin
 */
?>

<div class="page-header">
    <h2><span class="icon">&#128194;</span> 缓存管理</h2>
</div>

<!-- 缓存概览卡片 -->
<div class="stat-grid" style="margin-bottom:24px;">
    <div class="stat-card">
        <div class="stat-label">缓存文件数</div>
        <div class="stat-value"><?php echo $totalCount; ?></div>
    </div>
    <div class="stat-card">
        <div class="stat-label">总大小</div>
        <div class="stat-value"><?php echo e($totalSize); ?></div>
    </div>
    <div class="stat-card">
        <div class="stat-label">静态页面产物</div>
        <div class="stat-value"><?php echo (int)$staticSummary['count']; ?><span style="font-size:13px;font-weight:400;color:#888;margin-left:4px;"><?php echo e($staticSummary['size']); ?></span></div>
    </div>
    <div class="stat-card">
        <div class="stat-label">缓存目录</div>
        <div class="stat-value" style="font-size:13px;word-break:break-all;"><?php echo e($cacheDir); ?></div>
    </div>
</div>

<!-- 分域统计 -->
<?php if (!empty($domains)): ?>
<div class="panel" style="margin-bottom:24px;">
    <div class="panel-header">
        <h3>缓存域统计</h3>
    </div>
    <div class="panel-body">
        <table class="data-table">
            <thead>
                <tr>
                    <th>缓存域</th>
                    <th>文件数</th>
                    <th>大小</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($domains as $key => $d): ?>
                    <tr>
                        <td><?php echo e($d['label']); ?> <span style="color:#999;font-size:12px;">(<?php echo e($key); ?>)</span></td>
                        <td><?php echo (int)$d['count']; ?></td>
                        <td><?php echo e($d['size']); ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php endif; ?>

<!-- 操作栏 -->
<div class="panel" style="margin-bottom:24px;">
    <div class="panel-body" style="display:flex;align-items:center;gap:16px;flex-wrap:wrap;">
        <button type="button" class="btn btn-primary" id="cache-clear-all-btn" onclick="clearAllCache()">
            <span style="margin-right:4px;">&#128465;</span> 清除全部缓存
        </button>
        <label style="font-size:13px;color:#666;display:flex;align-items:center;gap:6px;">
            <input type="checkbox" id="cache-include-static"> 同时清除静态页面产物（慎用：会造成全站退回动态渲染）
        </label>
        <span id="cache-clear-msg" style="font-size:13px;color:#888;"></span>
    </div>
</div>

<!-- 缓存文件列表 -->
<div class="panel">
    <div class="panel-header">
        <h3>缓存文件列表</h3>
    </div>
    <div class="panel-body">
        <?php if (empty($files)): ?>
            <div class="empty-hint" style="text-align:center;padding:48px 0;color:#888;">
                <p style="font-size:16px;margin:0;">暂无缓存文件</p>
                <p style="font-size:13px;margin:8px 0 0;">缓存目录：<?php echo e($cacheDir); ?></p>
            </div>
        <?php else: ?>
            <table class="data-table">
                <thead>
                    <tr>
                        <th>文件名</th>
                        <th>大小</th>
                        <th>修改时间</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($files as $f): ?>
                        <tr>
                            <td><?php echo e($f['name']); ?></td>
                            <td><?php echo e($f['size']); ?></td>
                            <td><?php echo e($f['mtime']); ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>
</div>

<script>
function clearAllCache() {
    var btn = document.getElementById('cache-clear-all-btn');
    var msg = document.getElementById('cache-clear-msg');
    var staticBox = document.getElementById('cache-include-static');
    if (btn.disabled) return;
    var includeStatic = !!(staticBox && staticBox.checked);
    var tipText = includeStatic
        ? '确定要清除全部缓存并清空静态页面产物吗？（页面输出缓存、轮播数据缓存、标签片段缓存、模型注册表缓存、静态页面产物）'
        : '确定要清除全部缓存文件吗？（页面输出缓存、轮播数据缓存、标签片段缓存、模型注册表缓存）';
    if (!confirm(tipText)) return;

    btn.disabled = true;
    msg.textContent = '清除中…';

    var xhr = new XMLHttpRequest();
    xhr.open('POST', '<?php echo admin_url("Cache", "clear"); ?>', true);
    xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
    xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');
    xhr.onreadystatechange = function() {
        if (xhr.readyState === 4) {
            btn.disabled = false;
            if (xhr.status === 200) {
                try {
                    var res = JSON.parse(xhr.responseText);
                    if (res.success) {
                        msg.textContent = res.message + '（' + res.cleared + ' 个文件）';
                        // 刷新页面更新列表
                        setTimeout(function() {
                            window.location.reload();
                        }, 800);
                    } else {
                        msg.textContent = res.message || '清除失败';
                    }
                } catch (e) {
                    msg.textContent = '响应异常';
                }
            } else if (xhr.status === 401 || xhr.status === 403) {
                msg.textContent = '未登录或无权限';
            } else {
                msg.textContent = '请求失败 (' + xhr.status + ')';
            }
        }
    };
    xhr.send(includeStatic ? 'include_static=1' : '');
}
</script>
