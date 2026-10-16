<?php
/**
 * 静态 HTML 管理视图
 *
 * 接收变量：
 * @var string $msg   提示消息
 * @var string $type  提示类型（success / warning / error / info）
 */
$typeClass = 'alert-info';
switch ($type) {
    case 'success': $typeClass = 'alert-success'; break;
    case 'warning': $typeClass = 'alert-warning'; break;
    case 'error':   $typeClass = 'alert-error';   break;
}

$staticEnabled = site_config('html_static_enable', '0') === '1';
$autoEnabled   = site_config('html_static_auto', '0') === '1';
?>

<div class="page-header">
    <h2>静态 HTML 管理</h2>
    <p class="page-desc">一键生成或清理全站静态 HTML 文件，减轻服务器压力。</p>
</div>

<?php if (!empty($msg)): ?>
<div class="alert <?php echo $typeClass; ?>">
    <?php echo e($msg); ?>
</div>
<?php endif; ?>

<div class="panel">
    <div class="panel-header"><h3>当前状态</h3></div>
    <div class="panel-body">
        <div class="status-grid">
            <div class="status-item">
                <span class="status-label">静态生成</span>
                <span class="status-value <?php echo $staticEnabled ? 'on' : 'off'; ?>">
                    <?php echo $staticEnabled ? '已启用' : '已关闭'; ?>
                </span>
            </div>
            <div class="status-item">
                <span class="status-label">自动更新</span>
                <span class="status-value <?php echo $autoEnabled ? 'on' : 'off'; ?>">
                    <?php echo $autoEnabled ? '已启用' : '已关闭'; ?>
                </span>
            </div>
            <div class="status-item">
                <span class="status-label">开关位置</span>
                <span class="status-value">
                    <a href="<?php echo admin_url('Settings', 'index', ['tab' => 'system']); ?>">前往设置 → 系统功能</a>
                </span>
            </div>
        </div>
    </div>
</div>

<div class="panel">
    <div class="panel-header"><h3>操作</h3></div>
    <div class="panel-body">
        <div class="action-row">
            <form method="post" action="<?php echo admin_url('StaticHtml', 'generate'); ?>" class="inline-form">
                <button type="submit" class="btn btn-primary" onclick="return confirm('确定要一键生成全部静态页面吗？耗时取决于文章数量。');">
                    一键生成静态页面
                </button>
            </form>
            <form method="post" action="<?php echo admin_url('StaticHtml', 'clear'); ?>" class="inline-form">
                <button type="submit" class="btn btn-danger" onclick="return confirm('确定要删除全部静态文件吗？操作不可恢复。');">
                    清理全部静态文件
                </button>
            </form>
        </div>
        <div class="hint">一键生成：首页 + 所有栏目页 + 所有已发布文章 + 所有单页</div>
    </div>
</div>

<div class="panel">
    <div class="panel-header"><h3>目录说明</h3></div>
    <div class="panel-body">
        <ul class="dir-list">
            <li><code>static/index.html</code> — 首页</li>
            <li><code>static/list/{id}.html</code> — 栏目页</li>
            <li><code>static/article/{id}.html</code> — 文章页</li>
            <li><code>static/page/{id}.html</code> — 单页</li>
        </ul>
        <div class="hint">需配合 IIS / Nginx / Apache 伪静态规则，使 static/ 目录优先命中。</div>
    </div>
</div>

<style>
.status-grid { display: flex; gap: 40px; flex-wrap: wrap; }
.status-item { display: flex; flex-direction: column; gap: 4px; }
.status-label { font-size: 13px; color: #999; }
.status-value { font-size: 16px; font-weight: 500; color: #333; }
.status-value.on  { color: #52c41a; }
.status-value.off { color: #999; }
.status-value a { color: #4A6CF7; text-decoration: none; }
.status-value a:hover { text-decoration: underline; }
.action-row { display: flex; gap: 16px; align-items: center; flex-wrap: wrap; margin-bottom: 8px; }
.inline-form { display: inline-block; }
.hint { font-size: 12px; color: #999; margin-top: 8px; }
.dir-list { list-style: none; padding: 0; margin: 0; }
.dir-list li { font-size: 13px; color: #555; padding: 4px 0; }
.dir-list code { background: #f5f5f5; padding: 2px 6px; border-radius: 3px; font-size: 12px; }
.alert { padding: 12px 16px; border-radius: 4px; margin-bottom: 16px; font-size: 14px; }
.alert-success { background: #f0fff0; border: 1px solid #b7eb8f; color: #389e0d; }
.alert-warning { background: #fffbe6; border: 1px solid #ffe58f; color: #d48806; }
.alert-error   { background: #fff2f0; border: 1px solid #ffccc7; color: #cf1322; }
.alert-info    { background: #e6f7ff; border: 1px solid #91d5ff; color: #1890ff; }
</style>
