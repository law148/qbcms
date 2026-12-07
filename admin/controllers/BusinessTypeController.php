<?php
namespace adminc;

use qbcms\Core\Controller;
use qbcms\Core\BizRegistry;
use qbcms\Core\Db\BusinessSchema;
use qbcms\Core\FormService;

/**
 * 业务类型管理（B2 后台）
 *
 * 定位：业务类型的真源表 qbcms_business_type 的后台维护入口。
 *   - 列表：标识 / 名称 / 绑定表单 / 落库模型 / 权限键 / 启用 / 排序 / 业务量
 *   - 新建、编辑、启停、删除（内置类型只可改配置，不可删除；已有业务记录不可删除）
 *   - 首次进入时把代码 BizRegistry::defaults() 幂等播种进表，保证存量站点升级后无需手工造数据
 *
 * 权限键：business_type（后台角色权限）
 */
class BusinessTypeController extends Controller
{
    public function __construct()
    {
        parent::__construct();
        $this->checkAdminLogin();
        $this->ensureSchema();
    }

    /**
     * 幂等补齐业务类型表（既有站点升级后首次进入本页时建表）
     */
    private function ensureSchema()
    {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;
        try {
            BusinessSchema::ensure(new \qbcms\Core\Db\DDL());
        } catch (\Throwable $e) {
            // 建表失败时后续读取会回退到代码默认值，不阻断页面
        }
    }

    private function requirePerm()
    {
        if (!$this->hasPermission('business_type')) {
            redirect(admin_url('Dashboard'));
            return false;
        }
        return true;
    }

    private function table()
    {
        return $this->db->table(BusinessSchema::TABLE_BUSINESS_TYPE);
    }

    /**
     * 下拉数据：会员权限键、内容模型、表单定义
     */
    private function options()
    {
        $permMap = \model\MemberRoleModel::getPermissionMap();
        $models  = $this->db->fetchAll(
            'SELECT name, title FROM ' . $this->db->table('models') . ' ORDER BY id ASC'
        );
        $forms = $this->db->fetchAll(
            'SELECT biz_type, name FROM ' . $this->db->table(BusinessSchema::TABLE_FORM_DEF) . ' ORDER BY id ASC'
        );
        // 内部键（如 contribute）的表单由专用模块独占，不得被绑定为其它业务类型的表单
        $forms = array_values(array_filter($forms, function ($f) {
            return !BizRegistry::isInternal((string)$f['biz_type']);
        }));
        // 栏目清单：默认落库栏目用；带 model 以支持按模型过滤（不改可见性口径，停用栏目也可选）
        $categories = [];
        try {
            $categories = $this->db->fetchAll(
                'SELECT id, name, model, parent_id, sort_order FROM ' . $this->db->table('categories')
                . ' ORDER BY model ASC, sort_order ASC, id ASC'
            );
        } catch (\Throwable $e) {
            $categories = [];
        }
        return [$permMap, $models, $forms, $categories];
    }

