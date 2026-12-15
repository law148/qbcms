<?php
namespace adminc;

use qbcms\Core\Controller;
use qbcms\Core\BizRegistry;
use qbcms\Core\Db\BusinessSchema;
use qbcms\Core\FormService;

/**
 * 表单管理（B3 后台）
 *
 * 定位：表单定义表 qbcms_form_def 的后台维护入口。
 *   - 列表：表单名 / 绑定业务类型 / 字段数 / 业务量 / 更新时间
 *   - 编辑：字段名、显示名、类型、必填、选项、占位提示、排序；保存前走 FormService::parseFields 规范化
 *   - 预览：按当前定义渲染真实表单控件
 *   - 删除：被业务类型引用或已有业务记录时拦截
 *
 * 权限键：business_form
 */
class BusinessFormController extends Controller
{
    public function __construct()
    {
        parent::__construct();
        $this->checkAdminLogin();
    }

    private function requirePerm()
    {
        if (!$this->hasPermission('business_form')) {
            redirect(admin_url('Dashboard'));
            return false;
        }
        return true;
    }

    private function defTable()
    {
        return $this->db->table(BusinessSchema::TABLE_FORM_DEF);
    }

    private function typeTable()
    {
        return $this->db->table(BusinessSchema::TABLE_BUSINESS_TYPE);
    }

    /**
     * 列表
     */
    public function index()
    {
        if (!$this->requirePerm()) {
            return;
        }
        $forms = new FormService();
        // 首次进入时播种内置表单定义（幂等）
        $seed = $forms->seedDefaults();

        // 内部键（如 contribute 投稿表单）由投稿模块内置维护：不在表单管理列表显示，也不允许删除。
        // 其定义仍保留在库与 FormService 默认值中，文章投稿流程依赖它（fieldsFor/submit/getDefinition）。
        $rows = array_values(array_filter(
            $this->db->fetchAll('SELECT * FROM ' . $this->defTable() . ' ORDER BY id ASC'),
            function ($r) {
                return !BizRegistry::isInternal((string)$r['biz_type']);
            }
        ));
        $types = [];
        try {
            foreach ($this->db->fetchAll('SELECT biz_key, name, form_key, enabled FROM ' . $this->typeTable()) as $t) {
                $types[(string)$t['biz_key']] = $t;
            }
        } catch (\Throwable $e) {
            $types = [];
        }
        $counts = [];
        try {
            foreach ($this->db->fetchAll(
                'SELECT biz_type, COUNT(*) AS c FROM ' . $this->db->table(BusinessSchema::TABLE_BUSINESS) . ' GROUP BY biz_type'
            ) as $c) {
                $counts[(string)$c['biz_type']] = (int)$c['c'];
            }
        } catch (\Throwable $e) {
            $counts = [];
        }

        $list = [];
        foreach ($rows as $r) {
            $key = (string)$r['biz_type'];
            $list[] = [
                'biz_type'   => $key,
                'name'       => (string)$r['name'],
                'field_count'=> count($forms->fieldsFor($key)),
                'bound'      => isset($types[$key]) ? (string)$types[$key]['name'] : '',
                'is_bound'   => isset($types[$key]) && (string)$types[$key]['form_key'] === $key,
                'count'      => isset($counts[$key]) ? $counts[$key] : 0,
                'update_time'=> (int)$r['update_time'],
            ];
        }

        // 尚未建表单的业务类型（可用于新建）
        $missing = [];
        $defined = [];
        foreach ($rows as $r) {
            $defined[(string)$r['biz_type']] = true;
        }
        foreach ($types as $k => $t) {
            // 内部键不从「未建表单」清单里发起新建（其表单由专用模块独占）
            if (BizRegistry::isInternal((string)$k)) {
                continue;
            }
            if (!isset($defined[$k])) {
                $missing[$k] = $t;
            }
        }

        $this->adminDisplay('business_form_index', [
            'list'    => $list,
            'missing' => $missing,
            'seed'    => $seed,
            'admin'   => $this->getAdmin(),
        ]);
    }

