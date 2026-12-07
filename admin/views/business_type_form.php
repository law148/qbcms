<?php
/**
 * 业务类型新建 / 编辑视图
 *
 * 接收变量：
 * @var int   $id       0 = 新建
 * @var array $row      当前记录（编辑时）
 * @var array $permMap  会员权限键 => 名称
 * @var array $models   内容模型（name,title）
 * @var array $forms    表单定义（biz_type,name）
 * @var array $categories 栏目清单（id,name,model）
 * @var array $admin    管理员信息
 */
$errorMsg = (string)input('error', '', 'get');
$isEdit   = !empty($row);
$key      = $isEdit ? (string)$row['biz_key'] : '';
$isSys    = $isEdit && !empty($row['is_system']);
$val = function ($field, $default = '') use ($row, $isEdit) {
    return $isEdit && isset($row[$field]) ? $row[$field] : $default;
};
?>

<?php if ($errorMsg !== ''): ?>
<div class="alert alert-error"><strong>保存失败：</strong><?php echo e($errorMsg); ?></div>
<?php endif; ?>

<div class="page-header">
    <div class="page-header-left">
        <h2><?php echo $isEdit ? '编辑业务类型' : '新建业务类型'; ?></h2>
        <p class="page-desc">业务类型是业务的真源：绑定表单后，前台才会出现对应提交入口。</p>
    </div>
    <div class="page-header-right">
        <a href="<?php echo admin_url('BusinessType'); ?>" class="btn btn-secondary">返回列表</a>
    </div>
</div>

<?php if (!$isEdit): ?>
<div class="card" style="padding:16px 20px;margin-bottom:16px;">
    <div style="font-weight:600;margin-bottom:6px;">从场景模板开始</div>
    <p class="hint" style="margin:0 0 10px;">选择一种常见场景会自动填好标识、名称、权限键、表单与落库方式，之后仍可逐项调整。</p>
    <div style="display:flex;gap:10px;flex-wrap:wrap;">
        <button type="button" class="btn btn-secondary" data-scene="apply">应聘投递（投递型）</button>
        <button type="button" class="btn btn-secondary" data-scene="signup">活动报名（名额型）</button>
        <button type="button" class="btn btn-secondary" data-scene="ticket">服务工单（工单型）</button>
    </div>
</div>
<?php endif; ?>

