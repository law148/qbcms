<?php
/**
 * 系统更新页
 * @var array  $admin
 * @var string $currentVersion
 * @var string $checkUrl
 * @var array  $checkInfo   最近的检测结果（缓存）
 * @var string $lastCheck
 * @var bool   $zipEnabled
 * @var array  $logs
 */
$hasUpdate = !empty($checkInfo['has_update']);
$latest = isset($checkInfo['latest_version']) ? $checkInfo['latest_version'] : '';
$changelog = isset($checkInfo['changelog']) ? $checkInfo['changelog'] : '';
$downloadUrl = isset($checkInfo['download_url']) ? $checkInfo['download_url'] : '';
$packageMd5 = isset($checkInfo['package_md5']) ? $checkInfo['package_md5'] : '';
?>

<div class="page-header">
    <h2><span class="icon">&#128260;</span> 系统更新</h2>
</div>

<!-- 检测状态概览 -->
<div class="stat-grid" style="margin-bottom:24px;">
    <div class="stat-card">
        <div class="stat-label">当前版本</div>
        <div class="stat-value">v<?php echo e($currentVersion); ?></div>
    </div>
    <div class="stat-card">
        <div class="stat-label">最新版本</div>
        <div class="stat-value" style="color:<?php echo $hasUpdate ? '#f59e0b' : '#333'; ?>;">
            <?php echo $latest !== '' ? 'v' . e($latest) : '—'; ?>
        </div>
    </div>
    <div class="stat-card">
        <div class="stat-label">上次检查</div>
        <div class="stat-value" style="font-size:14px;"><?php echo e($lastCheck); ?></div>
    </div>
    <div class="stat-card">
        <div class="stat-label">zip 扩展</div>
        <div class="stat-value" style="font-size:16px;color:<?php echo $zipEnabled ? '#10b981' : '#ef4444'; ?>;">
            <?php echo $zipEnabled ? '已启用' : '未启用'; ?>
        </div>
    </div>
</div>

<div style="display:flex;gap:16px;flex-wrap:wrap;margin-bottom:24px;">
    <!-- 检测与升级 -->
    <div class="panel" style="flex:2;min-width:320px;">
        <div class="panel-header">
            <h3>更新检测与升级</h3>
        </div>
        <div class="panel-body">
            <div style="display:flex;align-items:center;gap:12px;margin-bottom:16px;">
                <button type="button" class="btn btn-primary" id="btn-check" onclick="checkUpdate()">
                    &#128269; 立即检查更新
                </button>
                <span id="check-msg" style="font-size:13px;color:#888;"></span>
            </div>

            <?php if ($hasUpdate): ?>
            <div id="upgrade-box" style="border:1px solid #f59e0b;background:#fffbf0;border-radius:8px;padding:16px;">
                <div style="display:flex;align-items:center;gap:10px;margin-bottom:10px;">
                    <span style="font-size:22px;">&#9888;</span>
                    <strong style="color:#b45309;font-size:15px;">发现新版本 v<?php echo e($latest); ?></strong>
                    <span style="color:#999;font-size:12px;">当前 v<?php echo e($currentVersion); ?></span>
                </div>
                <?php if ($changelog !== ''): ?>
                <div style="font-size:13px;color:#57534e;background:#fff;border:1px solid #fde68a;border-radius:6px;padding:10px 12px;margin-bottom:12px;max-height:140px;overflow:auto;white-space:pre-wrap;">
<?php echo e($changelog); ?>
                </div>
                <?php endif; ?>

                <table class="data-table" style="margin-bottom:12px;">
                    <tr>
                        <td style="width:120px;">更新包地址</td>
                        <td style="word-break:break-all;"><?php echo e($downloadUrl); ?></td>
                    </tr>
                    <tr>
                        <td>更新包 MD5</td>
                        <td style="font-family:monospace;font-size:12px;"><?php echo e($packageMd5); ?></td>
                    </tr>
                </table>

                <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;">
                    <input type="password" id="upgrade-password" placeholder="输入管理员密码确认升级"
                           style="min-width:220px;flex:1;" autocomplete="off">
                    <button type="button" class="btn" id="btn-upgrade" style="background:#f59e0b;border-color:#f59e0b;color:#fff;" onclick="startUpgrade()">
                        &#128640; 立即升级到 v<?php echo e($latest); ?>
                    </button>
                </div>
                <div style="font-size:12px;color:#999;margin-top:8px;">
                    升级前会自动备份数据库与将覆盖的文件；config.php、uploads/、data/、cache/、static/、install/ 受保护不参与覆盖；失败自动回滚。
                </div>
                <div id="upgrade-msg" style="font-size:13px;color:#888;margin-top:8px;"></div>
                <input type="hidden" id="upgrade-version" value="<?php echo e($latest); ?>">
                <input type="hidden" id="upgrade-url" value="<?php echo e($downloadUrl); ?>">
                <input type="hidden" id="upgrade-md5" value="<?php echo e($packageMd5); ?>">
            </div>
            <?php else: ?>
            <div id="upgrade-box" style="display:none;"></div>
            <?php endif; ?>
        </div>
    </div>

