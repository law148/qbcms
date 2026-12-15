<?php
/**
 * 应用中心视图（Tab 版 + 在线通道）
 *
 * @var string $tab        当前Tab: list / installed / market / upload
 * @var array  $plugins    插件列表（已按远端/本地三方合并）
 * @var array  $admin      管理员信息
 * @var string $success    成功消息
 * @var string $error      错误消息
 * @var bool   $devMode           开发者模式开关状态
 * @var bool   $devModeByConst   是否由 config.php 常量控制
 * @var int    $whitelistCount   官方白名单条目数
 * @var string $sourceUrl        插件接口地址
 * @var string $defaultSource    默认（官方）插件接口地址
 * @var bool   $channelConfigured 是否已启用在线通道
 * @var bool   $remoteChecked    是否已有远端清单缓存
 * @var string $lastCheck        上次检查时间
 * @var int    $remoteCount      远端插件数
 * @var bool   $zipEnabled       zip 扩展是否可用
 */

// 两级导航：一级 type = plugin | theme；二级 tab = list | installed | market | upload
$types = [
    'plugin' => '插件',
    'theme'  => '主题',
];

$type = isset($type) ? (string)$type : '';
$tab  = isset($tab) ? (string)$tab : 'list';

// 兼容历史扁平入口：?tab=themes 视为「主题 → 列表」
if ($tab === 'themes') {
    $tab = 'list';
    if ($type === '') {
        $type = 'theme';
    }
}
if (!isset($types[$type])) {
    $type = 'plugin';
}

// 仅保留「列表」与「上传安装」两种视图：上传入口移到列表标题行右侧，不再占用二级 Tab
$tab = ($tab === 'upload') ? 'upload' : 'list';

// 主题分发变量兜底（视图被其他入口复用时不至于未定义）
$__themes         = isset($themes) && is_array($themes) ? $themes : [];
$__themeInstalled = isset($themeInstalled) && is_array($themeInstalled) ? $themeInstalled : [];
$__currentTheme   = isset($currentTheme) ? (string)$currentTheme : 'default';
$__themeWlCount   = isset($themeWhitelistCount) ? (int)$themeWhitelistCount : 0;
$__themeRemoteCount = isset($themeRemoteCount) ? (int)$themeRemoteCount : 0;
$__themeLastCheck   = isset($themeLastCheck) ? (string)$themeLastCheck : '从未检查';

// 顶部变量兜底（容错：视图被其他入口复用时不至于未定义）
$__devMode     = !empty($devMode);
$__devByConst  = !empty($devModeByConst);
$__wlCount     = isset($whitelistCount) ? (int)$whitelistCount : 0;
$__sourceUrl   = isset($sourceUrl) ? (string)$sourceUrl : '';
$__defSource   = isset($defaultSource) ? (string)$defaultSource : '';
$__configured  = !empty($channelConfigured);
$__lastCheck   = isset($lastCheck) ? (string)$lastCheck : '从未检查';
$__remoteCount = isset($remoteCount) ? (int)$remoteCount : 0;
$__zipEnabled  = !empty($zipEnabled);
?>

<?php if (!empty($success)): ?>
<div class="alert alert-success"><?php echo e($success); ?></div>
<?php endif; ?>
<?php if (!empty($error)): ?>
<div class="alert alert-error"><?php echo e($error); ?></div>
<?php endif; ?>

<div class="page-header">
    <h2>应用中心</h2>
</div>