<div class="card" style="padding:20px;">
    <form method="post" action="<?php echo admin_url('BusinessType', 'save'); ?>">
        <?php echo csrf_field(); ?>
        <input type="hidden" name="id" value="<?php echo (int)$id; ?>">

        <div class="form-group">
            <label>业务标识 <span style="color:#e74c3c;">*</span></label>
            <?php if ($isSys): ?>
            <input type="text" value="<?php echo e($key); ?>" disabled>
            <input type="hidden" name="biz_key" value="<?php echo e($key); ?>">
            <p class="hint">内置业务类型的标识不可修改（插件与历史记录按标识引用）。</p>
            <?php else: ?>
            <input type="text" name="biz_key" value="<?php echo e($key); ?>" placeholder="小写字母、数字、下划线，如 job_apply" required>
            <p class="hint">仅小写字母、数字、下划线，1-32 位；创建后建议不要再改。</p>
            <?php endif; ?>
        </div>

        <div class="form-group">
            <label>业务名称 <span style="color:#e74c3c;">*</span></label>
            <input type="text" name="name" value="<?php echo e($val('name')); ?>" placeholder="如：应聘投递" required>
        </div>

        <div class="form-group">
            <label>绑定表单</label>
            <select name="form_key">
                <option value="">未绑定（前台不可提交）</option>
                <?php foreach ($forms as $f): ?>
                <option value="<?php echo e($f['biz_type']); ?>" <?php echo $val('form_key') === $f['biz_type'] ? 'selected' : ''; ?>>
                    <?php echo e($f['name']); ?>（<?php echo e($f['biz_type']); ?>）
                </option>
                <?php endforeach; ?>
            </select>
            <p class="hint">未绑定表单的业务类型不会出现在前台，也不建议启用。</p>
        </div>

        <details class="bt-adv"<?php echo $isEdit ? ' open' : ''; ?> style="margin:6px 0 18px;border:1px dashed #dbe4f1;border-radius:8px;padding:10px 14px;background:#fafbfd;">
            <summary style="cursor:pointer;font-weight:600;color:#334155;">高级设置（权限键 / 落库模型 / 发布状态 / 会员入口）</summary>
            <p class="hint" style="margin:8px 0 12px;">场景模板已给出常用组合；只有需要改变准入或落库方式时才展开调整。</p>

        <div class="form-group">
            <label>进入所需的会员权限键</label>
            <select name="perm">
                <option value="">仅需登录（不校验权限）</option>
                <?php foreach ($permMap as $pk => $plabel): ?>
                <option value="<?php echo e($pk); ?>" <?php echo $val('perm') === $pk ? 'selected' : ''; ?>>
                    <?php echo e($plabel); ?>（<?php echo e($pk); ?>）
                </option>
                <?php endforeach; ?>
            </select>
            <p class="hint">权限键来自「会员角色」的权限表；新建自定义权限键需先在该表登记。</p>
        </div>

        <div class="form-group">
            <label>审核通过后落库的内容模型</label>
            <select name="model">
                <option value="">不落内容（仅办结业务）</option>
                <?php foreach ($models as $m): ?>
                <option value="<?php echo e($m['name']); ?>" <?php echo $val('model') === $m['name'] ? 'selected' : ''; ?>>
                    <?php echo e($m['title']); ?>（<?php echo e($m['name']); ?>）
                </option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="form-group">
            <label>默认落库栏目</label>
            <select name="default_category_id" id="defaultCategoryId">
                <option value="0">不预设（审核时必须选栏目）</option>
                <?php foreach ($categories as $cat): ?>
                <?php
                $catModel = strtolower(trim((string)$cat['model']));
                if ($catModel === '') { $catModel = 'article'; }
                ?>
                <option value="<?php echo (int)$cat['id']; ?>"
                        data-model="<?php echo e($catModel); ?>"
                        <?php echo (int)$val('default_category_id', 0) === (int)$cat['id'] ? 'selected' : ''; ?>>
                    <?php echo e($cat['name'] . '（' . $catModel . '）'); ?>
                </option>
                <?php endforeach; ?>
            </select>
            <p class="hint">审核通过写内容时，若提交表单没带栏目，就用这里声明的栏目；审核时仍可在工作台下拉里改。留「不预设」则表示审核时必须选栏目，避免落成无栏目内容。</p>
        </div>

        <div class="form-group">
            <label>审核通过是否写入内容记录</label>
            <label style="font-weight:400;"><input type="checkbox" name="writes_content" value="1" <?php echo $val('writes_content', 1) ? 'checked' : ''; ?>> 是（交互型业务可取消）</label>
        </div>

        <div class="form-group">
            <label>写入内容的状态值</label>
            <select name="publish_status">
                <option value="-1" <?php echo (int)$val('publish_status', -1) === -1 ? 'selected' : ''; ?>>不干预（沿用模型默认）</option>
                <option value="1" <?php echo (int)$val('publish_status', -1) === 1 ? 'selected' : ''; ?>>1 · 已发布</option>
                <option value="0" <?php echo (int)$val('publish_status', -1) === 0 ? 'selected' : ''; ?>>0 · 未发布</option>
            </select>
        </div>

        <div class="form-group">
            <label>会员中心入口路由</label>
            <input type="text" name="route" value="<?php echo e($val('route')); ?>" placeholder="如 member:myBusiness，留空表示暂不提供会员入口">
            <p class="hint">留空则不在会员中心渲染入口，避免死链。</p>
        </div>
        </details>

        <div class="form-group">
            <label>名额上限</label>
            <input type="number" name="capacity" min="0" value="<?php echo (int)$val('capacity', 0); ?>" style="width:120px;">
            <p class="hint">0 = 不限。填正整数时，该业务「待处理 + 处理中 + 已完成」记录数达上限后，前台入口自动关闭、提交被拒；拒绝或撤回的记录不占名额。</p>
        </div>

        <div class="form-group" style="border-top:1px dashed #e5e7eb;padding-top:16px;">
            <label>收费（先付费才受理）</label>
            <label style="font-weight:400;margin-right:16px;"><input type="checkbox" name="fee_enabled" value="1" <?php echo $val('fee_enabled') ? 'checked' : ''; ?>> 开启</label>
            <p class="hint">开启后，会员提交本业务需先在线支付，付款成功才进入受理队列（未付款不占名额）；关闭则按原有逻辑直接受理。凭据与渠道在「网站设置 → 支付设置」维护。</p>
        </div>

        <div class="form-group">
            <label>收费金额（元）</label>
            <input type="number" name="fee_amount" step="0.01" min="0" max="1000000" style="width:160px;"
                   value="<?php echo e(number_format(((int)$val('fee_amount', 0)) / 100, 2, '.', '')); ?>">
            <p class="hint">0.01 元起，上限 100 万元；以「分」入库，不四舍五入到元。</p>
        </div>

        <div class="form-group">
            <label>费用名称</label>
            <input type="text" name="fee_title" maxlength="100" value="<?php echo e($val('fee_title')); ?>" placeholder="如：应聘押金、报名费；留空则用业务名称">
            <p class="hint">显示在支付页与渠道账单上（微信 description / 支付宝 subject），建议不超过 40 字，避免被渠道截断。</p>
        </div>

        <div class="form-group">
            <label>可用的支付方式</label>
            <div class="checkbox-group">
                <?php
                $__enabledPay = \model\PaymentModel::enabledMethods();
                $__picked = array_filter(array_map('trim', explode(',', (string)$val('fee_methods'))));
                ?>
                <?php foreach (\model\PaymentModel::METHODS as $__mk => $__ml): ?>
                <label style="display:inline-flex;align-items:center;gap:6px;margin-right:18px;<?php echo isset($__enabledPay[$__mk]) ? '' : 'color:#94a3b8;'; ?>">
                    <input type="checkbox" name="fee_methods[]" value="<?php echo e($__mk); ?>" <?php echo in_array($__mk, $__picked, true) ? 'checked' : ''; ?>>
                    <?php echo e($__ml); ?><?php echo isset($__enabledPay[$__mk]) ? '' : '（未启用）'; ?>
                </label>
                <?php endforeach; ?>
            </div>
            <p class="hint">不勾选 = 跟随「支付设置」已启用的渠道；勾选后只对这些渠道开放。灰色项需先在支付设置启用并填好凭据。</p>
        </div>

        <div class="form-group">
            <label>退款</label>
            <label style="font-weight:400;"><input type="checkbox" name="fee_refundable" value="1" <?php echo $val('fee_refundable') ? 'checked' : ''; ?>> 允许会员申请退款</label>
            <p class="hint">开启后会员可在业务详情提交退款申请；管理员在「支付订单」核对后调渠道退款。关闭时由管理员自行决定是否退。</p>
        </div>

        <div class="form-group">
            <label>其它</label>
            <label style="font-weight:400;margin-right:16px;"><input type="checkbox" name="trade" value="1" <?php echo $val('trade') ? 'checked' : ''; ?>> 交易型业务</label>
            <label style="font-weight:400;"><input type="checkbox" name="enabled" value="1" <?php echo $val('enabled', 1) ? 'checked' : ''; ?>> 启用</label>
        </div>

        <div class="form-group">
            <label>排序</label>
            <input type="number" name="sort_order" value="<?php echo (int)$val('sort_order', 0); ?>" style="width:120px;">
            <p class="hint">数字越小越靠前（后台列表与前台入口共用）。</p>
        </div>

        <div class="form-group">
            <label>备注</label>
            <textarea name="remark" rows="3" placeholder="内部说明，前台不展示"><?php echo e($val('remark')); ?></textarea>
        </div>

        <button type="submit" class="btn btn-primary">保存</button>
    </form>
