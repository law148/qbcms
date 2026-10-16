<?php
/**
 * 数据库备份管理视图（支持 SQLite / MySQL）
 *
 * @var array  $backups     备份文件列表
 * @var array  $dbInfo      数据库信息（含 type / size / host / port 等）
 * @var string $dbType      当前数据库类型 sqlite / mysql
 * @var string $backupDir   备份目录
 * @var array  $admin       当前管理员信息
 */
?>

<div class="page-header">
    <h2>数据库备份</h2>
    <p class="page-desc">
        <?php if ($dbType === 'sqlite'): ?>
            备份和恢复 SQLite 数据库文件。建议在进行重大操作前先创建备份。
        <?php else: ?>
            使用 mysqldump 备份 MySQL 数据库，使用 mysql 客户端恢复。建议在进行重大操作前先创建备份。
        <?php endif; ?>
    </p>
</div>

<div class="panel">
    <div class="panel-header">
        <h3>数据库信息</h3>
    </div>
    <div class="panel-body">
        <table class="data-table" style="max-width: 600px;">
            <tr>
                <td style="width: 120px; color: #64748b;">数据库类型</td>
                <td><?php echo e(strtoupper($dbType)); ?></td>
            </tr>
            <?php if ($dbType === 'sqlite'): ?>
                <tr>
                    <td style="color: #64748b;">数据库文件</td>
                    <td><code><?php echo e($dbInfo['name'] ?? ''); ?></code></td>
                </tr>
                <tr>
                    <td style="color: #64748b;">当前大小</td>
                    <td><?php echo e($dbInfo['size'] ?? '未知'); ?></td>
                </tr>
            <?php else: ?>
                <tr>
                    <td style="color: #64748b;">主机:端口</td>
                    <td><?php echo e(($dbInfo['host'] ?? '') . ':' . ($dbInfo['port'] ?? '3306')); ?></td>
                </tr>
                <tr>
                    <td style="color: #64748b;">数据库名</td>
                    <td><code><?php echo e($dbInfo['dbname'] ?? ''); ?></code></td>
                </tr>
                <tr>
                    <td style="color: #64748b;">字符集</td>
                    <td><?php echo e($dbInfo['charset'] ?? 'utf8mb4'); ?></td>
                </tr>
                <tr>
                    <td style="color: #64748b;">用户名</td>
                    <td><?php echo e($dbInfo['user'] ?? ''); ?></td>
                </tr>
            <?php endif; ?>
            <tr>
                <td style="color: #64748b;">备份目录</td>
                <td><code><?php echo e($backupDir); ?></code></td>
            </tr>
            <tr>
                <td style="color: #64748b;">备份数量</td>
                <td><?php echo count($backups); ?> / 10（最多保留 10 个）</td>
            </tr>
        </table>

        <div style="margin-top: 16px;">
            <button type="button" class="btn" id="btn-backup" onclick="doBackup()">
                <span class="icon">&#128190;</span> 立即备份
            </button>
            <span id="backup-msg" style="margin-left: 12px; font-size: 13px;"></span>
        </div>
    </div>
</div>

<div class="panel" style="margin-top: 20px;">
    <div class="panel-header">
        <h3>备份列表</h3>
    </div>
    <div class="panel-body">
        <?php if (empty($backups)): ?>
            <div class="alert" style="background: #f8fafc; border: 1px dashed #e2e8f0; color: #64748b;">
                暂无备份记录，请点击上方「立即备份」按钮创建第一份备份。
            </div>
        <?php else: ?>
            <table class="data-table">
                <thead>
                    <tr>
                        <th style="width: 40px;">#</th>
                        <th>文件名</th>
                        <th style="width: 100px;">大小</th>
                        <th style="width: 160px;">备份时间</th>
                        <th style="width: 200px;">操作</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($backups as $idx => $item): ?>
                    <tr>
                        <td><?php echo $idx + 1; ?></td>
                        <td><code><?php echo e($item['filename']); ?></code></td>
                        <td><?php echo e($item['size']); ?></td>
                        <td><?php echo e($item['time']); ?></td>
                        <td>
                            <div class="actions">
                                <a href="<?php echo admin_url('DatabaseBackup', 'download', ['filename' => $item['filename']]); ?>"
                                   class="btn btn-sm btn-outline">下载</a>
                                <button type="button" class="btn btn-sm btn-danger"
                                        onclick="doRestore('<?php echo e($item['filename']); ?>')">恢复</button>
                                <button type="button" class="btn btn-sm btn-danger"
                                        onclick="doDelete('<?php echo e($item['filename']); ?>')">删除</button>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>
</div>