<!-- 分发接口 / 分发安全通道：插件与主题共用，两栏并列常驻 -->
<div class="appcenter-panels">
    <!-- 左栏：分发接口（在线安装与更新） -->
    <div class="panel" style="margin:0;">
        <div class="panel-header">
            <h3>分发接口（在线安装与更新）</h3>
            <span style="display:flex;align-items:center;gap:10px;">
                <span style="font-size:12px;color:#888;">
                    <?php if ($__configured): ?>
                        在线通道：<span style="color:#10b981;">已启用</span>
                    <?php else: ?>
                        在线通道：<span style="color:#888;">未启用</span>
                    <?php endif; ?>
                </span>
                <a href="javascript:;" id="btn-source-toggle" class="plugin-source-toggle" title="设置接口地址"
                   onclick="togglePluginSource()"><span style="font-size:13px;">&#9881;</span> 接口设置</a>
            </span>
        </div>
        <div class="panel-body" style="padding:14px 16px;">
            <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;">
                <button type="button" class="btn btn-primary btn-sm" id="btn-check-remote" onclick="checkAllRemote()">检查更新</button>
                <span id="plugin-source-msg" style="font-size:12px;color:#888;"></span>
            </div>
            <div style="margin-top:8px;font-size:12px;color:#888;line-height:1.6;">
                上次检查：插件 <?php echo e($__lastCheck); ?> ｜ 主题 <?php echo e($__themeLastCheck); ?><br>
                远端插件：<?php echo $__remoteCount; ?> 个 ｜ 远端主题：<?php echo $__themeRemoteCount; ?> 个<br>
                接口与下载仅走 HTTPS，安装前仍校验白名单或签名。
                <?php if (!$__zipEnabled): ?>
                    <br><strong style="color:#d46b08;">服务器未启用 zip 扩展，在线安装不可用。</strong>
                <?php endif; ?>
            </div>
            <div id="plugin-source-box" style="display:none;margin-top:10px;padding:10px 12px;border:1px solid #e8e8e8;border-radius:6px;background:#fafafa;">
                <div style="font-size:12px;color:#666;line-height:1.6;margin-bottom:8px;">仅接受 HTTPS（本机可用 localhost）；留空保存即关闭在线通道。</div>
                <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
                    <input type="text" id="plugin-source-url" value="<?php echo e($__sourceUrl); ?>"
                           placeholder="<?php echo e($__defSource); ?>"
                           style="flex:1;min-width:180px;padding:6px 10px;border:1px solid #ddd;border-radius:4px;font-size:13px;">
                    <button type="button" class="btn btn-primary btn-sm" id="btn-save-source" onclick="savePluginSource()">保存</button>
                    <button type="button" class="btn btn-default btn-sm" onclick="fillDefaultSource()">默认地址</button>
                </div>
            </div>
        </div>
    </div>

    <!-- 右栏：分发安全通道（插件与主题共用） -->
    <div class="panel" style="margin:0;">
        <div class="panel-header">
            <h3>分发安全通道</h3>
            <span style="font-size:12px;color:#888;">
                白名单：插件 <?php echo $__wlCount; ?> 条 ｜ 主题 <?php echo $__themeWlCount; ?> 条
            </span>
        </div>
        <div class="panel-body" style="padding:14px 16px;">
            <p style="margin:0 0 10px;color:#666;font-size:12px;line-height:1.6;">
                ZIP 安装需通过白名单哈希或官方签名；主题包另禁止 .php 等可执行文件，安装后需到「系统设置 → 主题」手动启用。
            </p>
            <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;font-size:12px;">
                <span>开发者模式：</span>
                <?php if ($__devMode): ?>
                    <span class="badge badge-success">已开启</span>
                <?php else: ?>
                    <span class="badge badge-muted">已关闭</span>
                <?php endif; ?>

                <?php if ($__devByConst): ?>
                    <span style="color:#999;font-size:12px;">由 <code>PLUGIN_DEV_MODE</code> 常量控制</span>
                <?php elseif ($__devMode): ?>
                    <form method="post" action="<?php echo admin_url('Plugin', 'devMode'); ?>" style="display:inline;margin:0;"
                          onsubmit="return confirm('确定关闭开发者模式？关闭后未登记白名单且无有效签名的 ZIP 将无法安装。')">
                        <input type="hidden" name="enable" value="0">
                        <?php echo csrf_field(); ?>
                        <button type="submit" class="btn btn-default btn-sm">关闭开发者模式</button>
                    </form>
                <?php else: ?>
                    <form method="post" action="<?php echo admin_url('Plugin', 'devMode'); ?>" style="display:inline;margin:0;"
                          onsubmit="return confirm('确定开启开发者模式？开启后允许安装未登记白名单且无有效签名的 ZIP，存在安全风险，请在安装完成后立即关闭。')">
                        <input type="hidden" name="enable" value="1">
                        <?php echo csrf_field(); ?>
                        <button type="submit" class="btn btn-warning btn-sm">开启开发者模式</button>
                    </form>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<!-- 一级切换：插件 / 主题 -->
