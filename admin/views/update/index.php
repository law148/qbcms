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
 * @var array       $upgradePath 逐级升级路径（取自服务端版本序列；无序列时为空数组）
 * @var bool        $canDirect   是否可直接升到最新版
 * @var bool|string $locked      服务端升级锁状态：锁定中为提示文本，否则 false
 */
$hasUpdate = !empty($checkInfo['has_update']);
$latest = isset($checkInfo['latest_version']) ? $checkInfo['latest_version'] : '';
$changelog = isset($checkInfo['changelog']) ? $checkInfo['changelog'] : '';
$downloadUrl = isset($checkInfo['download_url']) ? $checkInfo['download_url'] : '';
$packageMd5 = isset($checkInfo['package_md5']) ? $checkInfo['package_md5'] : '';

// 双入口升级：只有拿到服务端版本序列（且路径可达、含可下载地址与校验值）时才启用；
// 否则原样回退到单入口逻辑（老服务端 / 旧缓存）。版本号一律来自服务端序列，不在此虚构。
$hasPath = !empty($upgradePath) && is_array($upgradePath);
$stepCount = $hasPath ? count($upgradePath) : 0;
$pathTarget = $hasPath ? $upgradePath[$stepCount - 1]['version'] : '';
// 服务端 check 的 latest_version 可能是“分步发布的下一个版本”（例如 1.6.0 站点返回 1.6.1），
// 而 versions 序列已给出完整可达链路。页面统一以「可达路径终点」为最新版本：
// 否则逐级升级的目标会被截断成单步，每步结束都会刷新页面并要求重新输入密码。
if ($hasPath && ($latest === '' || version_compare($pathTarget, $latest, '>'))) {
    $latest = $pathTarget;
}
// 直升仅在「服务端判定可达」且「可达路径终点就是最新版」时开放，避免直升落到中间版本
$directOk = $hasPath && $canDirect && $pathTarget === $latest;

