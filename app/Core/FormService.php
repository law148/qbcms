<?php
/**
 * FormService - 内核级表单服务（业务提交的统一入口）
 *
 * 定位：把「会员/访客提交一件事」的收口能力从插件升格为内核公共设施。
 *   1. 定义：每个 biz_type 一条表单定义（qbcms_form_def），由后台维护；
 *   2. 渲染：按定义输出表单 HTML（含 CSRF 字段），字段类型走白名单；
 *   3. 校验：必填 / 类型 / 长度，并在剔除「保留字段」之后再判定未知字段；
 *   4. 输出：返回结构化数据与业务落库用的字段快照（与 business.payload 同构）。
 *
 * 关键约定（防「浏览器失败、curl 正常」）：
 *   - 内核 Controller 构造函数会对非 GET 请求执行 csrf_guard()，只认 $_POST['_token'] 或头 X-CSRF-Token；
 *   - inject_csrf_js() 会给核心渲染页面里的非 GET 表单自动补 _token，并给 XHR/fetch 加 X-CSRF-Token；
 *   - 因此任何自建提交入口做字段白名单时都必须放行保留字段，见 RESERVED_FIELDS。
 *
 * 边界：表单只负责「收得对」；状态流转、审核规则、金额计算属于 biz_type 注册表与状态机。
 *
 * @package qbcms\Core
 */
namespace qbcms\Core;

use qbcms\Core\Db\BusinessSchema;

class FormService
{
    /**
     * 保留字段放行集
     *
     * 这些字段不参与业务字段白名单判定（既不属于未知字段，也不写入业务快照）：
     *   _token     核心 CSRF 令牌（浏览器由 inject_csrf_js 自动补，XHR 走 X-CSRF-Token 头）
     *   _form_token 表单插件风控令牌（过渡期兼容，退场后不再生成）
     *   _form_hp    蜜罐字段
     *   _format     期望响应格式（json 时走 ajax/小程序分支）
     *   biz_type    业务类型（业务上下文，非表单字段）
     *   id          业务记录 ID（编辑场景）
     *   form_id     表单定义 ID
     *   target_id   业务关联对象 ID（如投递的岗位 ID，由入口页带入）
     */
const RESERVED_FIELDS = [
        '_token', '_form_token', '_form_hp', '_format',
        'biz_type', 'id', 'form_id', 'target_id',
        // P0：内容表系统列不得由业务表单提交，避免表单字段覆盖审核状态、栏目归属与排序
        'status', 'member_id', 'category_id', 'sort_order',
        'create_time', 'update_time', 'is_top', 'is_recommend',
    ];

    /**
     * 允许的字段类型（label => 控件类型）
     */
    const FIELD_TYPES = [
        'text'     => '单行文本',
        'textarea' => '多行文本',
        'number'   => '数字',
        'select'   => '下拉单选',
        'radio'    => '单选',
        'checkbox' => '多选',
        'date'     => '日期',
        'datetime' => '日期时间',
        'email'    => '邮箱',
        'url'      => '链接',
        'json'     => 'JSON',
        'image'    => '图片',
        'file'     => '附件',
        'hidden'   => '隐藏域',
    ];

    /** @var Database */
    private $db;

    public function __construct(?Database $db = null)
    {
        $this->db = $db ?: Database::getInstance();
    }

    /**
     * 是否为保留字段（提交入口做字段白名单时必须放行）
     */
    public static function isReserved($key)
    {
        return in_array((string)$key, self::RESERVED_FIELDS, true);
    }

    /**
     * 从提交数据中剔除保留字段，只留业务字段
     */
    public static function stripReserved(array $input)
    {
        $out = [];
        foreach ($input as $k => $v) {
            if (self::isReserved($k)) {
                continue;
            }
            $out[$k] = $v;
        }
        return $out;
    }

    /**
     * 取某个业务类型的表单定义行
     */
    public function getDefinition($bizType)
    {
        $bizType = trim((string)$bizType);
        if ($bizType === '') {
            return null;
        }
        return $this->db->fetch(
            'SELECT * FROM ' . $this->db->table(BusinessSchema::TABLE_FORM_DEF) . ' WHERE biz_type = ? LIMIT 1',
            [$bizType]
        ) ?: null;
    }

