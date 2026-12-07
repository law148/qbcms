<?php
/**
 * 发送站内消息（广播 / 单人通知）
 *
 * @var array $roles 会员角色（id,name）
 */
$errorMsg = (string)input('error', '', 'get');
$token = (string)($_SESSION['csrf_token'] ?? '');
$roles = isset($roles) && is_array($roles) ? $roles : [];
?>

<?php if ($errorMsg !== ''): ?>
<div class="alert alert-error"><strong>发送失败：</strong><?php echo e($errorMsg); ?></div>
<?php endif; ?>

<style>
.msg-target-group { display: flex; gap: 12px; flex-wrap: wrap; }
.msg-target {
    display: inline-flex; align-items: center; gap: 8px;
    white-space: nowrap; font-weight: 400; font-size: 13px; color: #334155;
    padding: 9px 16px; border: 1px solid #e2e8f0; border-radius: 8px;
    background: #fff; cursor: pointer;
    transition: border-color .2s, background .2s, box-shadow .2s;
}
.msg-target:hover { border-color: #c7d2fe; background: #f8faff; }
.msg-target.is-active,
.msg-target:has(input:checked) {
    border-color: #4A6CF7; background: #f3f6ff; color: #1d4ed8;
    box-shadow: 0 0 0 3px rgba(74, 108, 247, .10);
}
.msg-target input[type="radio"] { margin: 0; accent-color: #4A6CF7; }
.msg-actions { display: flex; align-items: center; gap: 12px; flex-wrap: wrap; }
.msg-actions .hint-inline { font-size: 12px; color: #94a3b8; }
</style>

<div class="page-header">
    <div class="page-header-left">
        <h2>发送消息</h2>
        <p class="page-desc">
            消息写入会员中心「我的消息」，会同时出现在「消息管理」列表里。广播按会员等级群发，也可以只发给某一个会员。
            本功能只发站内信，不会发送邮件；业务邮件受「邮件通知 → 业务通知」开关控制。
        </p>
    </div>
    <div class="page-header-right">
        <a href="<?php echo admin_url('Message'); ?>" class="btn-mini">返回消息列表</a>
    </div>
</div>

<div class="card" style="padding:20px;max-width:760px;">
    <form method="post" action="<?php echo admin_url('Message', 'broadcast'); ?>" id="msgForm">
        <input type="hidden" name="_token" value="<?php echo e($token); ?>">

        <div class="form-group">
            <label>发送对象</label>
            <div class="msg-target-group">
                <label class="msg-target is-active">
                    <input type="radio" name="target" value="role" checked> 按会员等级群发
                </label>
                <label class="msg-target">
                    <input type="radio" name="target" value="member"> 发给指定会员
                </label>
            </div>
        </div>

        <div class="form-group" id="roleBox">
            <label>会员等级</label>
            <select name="role_id" id="roleId" style="max-width:280px;">
                <option value="0">全部会员</option>
                <?php foreach ($roles as $r): ?>
                <option value="<?php echo (int)$r['id']; ?>"><?php echo e((string)$r['name']); ?></option>
                <?php endforeach; ?>
            </select>
            <div class="hint">只发给状态为「启用」的会员；被禁用的会员不会收到。</div>
        </div>

        <div class="form-group" id="memberBox" style="display:none;">
            <label>会员 ID</label>
            <input type="number" name="member_id" id="memberId" min="0" placeholder="如 28"
                   style="max-width:200px;">
            <div class="hint">只发给这一个会员（可在「会员管理」列表查看 ID）。</div>
        </div>

        <div class="form-group">
            <label>接收人数预览</label>
            <div style="display:flex;align-items:center;gap:10px;">
                <button type="button" class="btn-mini" id="previewBtn">计算接收人数</button>
                <span id="previewText" style="font-size:13px;color:#64748b;">发送前建议先预览影响范围</span>
            </div>
        </div>

        <div class="form-group">
            <label>标题</label>
            <input type="text" name="title" maxlength="255" required placeholder="如：系统维护通知"
                   style="max-width:560px;">
        </div>

        <div class="form-group">
            <label>内容</label>
            <textarea name="content" rows="6" required placeholder="支持换行，会员在「我的消息」中看到的就是这段文字"
                      style="width:100%;max-width:560px;box-sizing:border-box;padding:8px 10px;border:1px solid #ddd;border-radius:6px;font-size:13px;line-height:1.7;"></textarea>
        </div>

        <div class="form-group">
            <div class="msg-actions">
                <button type="submit" class="btn-primary" id="sendBtn">发送消息</button>
                <span class="hint-inline">发送后不可撤回，但可在「消息管理」按批次整批删除。</span>
            </div>
        </div>
    </form>
</div>

<script>
(function () {
    var form = document.getElementById('msgForm');
    var roleBox = document.getElementById('roleBox');
    var memberBox = document.getElementById('memberBox');
    var previewUrl = <?php echo json_encode(admin_url('Message', 'broadcastPreview')); ?>;
    var previewText = document.getElementById('previewText');

    function target() {
        var el = form.querySelector('input[name="target"]:checked');
        return el ? el.value : 'role';
    }
    function syncBoxes() {
        var t = target();
        roleBox.style.display = t === 'role' ? '' : 'none';
        memberBox.style.display = t === 'member' ? '' : 'none';
        previewText.textContent = '发送前建议先预览影响范围';
        previewText.style.color = '#64748b';
        form.querySelectorAll('.msg-target').forEach(function (lab) {
            var input = lab.querySelector('input[name="target"]');
            lab.classList.toggle('is-active', !!(input && input.checked));
        });
    }
    form.querySelectorAll('input[name="target"]').forEach(function (r) {
        r.addEventListener('change', syncBoxes);
    });

    document.getElementById('previewBtn').addEventListener('click', function () {
        var t = target();
        var q = 'target=' + encodeURIComponent(t)
            + '&role_id=' + encodeURIComponent(document.getElementById('roleId').value)
            + '&member_id=' + encodeURIComponent(document.getElementById('memberId').value || 0);
        fetch(previewUrl + (previewUrl.indexOf('?') >= 0 ? '&' : '?') + q, {credentials: 'same-origin'})
            .then(function (r) { return r.json(); })
            .then(function (d) {
                if (d && d.success) {
                    previewText.textContent = '本次将发送给 ' + d.count + ' 位会员';
                    previewText.style.color = d.count > 0 ? '#15803d' : '#b45309';
                } else {
                    previewText.textContent = '预览失败，请重试';
                }
            })
            .catch(function () { previewText.textContent = '预览失败，请重试'; });
    });

    form.addEventListener('submit', function (e) {
        var t = target();
        var who = t === 'member'
            ? ('会员 #' + (document.getElementById('memberId').value || '?'))
            : ('等级「' + document.getElementById('roleId').selectedOptions[0].text + '」');
        if (!window.confirm('确认向 ' + who + ' 发送这条消息？')) {
            e.preventDefault();
        }
    });
})();
</script>