</div>

<!-- 升级日志 -->
<div class="panel">
    <div class="panel-header">
        <h3>升级日志</h3>
    </div>
    <div class="panel-body">
        <?php if (empty($logs)): ?>
            <div class="empty-hint" style="text-align:center;padding:36px 0;color:#888;">
                <p style="font-size:14px;margin:0;">暂无升级记录</p>
            </div>
        <?php else: ?>
            <table class="data-table">
                <thead>
                    <tr>
                        <th>时间</th>
                        <th>版本</th>
                        <th>操作</th>
                        <th>状态</th>
                        <th>说明</th>
                        <th>备份目录</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($logs as $log): ?>
                    <tr>
                        <td style="white-space:nowrap;"><?php echo e(date('Y-m-d H:i', (int)($log['created_at'] ?? 0))); ?></td>
                        <td>
                            <?php if (!empty($log['old_version'])): ?>v<?php echo e($log['old_version']); ?> → <?php endif; ?>
                            <?php if (!empty($log['new_version'])): ?>v<?php echo e($log['new_version']); endif; ?>
                        </td>
                        <td><?php echo e($log['action'] ?? ''); ?></td>
                        <td>
                            <?php
                            $color = ($log['status'] ?? '') === 'success' ? '#10b981' : (($log['status'] ?? '') === 'failed' ? '#ef4444' : '#888');
                            ?>
                            <span style="color:<?php echo $color; ?>;"><?php echo e($log['status'] ?? ''); ?></span>
                        </td>
                        <td style="max-width:300px;word-break:break-all;"><?php echo e($log['message'] ?? ''); ?></td>
                        <td style="font-size:12px;word-break:break-all;"><?php echo e($log['backup_dir'] ?? ''); ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>
</div>

<script>
function qbcmsAjax(url, data, done) {
    var xhr = new XMLHttpRequest();
    xhr.open('POST', url, true);
    xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
    xhr.onreadystatechange = function() {
        if (xhr.readyState === 4) {
            if (xhr.status === 200) {
                try {
                    done(null, JSON.parse(xhr.responseText));
                } catch (e) {
                    done('响应解析失败');
                }
            } else if (xhr.status === 401 || xhr.status === 403) {
                done('未登录或无权限');
            } else {
                done('请求失败 (' + xhr.status + ')');
            }
        }
    };
    xhr.send(data);
}

function checkUpdate() {
    var btn = document.getElementById('btn-check');
    var msg = document.getElementById('check-msg');
    if (btn.disabled) return;
    btn.disabled = true;
    msg.textContent = '正在检查…';
    qbcmsAjax('<?php echo admin_url("Update", "check"); ?>', null, function(err, res) {
        btn.disabled = false;
        if (err) {
            msg.textContent = err;
            return;
        }
        if (!res.success) {
            msg.textContent = res.message || '检查失败';
            return;
        }
        msg.textContent = res.message || '检查完成';
        setTimeout(function() { window.location.reload(); }, 900);
    });
}

function saveSource() {
    var btn = document.getElementById('btn-source');
    var msg = document.getElementById('source-msg');
    var fd = new FormData();
    fd.append('url', document.getElementById('source-url').value.trim());
    if (btn.disabled) return;
    btn.disabled = true;
    msg.textContent = '保存中…';
    qbcmsAjax('<?php echo admin_url("Update", "saveSource"); ?>', fd, function(err, res) {
        btn.disabled = false;
        if (err) {
            msg.textContent = err;
            return;
        }
        msg.textContent = res.message || (res.success ? '已保存' : '保存失败');
    });
}

function startUpgrade() {
    var btn = document.getElementById('btn-upgrade');
    var msg = document.getElementById('upgrade-msg');
    var password = document.getElementById('upgrade-password').value;
    if (!password) {
        alert('请先输入管理员密码进行二次确认');
        return;
    }
    if (!confirm('即将执行在线升级，升级前会自动备份数据库与文件。确定继续吗？')) return;
    if (btn.disabled) return;
    btn.disabled = true;
    msg.textContent = '正在下载并升级，请勿关闭页面（可能耗时较长）…';

    var fd = new FormData();
    fd.append('password', password);
    fd.append('version', document.getElementById('upgrade-version').value);
    fd.append('download_url', document.getElementById('upgrade-url').value);
    fd.append('package_md5', document.getElementById('upgrade-md5').value);

    qbcmsAjax('<?php echo admin_url("Update", "install"); ?>', fd, function(err, res) {
        btn.disabled = false;
        if (err) {
            msg.textContent = err;
            return;
        }
        if (res.success) {
            msg.innerHTML = '<span style="color:#10b981;">' + res.message + '</span>';
            setTimeout(function() { window.location.reload(); }, 1500);
        } else {
            msg.innerHTML = '<span style="color:#ef4444;">' + res.message + '</span>'
                + (res.rollback ? '<br><span style="color:#b45309;">' + res.rollback + '</span>' : '');
        }
    });
}
</script>