// 服务端升级锁：锁定中则页面加载即前置置灰全部升级按钮并给出提示。
// 服务端 install() 仍会兜底拒绝重复提交，这里是第一层（前端置灰）。
$locked = isset($locked) ? $locked : false;
$isLocked = ($locked !== false && $locked !== null && $locked !== '');
$lockedMsg = $isLocked
    ? (is_string($locked) ? $locked : '已有升级任务正在进行，请等待完成后再试')
    : '';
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
            <style>
            /* 升级确认卡片：沿用后台琥珀警示调性，统一圆角/间距/控件样式（局部作用，不污染全局） */
            #upgrade-box { border:1px solid #fde68a; background:#fff; border-radius:8px; box-shadow:0 1px 3px rgba(0,0,0,.06); overflow:hidden; }
            #upgrade-box .upg-head { display:flex; align-items:center; gap:12px; padding:14px 18px; background:linear-gradient(90deg,#fffbeb,#fff); border-bottom:1px solid #fde68a; }
            #upgrade-box .upg-badge { flex:none; width:36px; height:36px; border-radius:50%; background:#fef3c7; color:#d97706; display:flex; align-items:center; justify-content:center; font-size:19px; line-height:1; }
            #upgrade-box .upg-title { font-size:15px; font-weight:600; color:#b45309; }
            #upgrade-box .upg-sub { font-size:12px; color:#999; margin-top:2px; }
            #upgrade-box .upg-ver { margin-left:auto; font-size:12px; color:#b45309; background:#fef3c7; border:1px solid #fde68a; border-radius:12px; padding:2px 10px; white-space:nowrap; }
            #upgrade-box .upg-body { padding:16px 18px; }
            #upgrade-box .upg-log { font-size:13px; color:#57534e; background:#fffbeb; border:1px solid #fde68a; border-radius:6px; padding:10px 12px; margin-bottom:14px; max-height:150px; overflow:auto; white-space:pre-wrap; line-height:1.6; }
            #upgrade-box .upg-meta { width:100%; border-collapse:collapse; margin-bottom:14px; }
            #upgrade-box .upg-meta td { padding:8px 12px; font-size:13px; border-bottom:1px solid #f5f5f5; vertical-align:top; }
            #upgrade-box .upg-meta td.upg-label { width:110px; color:#888; white-space:nowrap; }
            #upgrade-box .upg-meta td.upg-url { word-break:break-all; color:#475569; }
            #upgrade-box .upg-meta td.upg-md5 { font-family:Consolas,Monaco,monospace; font-size:12px; color:#475569; }
            #upgrade-box .upg-confirm { background:#fffbeb; border:1px solid #fde68a; border-radius:6px; padding:14px; }
            #upgrade-box .upg-confirm-label { font-size:13px; color:#b45309; font-weight:500; margin-bottom:8px; }
            #upgrade-box .upg-confirm-row { display:flex; align-items:center; gap:10px; flex-wrap:wrap; }
            #upgrade-box .upg-input { flex:1; min-width:220px; padding:8px 12px; border:1px solid #ddd; border-radius:4px; font-size:14px; font-family:inherit; transition:border-color .2s, box-shadow .2s; }
            #upgrade-box .upg-input:focus { border-color:#f59e0b; outline:none; box-shadow:0 0 0 3px rgba(245,158,11,.15); }
            #upgrade-box .upg-btn { padding:8px 20px; background:#f59e0b; border:1px solid #f59e0b; border-radius:4px; color:#fff; font-size:14px; font-family:inherit; cursor:pointer; transition:background .2s; white-space:nowrap; }
            #upgrade-box .upg-btn:hover { background:#d97706; border-color:#d97706; }
            #upgrade-box .upg-btn:disabled { opacity:.6; cursor:not-allowed; }
            #upgrade-box .upg-note { font-size:12px; color:#999; margin-top:12px; line-height:1.7; }
            /* 升级路径表：逐级升级的步骤序列（完全取自服务端版本序列） */
            #upgrade-box .upg-path { width:100%; border-collapse:collapse; margin-bottom:10px; }
            #upgrade-box .upg-path th { text-align:left; font-size:12px; color:#888; font-weight:500; padding:6px 12px; border-bottom:1px solid #eee; background:#fafafa; }
            #upgrade-box .upg-path td { padding:8px 12px; font-size:13px; color:#475569; border-bottom:1px solid #f5f5f5; }
            #upgrade-box .upg-path tr.upg-path-final td { background:#fffbeb; color:#b45309; }
            #upgrade-box .upg-path-summary { font-size:13px; color:#57534e; margin-bottom:14px; line-height:1.7; }
            #upgrade-box .upg-btn-alt { background:#2563eb; border-color:#2563eb; }
            #upgrade-box .upg-btn-alt:hover { background:#1d4ed8; border-color:#1d4ed8; }
            #upgrade-box .upg-hint { font-size:12px; color:#b45309; background:#fffbeb; border:1px solid #fde68a; border-radius:4px; padding:8px 10px; margin-top:10px; line-height:1.7; }
            </style>
            <div id="upgrade-box">
                <div class="upg-head">
                    <span class="upg-badge">&#9888;</span>
                    <div>
                        <div class="upg-title">发现新版本 v<?php echo e($latest); ?></div>
                        <div class="upg-sub">当前版本 v<?php echo e($currentVersion); ?></div>
                    </div>
                    <span class="upg-ver">可升级</span>
                </div>
                <div class="upg-body">
                    <?php if ($changelog !== ''): ?>
                    <div class="upg-log"><?php echo e($changelog); ?></div>
                    <?php endif; ?>

                    <?php if ($hasPath): ?>
                    <?php /* 逐级升级路径：步骤与版本号全部来自服务端版本序列，此处不虚构任何版本号 */ ?>
                    <table class="upg-path">
                        <thead>
                            <tr>
                                <th style="width:56px;">步骤</th>
                                <th>版本</th>
                                <th>发布日期</th>
                                <th>最小前置版本</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php $stepNo = 1; foreach ($upgradePath as $step): ?>
                            <tr<?php echo $stepNo === $stepCount ? ' class="upg-path-final"' : ''; ?>>
                                <td><?php echo $stepNo; ?></td>
                                <td><strong>v<?php echo e($step['version']); ?></strong></td>
                                <td><?php echo $step['release_date'] !== '' ? e($step['release_date']) : '—'; ?></td>
                                <td><?php echo $step['min_version'] !== '' ? 'v' . e($step['min_version']) : '—'; ?></td>
                            </tr>
                            <?php $stepNo++; endforeach; ?>
                        </tbody>
                    </table>
                    <div class="upg-path-summary">
                        升级路径：v<?php echo e($currentVersion); ?> →<?php foreach ($upgradePath as $step): ?> v<?php echo e($step['version']); ?> →<?php endforeach; ?> 完成，共 <strong><?php echo $stepCount; ?></strong> 步。
                    </div>
                    <?php else: ?>
                    <table class="upg-meta">
                        <tr>
                            <td class="upg-label">更新包地址</td>
                            <td class="upg-url"><?php echo e($downloadUrl); ?></td>
                        </tr>
                        <tr>
                            <td class="upg-label">更新包 MD5</td>
                            <td class="upg-md5"><?php echo e($packageMd5); ?></td>
                        </tr>
                    </table>
                    <?php endif; ?>

                    <div class="upg-confirm">
                        <div class="upg-confirm-label">二次确认：输入管理员密码后执行升级</div>
                        <?php if (!empty($passwordConfirmed)): ?>
                        <div class="upg-hint" style="margin-bottom:8px;">
                            <strong>本次升级已通过密码确认</strong>（有效至 <?php echo e($passwordConfirmedUntil); ?>），同一升级链内无需重复输入；如需重新验证可直接填写密码。
                        </div>
                        <?php endif; ?>
                        <div class="upg-confirm-row">
                            <input type="password" id="upgrade-password" class="upg-input" placeholder="<?php echo !empty($passwordConfirmed) ? '已通过确认，可留空' : '输入管理员密码确认升级'; ?>" autocomplete="off">
                            <?php if ($hasPath): ?>
                            <button type="button" class="upg-btn" id="btn-upgrade-latest" onclick="startUpgradeLatest()"
                                    data-direct-ok="<?php echo $directOk ? '1' : '0'; ?>"<?php echo ($directOk && !$isLocked) ? '' : ' disabled'; ?>>
                                &#128640; 直接升级到最新版 v<?php echo e($latest); ?>
                            </button>
                            <?php if ($stepCount >= 2 || !$directOk): ?>
                            <button type="button" class="upg-btn upg-btn-alt" id="btn-upgrade-stepwise" onclick="startUpgradeStepwise()"<?php echo $isLocked ? ' disabled' : ''; ?>>
                                逐级升级（共 <?php echo $stepCount; ?> 步）
                            </button>
                            <?php endif; ?>
                            <?php else: ?>
                            <button type="button" class="upg-btn" id="btn-upgrade" onclick="startUpgrade()"<?php echo $isLocked ? ' disabled' : ''; ?>>
                                &#128640; 立即升级到 v<?php echo e($latest); ?>
                            </button>
                            <?php endif; ?>
                        </div>
                        <?php if ($hasPath && !$directOk): ?>
                        <div class="upg-hint">
                            <?php if (!$canDirect): ?>
                            当前版本 v<?php echo e($currentVersion); ?> 低于最新累积升级包的最小前置版本要求，无法直接升级；请改用「逐级升级」。
                            <?php else: ?>
                            服务端版本序列不完整（最新版 v<?php echo e($latest); ?> 不在可达升级路径中），已停用「直接升级到最新版」；请改用「逐级升级」。
                            <?php endif; ?>
                        </div>
                        <?php endif; ?>
                        <?php if ($isLocked): ?>
                        <div class="upg-hint">
                            <strong>升级已锁定：</strong><?php echo e($lockedMsg); ?>
                        </div>
                        <?php endif; ?>
                        <div id="upgrade-msg" style="font-size:13px;color:#888;margin-top:10px;"></div>
                    </div>

                    <div class="upg-note">
                        升级前会自动备份数据库与将覆盖的文件；config.php、uploads/、data/、cache/、static/、install/ 受保护不参与覆盖；失败自动回滚。逐级升级每完成一步都会再次确认，整条升级链只需验证一次管理员密码。
                    </div>
                    <?php if ($hasPath): ?>
                    <input type="hidden" id="upgrade-mode-target-latest" value="<?php echo e($latest); ?>">
                    <input type="hidden" id="upgrade-mode-target-stepwise" value="<?php echo e($latest); ?>">
                    <input type="hidden" id="upgrade-latest-version" value="<?php echo e($latest); ?>">
                    <input type="hidden" id="upgrade-step-count" value="<?php echo $stepCount; ?>">
                    <?php else: ?>
                    <input type="hidden" id="upgrade-version" value="<?php echo e($latest); ?>">
                    <input type="hidden" id="upgrade-url" value="<?php echo e($downloadUrl); ?>">
                    <input type="hidden" id="upgrade-md5" value="<?php echo e($packageMd5); ?>">
                    <?php endif; ?>
                    <input type="hidden" id="upgrade-server-locked" value="<?php echo $isLocked ? '1' : '0'; ?>">
                    <input type="hidden" id="upgrade-ticket-active" value="<?php echo !empty($passwordConfirmed) ? '1' : '0'; ?>">
                </div>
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

