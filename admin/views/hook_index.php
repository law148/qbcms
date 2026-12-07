<?php
/**
 * Hook 事件中心调试视图
 *
 * 接收变量：
 * @var bool   $debugEnabled  调试模式是否开启
 * @var bool   $saved         是否刚保存过配置
 * @var array  $listeners     已注册监听器 [event => [priority, callback, once, id]...]
 * @var int    $listenerCount 当前注册监听器总数
 * @var array  $logLines      触发日志行（倒序）
 * @var int    $logSize       日志文件字节数
 * @var bool   $logExists     日志文件是否存在
 * @var array  $events        内置事件清单 [name, desc, listeners]
 * @var array  $admin         管理员信息
 */

$cleared = (int)input('cleared', 0, 'get');
?>

<?php if (!empty($saved)): ?>
<div class="alert alert-success"><strong>✓ 保存成功！</strong> Hook 调试设置已更新。</div>
<?php endif; ?>
<?php if (!empty($cleared)): ?>
<div class="alert alert-success"><strong>✓ 清空成功！</strong> Hook 触发日志已清空。</div>
<?php endif; ?>

<div class="page-header">
    <div class="page-header-left">
        <h2>Hook 调试</h2>
        <p class="page-desc">事件中心调试与监控：查看可用的业务事件、已注册监听器与触发日志</p>
    </div>
</div>

<?php include __DIR__ . '/hook_panel.php'; ?>
