<?php
/**
 * Hook 调试面板（后台「更多工具 → Hook 调试」页面使用）
 *
 * 接收变量：
 * @var bool   $debugEnabled  调试模式是否开启
 * @var array  $listeners     已注册监听器 [event => [priority, callback_desc, once, id]...]
 * @var int    $listenerCount 当前注册监听器总数
 * @var array  $logLines      触发日志行（倒序）
 * @var int    $logSize       日志文件字节数
 * @var bool   $logExists     日志文件是否存在
 * @var array  $events        内置事件清单 [name, desc, listeners]
 */
$hookClearUrl = admin_url('Hook', 'clear');
?>
<div class="qbh-wrap">

    <!-- 调试开关 -->
    <div class="panel">
        <div class="panel-title">调试开关</div>
        <form method="post" action="<?php echo admin_url('Hook'); ?>">
            <div class="form-group" style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:14px;">
                <label style="min-width:140px;"><strong>记录触发日志</strong></label>
                <label style="display:flex;align-items:center;gap:6px;cursor:pointer;">
                    <input type="checkbox" name="hook_debug" value="1" <?php echo $debugEnabled ? 'checked' : ''; ?>>
                    <span>开启后，每次事件触发都会写入日志（默认关闭，建议仅开发调试时开启）</span>
                </label>
            </div>
            <div class="form-group" style="margin-bottom:0;">
                <button type="submit" class="btn btn-primary">保存设置</button>
            </div>
        </form>
    </div>

    <!-- 事件清单 -->
    <div class="panel">
        <div class="panel-title">内置业务事件（供插件开发参考）</div>
        <table class="table table-hover">
            <thead>
                <tr>
                    <th style="width:32%;">事件名称</th>
                    <th>说明</th>
                    <th style="width:90px;">监听器数</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($events)): ?>
                <tr><td colspan="3" style="text-align:center;color:#999;padding:24px 0;">暂无内置事件</td></tr>
                <?php else: ?>
                <?php foreach ($events as $ev): ?>
                <tr>
                    <td><code><?php echo e($ev['name']); ?></code></td>
                    <td><?php echo e($ev['desc']); ?></td>
                    <td><?php echo (int)$ev['listeners']; ?></td>
                </tr>
                <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
        <p style="margin:10px 0 0;font-size:12px;color:#888;">
            提示：插件可在全局入口调用 <code>hook('article.after_create', function($id, $data){ ... })</code> 或
            <code>add_filter('article.before_create', function($data){ return $data; })</code> 订阅以上事件。
            Action 用 <code>hook()</code> 触发、Filter 用 <code>apply_filter()</code> 触发。
        </p>
    </div>

    <!-- 当前监听器 -->
    <div class="panel">
        <div class="panel-title">当前已注册监听器（共 <?php echo (int)$listenerCount; ?> 个）</div>
        <?php if (empty($listeners)): ?>
        <p style="color:#999;padding:12px 0;">当前请求未注册任何监听器。插件注册后，这里会显示其回调与优先级。</p>
        <?php else: ?>
        <table class="table table-hover">
            <thead>
                <tr>
                    <th style="width:32%;">事件</th>
                    <th>回调</th>
                    <th style="width:80px;">优先级</th>
                    <th style="width:80px;">一次性</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($listeners as $event => $items): ?>
                <?php foreach ($items as $it): ?>
                <tr>
                    <td><code><?php echo e($event); ?></code></td>
                    <td><code><?php echo e($it['callback_desc']); ?></code></td>
                    <td><?php echo (int)$it['priority']; ?></td>
                    <td><?php echo $it['once'] ? '是' : '否'; ?></td>
                </tr>
                <?php endforeach; ?>
                <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
    </div>

    <!-- 触发日志 -->
    <div class="panel">
        <div class="panel-title">
            触发日志
            <span style="font-size:12px;color:#999;font-weight:normal;">
                <?php if ($logExists): ?>
                （<?php echo count($logLines); ?> 条 / <?php echo round($logSize / 1024, 1); ?> KB，最近在前）
                <?php else: ?>
                （暂无日志）
                <?php endif; ?>
            </span>
        </div>

        <?php if (!$debugEnabled): ?>
        <div class="alert-warning" style="margin-bottom:12px;"><strong>提示：</strong>调试开关未开启，不会记录触发日志。开启后前台/后台发生业务操作（发布文章、评论、留言、会员注册等）时会自动记录。</div>
        <?php endif; ?>

        <?php if (empty($logLines)): ?>
        <p style="color:#999;padding:12px 0;">暂无触发记录<?php echo $debugEnabled ? '，执行一次业务操作后再来查看。' : '。'; ?></p>
        <?php else: ?>
        <div class="qbh-log">
            <?php foreach ($logLines as $line): ?><?php echo e($line); ?><?php echo "\n"; ?><?php endforeach; ?>
        </div>
        <div style="margin-top:12px;">
            <form method="post" action="<?php echo e($hookClearUrl); ?>"
                  onsubmit="return confirm('确定清空全部 Hook 触发日志吗？');">
                <button type="submit" class="btn btn-danger btn-sm">清空日志</button>
            </form>
        </div>
        <?php endif; ?>
    </div>
</div>

<style>
/* 全部选择器限定在 .qbh-wrap 内，避免影响页面上其它面板样式 */
.qbh-wrap .panel { background:#fff; border:1px solid #e3e6ef; border-radius:10px; padding:18px 20px; margin-bottom:16px; }
.qbh-wrap .panel-title { font-size:15px; font-weight:600; color:#333; margin-bottom:14px; padding-bottom:10px; border-bottom:1px solid #f0f2f7; }
.qbh-wrap code { background:#f4f6fb; border:1px solid #e6e9f2; border-radius:4px; padding:1px 6px; font-size:12px; color:#4050b5; }
.qbh-wrap .alert-warning { background:#fff8e6; border:1px solid #f5e2b0; color:#8a6d1a; border-radius:8px; padding:10px 14px; font-size:13px; }
.qbh-wrap .btn-danger { background:#d9534f; border:1px solid #d43f3a; }
.qbh-wrap .btn-sm { padding:5px 14px; font-size:13px; }
.qbh-log { background:#1e1e1e;color:#d4d4d4;border-radius:6px;padding:12px 14px;font-family:Consolas,Monaco,monospace;font-size:12px;line-height:1.7;max-height:420px;overflow:auto;white-space:pre-wrap;word-break:break-all; }
</style>