    /**
     * 新建 / 编辑表单
     */
    public function form()
    {
        if (!$this->requirePerm()) {
            return;
        }
        $bizType = strtolower(trim((string)input('biz_type', '', 'get')));
        $forms   = new FormService();
        $def     = $bizType !== '' ? $forms->getDefinition($bizType) : null;
        $fields  = $def ? FormService::parseFields($def) : [];

        // 可选业务类型：已有表单的和尚未建表单的都要能选
        $typeRows = [];
        try {
            $typeRows = $this->db->fetchAll('SELECT biz_key, name FROM ' . $this->typeTable() . ' ORDER BY sort_order ASC, id ASC');
        } catch (\Throwable $e) {
            $typeRows = [];
        }

        $this->adminDisplay('business_form_form', [
            'bizType'  => $bizType,
            'def'      => $def,
            'fields'   => $fields,
            'types'    => $typeRows,
            'typesArr' => FormService::FIELD_TYPES,
            'admin'    => $this->getAdmin(),
        ]);
    }

    /**
     * 保存表单定义
     */
    public function save()
    {
        if (!$this->requirePerm()) {
            return;
        }

        $bizType = strtolower(trim((string)input('biz_type', '', 'post')));
        $name    = trim((string)input('name', '', 'post'));
        $back    = admin_url('BusinessForm', 'form', ['biz_type' => $bizType]);

        if ($bizType === '' || !preg_match('/^[a-z0-9_]{1,32}$/', $bizType)) {
            redirect(admin_url('BusinessForm') . '&error=' . urlencode('业务类型标识不合法'));
            return;
        }
        if ($name === '') {
            redirect($back . '&error=' . urlencode('表单名称不能为空'));
            return;
        }

        // 收集字段行（并行数组）
        $names   = isset($_POST['f_name']) ? (array)$_POST['f_name'] : [];
        $labels  = isset($_POST['f_label']) ? (array)$_POST['f_label'] : [];
        $types   = isset($_POST['f_type']) ? (array)$_POST['f_type'] : [];
        $reqs    = isset($_POST['f_required']) ? (array)$_POST['f_required'] : [];
        $opts    = isset($_POST['f_options']) ? (array)$_POST['f_options'] : [];
        $holds   = isset($_POST['f_placeholder']) ? (array)$_POST['f_placeholder'] : [];

        $rows = [];
        $seen = [];
        foreach ($names as $i => $fname) {
            $fname = trim((string)$fname);
            if ($fname === '') {
                continue;
            }
            if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]{0,63}$/', $fname)) {
                redirect($back . '&error=' . urlencode('字段名「' . $fname . '」不合法：需以字母或下划线开头'));
                return;
            }
            if (isset($seen[$fname])) {
                redirect($back . '&error=' . urlencode('字段名重复：' . $fname));
                return;
            }
            if (FormService::isReserved($fname)) {
                redirect($back . '&error=' . urlencode('字段名「' . $fname . '」为系统保留名'));
                return;
            }
            $seen[$fname] = true;

