<?php
/**
 * 附件汇总视图（按业务归档版）
 *
 * 只按业务展示：每笔业务一张卡片、一份打包；资料明细与会员可见性设置在卡片内展开。
 *
 * 接收变量：
 * @var array  $byBusiness 当前页业务（每项含 business_id/receipt_no/title/biz_type_name/member_display/payload/stage/count/size/visible/internal/items）
 * @var array  $stats      全量统计（total/size/size_text/visible/internal/business）
 * @var int    $totalBiz   业务总数
 * @var int    $page       当前页
 * @var int    $pageSize   每页业务数
 * @var int    $totalPages 总页数
 * @var bool   $changed    是否刚切换过可见性
 * @var string $error      错误信息
 * @var array  $admin      当前管理员
 */

if (!function_exists('attachment_biz_page_url')) {
    /**
     * 业务分页链接
     */
    function attachment_biz_page_url($page) {
        return admin_url('Attachment', 'index', ['page' => (int)$page]);
    }
}
?>
<?php if (!empty($error)): ?>
<div class="alert alert-error"><strong>错误：</strong><?php echo e($error); ?></div>
<?php endif; ?>
<?php if (!empty($changed)): ?>
<div class="alert alert-success"><strong>✓</strong> 会员可见性已更新。</div>
<?php endif; ?>

<div class="page-header">
    <div class="page-header-left">
        <h2>附件汇总</h2>
        <p class="page-desc">按业务归档：一笔业务一份打包（申请材料 + 全部环节资料），展开可查看资料明细与会员可见性。</p>
    </div>
    <div class="page-header-right">
        <a href="<?php echo admin_url('Attachment', 'export'); ?>" class="btn" style="background:#1a73e8;text-decoration:none;">导出 CSV 清单</a>
    </div>
</div>

<div style="display:flex;gap:12px;flex-wrap:wrap;margin-bottom:14px;">
    <div class="panel" style="flex:1;min-width:150px;margin:0;">
        <div class="panel-body" style="padding:14px 16px;">
            <div style="font-size:12px;color:#64748b;">业务条数</div>
            <div style="font-size:22px;font-weight:600;color:#0f172a;"><?php echo (int)$stats['business']; ?></div>
            <div style="font-size:12px;color:#94a3b8;">有待归档资料的业务</div>
        </div>
    </div>
    <div class="panel" style="flex:1;min-width:150px;margin:0;">
        <div class="panel-body" style="padding:14px 16px;">
            <div style="font-size:12px;color:#64748b;">资料总数</div>
            <div style="font-size:22px;font-weight:600;color:#0f172a;"><?php echo (int)$stats['total']; ?></div>
            <div style="font-size:12px;color:#94a3b8;">申请材料 + 环节资料</div>
        </div>
    </div>
    <div class="panel" style="flex:1;min-width:150px;margin:0;">
        <div class="panel-body" style="padding:14px 16px;">
            <div style="font-size:12px;color:#64748b;">占用空间</div>
            <div style="font-size:22px;font-weight:600;color:#0f172a;"><?php echo e($stats['size_text']); ?></div>
            <div style="font-size:12px;color:#94a3b8;">按文件实际体积统计</div>
        </div>
    </div>
    <div class="panel" style="flex:1;min-width:150px;margin:0;">
        <div class="panel-body" style="padding:14px 16px;">
            <div style="font-size:12px;color:#64748b;">会员可见 / 仅内部</div>
            <div style="font-size:22px;font-weight:600;color:#15803d;"><?php echo (int)$stats['visible']; ?>
                <span style="color:#b45309;font-size:16px;">/ <?php echo (int)$stats['internal']; ?></span>
            </div>
            <div style="font-size:12px;color:#94a3b8;">可自行调整每份资料</div>
        </div>
    </div>
</div>

<?php if (empty($byBusiness)): ?>
<div class="panel">
    <div class="panel-body" style="padding:40px;text-align:center;color:#999;">暂无业务资料</div>