    /**
     * 列表
     */
    public function index()
    {
        if (!$this->requirePerm()) {
            return;
        }
        // 幂等播种：内置业务类型首次进入时落库（已存在的键不动）
        $seed = BizRegistry::seedDefaults();
        // 历史默认值修正：1.6.x 播种的「应聘投递」为启用，未改动且无业务数据时降为未启用
        BizRegistry::normalizeLegacyApplyDefault();

        $rows = $this->db->fetchAll('SELECT * FROM ' . $this->table() . ' ORDER BY sort_order ASC, id ASC');
        // 内部键不参与「业务类型」配置（键与表单由专用模块保留，见 BizRegistry::INTERNAL_KEYS）
        $rows = array_values(array_filter($rows, function ($r) {
            return !BizRegistry::isInternal((string)$r['biz_key']);
        }));

        $formRows = $this->db->fetchAll(
            'SELECT biz_type, name FROM ' . $this->db->table(BusinessSchema::TABLE_FORM_DEF)
        );
        $formNames = [];
        $formFields = [];
        $forms = new FormService();
        foreach ($formRows as $f) {
            $formNames[(string)$f['biz_type']] = (string)$f['name'];
            $formFields[(string)$f['biz_type']] = count($forms->fieldsFor((string)$f['biz_type']));
        }

        $counts = [];
        // 占名额的用量（待处理 + 处理中 + 已完成），口径与 BizGate::quota 一致
        $used = [];
        try {
            foreach ($this->db->fetchAll(
                'SELECT biz_type, COUNT(*) AS c FROM ' . $this->db->table(BusinessSchema::TABLE_BUSINESS) . ' GROUP BY biz_type'
            ) as $c) {
                $counts[(string)$c['biz_type']] = (int)$c['c'];
            }
            foreach ($this->db->fetchAll(
                'SELECT biz_type, COUNT(*) AS c FROM ' . $this->db->table(BusinessSchema::TABLE_BUSINESS)
                . ' WHERE status IN (0, 1, 2) GROUP BY biz_type'
            ) as $c) {
                $used[(string)$c['biz_type']] = (int)$c['c'];
            }
        } catch (\Throwable $e) {
            $counts = [];
            $used = [];
        }

        // 栏目名称：列表展示默认落库栏目，避免只显示 ID
        $categoryMap = [];
        try {
            foreach ($this->db->fetchAll('SELECT id, name FROM ' . $this->db->table('categories')) as $cat) {
                $categoryMap[(int)$cat['id']] = (string)$cat['name'];
            }
        } catch (\Throwable $e) {
            $categoryMap = [];
        }

        $this->adminDisplay('business_type_index', [
            'rows'       => $rows,
            'formNames'  => $formNames,
            'formFields' => $formFields,
            'counts'     => $counts,
            'usedQuota'  => $used,
            'categoryMap'=> $categoryMap,
            'seed'       => $seed,
            'canForm'    => $this->hasPermission('business_form'),
            'canStage'   => $this->hasPermission('stage_def'),
            'admin'      => $this->getAdmin(),
        ]);
    }

    /**
     * 新建 / 编辑
     */
    public function form()
    {
        if (!$this->requirePerm()) {
            return;
        }
        $id   = (int)input('id', 0, 'get');
        $row  = null;
        if ($id > 0) {
            $row = $this->db->fetch('SELECT * FROM ' . $this->table() . ' WHERE id = ? LIMIT 1', [$id]);
            if (!$row) {
                redirect(admin_url('BusinessType') . '&error=' . urlencode('业务类型不存在'));
                return;
            }
        }
        list($permMap, $models, $forms, $categories) = $this->options();

        $this->adminDisplay('business_type_form', [
            'id'         => $id,
            'row'        => $row,
            'permMap'    => $permMap,
            'models'     => $models,
            'forms'      => $forms,
            'categories' => $categories,
            'admin'      => $this->getAdmin(),
        ]);
    }