</div>

<div class="alert alert-success" style="background:#f7f9fc;border-color:#e2e8f0;color:#475569;">
    提示：业务类型启用且绑定表单后，前台 <code>/business/form?biz_type=标识</code> 才可提交；停用或未绑定表单时，会员中心入口与提交页都会关闭。
</div>

<script>
(function () {
    // 默认落库栏目随「落库模型」联动：只列同模型栏目，模型为空时锁定为「不预设」
    var modelSel = document.querySelector('select[name="model"]');
    var catSel   = document.getElementById('defaultCategoryId');
    if (!modelSel || !catSel) { return; }
    var all = Array.prototype.slice.call(catSel.querySelectorAll('option[data-model]'));
    function sync() {
        var model = modelSel.value;
        var keep  = catSel.value;
        var matched = false;
        all.forEach(function (opt) {
            var hit = (model !== '' && opt.getAttribute('data-model') === model);
            opt.hidden = !hit;
            opt.disabled = !hit;
            if (hit && opt.value === keep) { matched = true; }
        });
        if (model === '') {
            catSel.value = '0';
            catSel.disabled = true;
            return;
        }
        catSel.disabled = false;
        if (!matched) { catSel.value = '0'; }
    }
    modelSel.addEventListener('change', sync);
    sync();
})();
</script>

<?php if (!$isEdit): ?>
<script>
(function () {
    var SCENES = {
        apply:  { biz_key: 'job_apply',      name: '应聘投递', form_key: 'apply',     perm: 'apply', model: '',     writes: 0, publish: '-1' },
        signup: { biz_key: 'event_signup',   name: '活动报名', form_key: 'signup',    perm: 'apply', model: '',     writes: 0, publish: '-1' },
        ticket: { biz_key: 'service_ticket', name: '服务工单', form_key: 'aftersale', perm: 'order', model: '',     writes: 0, publish: '-1' }
    };
    function setVal(name, val) {
        var el = document.querySelector('[name="' + name + '"]');
        if (!el) { return; }
        if (el.type === 'checkbox') { el.checked = !!val; return; }
        el.value = val;
    }
    var btns = document.querySelectorAll('[data-scene]');
    for (var i = 0; i < btns.length; i++) {
        btns[i].addEventListener('click', function () {
            var cfg = SCENES[this.getAttribute('data-scene')];
            if (!cfg) { return; }
            setVal('biz_key', cfg.biz_key);
            setVal('name', cfg.name);
            setVal('form_key', cfg.form_key);
            setVal('perm', cfg.perm);
            setVal('model', cfg.model);
            setVal('writes_content', cfg.writes);
            setVal('publish_status', cfg.publish);
            setVal('enabled', 1);
            var adv = document.querySelector('.bt-adv');
            if (adv) { adv.open = false; }
        });
    }
})();
</script>
<?php endif; ?>