</div>
<?php else: ?>
    <?php foreach ($byBusiness as $b): ?>
    <div class="panel" style="margin-bottom:12px;">
        <div class="panel-body" style="padding:14px 16px;">
            <div style="display:flex;gap:16px;align-items:flex-start;flex-wrap:wrap;">
                <div style="flex:1;min-width:240px;">
                    <div style="font-size:14px;font-weight:600;color:#1f2937;">
                        <span style="color:#2b4eff;"><?php echo e($b['receipt_no']); ?></span>
                        · <?php echo e($b['title']); ?>
                    </div>
                    <div style="font-size:12px;color:#64748b;margin-top:4px;">
                        <?php echo e($b['biz_type_name']); ?> · 会员：<?php echo e($b['member_display']); ?>
                    </div>
                    <div style="font-size:12px;color:#94a3b8;margin-top:2px;">
                        申请材料 <?php echo (int)$b['payload']; ?> 份 · 环节资料 <?php echo (int)$b['stage']; ?> 份
                        · 合计 <?php echo e(\qbcms\Core\StageAttachments::humanSize((int)$b['size'])); ?>
                        · 会员可见 <?php echo (int)$b['visible']; ?> / 仅内部 <?php echo (int)$b['internal']; ?>
                    </div>
                </div>
                <div style="display:flex;gap:8px;align-items:center;">
                    <a href="<?php echo admin_url('Attachment', 'package', ['id' => (int)$b['business_id']]); ?>"
                       class="btn" style="background:#1a73e8;text-decoration:none;">打包下载 zip</a>
                </div>
            </div>

            <details style="margin-top:10px;">
                <summary style="cursor:pointer;font-size:13px;color:#1f5fa9;">资料明细（<?php echo (int)$b['count']; ?> 份）</summary>
                <div style="overflow-x:auto;margin-top:8px;">
                    <table class="data-table" style="font-size:12px;">
                        <thead>
                            <tr>
                                <th>资料名称</th>
                                <th style="width:150px;">来源</th>
                                <th style="width:80px;">大小</th>
                                <th style="width:130px;">时间</th>
                                <th style="width:90px;">可见性</th>
                                <th style="width:150px;">操作</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ((array)$b['items'] as $it): ?>
                            <tr>
                                <td style="word-break:break-all;">
                                    <a href="<?php echo e($it['path']); ?>" target="_blank" rel="noopener" style="color:#1f5fa9;text-decoration:underline;"><?php echo e($it['name']); ?></a>
                                </td>
                                <td style="color:#475569;"><?php echo e($it['source']); ?></td>
                                <td style="color:#64748b;"><?php echo e(\qbcms\Core\StageAttachments::humanSize((int)$it['size'])); ?></td>
                                <td style="color:#64748b;"><?php echo !empty($it['time']) ? e(date('Y-m-d H:i', (int)$it['time'])) : '-'; ?></td>
                                <td>
                                    <?php if ((int)$it['visible'] === \qbcms\Core\StageAttachments::VISIBLE_MEMBER): ?>
                                    <span class="badge" style="background:#e7f7ed;color:#15803d;">会员可见</span>
                                    <?php else: ?>
                                    <span class="badge" style="background:#fff4e5;color:#b45309;">仅内部</span>
                                    <?php endif; ?>
                                </td>
                                <td style="white-space:nowrap;">
                                    <?php if ($it['kind'] === 'stage'): ?>
                                    <form method="post" action="<?php echo admin_url('Attachment', 'toggle'); ?>" style="display:inline;">
                                        <?php echo csrf_field(); ?>
                                        <input type="hidden" name="business_id" value="<?php echo (int)$it['business_id']; ?>">
                                        <input type="hidden" name="stage_key" value="<?php echo e($it['stage_key']); ?>">
                                        <input type="hidden" name="path" value="<?php echo e($it['path']); ?>">
                                        <input type="hidden" name="visible" value="<?php echo (int)$it['visible'] === 1 ? 0 : 1; ?>">
                                        <button type="submit" class="btn-mini" style="white-space:nowrap;">
                                            <?php echo (int)$it['visible'] === 1 ? '设为仅内部' : '设为会员可见'; ?>
                                        </button>
                                    </form>
                                    <?php else: ?>
                                    <span style="color:#94a3b8;">会员自带</span>
                                    <?php endif; ?>
                                    <a href="<?php echo e($it['path']); ?>" download class="btn-mini" style="text-decoration:none;margin-left:4px;">下载</a>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </details>
        </div>
    </div>
    <?php endforeach; ?>

    <?php if ($totalPages > 1): ?>
    <div style="display:flex;gap:6px;align-items:center;justify-content:center;padding:14px 0;">
        <?php if ($page > 1): ?>
        <a href="<?php echo attachment_biz_page_url($page - 1); ?>" class="btn-mini" style="text-decoration:none;">上一页</a>
        <?php endif; ?>
        <?php
        $start = max(1, $page - 3);
        $end   = min($totalPages, $page + 3);
        for ($p = $start; $p <= $end; $p++):
        ?>
        <a href="<?php echo attachment_biz_page_url($p); ?>"
           class="btn-mini" style="text-decoration:none;<?php echo $p === $page ? 'background:#1a73e8;color:#fff;' : ''; ?>"><?php echo (int)$p; ?></a>
        <?php endfor; ?>
        <?php if ($page < $totalPages): ?>
        <a href="<?php echo attachment_biz_page_url($page + 1); ?>" class="btn-mini" style="text-decoration:none;">下一页</a>
        <?php endif; ?>
        <span style="font-size:12px;color:#94a3b8;">第 <?php echo (int)$page; ?> / <?php echo (int)$totalPages; ?> 页，共 <?php echo (int)$totalBiz; ?> 笔业务</span>
    </div>
    <?php endif; ?>
<?php endif; ?>