    /**
     * 保存
     */
    public function save()
    {
        if (!$this->requirePerm()) {
            return;
        }

        $id      = (int)input('id', 0, 'post');
        $bizKey  = strtolower(trim((string)input('biz_key', '', 'post')));
        $name    = trim((string)input('name', '', 'post'));
        $perm    = trim((string)input('perm', '', 'post'));
        $model   = trim((string)input('model', '', 'post'));
        $formKey = trim((string)input('form_key', '', 'post'));
        $route   = trim((string)input('route', '', 'post'));
        $trade   = (int)input('trade', 0, 'post') ? 1 : 0;
        $content = (int)input('writes_content', 0, 'post') ? 1 : 0;
        $publish = (int)input('publish_status', -1, 'post');
        $enabled = (int)input('enabled', 0, 'post') ? 1 : 0;
        $sort    = (int)input('sort_order', 0, 'post');
        $remark  = trim((string)input('remark', '', 'post'));
        // 名额上限：0 = 不限；名额型业务填正整数
        $capacity = (int)input('capacity', 0, 'post');
        if ($capacity < 0) {
            $capacity = 0;
        }
        // 默认落库栏目：0 = 不预设（审核时必须选栏目）
        $defaultCategory = (int)input('default_category_id', 0, 'post');
        if ($defaultCategory < 0) {
            $defaultCategory = 0;
        }

        $back = admin_url('BusinessType', 'form', $id > 0 ? ['id' => $id] : []);

        // 收费：先付费才受理（金额填元，入库转分；默认关闭，由管理员按业务自行开启）
        $feeEnabled = (int)input('fee_enabled', 0, 'post') ? 1 : 0;
        $feeFen     = \model\PaymentModel::toFen(input('fee_amount', '', 'post'));
        $feeTitle   = trim((string)input('fee_title', '', 'post'));
        $feeRefund  = (int)input('fee_refundable', 0, 'post') ? 1 : 0;
        $feeRaw     = isset($_POST['fee_methods']) && is_array($_POST['fee_methods']) ? $_POST['fee_methods'] : [];
        $feeMethods = array_values(array_intersect(array_keys(\model\PaymentModel::METHODS), array_map('strval', $feeRaw)));
        if ($feeEnabled) {
            if ($feeFen <= 0) {
                redirect($back . '&error=' . urlencode('开启「先付费才受理」时必须填写大于 0 的金额'));
                return;
            }
            if ($feeFen > 100000000) {
                redirect($back . '&error=' . urlencode('金额超出上限（100 万元）'));
                return;
            }
            $payEnabled = \model\PaymentModel::enabledMethods();
            if (empty($payEnabled)) {
                redirect($back . '&error=' . urlencode('还没有启用任何支付方式：请先在「网站设置 → 支付设置」启用渠道并填好凭据'));
                return;
            }
            $bad = array_diff($feeMethods, array_keys($payEnabled));
            if (!empty($bad)) {
                redirect($back . '&error=' . urlencode('所选支付方式尚未在「支付设置」启用：' . implode('、', $bad)));
                return;
            }
        } else {
            $feeFen     = 0;
            $feeMethods = [];
        }
        if ($bizKey === '' || !preg_match('/^[a-z0-9_]{1,32}$/', $bizKey)) {
            redirect($back . '&error=' . urlencode('业务标识只能由小写字母、数字、下划线组成（1-32 位）'));
            return;
        }
        if ($name === '') {
            redirect($back . '&error=' . urlencode('业务名称不能为空'));
            return;
        }
        // 标识唯一性（新建，或编辑时改标识）
        $exists = $this->db->fetch('SELECT id FROM ' . $this->table() . ' WHERE biz_key = ? LIMIT 1', [$bizKey]);
        if ($exists && (int)$exists['id'] !== $id) {
            redirect($back . '&error=' . urlencode('业务标识「' . $bizKey . '」已被占用'));
            return;
        }
        // 权限键必须来自会员权限表，避免建了业务却无法授权
        if ($perm !== '' && !isset(\model\MemberRoleModel::getPermissionMap()[$perm])) {
            redirect($back . '&error=' . urlencode('权限键不存在：' . $perm));
            return;
        }
        // 绑定表单必须已存在
        if ($formKey !== '') {
            $f = $this->db->fetch(
                'SELECT id FROM ' . $this->db->table(BusinessSchema::TABLE_FORM_DEF) . ' WHERE biz_type = ? LIMIT 1',
                [$formKey]
            );
            if (!$f) {
                redirect($back . '&error=' . urlencode('表单不存在：' . $formKey));
                return;
            }
        }
        // 落库模型必须已存在
        if ($model !== '') {
            $m = $this->db->fetch('SELECT id FROM ' . $this->db->table('models') . ' WHERE name = ? LIMIT 1', [$model]);
            if (!$m) {
                redirect($back . '&error=' . urlencode('内容模型不存在：' . $model));
                return;
            }
        }
        // 默认落库栏目：必须存在，且与所绑定的落库模型一致（栏目按模型归属内容，跨模型会写坏归属）
        if ($defaultCategory > 0) {
            $cat = $this->db->fetch(
                'SELECT id, name, model FROM ' . $this->db->table('categories') . ' WHERE id = ? LIMIT 1',
                [$defaultCategory]
            );
            if (!$cat) {
                redirect($back . '&error=' . urlencode('默认落库栏目不存在'));
                return;
            }
            if ($model === '') {
                redirect($back . '&error=' . urlencode('未设置落库模型时不能指定默认落库栏目'));
                return;
            }
            $catModel = strtolower(trim((string)$cat['model']));
            if ($catModel === '') {
                $catModel = 'article';
            }
            if ($catModel !== strtolower($model)) {
                redirect($back . '&error=' . urlencode(
                    '默认栏目「' . $cat['name'] . '」属于模型 ' . $catModel . '，与所选落库模型 ' . $model . ' 不一致'
                ));
                return;
            }
        }

        $now = time();
        $data = [
            'name'           => $name,
            'perm'           => $perm,
            'model'          => $model,
            'form_key'       => $formKey,
            'route'          => $route,
            'trade'          => $trade,
            'writes_content' => $content,
            'publish_status' => $publish >= 0 ? $publish : -1,
'enabled'        => $enabled,
            'capacity'       => $capacity,
            'default_category_id' => $defaultCategory,
            'fee_enabled'    => $feeEnabled,
            'fee_amount'     => $feeFen,
            'fee_title'      => mb_substr($feeTitle, 0, 100),
            'fee_refundable' => $feeRefund,
            'fee_methods'    => implode(',', $feeMethods),
            'sort_order'     => $sort,
            'remark'         => mb_substr($remark, 0, 255),
            'update_time'    => $now,
        ];

        if ($id > 0) {
            $row = $this->db->fetch('SELECT id, biz_key, is_system FROM ' . $this->table() . ' WHERE id = ? LIMIT 1', [$id]);
            if (!$row) {
                redirect(admin_url('BusinessType') . '&error=' . urlencode('业务类型不存在'));
                return;
            }
            // 内置类型的标识不允许改（插件与会话可能已按标识引用），只能改配置
            if (!empty($row['is_system']) && $row['biz_key'] !== $bizKey) {
                redirect($back . '&error=' . urlencode('内置业务类型的标识不可修改'));
                return;
            }
            $this->db->update(BusinessSchema::TABLE_BUSINESS_TYPE, $data, 'id = ?', [$id]);
        } else {
            $data['biz_key']     = $bizKey;
            $data['is_system']   = 0;
            $data['create_time'] = $now;
            $this->db->insert(BusinessSchema::TABLE_BUSINESS_TYPE, $data);
        }

        // 场景模板选中的示例表单若还没建，保存业务类型时一并建好（一次成型，避免「已绑定未建表单」）
        try {
            (new \qbcms\Core\FormService($this->db))->ensureExampleForm($formKey);
        } catch (\Throwable $e) {
            // 建表单失败不阻断业务类型保存
        }

        BizRegistry::flushCache();
        redirect(admin_url('BusinessType') . '&saved=1');
    }