<div class="appcenter-tabs">
    <?php foreach ($types as $key => $label): ?>
    <a href="<?php echo admin_url('Plugin', 'index', ['type' => $key]); ?>"
       class="appcenter-tab <?php echo $type === $key ? 'is-active' : ''; ?>">
        <?php echo e($label); ?>
    </a>
    <?php endforeach; ?>
</div>

<!-- 当前入口的用途说明：放在切换下方，与下列表对应 -->
<p class="appcenter-desc-line">
    <?php echo $type === 'theme'
        ? '管理主题的安装、启用与卸载；模板编辑仍在「模板管理」。'
        : '管理插件的安装、启用、配置与卸载，扩展系统功能。'; ?>
</p>

<?php if ($type === 'theme'): ?>
<?php if ($tab === 'upload'): ?>
<!-- ===== 主题 · 上传安装 ===== -->
<div class="panel" style="margin-bottom:16px;">
    <div class="panel-header">
        <h3>上传主题 ZIP 包</h3>
        <span style="font-size:13px;color:#888;">白名单 themes 段：<?php echo $__themeWlCount; ?> 条</span>
    </div>
    <div class="panel-body">
        <form method="post" action="<?php echo admin_url('Plugin', 'uploadTheme'); ?>" enctype="multipart/form-data" class="form-group" style="max-width:600px;">
            <?php echo csrf_field(); ?>
            <div class="form-group">
                <label>选择主题包</label>
                <input type="file" name="theme_zip" accept=".zip" required style="padding:6px 0;">
                <div class="hint">
                    支持格式：.zip ｜ 主题包根目录必须包含 theme.json（name/title/version 必填）；禁止包含 .php 等可执行文件。<br>
                    安装成功后<b>不会自动启用</b>，请到「系统设置 → 主题」切换；模板编辑仍在「模板管理」。
                </div>
            </div>
            <div class="form-group" style="margin-bottom:0;">
                <button type="submit" class="btn btn-primary">上传并安装</button>
            </div>
        </form>
    </div>
</div>

