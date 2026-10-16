<?php
/**
 * 应用中心视图（Tab 版）
 *
 * @var string $tab       当前Tab: list / installed / available / upload
 * @var array  $plugins   插件列表
 * @var array  $admin     管理员信息
 * @var string $success   成功消息
 * @var string $error     错误消息
 */

$tabs = [
    'list'      => '插件列表',
    'upload'    => '上传安装',
];

if (!isset($tabs[$tab])) {
    $tab = 'list';
}
?>

<?php if (!empty($success)): ?>
<div class="alert alert-success"><?php echo e($success); ?></div>
<?php endif; ?>
<?php if (!empty($error)): ?>
<div class="alert alert-error"><?php echo e($error); ?></div>
<?php endif; ?>

<div class="page-header">
    <h2>应用中心</h2>
    <p class="page-desc">管理插件的安装、启用、配置与卸载，扩展系统功能。</p>
</div>

<!-- Tab 导航 -->
<div class="tab-nav" style="margin-bottom:20px;">
    <?php foreach ($tabs as $key => $label): ?>
    <a href="<?php echo admin_url('Plugin', 'index', ['tab' => $key]); ?>" class="tab-item <?php echo $tab === $key ? 'active' : ''; ?>">
        <?php echo e($label); ?>
    </a>
    <?php endforeach; ?>
</div>

<?php if ($tab === 'upload'): ?>
<!-- ===== 上传安装 Tab ===== -->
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
<!-- ===== 插件列表 Tab ===== -->
<div class="panel">
    <div class="panel-header">
        <h3>插件列表</h3>
        <span style="font-size:13px;color:#888;">共 <?php echo count($plugins); ?> 个插件</span>
    </div>
    <div class="panel-body" style="padding:0;">
        <?php if (empty($plugins)): ?>
        <div class="empty-hint" style="text-align:center;padding:40px 0;color:#888;">
            <p style="font-size:14px;margin:0;">
                <?php if ($tab === 'installed'): ?>暂无已安装插件<?php else: ?>暂无可安装插件<?php endif; ?>
            </p>
        </div>
        <?php else: ?>
        <table class="data-table" style="margin-bottom:0;">
            <thead>
                <tr>
                    <th style="width:180px;">插件名称</th>
                    <th style="width:70px;">版本</th>
                    <th>功能介绍</th>
                    <th style="width:140px;">作者</th>
                    <th style="width:90px;">状态</th>
                    <th style="width:200px;">操作</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($plugins as $name => $plugin): ?>
                <tr>
                    <td>
                        <strong><?php echo e($plugin['title'] ?? $name); ?></strong>
                        <?php if (!empty($plugin['official']) && $plugin['official']): ?>
                        <span class="badge badge-success" style="margin-left:4px;">官方</span>
                        <?php endif; ?>
                    </td>
                    <td>v<?php echo e($plugin['version'] ?? '-'); ?></td>
                    <td style="max-width:300px;word-break:break-word;"><?php echo e($plugin['description'] ?? '暂无简介'); ?></td>
                    <td><?php echo e($plugin['author'] ?? '未知'); ?></td>
                    <td>
                        <?php if ($plugin['installed'] ?? false): ?>
                            <?php if ($plugin['enabled'] ?? false): ?>
                            <span class="badge badge-success">已启用</span>
                            <?php else: ?>
                            <span class="badge badge-muted">已停用</span>
                            <?php endif; ?>
                        <?php else: ?>
                        <span class="badge badge-muted">未安装</span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <div class="data-table actions" style="justify-content:flex-start;">
                            <?php if ($plugin['installed'] ?? false): ?>
                                <?php if ($plugin['enabled'] ?? false): ?>
                                <form method="post" action="<?php echo admin_url('Plugin', 'disable'); ?>" style="display:inline;" onsubmit="return confirm('确定停用此插件？')">
                                    <input type="hidden" name="name" value="<?php echo e($name); ?>">
                                    <?php echo csrf_field(); ?>
                                    <button type="submit" class="btn btn-warning btn-sm">停用</button>
                                </form>
                                <?php else: ?>
                                <form method="post" action="<?php echo admin_url('Plugin', 'enable'); ?>" style="display:inline;">
                                    <input type="hidden" name="name" value="<?php echo e($name); ?>">
                                    <?php echo csrf_field(); ?>
                                    <button type="submit" class="btn btn-success btn-sm">启用</button>
                                </form>
                                <?php endif; ?>
                                <?php if (!empty($plugin['has_config'])): ?>
                                <a href="<?php echo admin_url('Plugin', 'config', ['name' => $name]); ?>" class="btn btn-default btn-sm">配置</a>
                                <?php endif; ?>
                                <a href="<?php echo admin_url('Plugin', 'uninstall', ['name' => $name]); ?>" class="btn btn-danger btn-sm" onclick="return confirm('确定卸载此插件？此操作不可恢复！')">卸载</a>
                            <?php else: ?>
                            <form method="post" action="<?php echo admin_url('Plugin', 'install'); ?>" style="display:inline;" onsubmit="return confirm('确定安装插件 <?php echo e($plugin['title'] ?? $name); ?>？')">
                                <input type="hidden" name="name" value="<?php echo e($name); ?>">
                                <?php echo csrf_field(); ?>
                                <button type="submit" class="btn btn-primary btn-sm">安装</button>
                            </form>
                            <?php endif; ?>
                        </div>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
    </div>
</div>
<?php endif; ?>