    /**
     * 默认业务表单定义（唯一来源）
     *
     * 供运行期自愈（seedDefaults）与离线迁移脚本（install/upgrade/1.6.0_forms.php）共用，
     * 避免两处各写一份导致漂移。
     *
     * @return array biz_type => ['name'=>..,'fields'=>..]
     */
    public static function defaultDefinitions()
    {
        return [
            // v1.8.x 起只默认播种内部键 contribute；示例表单（apply/signup/aftersale）
            // 改为新建业务类型时按场景按需创建，见 examples() 与 ensureExampleForm()
            'contribute' => [
                'name' => '内容投稿',
                'fields' => [
                    ['name' => 'title', 'label' => '标题', 'type' => 'text', 'required' => true],
                    ['name' => 'category_id', 'label' => '栏目', 'type' => 'text', 'required' => true],
                    ['name' => 'description', 'label' => '摘要', 'type' => 'textarea', 'required' => false],
                    ['name' => 'content', 'label' => '正文', 'type' => 'textarea', 'required' => true],
                    ['name' => 'keywords', 'label' => '关键词', 'type' => 'text', 'required' => false],
                    ['name' => 'source', 'label' => '来源', 'type' => 'text', 'required' => false],
                ],
            ],
        ];
    }

    /**
     * 示例表单定义（不默认播种，与 BizRegistry::examples() 一一对应）
     *
     * 供新建业务类型页「场景模板」一键套用：业务类型保存时若绑定的示例表单尚不存在，
     * 由 ensureExampleForm() 当场建好，用户只需按需改字段。
     *
     * @return array biz_type => ['name'=>..,'fields'=>..]
     */
    public static function examples()
    {
        return [
            'apply' => [
                'name' => '应聘投递',
                'fields' => [
                    ['name' => 'realname', 'label' => '姓名', 'type' => 'text', 'required' => true],
                    ['name' => 'phone', 'label' => '联系电话', 'type' => 'text', 'required' => true],
                    ['name' => 'email', 'label' => '邮箱', 'type' => 'email', 'required' => false],
                    ['name' => 'resume', 'label' => '简历附件', 'type' => 'file', 'required' => false],
                ],
            ],
            'signup' => [
                'name' => '活动报名',
                'fields' => [
                    ['name' => 'realname', 'label' => '姓名', 'type' => 'text', 'required' => true],
                    ['name' => 'phone', 'label' => '联系电话', 'type' => 'text', 'required' => true],
                    ['name' => 'people', 'label' => '报名人数', 'type' => 'number', 'required' => false, 'placeholder' => '默认 1 人'],
                    ['name' => 'company', 'label' => '单位 / 学校', 'type' => 'text', 'required' => false],
                    ['name' => 'remark', 'label' => '备注', 'type' => 'textarea', 'required' => false],
                ],
            ],
            'aftersale' => [
                'name' => '服务工单',
                'fields' => [
                    ['name' => 'bill_no', 'label' => '单据号 / 合同号', 'type' => 'text', 'required' => false],
                    ['name' => 'issue_type', 'label' => '问题类型', 'type' => 'select', 'required' => true,
                     'options' => ['设备故障', '使用咨询', '服务投诉', '其他']],
                    ['name' => 'contact', 'label' => '联系方式', 'type' => 'text', 'required' => true],
                    ['name' => 'description', 'label' => '问题描述', 'type' => 'textarea', 'required' => true],
                ],
            ],
        ];
    }

    /**
     * 按需创建示例表单（已存在则不动）
     *
     * @param string $bizType 表单标识（仅 apply/signup/aftersale 生效）
     * @return int 新建的定义 ID；0 表示未创建（非示例键或已存在）
     */
    public function ensureExampleForm($bizType)
    {
        $bizType = trim((string)$bizType);
        $examples = self::examples();
        if (!isset($examples[$bizType])) {
            return 0;
        }
        if ($this->getDefinition($bizType)) {
            return 0;
        }
        $def = $examples[$bizType];
        return $this->saveDefinition($bizType, $def['name'], $def['fields']);
    }