<?php else: ?>
<!-- ===== 主题列表 ===== -->
<div class="panel">
    <div class="panel-header">
        <h3>主题列表</h3>
        <div class="panel-header-actions">
            <span>共 <?php echo count($__themes); ?> 个主题</span>
            <a class="btn-mini" href="<?php echo admin_url('Plugin', 'index', ['type' => 'theme', 'tab' => 'upload']); ?>">上传安装</a>
        </div>
    </div>
    <div class="panel-body" style="padding:0;">
        <?php if (empty($__themes)): ?>
        <div class="empty-hint" style="text-align:center;padding:40px 0;color:#888;">
            <p style="font-size:14px;margin:0;">template/ 目录下暂无主题</p>
        </div>
        <?php else: ?>
        <table class="data-table appcenter-table" style="margin-bottom:0;">
            <thead>
                <tr>
                    <th style="width:260px;">主题</th>
                    <th style="width:110px;">版本</th>
                    <th style="width:100px;">作者</th>
                    <th style="width:120px;">状态</th>
                    <th>操作</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($__themes as $theme): ?>
                <tr>
                    <td>
                        <strong><?php echo e($theme['title']); ?></strong>
                        <span class="appcenter-sub"><?php echo e($theme['name']); ?></span>
                        <?php $themeSource = (string)($theme['source'] ?? ''); ?>
                        <?php if ($themeSource === 'builtin' || !empty($theme['builtin'])): ?>
                        <span class="badge badge-muted">内置</span>
                        <?php elseif (!empty($theme['official'])): ?>
                        <span class="badge badge-success">官方</span>
                        <?php elseif ($themeSource === 'contribution'): ?>
                        <span class="badge badge-info">投稿</span>
                        <?php endif; ?>
                        <?php if (!empty($theme['parent'])): ?>
                        <span class="badge badge-muted" title="父主题">父：<?php echo e($theme['parent']); ?></span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <?php if (!empty($theme['installed'])): ?>
                            <?php echo $theme['version'] !== '' ? 'v' . e($theme['version']) : '—'; ?>
                            <?php if (!empty($theme['remote_version']) && (($theme['remote_status'] ?? '') === 'upgradable')): ?>
                            <span class="appcenter-upgrade">→ v<?php echo e($theme['remote_version']); ?></span>
                            <?php endif; ?>
                        <?php else: ?>
                            v<?php echo e((string)($theme['remote_version'] ?? '')); ?>
                        <?php endif; ?>
                    </td>
                    <td><?php echo e(($theme['author'] ?? '') !== '' ? $theme['author'] : '未知'); ?></td>
                    <td>
                        <?php if (!empty($theme['current'])): ?>
                        <span class="badge badge-success">当前启用</span>
                        <?php elseif (!empty($theme['installed'])): ?>
                        <span class="badge badge-muted">已安装</span>
                        <?php elseif (($theme['remote_status'] ?? '') === 'installable'): ?>
                        <span class="badge badge-info">可安装</span>
                        <?php else: ?>
                        <span class="badge badge-muted">未安装</span>
                        <?php endif; ?>
                    </td>
                    <td class="td-actions">
                        <?php if (!empty($theme['installed'])): ?>
                            <?php if (($theme['remote_status'] ?? '') === 'upgradable'): ?>
                            <form method="post" action="<?php echo admin_url('Plugin', 'upgradeThemeOnline'); ?>" style="display:inline;margin:0;"
                                  onsubmit="return confirm('确定在线升级主题「<?php echo e($theme['title']); ?>」到 v<?php echo e((string)$theme['remote_version']); ?>？升级前会自动备份旧版本。');">
                                <?php echo csrf_field(); ?>
                                <input type="hidden" name="name" value="<?php echo e($theme['name']); ?>">
                                <input type="hidden" name="version" value="<?php echo e((string)$theme['remote_version']); ?>">
                                <button type="submit" class="btn-mini btn-primary-mini">在线升级</button>
                            </form>
                            <?php endif; ?>

                            <?php if (!empty($theme['current'])): ?>
                            <span class="appcenter-hint">已启用</span>
                            <?php else: ?>
                            <form method="post" action="<?php echo admin_url('Plugin', 'themeEnable'); ?>" style="display:inline;margin:0;"
                                  onsubmit="return confirm('确定启用主题「<?php echo e($theme['title']); ?>」？前台将立即切换。');">
                                <?php echo csrf_field(); ?>
                                <input type="hidden" name="name" value="<?php echo e($theme['name']); ?>">
                                <button type="submit" class="btn-mini btn-success-mini">启用</button>
                            </form>
                            <?php endif; ?>

                            <?php if (!empty($theme['has_settings'])): ?>
                            <a href="<?php echo admin_url('Plugin', 'themeConfig', ['name' => $theme['name']]); ?>" class="btn-mini">配置</a>
                            <?php endif; ?>

                            <?php if (!empty($theme['builtin']) || empty($theme['has_manifest'])): ?>
                            <span class="appcenter-hint"><?php echo !empty($theme['builtin']) ? '内置主题' : '非应用中心安装'; ?></span>
                            <?php elseif (empty($theme['current'])): ?>
                            <form method="post" action="<?php echo admin_url('Plugin', 'uninstallTheme'); ?>" style="display:inline;margin:0;"
                                  onsubmit="return confirm('确定卸载主题「<?php echo e($theme['title']); ?>」吗？目录会移入 data/backup/themes/ 备份。');">
                                <?php echo csrf_field(); ?>
                                <input type="hidden" name="name" value="<?php echo e($theme['name']); ?>">
                                <button type="submit" class="btn-mini btn-danger-mini">卸载</button>
                            </form>
                            <?php endif; ?>
                        <?php else: ?>
                            <?php if (($theme['remote_status'] ?? '') === 'installable'): ?>
                            <form method="post" action="<?php echo admin_url('Plugin', 'installThemeOnline'); ?>" style="display:inline;margin:0;"
                                  onsubmit="return confirm('确定在线安装主题「<?php echo e($theme['title']); ?>」v<?php echo e((string)$theme['remote_version']); ?>？安装后不会自动启用。');">
                                <?php echo csrf_field(); ?>
                                <input type="hidden" name="name" value="<?php echo e($theme['name']); ?>">
                                <input type="hidden" name="version" value="<?php echo e((string)$theme['remote_version']); ?>">
                                <button type="submit" class="btn-mini btn-primary-mini">在线安装</button>
                            </form>
                            <?php else: ?>
                            <span class="appcenter-hint">仅远端提供</span>
                            <?php endif; ?>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
    </div>