<!-- 升级中全屏遮罩：提交后立即置灰按钮并阻断重复点击（服务端另有原子升级锁兜底） -->
<div id="upgrade-mask" style="display:none;position:fixed;top:0;left:0;right:0;bottom:0;background:rgba(255,255,255,.86);z-index:9999;align-items:center;justify-content:center;flex-direction:column;">
    <div style="width:38px;height:38px;border:4px solid #e5e7eb;border-top-color:#f59e0b;border-radius:50%;animation:upgspin 1s linear infinite;"></div>
    <p style="color:#333;font-size:15px;margin:16px 0 6px;" id="upgrade-mask-title">正在下载更新包并执行升级</p>
    <p style="color:#888;font-size:13px;margin:0;" id="upgrade-mask-sub">请勿刷新或关闭页面，升级完成后本页会自动刷新</p>
</div>
<style>@keyframes upgspin { to { transform: rotate(360deg); } }</style>

<script>
function showUpgradeMask() {
    var m = document.getElementById('upgrade-mask');
    if (m) { m.style.display = 'flex'; }
}
function hideUpgradeMask() {
    var m = document.getElementById('upgrade-mask');
    if (m) { m.style.display = 'none'; }
}
/** 更新遮罩文案（逐级升级会逐步报进度） */
function setMaskText(title, sub) {
    var t = document.getElementById('upgrade-mask-title');
    var s = document.getElementById('upgrade-mask-sub');
    if (t && title) { t.textContent = title; }
    if (s && sub) { s.textContent = sub; }
}
/** 非致命提示（如后台目录已改名导致 admin/ 被自动映射）逐条渲染 */
function warningsHtml(list) {
    if (!list || !list.length) { return ''; }
    return '<br><span style="color:#b45309;">' + list.join('<br>') + '</span>';
}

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