    /**
     * 幂等播种默认表单定义（已存在的定义保持原样，不覆盖后台已维护的字段）
     *
     * @return array ['created'=>string[], 'kept'=>string[]]
     */
    public function seedDefaults()
    {
        $report = ['created' => [], 'kept' => []];
        foreach (self::defaultDefinitions() as $bizType => $def) {
            if ($this->getDefinition($bizType)) {
                $report['kept'][] = $bizType;
                continue;
            }
            if ($this->saveDefinition($bizType, $def['name'], $def['fields']) > 0) {
                $report['created'][] = $bizType;
            }
        }
        return $report;
    }

    /**
     * 幂等写入/更新表单定义
     *
     * @return int 定义 ID；0 表示失败
     */
    public function saveDefinition($bizType, $name, array $fields)
    {
        $bizType = trim((string)$bizType);
        if ($bizType === '' || !preg_match('/^[a-z0-9_]{1,32}$/', $bizType)) {
            return 0;
        }
        $json = json_encode(array_values($fields), JSON_UNESCAPED_UNICODE);
        $now  = time();
        $row  = $this->getDefinition($bizType);
        // 注意：Database::insert/update 内部会补表前缀，此处须传「不含前缀」的表名
        $table = BusinessSchema::TABLE_FORM_DEF;

        if ($row) {
            $this->db->update($table, [
                'name'        => mb_substr((string)$name, 0, 100),
                'fields'      => $json,
                'update_time' => $now,
            ], 'id = ?', [(int)$row['id']]);
            return (int)$row['id'];
        }

        $id = $this->db->insert($table, [
            'biz_type'    => $bizType,
            'name'        => mb_substr((string)$name, 0, 100),
            'fields'      => $json,
            'status'      => 1,
            'create_time' => $now,
            'update_time' => $now,
        ]);
        return (int)$id;
    }

    /**
     * 解析定义中的字段清单
     *
     * @param array|string|null $definition 定义行或 fields JSON
     * @return array 规范化字段数组 [{name,label,type,required,options,placeholder}]
     */
    public static function parseFields($definition)
    {
        if (is_array($definition)) {
            $raw = isset($definition['fields']) ? $definition['fields'] : (isset($definition['0']) ? $definition : []);
        } else {
            $raw = $definition;
        }
        if (is_string($raw)) {
            $raw = json_decode($raw, true);
        }
        if (!is_array($raw)) {
            return [];
        }

        $fields = [];
        $seen   = [];
        foreach ($raw as $idx => $f) {
            if (!is_array($f)) {
                continue;
            }
            $name = isset($f['name']) ? trim((string)$f['name']) : '';
            if ($name === '' || !preg_match('/^[a-zA-Z_][a-zA-Z0-9_]{0,63}$/', $name)) {
                continue;
            }
            if (isset($seen[$name]) || self::isReserved($name)) {
                continue;
            }
            $seen[$name] = true;
            $type = isset($f['type']) ? (string)$f['type'] : 'text';
            if (!isset(self::FIELD_TYPES[$type])) {
                $type = 'text';
            }
            $fields[] = [
                'name'        => $name,
                'label'       => isset($f['label']) ? (string)$f['label'] : $name,
                'type'        => $type,
                'required'    => !empty($f['required']),
                'options'     => isset($f['options']) && is_array($f['options']) ? $f['options'] : [],
                'placeholder' => isset($f['placeholder']) ? (string)$f['placeholder'] : '',
                'sort'        => is_numeric($idx) ? (int)$idx : count($fields),
            ];
        }
        return $fields;
    }

    /**
     * 按 biz_type 直接取字段清单
     */
    public function fieldsFor($bizType)
    {
        $def = $this->getDefinition($bizType);
        return $def ? self::parseFields($def) : [];
    }