</div>
<?php endif; ?>
<?php elseif ($tab === 'upload'): ?>
<!-- ===== 插件 · 上传安装 ===== -->
<div class="panel">
    <div class="panel-header">
        <h3>上传插件 ZIP 包</h3>
    </div>
    <div class="panel-body">
        <form method="post" action="<?php echo admin_url('Plugin', 'upload'); ?>" enctype="multipart/form-data" class="form-group" style="max-width:600px;">
            <?php echo csrf_field(); ?>
            <div class="form-group">
                <label>选择插件包</label>
                <input type="file" name="plugin_zip" accept=".zip" required style="padding:6px 0;">
                <div class="hint">支持格式：.zip ｜ 插件包根目录必须包含 plugin.json</div>
            </div>
            <div class="form-group" style="margin-bottom:0;">
                <button type="submit" class="btn btn-primary">上传并安装</button>
            </div>
        </form>
    </div>
</div>
<?php else: ?>
<!-- ===== 插件列表 ===== -->
<div class="panel">
    <div class="panel-header">
        <h3>插件列表</h3>
        <div class="panel-header-actions">
            <span>共 <?php echo count($plugins); ?> 个插件</span>
            <a class="btn-mini" href="<?php echo admin_url('Plugin', 'index', ['type' => 'plugin', 'tab' => 'upload']); ?>">上传安装</a>
        </div>
    </div>
    <div class="panel-body" style="padding:0;">
        <?php if (empty($plugins)): ?>
        <div class="empty-hint" style="text-align:center;padding:40px 0;color:#888;">
            <p style="font-size:14px;margin:0;">暂无可安装插件</p>
        </div>
        <?php else: ?>
        <table class="data-table appcenter-table" style="margin-bottom:0;">
            <thead>
                <tr>
                    <th style="width:220px;">插件名称</th>
                    <th style="width:140px;">版本</th>
                    <th>功能介绍</th>
                    <th style="width:100px;">作者</th>
                    <th style="width:90px;">状态</th>
                    <th style="width:280px;">操作</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($plugins as $name => $plugin): ?>
                <?php
                $installed     = !empty($plugin['installed']);
                $enabled       = !empty($plugin['enabled']);
                $hasUpgrade    = !empty($plugin['has_upgrade']);
                $remoteUpg     = !empty($plugin['remote_upgradable']);
                $source        = isset($plugin['source']) ? $plugin['source'] : 'local';
                $remoteVer     = isset($plugin['remote_version']) ? (string)$plugin['remote_version'] : '';
                $diskVer       = isset($plugin['version']) ? (string)$plugin['version'] : '';
                $installedVer  = isset($plugin['installed_version']) ? (string)$plugin['installed_version'] : '';
                $canOnlineInstall = (!$installed && in_array($source, ['remote', 'both'], true) && $remoteVer !== '');
                $pluginTitle   = (string)($plugin['title'] ?? $name);
                ?>
                <tr>
                    <td>
                        <strong><?php echo e($pluginTitle); ?></strong>
                        <?php if (!empty($plugin['official'])): ?>
                        <span class="badge badge-success" style="margin-left:6px;">官方</span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <?php if ($installed): ?>
                            v<?php echo e($installedVer !== '' ? $installedVer : $diskVer); ?>
                            <?php if ($remoteUpg && $remoteVer !== ''): ?>
                            <span class="appcenter-upgrade">→ v<?php echo e($remoteVer); ?></span>
                            <?php elseif ($hasUpgrade): ?>
                            <span class="appcenter-upgrade">→ v<?php echo e($diskVer); ?></span>
                            <?php endif; ?>
                        <?php else: ?>
                            v<?php echo e($diskVer !== '' ? $diskVer : $remoteVer); ?>
                        <?php endif; ?>
                    </td>
                    <td><div class="appcenter-desc"><?php echo e($plugin['description'] ?? '暂无简介'); ?></div></td>
                    <td><?php echo e($plugin['author'] ?? '未知'); ?></td>
                    <td>
                        <?php if ($enabled): ?>
                        <span class="badge badge-success">已启用</span>
                        <?php elseif ($installed): ?>
                        <span class="badge badge-muted">已停用</span>
                        <?php else: ?>
                        <span class="badge badge-muted">未安装</span>
                        <?php endif; ?>
                    </td>
                    <td class="td-actions">
                        <?php if ($installed): ?>
                            <?php if ($enabled): ?>
                            <form method="post" action="<?php echo admin_url('Plugin', 'disable'); ?>" style="display:inline;margin:0;"
                                  onsubmit="return confirm('确定停用此插件？')">
                                <input type="hidden" name="name" value="<?php echo e($name); ?>">
                                <?php echo csrf_field(); ?>
                                <button type="submit" class="btn-mini">停用</button>
                            </form>
                            <?php else: ?>
                            <form method="post" action="<?php echo admin_url('Plugin', 'enable'); ?>" style="display:inline;margin:0;">
                                <input type="hidden" name="name" value="<?php echo e($name); ?>">
                                <?php echo csrf_field(); ?>
                                <button type="submit" class="btn-mini btn-success-mini">启用</button>
                            </form>
                            <?php endif; ?>

                            <?php if (!empty($plugin['has_config'])): ?>
                            <a href="<?php echo admin_url('Plugin', 'config', ['name' => $name]); ?>" class="btn-mini">配置</a>
                            <?php endif; ?>

                            <?php if ($remoteUpg && $remoteVer !== ''): ?>
                            <form method="post" action="<?php echo admin_url('Plugin', 'upgradeOnline'); ?>" style="display:inline;margin:0;"
                                  onsubmit="return confirmOnline('<?php echo e($pluginTitle); ?>', '<?php echo e($installedVer); ?>', '<?php echo e($remoteVer); ?>')">
                                <input type="hidden" name="name" value="<?php echo e($name); ?>">
                                <input type="hidden" name="version" value="<?php echo e($remoteVer); ?>">
                                <?php echo csrf_field(); ?>
                                <button type="submit" class="btn-mini btn-primary-mini">在线升级</button>
                            </form>
                            <?php elseif ($hasUpgrade): ?>
                            <form method="post" action="<?php echo admin_url('Plugin', 'upgrade'); ?>" style="display:inline;margin:0;"
                                  onsubmit="return confirm('确定把插件 <?php echo e($pluginTitle); ?> 从 v<?php echo e($installedVer); ?> 升级到 v<?php echo e($diskVer); ?>？')">
                                <input type="hidden" name="name" value="<?php echo e($name); ?>">
                                <?php echo csrf_field(); ?>
                                <button type="submit" class="btn-mini">升级</button>
                            </form>
                            <?php endif; ?>

                            <a href="<?php echo admin_url('Plugin', 'uninstall', ['name' => $name]); ?>" class="btn-mini btn-danger-mini"
                               onclick="return confirm('确定卸载此插件？此操作不可恢复！')">卸载</a>
                        <?php else: ?>
                            <?php if ($canOnlineInstall): ?>
                            <form method="post" action="<?php echo admin_url('Plugin', 'installOnline'); ?>" style="display:inline;margin:0;"
                                  onsubmit="return confirmOnline('<?php echo e($pluginTitle); ?>', '', '<?php echo e($remoteVer); ?>')">
                                <input type="hidden" name="name" value="<?php echo e($name); ?>">
                                <input type="hidden" name="version" value="<?php echo e($remoteVer); ?>">
                                <?php echo csrf_field(); ?>
                                <button type="submit" class="btn-mini btn-primary-mini">在线安装</button>
                            </form>
                            <?php else: ?>
                            <form method="post" action="<?php echo admin_url('Plugin', 'install'); ?>" style="display:inline;margin:0;"
                                  onsubmit="return confirm('确定安装插件 <?php echo e($pluginTitle); ?>？')">
                                <input type="hidden" name="name" value="<?php echo e($name); ?>">
                                <?php echo csrf_field(); ?>
                                <button type="submit" class="btn-mini btn-primary-mini">安装</button>
                            </form>
                            <?php endif; ?>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
    </div>