/** 服务端升级锁标志：由隐藏域读取，锁定时页面加载即置灰按钮，且任何“恢复”都不得解锁 */
var serverLocked = (function() {
    var el = document.getElementById('upgrade-server-locked');
    return !!(el && el.value === '1');
})();

/** 升级按钮置灰/恢复：升级进行中一律阻断重复点击（服务端另有原子锁兜底） */
var upgradeRunning = false;
function lockUpgradeButtons() {
    upgradeRunning = true;
    var ids = ['btn-upgrade', 'btn-upgrade-latest', 'btn-upgrade-stepwise'];
    for (var i = 0; i < ids.length; i++) {
        var el = document.getElementById(ids[i]);
        if (el) { el.disabled = true; }
    }
}
function unlockUpgradeButtons() {
    upgradeRunning = false;
    // 服务端仍处于升级锁定时保持置灰，避免把“服务端拒绝重复提交”误恢复成可点
    if (serverLocked) { return; }
    var legacy = document.getElementById('btn-upgrade');
    if (legacy) { legacy.disabled = false; }
    var latest = document.getElementById('btn-upgrade-latest');
    if (latest) { latest.disabled = latest.getAttribute('data-direct-ok') !== '1'; }
    var stepwise = document.getElementById('btn-upgrade-stepwise');
    if (stepwise) { stepwise.disabled = false; }
}