            $optRaw = isset($opts[$i]) ? trim((string)$opts[$i]) : '';
            $options = [];
            if ($optRaw !== '') {
                foreach (preg_split('/[,\n，、]+/u', $optRaw) as $o) {
                    $o = trim((string)$o);
                    if ($o !== '') {
                        $options[] = $o;
                    }
                }
            }
            $rows[] = [
                'name'        => $fname,
                'label'       => isset($labels[$i]) ? trim((string)$labels[$i]) : $fname,
                'type'        => isset($types[$i]) ? (string)$types[$i] : 'text',
                'required'    => !empty($reqs[$i]),
                'options'     => $options,
                'placeholder' => isset($holds[$i]) ? (string)$holds[$i] : '',
            ];
        }

        // 走内核规范化（类型白名单、保留字段、去重）
        $clean = FormService::parseFields(['fields' => $rows]);
        if (empty($clean)) {
            redirect($back . '&error=' . urlencode('至少需要一个合法字段'));
            return;
        }

        $forms = new FormService();
        $id = $forms->saveDefinition($bizType, $name, $clean);
        if ($id <= 0) {
            redirect($back . '&error=' . urlencode('保存失败，请检查字段定义'));
            return;
        }

        // 若该业务类型尚未绑定表单，自动绑定，避免「建了表单但业务仍不可用」
        try {
            $type = $this->db->fetch('SELECT id, form_key FROM ' . $this->typeTable() . ' WHERE biz_key = ? LIMIT 1', [$bizType]);
            if ($type && (string)$type['form_key'] === '') {
                $this->db->update(BusinessSchema::TABLE_BUSINESS_TYPE, [
                    'form_key'    => $bizType,
                    'update_time' => time(),
                ], 'id = ?', [(int)$type['id']]);
                BizRegistry::flushCache();
            }
        } catch (\Throwable $e) {
            // 业务类型表缺失时忽略，保持表单保存结果
        }

        redirect(admin_url('BusinessForm') . '&saved=1');
    }

    /**
     * 预览：按当前定义渲染真实控件
     */
    public function preview()
    {
        if (!$this->requirePerm()) {
            return;
        }
        $bizType = strtolower(trim((string)input('biz_type', '', 'get')));
        $forms   = new FormService();
        $def     = $bizType !== '' ? $forms->getDefinition($bizType) : null;
        if (!$def) {
            header('Content-Type: text/html; charset=utf-8');
            echo '<p style="font-family:sans-serif;padding:20px;color:#999;">该业务类型尚未建表单定义。</p>';
            return;
        }
        $fields = FormService::parseFields($def);
        $html   = $forms->render($fields, [], $bizType, '#preview');
        $name   = htmlspecialchars((string)$def['name'], ENT_QUOTES, 'UTF-8');

        header('Content-Type: text/html; charset=utf-8');
        echo '<!DOCTYPE html><html lang="zh-CN"><head><meta charset="UTF-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>表单预览 · ' . $name . '</title>'
            . '<style>body{font-family:-apple-system,"Segoe UI",sans-serif;background:#f5f7fa;margin:0;padding:24px;}'
            . '.wrap{max-width:720px;margin:0 auto;background:#fff;border-radius:8px;padding:24px;box-shadow:0 2px 8px rgba(0,0,0,.06);}'
            . 'h1{font-size:18px;margin:0 0 16px;color:#333;}'
            . '.tip{font-size:12px;color:#999;margin-bottom:16px;}'
            . '.qbcms-biz-form label{display:block;margin-bottom:4px;font-size:13px;color:#555;}'
            . '.qbcms-biz-form input[type=text],.qbcms-biz-form textarea,.qbcms-biz-form select{width:100%;padding:8px 10px;border:1px solid #ddd;border-radius:4px;font-size:14px;box-sizing:border-box;}'
            . '.qbcms-biz-form .form-row{margin-bottom:14px;}'
            . '.qbcms-biz-form button{margin-top:8px;padding:8px 18px;background:#4A6CF7;color:#fff;border:0;border-radius:4px;}'
            . '</style></head><body><div class="wrap"><h1>' . $name . ' · 表单预览</h1>'
            . '<p class="tip">预览仅渲染控件与校验提示，不写入任何业务记录。</p>'
            . $html . '</div></body></html>';
    }

    /**
     * 删除表单定义
     */
public function delete()
    {
        if (PHP_SAPI !== 'cli' && (!isset($_SERVER['REQUEST_METHOD']) || $_SERVER['REQUEST_METHOD'] !== 'POST')) {
            redirect(admin_url('BusinessForm'));
            return;
        }
        if (!$this->requirePerm()) {
            return;
        }
        $bizType = strtolower(trim((string)input('biz_type', '', 'post')));
        if ($bizType === '') {
            redirect(admin_url('BusinessForm') . '&error=' . urlencode('参数缺失'));
            return;
        }
        // 内部键的表单由专用模块独占（如 contribute 的投稿表单），不允许从表单管理中删除
        if (BizRegistry::isInternal($bizType)) {
            redirect(admin_url('BusinessForm') . '&error=' . urlencode('该表单由投稿模块专用，不可删除'));
            return;
        }
        // 被业务类型引用时不可删
        try {
            $bound = $this->db->fetch(
                'SELECT id FROM ' . $this->typeTable() . ' WHERE form_key = ? LIMIT 1',
                [$bizType]
            );
            if ($bound) {
                redirect(admin_url('BusinessForm') . '&error=' . urlencode('该表单仍被业务类型引用，请先在业务类型中解除绑定'));
                return;
            }
        } catch (\Throwable $e) {
            // 表缺失时不阻断
        }
        // 已有业务记录时不可删（历史快照仍可查看，但表单不应失去定义）
        $n = (int)$this->db->fetchColumn(
            'SELECT COUNT(*) FROM ' . $this->db->table(BusinessSchema::TABLE_BUSINESS) . ' WHERE biz_type = ?',
            [$bizType]
        );
        if ($n > 0) {
            redirect(admin_url('BusinessForm') . '&error=' . urlencode('该业务已有 ' . $n . ' 条记录，表单不可删除'));
            return;
        }

        $this->db->exec('DELETE FROM ' . $this->defTable() . ' WHERE biz_type = ?', [$bizType]);
        redirect(admin_url('BusinessForm') . '&deleted=1');
    }
}