</div>
<?php endif; ?>

<style>
.plugin-source-toggle { font-size: 13px; color: #2563eb; text-decoration: none; white-space: nowrap; }
.plugin-source-toggle:hover { text-decoration: underline; }
.appcenter-panels { display: grid; grid-template-columns: 1fr 1fr; gap: 16px; align-items: stretch; margin-bottom: 16px; }
.appcenter-panels > .panel { display: flex; flex-direction: column; }
.appcenter-panels > .panel > .panel-body { flex: 1; }
@media (max-width: 900px) { .appcenter-panels { grid-template-columns: 1fr; } }
</style>
<script>
function togglePluginSource() {
    var box = document.getElementById('plugin-source-box');
    if (!box) { return; }
    var open = (box.style.display === 'none' || box.style.display === '');
    box.style.display = open ? 'block' : 'none';
    if (open) {
        var el = document.getElementById('plugin-source-url');
        if (el) { el.focus(); }
    }
}

function pluginAjax(url, data, done) {
    var xhr = new XMLHttpRequest();
    xhr.open('POST', url, true);
    xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
    xhr.onreadystatechange = function() {
        if (xhr.readyState === 4) {
            if (xhr.status === 200) {
                try { done(null, JSON.parse(xhr.responseText)); }
                catch (e) { done('响应解析失败'); }
            } else if (xhr.status === 401 || xhr.status === 403) {
                done('未登录或无权限');
            } else {
                done('请求失败 (' + xhr.status + ')');
            }
        }
    };
    xhr.send(data);
}

function savePluginSource() {
    var btn = document.getElementById('btn-save-source');
    var msg = document.getElementById('plugin-source-msg');
    var el = document.getElementById('plugin-source-url');
    if (!btn || btn.disabled) { return; }
    btn.disabled = true;
    msg.textContent = '保存中…';
    var fd = new FormData();
    fd.append('url', el.value.trim());
    pluginAjax('<?php echo admin_url("Plugin", "saveSource"); ?>', fd, function(err, res) {
        btn.disabled = false;
        if (err) { msg.textContent = err; return; }
        msg.textContent = (res && res.message) || (res && res.success ? '已保存' : '保存失败');
        if (res && res.success) {
            var box = document.getElementById('plugin-source-box');
            if (box) { box.style.display = 'none'; }
            setTimeout(function() { window.location.reload(); }, 600);
        }
    });
}

function checkAllRemote() {
    var btn = document.getElementById('btn-check-remote');
    var msg = document.getElementById('plugin-source-msg');
    if (!btn || btn.disabled) { return; }
    btn.disabled = true;
    if (msg) { msg.textContent = '正在检查插件与主题…'; }
    pluginAjax('<?php echo admin_url("Plugin", "checkAllRemote"); ?>', null, function(err, res) {
        btn.disabled = false;
        if (err) { if (msg) { msg.textContent = err; } return; }
        if (msg) { msg.textContent = (res && res.message) || '检查完成'; }
        setTimeout(function() { window.location.reload(); }, 1200);
    });
}

function fillDefaultSource() {
    var el = document.getElementById('plugin-source-url');
    var def = el.getAttribute('placeholder') || '';
    if (def) { el.value = def; el.focus(); }
}

/** 在线安装 / 在线升级的确认提示（含来源与版本） */
function confirmOnline(title, fromVer, toVer) {
    var tip = fromVer
        ? '确定在线升级「' + title + '」：v' + fromVer + ' → v' + toVer + '？'
        : '确定在线安装「' + title + '」v' + toVer + '？';
    return confirm(tip + '\n将从接口下载插件包并执行白名单/签名校验，请勿关闭页面。');
}
</script>