<!-- 恢复确认弹窗 -->
<div id="restore-modal" style="display:none; position:fixed; top:0; left:0; right:0; bottom:0; background:rgba(0,0,0,0.4); z-index:9999; align-items:center; justify-content:center;">
    <div style="background:#fff; border-radius:8px; padding:24px; max-width:420px; width:90%; box-shadow:0 10px 40px rgba(0,0,0,0.15);">
        <h3 style="margin:0 0 12px; font-size:16px; color:#dc2626;">&#9888; 确认恢复数据库</h3>
        <p style="margin:0 0 8px; font-size:14px; color:#475569; line-height:1.6;">
            即将用备份文件 <code id="restore-filename" style="background:#f1f5f9; padding:2px 6px; border-radius:3px;"></code> 覆盖当前数据库。
        </p>
        <p style="margin:0 0 20px; font-size:13px; color:#ef4444; font-weight:500;">
            此操作不可撤销！当前数据将被替换。
        </p>
        <div style="display:flex; gap:10px; justify-content:flex-end;">
            <button type="button" class="btn btn-secondary" onclick="closeRestoreModal()">取消</button>
            <button type="button" class="btn btn-danger" id="btn-confirm-restore" onclick="confirmRestore()">确认恢复</button>
        </div>
    </div>
</div>

<script>
var currentRestoreFile = '';

function doBackup() {
    var btn = document.getElementById('btn-backup');
    var msg = document.getElementById('backup-msg');
    btn.disabled = true;
    msg.textContent = '备份中...';

    var xhr = new XMLHttpRequest();
    xhr.open('POST', '<?php echo admin_url("DatabaseBackup", "create"); ?>', true);
    xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
    xhr.onreadystatechange = function() {
        if (xhr.readyState === 4) {
            btn.disabled = false;
            try {
                var res = JSON.parse(xhr.responseText);
                if (res.success) {
                    msg.innerHTML = '<span style="color:#16a34a;">&#10003; ' + res.message + '（' + res.size + '）</span>';
                    setTimeout(function() { location.reload(); }, 1200);
                } else {
                    msg.innerHTML = '<span style="color:#dc2626;">&#10007; ' + res.message + '</span>';
                }
            } catch(e) {
                // 调试信息：显示原始响应以便定位问题
                var snippet = xhr.responseText ? xhr.responseText.substring(0, 300) : '(无响应内容)';
                msg.innerHTML = '<span style="color:#dc2626;">&#10007; 请求失败（HTTP ' + xhr.status + '）：<br><pre style="font-size:11px;margin:4px 0;background:#f8fafc;padding:6px;border-radius:4px;max-height:120px;overflow:auto;">' + snippet.replace(/</g, '&lt;') + '</pre></span>';
            }
        }
    };
    xhr.send();
}

function doRestore(filename) {
    currentRestoreFile = filename;
    document.getElementById('restore-filename').textContent = filename;
    document.getElementById('restore-modal').style.display = 'flex';
}

function closeRestoreModal() {
    document.getElementById('restore-modal').style.display = 'none';
    currentRestoreFile = '';
}

function confirmRestore() {
    if (!currentRestoreFile) return;
    var btn = document.getElementById('btn-confirm-restore');
    btn.disabled = true;
    btn.textContent = '恢复中...';

    var xhr = new XMLHttpRequest();
    xhr.open('POST', '<?php echo admin_url("DatabaseBackup", "restore"); ?>', true);
    xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');
    xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
    xhr.onreadystatechange = function() {
        if (xhr.readyState === 4) {
            btn.disabled = false;
            btn.textContent = '确认恢复';
            closeRestoreModal();
            try {
                var res = JSON.parse(xhr.responseText);
                if (res.success) {
                    alert('&#10003; ' + res.message + '\n请重新登录后台。');
                    location.reload();
                } else {
                    alert('&#10007; ' + res.message);
                }
            } catch(e) {
                alert('&#10007; 恢复请求失败，请检查网络或联系管理员');
            }
        }
    };
    xhr.send('filename=' + encodeURIComponent(currentRestoreFile));
}

function doDelete(filename) {
    if (!confirm('确认删除备份文件「' + filename + '」？\n删除后不可恢复。')) {
        return;
    }
    var xhr = new XMLHttpRequest();
    xhr.open('POST', '<?php echo admin_url("DatabaseBackup", "delete"); ?>', true);
    xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');
    xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
    xhr.onreadystatechange = function() {
        if (xhr.readyState === 4) {
            try {
                var res = JSON.parse(xhr.responseText);
                if (res.success) {
                    location.reload();
                } else {
                    alert('&#10007; ' + res.message);
                }
            } catch(e) {
                alert('&#10007; 删除请求失败');
            }
        }
    };
    xhr.send('filename=' + encodeURIComponent(filename));
}

// 点击遮罩关闭弹窗
document.getElementById('restore-modal').addEventListener('click', function(e) {
    if (e.target === this) closeRestoreModal();
});
</script>