    /**
     * 启用 / 停用
     */
    public function toggle()
    {
        if (PHP_SAPI !== 'cli' && (!isset($_SERVER['REQUEST_METHOD']) || $_SERVER['REQUEST_METHOD'] !== 'POST')) {
            redirect(admin_url('BusinessType'));
            return;
        }
        if (!$this->requirePerm()) {
            return;
        }
        $id = (int)input('id', 0, 'post');
        $row = $id > 0 ? $this->db->fetch('SELECT id, enabled FROM ' . $this->table() . ' WHERE id = ? LIMIT 1', [$id]) : null;
        if (!$row) {
            redirect(admin_url('BusinessType') . '&error=' . urlencode('业务类型不存在'));
            return;
        }
        $this->db->update(BusinessSchema::TABLE_BUSINESS_TYPE, [
            'enabled'     => !empty($row['enabled']) ? 0 : 1,
            'update_time' => time(),
        ], 'id = ?', [$id]);
        BizRegistry::flushCache();
        redirect(admin_url('BusinessType') . '&saved=1');
    }

    /**
     * 删除（内置类型与已有业务记录的类型不可删除）
     */
    public function delete()
    {
        if (PHP_SAPI !== 'cli' && (!isset($_SERVER['REQUEST_METHOD']) || $_SERVER['REQUEST_METHOD'] !== 'POST')) {
            redirect(admin_url('BusinessType'));
            return;
        }
        if (!$this->requirePerm()) {
            return;
        }
        $id  = (int)input('id', 0, 'post');
        $row = $id > 0 ? $this->db->fetch('SELECT id, biz_key, is_system FROM ' . $this->table() . ' WHERE id = ? LIMIT 1', [$id]) : null;
        if (!$row) {
            redirect(admin_url('BusinessType') . '&error=' . urlencode('业务类型不存在'));
            return;
        }
        if (!empty($row['is_system'])) {
            redirect(admin_url('BusinessType') . '&error=' . urlencode('内置业务类型不可删除，可改为停用'));
            return;
        }
        $n = (int)$this->db->fetchColumn(
            'SELECT COUNT(*) FROM ' . $this->db->table(BusinessSchema::TABLE_BUSINESS) . ' WHERE biz_type = ?',
            [(string)$row['biz_key']]
        );
        if ($n > 0) {
            redirect(admin_url('BusinessType') . '&error=' . urlencode('该业务已有 ' . $n . ' 条记录，不能删除，可改为停用'));
            return;
        }
        $this->db->exec('DELETE FROM ' . $this->table() . ' WHERE id = ?', [$id]);
        BizRegistry::flushCache();
        redirect(admin_url('BusinessType') . '&deleted=1');
    }
}