    /**
     * 校验提交数据
     *
     * @return array ['ok'=>bool,'errors'=>array<string,string>,'data'=>array<string,string>]
     */
public function validate(array $fields, array $input)
    {
        $errors = [];
        $data   = [];
        $names  = [];

        // 蜜罐：正常浏览器看不到该字段也不会填写；有值即视为机器提交，直接拒绝。
        $hp = isset($input['_form_hp']) ? trim((string)$input['_form_hp']) : '';
        if ($hp !== '') {
            return ['ok' => false, 'errors' => ['_hp' => '提交被拦截，请刷新后重试'], 'data' => []];
        }

        foreach ($fields as $f) {
            $name = $f['name'];
            $names[$name] = true;

            $value = isset($input[$name]) ? $input[$name] : null;
            if (is_array($value)) {
                $value = implode(',', array_map('strval', $value));
            }
            $value = is_string($value) ? trim($value) : (string)$value;

            // 必填
            if (!empty($f['required']) && $value === '') {
                $errors[$name] = ($f['label'] !== '' ? $f['label'] : $name) . ' 为必填项';
                continue;
            }
            if ($value === '') {
                $data[$name] = '';
                continue;
            }

            // 类型校验（只在有值时执行）
            $bad = '';
            switch ($f['type']) {
                case 'number':
                    if (!is_numeric($value)) { $bad = '必须是数字'; }
                    break;
                case 'email':
                    if (filter_var($value, FILTER_VALIDATE_EMAIL) === false) { $bad = '邮箱格式不正确'; }
                    break;
                case 'date':
                    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
                        $bad = '日期格式应为 YYYY-MM-DD';
                    } else {
                        $bad = \qbcms\Core\FieldRules::validateValue('date', $value, ['label' => $f['label']]);
                    }
                    break;
                case 'url':
                    $bad = \qbcms\Core\FieldRules::validateValue('url', $value, ['label' => $f['label']]);
                    break;
                case 'json':
                    $bad = \qbcms\Core\FieldRules::validateValue('json', $value, ['label' => $f['label']]);
                    break;
                case 'datetime':
                    if (!preg_match('/^\d{4}-\d{2}-\d{2}( \d{2}:\d{2}(:\d{2})?)?$/', $value)) { $bad = '日期时间格式不正确'; }
                    break;
                case 'select':
                case 'radio':
                    if (!empty($f['options']) && is_array($f['options'])) {
                        $allowed = \qbcms\Core\FieldRules::optionValues($f['options']);
                        if (!in_array((string)$value, $allowed, true)) {
                            $bad = '取值不在允许范围内';
                        }
                    }
                    break;
                default:
                    break;
            }
            if ($bad !== '') {
                $errors[$name] = ($f['label'] !== '' ? $f['label'] : $name) . ' ' . $bad;
                continue;
            }

            // 长度上限（文本类）
            if ($f['type'] === 'textarea') {
                $value = mb_substr($value, 0, 20000);
            } elseif (in_array($f['type'], ['text', 'select', 'radio', 'email', 'date', 'datetime', 'hidden'], true)) {
                $value = mb_substr($value, 0, 2000);
            } elseif (in_array($f['type'], ['image', 'file'], true)) {
                $value = mb_substr($value, 0, 255);
            }

            $data[$name] = $value;
        }

        // 未知字段：关键一步——先剔除保留字段，再判非法
        $extra = self::stripReserved($input);
        foreach ($extra as $k => $v) {
            if (!isset($names[$k])) {
                $errors['_unknown'] = '提交内容包含未定义字段：' . (string)$k;
                break;
            }
        }