/** 升级票据是否有效：本次升级链已通过密码确认，后续步骤与刷新后可免密续跑 */
function upgradeTicketActive() {
    var el = document.getElementById('upgrade-ticket-active');
    return !!(el && el.value === '1');
}

/**
 * 二次确认密码
 * @return {string|null} 密码；已确认的升级链返回空串（免密续跑）；无密码且无票据返回 null（调用方中止）
 */
function requiredPassword() {
    var el = document.getElementById('upgrade-password');
    var password = el ? el.value : '';
    if (password) { return password; }
    if (upgradeTicketActive()) { return ''; }
    alert('请先输入管理员密码进行二次确认');
    return null;
}

/** 只在实际填写了密码时才提交，票据有效时服务端凭会话放行 */
function appendPassword(fd, password) {
    if (password) { fd.append('password', password); }
}

/** 统一的升级请求封装 */
function postInstall(fd, onOk, onErr) {
    qbcmsAjax('<?php echo admin_url("Update", "install"); ?>', fd, function(err, res) {
        if (err) { onErr(err, null); return; }
        if (res && res.success) { onOk(res); } else { onErr((res && res.message) || '升级失败', res); }
    });
}

/** 失败提示（含回滚信息与非致命告警） */
function failHtml(message, res) {
    var html = '<span style="color:#ef4444;">' + message + '</span>';
    if (res && res.rollback) { html += '<br><span style="color:#b45309;">' + res.rollback + '</span>'; }
    if (res) { html += warningsHtml(res.warnings); }
    return html;
}

/** 升级完成：保持遮罩与置灰，等待页面自动刷新后重新渲染最新状态 */
function finishUpgradeOk(msgEl, res, extraNote) {
    var legacy = document.getElementById('btn-upgrade');
    if (legacy) { legacy.textContent = '升级完成，正在刷新…'; }
    var latest = document.getElementById('btn-upgrade-latest');
    if (latest) { latest.textContent = '升级完成，正在刷新…'; }
    if (msgEl) {
        msgEl.innerHTML = '<span style="color:#10b981;">' + (res.message || '升级完成') + '</span>'
            + (extraNote || '') + warningsHtml(res.warnings);
    }
    setTimeout(function() { window.location.reload(); }, 1500);
}

/** 逐级升级到达终点时的补充说明：可达路径终点与最新版不一致时明确告知 */
function stepwiseTailNote(applied) {
    var latestEl = document.getElementById('upgrade-latest-version');
    if (!applied || !latestEl || latestEl.value === '' || applied === latestEl.value) { return ''; }
    return '<br><span style="color:#b45309;">已升级到 v' + applied
        + '（服务端版本序列在此处中断，未到达最新版 v' + latestEl.value + '）。</span>';
}

/** 入口一：直接升级到最新版（复用最新累积升级包，一次请求完成） */
function startUpgradeLatest() {
    if (upgradeRunning) { return; }
    var msg = document.getElementById('upgrade-msg');
    var hidden = document.getElementById('upgrade-mode-target-latest');
    if (!msg || !hidden) { return; }
    var password = requiredPassword();
    if (password === null) { return; }
    if (!confirm('即将执行在线升级，升级前会自动备份数据库与文件。确定继续吗？')) { return; }
    lockUpgradeButtons();
    msg.textContent = '正在下载并升级，请勿关闭页面（可能耗时较长）…';
    showUpgradeMask();
    setMaskText('正在下载更新包并执行升级', '请勿刷新或关闭页面，升级完成后本页会自动刷新');

    var fd = new FormData();
    appendPassword(fd, password);
    fd.append('mode', 'latest');
    fd.append('target_version', hidden.value);

    postInstall(fd, function(res) {
        finishUpgradeOk(msg, res, '');
    }, function(message, res) {
        hideUpgradeMask();
        unlockUpgradeButtons();
        msg.innerHTML = failHtml(message, res);
    });
}

