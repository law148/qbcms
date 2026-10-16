<?php
/**
 * 模板编辑视图
 *
 * @var string $file        相对路径
 * @var string $theme       主题名
 * @var string $content     文件内容
 * @var array  $backups     备份列表
 * @var array  $warnings    预检警告
 * @var array  $admin       当前管理员信息
 */
?>

<div class="page-header" style="display:flex;align-items:center;justify-content:space-between;">
    <div>
        <h2><span class="icon">&#9998;</span> 编辑模板</h2>
        <p class="page-desc"><?php echo ($theme === '__member__' ? '公共会员模板' : e($theme)) . '/' . e($file); ?></p>
    </div>
    <a href="<?php echo admin_url('Template', 'index', ['theme' => $theme]); ?>" class="btn btn-secondary">返回目录</a>
</div>

<?php if (!empty($warnings)): ?>
<div class="alert" style="background:#fef3c7;border:1px solid #f59e0b;color:#92400e;margin-bottom:16px;">
    <strong>警告：</strong>
    <ul style="margin:4px 0 0 16px;padding:0;">
        <?php foreach ($warnings as $w): ?>
            <li><?php echo e($w); ?></li>
        <?php endforeach; ?>
    </ul>
</div>
<?php endif; ?>

<div id="save-msg" style="margin-bottom:12px;font-size:14px;"></div>

<!-- 编辑区 -->
<div class="panel" style="margin-bottom:16px;">
    <div class="panel-header" style="display:flex;align-items:center;justify-content:space-between;">
        <h3>代码编辑</h3>
        <div style="display:flex;gap:8px;">
            <a href="<?php echo admin_url('Template', 'preview', ['theme' => $theme, 'file' => $file]); ?>" target="_blank" class="btn btn-sm btn-outline">预览</a>
            <button type="button" class="btn btn-sm btn-primary" onclick="doSave()">保存</button>
        </div>
    </div>
    <div class="panel-body" style="padding:0;">
        <textarea id="editor" style="width:100%;min-height:520px;font-family:'SF Mono',Monaco,monospace;font-size:13px;line-height:1.6;border:none;outline:none;padding:16px;resize:vertical;box-sizing:border-box;background:#0f172a;color:#e2e8f0;" spellcheck="false"><?php echo e($content); ?></textarea>
    </div>
</div>

<!-- 备份列表 -->
<div class="panel">
    <div class="panel-header">
        <h3>历史备份（最近 <?php echo count($backups); ?> 个，最多保留 20 个）</h3>
    </div>
    <div class="panel-body">
        <?php if (empty($backups)): ?>
            <p style="color:#64748b;font-size:13px;">暂无备份，保存后将自动创建。</p>
        <?php else: ?>
            <table class="data-table">
                <thead>
                    <tr>
                        <th>备份文件名</th>
                        <th style="width:140px;">备份时间</th>
                        <th style="width:80px;">大小</th>
                        <th style="width:100px;">操作</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($backups as $b): ?>
                        <tr>
                            <td><code><?php echo e($b['name']); ?></code></td>
                            <td><?php echo e($b['time']); ?></td>
                            <td><?php echo e($b['size']); ?></td>
                            <td>
                                <button type="button" class="btn btn-sm btn-danger" onclick="doRestore('<?php echo e(addslashes($b['name'])); ?>')">恢复</button>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>
</div>

<script>
function doSave() {
    var btn = document.querySelector('.btn-primary');
    var msg = document.getElementById('save-msg');
    var content = document.getElementById('editor').value;

    btn.disabled = true;
    btn.textContent = '保存中...';
    msg.innerHTML = '<span style="color:#64748b;">正在校验并保存...</span>';

    var xhr = new XMLHttpRequest();
    xhr.open('POST', '<?php echo admin_url("Template", "edit", ["theme" => $theme, "file" => $file]); ?>', true);
    xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');
    xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
    xhr.onreadystatechange = function() {
        if (xhr.readyState === 4) {
            btn.disabled = false;
            btn.textContent = '保存';
            try {
                var res = JSON.parse(xhr.responseText);
                if (res.success) {
                    msg.innerHTML = '<span style="color:#16a34a;">&#10003; ' + res.message + '</span>';
                    setTimeout(function() { location.reload(); }, 800);
                } else {
                    msg.innerHTML = '<span style="color:#dc2626;">&#10007; ' + res.message + '</span>';
                }
            } catch(e) {
                msg.innerHTML = '<span style="color:#dc2626;">&#10007; 请求失败</span>';
            }
        }
    };
    xhr.send('content=' + encodeURIComponent(content) + '&_token=<?php echo csrf_token(); ?>');
}

function doRestore(backupName) {
    if (!confirm('确认恢复到备份版本「' + backupName + '」？\n当前内容将被覆盖，并已自动创建新备份。')) return;

    var xhr = new XMLHttpRequest();
    xhr.open('POST', '<?php echo admin_url("Template", "restore"); ?>', true);
    xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');
    xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
    xhr.onreadystatechange = function() {
        if (xhr.readyState === 4) {
            try {
                var res = JSON.parse(xhr.responseText);
                if (res.success) {
                    alert('&#10003; ' + res.message);
                    location.reload();
                } else {
                    alert('&#10007; ' + res.message);
                }
            } catch(e) {
                alert('&#10007; 请求失败');
            }
        }
    };
    xhr.send('file=<?php echo urlencode($file); ?>&theme=<?php echo urlencode($theme); ?>&backup=' + encodeURIComponent(backupName) + '&_token=<?php echo csrf_token(); ?>');
}

// Tab 键支持
document.getElementById('editor').addEventListener('keydown', function(e) {
    if (e.key === 'Tab') {
        e.preventDefault();
        var start = this.selectionStart;
        var end = this.selectionEnd;
        this.value = this.value.substring(0, start) + '    ' + this.value.substring(end);
        this.selectionStart = this.selectionEnd = start + 4;
    }
});
</script>