        return [
            'ok'     => empty($errors),
            'errors' => $errors,
            'data'   => $data,
        ];
    }

    /**
     * 构造业务字段快照（与 business.payload 同构）
     *
     * @return array [{name,label,value}]
     */
    public static function buildPayload(array $fields, array $data)
    {
        $payload = [];
        foreach ($fields as $f) {
            $name = $f['name'];
            if (!array_key_exists($name, $data)) {
                continue;
            }
            $payload[] = [
                'name'  => $name,
                'label' => $f['label'] !== '' ? $f['label'] : $name,
                'value' => (string)$data[$name],
            ];
        }
        return $payload;
    }

    /**
     * 提交收口：校验 → 写入 business（状态待处理）
     *
     * 保留字段（_token / _form_token / _form_hp / _format / biz_type / id / form_id）
     * 在校验内部被剔除，既不判为未知字段，也不进入业务快照。
     *
* @param string $bizType  业务类型（写入 business.biz_type）
     * @param array  $input    原始提交数据（可直接传 $_POST）
     * @param int    $memberId 提交会员；0 = 游客
     * @param array  $meta     业务上下文：form_key / model / target_id / form_id / title
     *                         form_key 为业务绑定的表单定义标识（可为多个业务类型共用一个表单），缺省按 bizType 取
     * @return array ['ok'=>bool,'errors'=>array,'id'=>int,'payload'=>array]
     */
    public function submit($bizType, array $input, $memberId = 0, array $meta = [])
    {
        $bizType = trim((string)$bizType);
        // 表单定义按业务绑定的 form_key 取（与提交页渲染、后台表单管理同口径）
        $formKey = isset($meta['form_key']) ? trim((string)$meta['form_key']) : '';
        if ($formKey === '') {
            $formKey = $bizType;
        }
        $fields  = $this->fieldsFor($formKey);
        if (empty($fields)) {
            return ['ok' => false, 'errors' => ['_form' => '该业务尚未配置表单定义'], 'id' => 0, 'payload' => []];
        }

        $check = $this->validate($fields, $input);
        if (!$check['ok']) {
            return ['ok' => false, 'errors' => $check['errors'], 'id' => 0, 'payload' => []];
        }

        $payload = self::buildPayload($fields, $check['data']);
        $title   = isset($meta['title']) && $meta['title'] !== ''
            ? (string)$meta['title']
            : $this->defaultTitle($bizType, $fields, $check['data']);

        $biz = new \model\BusinessModel();
        $id  = $biz->create([
            'biz_type'  => $bizType,
            'model'     => isset($meta['model']) ? (string)$meta['model'] : '',
            'target_id' => isset($meta['target_id']) ? (int)$meta['target_id'] : 0,
            'form_id'   => isset($meta['form_id']) ? (int)$meta['form_id'] : 0,
            'member_id' => (int)$memberId,
            'title'     => $title,
            'payload'   => $payload,
        ]);

        if ($id <= 0) {
            return ['ok' => false, 'errors' => ['_save' => '写入业务记录失败'], 'id' => 0, 'payload' => $payload];
        }
        return ['ok' => true, 'errors' => [], 'id' => $id, 'payload' => $payload];
    }

    /**
     * 默认标题：表单定义名 + 首个有值的字段内容
     * （通用提交与「撤回后修改重提」共用同一口径）
     */
    public function defaultTitle($bizType, array $fields, array $data)
    {
        $def  = $this->getDefinition($bizType);
        $name = ($def && !empty($def['name'])) ? (string)$def['name'] : $bizType;
        foreach ($fields as $f) {
            $v = isset($data[$f['name']]) ? (string)$data[$f['name']] : '';
            if ($v !== '') {
                return mb_substr($name . '：' . $v, 0, 255);
            }
        }
        return mb_substr($name, 0, 255);
    }

    /**
     * 渲染表单 HTML（含 _token，不经 JS 注入也可提交）
     *
     * @param array  $fields   字段清单（parseFields 输出）
     * @param array  $values   回填值
     * @param string $bizType  业务类型（作为隐藏上下文，非表单字段）
     * @param string $action   提交地址；空串则提交到当前地址
     * @param array  $meta     额外上下文（target_id：业务关联对象 ID，如投递的岗位 ID）
     * @return string
     */
    public function render(array $fields, array $values = [], $bizType = '', $action = '', array $meta = [])
    {
        $h = function ($v) {
            return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
        };

        $html = '<form method="post" class="qbcms-form" action="' . $h($action) . '">';
        if (function_exists('csrf_field')) {
            // 核心 CSRF 字段：页面经核心渲染时 JS 也会补，二者互不重复（已存在则不再注入）
            $html .= csrf_field();
        }
        if ($bizType !== '') {
            $html .= '<input type="hidden" name="biz_type" value="' . $h($bizType) . '">';
        }
        // 蜜罐字段：对用户与辅助技术隐藏，正常提交恒为空；有值由 validate() 拦截
        $html .= '<div style="position:absolute;left:-9999px;top:-9999px;height:0;overflow:hidden;" aria-hidden="true">'
               . '<input type="text" name="_form_hp" value="" tabindex="-1" autocomplete="off">'
               . '</div>';
        // 关联对象 ID：投递类业务由入口页（如岗位详情）带过来，提交时写入 business.target_id
        $targetId = isset($meta['target_id']) ? (int)$meta['target_id'] : 0;
        if ($targetId > 0) {
            $html .= '<input type="hidden" name="target_id" value="' . $targetId . '">';
        }

        foreach ($fields as $f) {
            $name  = $f['name'];
            $label = $f['label'] !== '' ? $f['label'] : $name;
            $val   = isset($values[$name]) ? $values[$name] : '';
            $req   = !empty($f['required']) ? ' required' : '';
            $ph    = $f['placeholder'] !== '' ? ' placeholder="' . $h($f['placeholder']) . '"' : '';

            $html .= '<div class="qbcms-field qbcms-field-' . $h($f['type']) . '">';
            if ($f['type'] !== 'hidden') {
                $html .= '<label for="f_' . $h($name) . '">' . $h($label) . (!$req ? '' : ' <span class="req">*</span>') . '</label>';
            }

            switch ($f['type']) {
                case 'textarea':
                    $html .= '<textarea id="f_' . $h($name) . '" name="' . $h($name) . '"' . $req . $ph . '>' . $h($val) . '</textarea>';
                    break;
                case 'select':
                    $html .= '<select id="f_' . $h($name) . '" name="' . $h($name) . '"' . $req . '>';
                    $html .= '<option value="">请选择</option>';
                    foreach ($f['options'] as $opt) {
                        $opt = (string)$opt;
                        $html .= '<option value="' . $h($opt) . '"' . ($opt === (string)$val ? ' selected' : '') . '>' . $h($opt) . '</option>';
                    }
                    $html .= '</select>';
                    break;
                case 'radio':
                    foreach ($f['options'] as $opt) {
                        $opt = (string)$opt;
                        $html .= '<label class="opt"><input type="radio" name="' . $h($name) . '" value="' . $h($opt) . '"'
                            . ($opt === (string)$val ? ' checked' : '') . '> ' . $h($opt) . '</label>';
                    }
                    break;
                case 'checkbox':
                    $cur = array_map('strval', array_filter(explode(',', (string)$val), 'strlen'));
                    foreach ($f['options'] as $opt) {
                        $opt = (string)$opt;
                        $html .= '<label class="opt"><input type="checkbox" name="' . $h($name) . '[]" value="' . $h($opt) . '"'
                            . (in_array($opt, $cur, true) ? ' checked' : '') . '> ' . $h($opt) . '</label>';
                    }
                    break;
                case 'hidden':
                    $html .= '<input type="hidden" name="' . $h($name) . '" value="' . $h($val) . '">';
                    break;
                case 'number':
                case 'date':
                case 'datetime':
                case 'email':
                    $t = $f['type'] === 'datetime' ? 'datetime-local' : ($f['type'] === 'number' ? 'number' : $f['type']);
                    $html .= '<input type="' . $t . '" id="f_' . $h($name) . '" name="' . $h($name) . '" value="' . $h($val) . '"' . $req . $ph . '>';
                    break;
                case 'image':
                case 'file':
                    $html .= '<input type="text" id="f_' . $h($name) . '" name="' . $h($name) . '" value="' . $h($val) . '"'
                        . ' data-upload="' . $h($f['type']) . '"' . $req . $ph . '>';
                    break;
                default:
                    $html .= '<input type="text" id="f_' . $h($name) . '" name="' . $h($name) . '" value="' . $h($val) . '"' . $req . $ph . '>';
                    break;
            }

            $html .= '</div>';
        }

        $html .= '<div class="qbcms-field qbcms-actions"><button type="submit">提交</button></div>';
        $html .= '</form>';

        return $html;
    }
}