/** 入口二：逐级升级（按服务端版本序列依次应用，每步一次请求、每步确认） */
function startUpgradeStepwise() {
    if (upgradeRunning) { return; }
    var msg = document.getElementById('upgrade-msg');
    var hidden = document.getElementById('upgrade-mode-target-stepwise');
    var countEl = document.getElementById('upgrade-step-count');
    if (!msg || !hidden) { return; }
    var total = countEl ? (parseInt(countEl.value, 10) || 0) : 0;
    var password = requiredPassword();
    if (password === null) { return; }
    if (!confirm('即将开始逐级升级：共 ' + total + ' 步，每完成一步都会再次确认。升级前会自动备份数据库与文件。确定继续吗？')) { return; }
    lockUpgradeButtons();
    doStepwiseStep(password, 1, total, '');
}

function doStepwiseStep(password, index, total, lastApplied) {
    var msg = document.getElementById('upgrade-msg');
    var hidden = document.getElementById('upgrade-mode-target-stepwise');
    if (!msg || !hidden) { return; }
    msg.textContent = '正在执行第 ' + index + ' / ' + total + ' 步…';
    showUpgradeMask();
    setMaskText('正在执行第 ' + index + ' / ' + total + ' 步升级', '请勿刷新或关闭页面，升级完成后本页会自动刷新');

    var fd = new FormData();
    appendPassword(fd, password);
    fd.append('mode', 'stepwise');
    fd.append('target_version', hidden.value);

    postInstall(fd, function(res) {
        var applied = res.applied_version || '';
        var remaining = (res.remaining && res.remaining.length) ? res.remaining : [];
        if (res.done || !remaining.length) {
            finishUpgradeOk(msg, res, stepwiseTailNote(applied));
            return;
        }
        if (applied === '' || applied === lastApplied) {
            // 版本未推进：中止循环，避免原地反复请求
            hideUpgradeMask();
            unlockUpgradeButtons();
            msg.innerHTML = '<span style="color:#b45309;">升级未继续推进（当前 v'
                + (applied || lastApplied) + '），已停止逐级升级。请点击「立即检查更新」后重试。</span>';
            return;
        }
        var next = res.next_version || remaining[0];
        hideUpgradeMask();
        if (!confirm('已升级到 v' + applied + '，继续升级到 v' + next + ' 吗？')) {
            unlockUpgradeButtons();
            msg.innerHTML = '<span style="color:#b45309;">已升级到 v' + applied
                + '，逐级升级已暂停。再次点击「逐级升级」可从 v' + applied + ' 继续。</span>';
            return;
        }
        doStepwiseStep(password, index + 1, total, applied);
    }, function(message, res) {
        hideUpgradeMask();
        unlockUpgradeButtons();
        msg.innerHTML = failHtml(message, res);
    });
}

/** 单入口升级（兼容：服务端未提供版本序列时使用） */
function startUpgrade() {
    var btn = document.getElementById('btn-upgrade');
    var msg = document.getElementById('upgrade-msg');
    var password = requiredPassword();
    if (password === null) { return; }
    if (!confirm('即将执行在线升级，升级前会自动备份数据库与文件。确定继续吗？')) return;
    if (btn.disabled) return;
    btn.disabled = true;
    msg.textContent = '正在下载并升级，请勿关闭页面（可能耗时较长）…';
    showUpgradeMask();

    var fd = new FormData();
    appendPassword(fd, password);
    fd.append('version', document.getElementById('upgrade-version').value);
    fd.append('download_url', document.getElementById('upgrade-url').value);
    fd.append('package_md5', document.getElementById('upgrade-md5').value);

    qbcmsAjax('<?php echo admin_url("Update", "install"); ?>', fd, function(err, res) {
        if (err) {
            hideUpgradeMask();
            btn.disabled = false;
            msg.textContent = err;
            return;
        }
        if (res.success) {
            // 升级成功：保持遮罩与置灰，升级完成后由服务端回执的最新版本状态生效，本页刷新后角标与升级卡片即消失
            btn.textContent = '升级完成，正在刷新…';
            msg.innerHTML = '<span style="color:#10b981;">' + res.message + '</span>' + warningsHtml(res.warnings);
            setTimeout(function() { window.location.reload(); }, 1500);
        } else {
            hideUpgradeMask();
            btn.disabled = false;
            msg.innerHTML = '<span style="color:#ef4444;">' + res.message + '</span>'
                + (res.rollback ? '<br><span style="color:#b45309;">' + res.rollback + '</span>' : '')
                + warningsHtml(res.warnings);
        }
    });
}
</script>