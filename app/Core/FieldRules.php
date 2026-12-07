<?php
/**
 * FieldRules - 内容字段与业务表单共用的类型与校验词表
 *
 * 解决的问题：内容模型走 Manifest 的 19 种字段类型，业务表单走 FormService 的 12 种类型，
 * 两套词表各自为政，内容保存只做「必填 + 时间归一化」，邮箱、链接、整数、日期、JSON、
 * 长度与唯一索引都没有在后端校验。
 *
 * 本类只做「值级校验」，不碰表结构、不做字段映射：
 *   - canonical()   把两套类型名归一为同一种校验语义；
 *   - validateValue() 单值校验，返回中文错误说明（空串表示通过）；
 *   - validateContent() 按模型字段定义批量校验，并可注入唯一索引检查回调。
 *
 * @package qbcms\Core
 */
namespace qbcms\Core;

class FieldRules
{
    /** 文本类型默认长度上限（未显式声明 length 时） */
    const TEXT_MAX = 2000;

    /** 多行文本默认长度上限 */
    const TEXTAREA_MAX = 20000;

    /**
     * 统一类型词表
     *
     * key 为规范类型；form 列出业务表单里的等价类型名；label 供后台与错误提示使用。
     * @return array
     */
    public static function types()
    {
        return [
            'text'     => ['label' => '单行文本', 'form' => ['text', 'hidden']],
            'textarea' => ['label' => '多行文本', 'form' => ['textarea']],
            'editor'   => ['label' => '富文本',   'form' => []],
            'int'      => ['label' => '整数',     'form' => ['int', 'bigint']],
            'number'   => ['label' => '数字',     'form' => ['number', 'decimal']],
            'bool'     => ['label' => '布尔',     'form' => ['bool']],
            'date'     => ['label' => '日期',     'form' => ['date']],
            'datetime' => ['label' => '日期时间', 'form' => ['datetime']],
            'time'     => ['label' => '时间',     'form' => []],
            'select'   => ['label' => '下拉单选', 'form' => ['select', 'radio']],
            'checkbox' => ['label' => '多选',     'form' => ['checkbox']],
            'image'    => ['label' => '图片',     'form' => ['image']],
            'images'   => ['label' => '图集',     'form' => []],
            'file'     => ['label' => '文件',     'form' => ['file']],
            'url'      => ['label' => '链接',     'form' => ['url']],
            'email'    => ['label' => '邮箱',     'form' => ['email']],
            'json'     => ['label' => 'JSON',     'form' => ['json']],
            'array'    => ['label' => '数组',     'form' => []],
            'html'     => ['label' => 'HTML',     'form' => []],
        ];
    }

    /**
     * 把类型名归一为校验语义
     *
     * Manifest 的 int/bigint → int 与 number 分开：整数严格整数，decimal 用 number；
     * 业务表单的 select/radio 共用一组选项校验。
     *
     * @param string $type
     * @return string
     */
    /**
     * 归一化选项集合：兼容 {'value'=>..,'label'=>..} 列表、键值对与纯值列表
     * 返回允许提交的取值列表（同时接受 value 与 label，保持既有宽松口径）
     * @param array $options
     * @return string[]
     */
    public static function optionValues(array $options)
    {
        $out = [];
        foreach ($options as $k => $v) {
            if (is_array($v)) {
                if (isset($v['value'])) { $out[] = (string)$v['value']; }
                if (isset($v['label'])) { $out[] = (string)$v['label']; }
                continue;
            }
            $out[] = (string)$k;
            if (is_scalar($v)) { $out[] = (string)$v; }
        }
        return array_values(array_unique($out));
    }

    public static function canonical($type)
    {
        $type = strtolower(trim((string)$type));
        $map = [
            'bigint'   => 'int',
            'decimal'  => 'number',
            'radio'    => 'select',
            'images'   => 'images',
            'image'    => 'image',
            'file'     => 'file',
            'hidden'   => 'text',
            'number'   => 'number',
            'integer'  => 'int',
            'string'   => 'text',
        ];
        if (isset($map[$type])) {
            return $map[$type];
        }
        return isset(self::types()[$type]) ? $type : 'text';
    }

    /**
     * 单值校验
     *
     * @param string $type    字段类型（两套词表均可）
     * @param mixed  $value   已归一化的值（字符串 / 数组）
     * @param array  $def     字段定义：required / length / options / label / index
     * @return string 中文错误说明；空串表示通过
     */
    public static function validateValue($type, $value, array $def = [])
    {
        $type = self::canonical($type);
        $label = isset($def['label']) && trim((string)$def['label']) !== ''
            ? trim((string)$def['label']) : '字段';
        $required = !empty($def['required']);

        if ($type === 'checkbox' || $type === 'images' || $type === 'array') {
            if (is_string($value)) {
                $value = trim($value) === '' ? [] : explode(',', $value);
            }
            if (!is_array($value)) {
                return $label . ' 取值格式不正确';
            }
            $value = array_values(array_filter($value, function ($v) {
                return is_scalar($v) && trim((string)$v) !== '';
            }));
            if ($required && empty($value)) {
                return $label . ' 为必填项';
            }
            if ($type === 'checkbox' && !empty($def['options']) && is_array($def['options'])) {
                $allowed = array_map('strval', array_keys($def['options']));
                foreach ($value as $v) {
                    if (!in_array((string)$v, $allowed, true)) {
                        return $label . ' 含不在允许范围内的取值';
                    }
                }
            }
            return '';
        }

        $value = is_array($value) ? implode(',', $value) : (string)$value;
        $trimmed = trim($value);
        if ($required && $trimmed === '') {
            return $label . ' 为必填项';
        }
        if ($trimmed === '') {
            return '';
        }

        switch ($type) {
            case 'int':
                if (!preg_match('/^-?\d+$/', $trimmed)) {
                    return $label . ' 必须为整数';
                }
                break;
            case 'number':
                if (!is_numeric($trimmed)) {
                    return $label . ' 必须为数字';
                }
                break;
            case 'bool':
                if (!in_array(strtolower($trimmed), ['0', '1', 'true', 'false', 'on', 'off'], true)) {
                    return $label . ' 必须为布尔值';
                }
                break;
            case 'date':
                if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $trimmed) || !self::isRealDate($trimmed)) {
                    return $label . ' 日期格式应为 YYYY-MM-DD 且须为有效日期';
                }
                break;
            case 'datetime':
                if (!preg_match('/^\d{4}-\d{2}-\d{2}([ T]\d{2}:\d{2}(:\d{2})?)?$/', $trimmed)) {
                    return $label . ' 日期时间格式不正确';
                }
                break;
            case 'time':
                if (!preg_match('/^\d{2}:\d{2}(:\d{2})?$/', $trimmed)) {
                    return $label . ' 时间格式应为 HH:MM 或 HH:MM:SS';
                }
                break;
            case 'email':
                if (filter_var($trimmed, FILTER_VALIDATE_EMAIL) === false) {
                    return $label . ' 不是有效的邮箱地址';
                }
                break;
            case 'url':
                if (!self::isValidUrl($trimmed)) {
                    return $label . ' 不是有效的链接地址';
                }
                break;
            case 'json':
                json_decode($trimmed, true);
                if (json_last_error() !== JSON_ERROR_NONE) {
                    return $label . ' 不是有效的 JSON';
                }
                break;
            case 'select':
                if (!empty($def['options']) && is_array($def['options'])) {
                    $allowed = self::optionValues($def['options']);
                    if (!in_array($trimmed, $allowed, true)) {
                        return $label . ' 取值不在允许范围内';
                    }
                }
                break;
        }

        $max = isset($def['length']) ? (int)$def['length'] : 0;
        if ($max <= 0 && empty($def['_skip_default_length'])) {
            $max = $type === 'textarea' ? self::TEXTAREA_MAX : self::TEXT_MAX;
        }
        if ($max > 0
            && in_array($type, ['text', 'textarea', 'select', 'email', 'url', 'image', 'file'], true)
            && mb_strlen($trimmed) > $max) {
            return $label . ' 长度不能超过 ' . $max . ' 个字符';
        }
        return '';
    }

    /**
     * 按字段定义批量校验内容数据
     *
     * @param array         $defs        字段定义（name => def）
     * @param array         $data        待保存数据（name => value）
     * @param callable|null $uniqueCheck function(string $field, string $value): bool
     *                                   返回 true 表示已存在同值记录（校验失败）
     * @return array name => 错误说明；空数组表示全部通过
     */
    public static function validateContent(array $defs, array $data, $uniqueCheck = null, array $context = [], array &$warnings = null)
    {
        $warnings = [];
        $errors = [];
        $isExisting = !empty($context['existing']) || (isset($context['id']) && (int)$context['id'] > 0);
        foreach ($defs as $name => $def) {
            if (!is_array($def)) {
                continue;
            }
            $type = isset($def['type']) ? $def['type'] : 'text';
            if (!array_key_exists($name, $data)) {
                continue;
            }
            $checkDef = $def;
            $declaredLength = isset($def['length']) ? (int)$def['length'] : 0;
            // 存量记录：未显式声明长度的字段不套默认上限（历史内容仍可保存），超限只提示
            if ($isExisting && $declaredLength <= 0) {
                $checkDef['_skip_default_length'] = true;
            }
            $msg = self::validateValue($type, $data[$name], $checkDef);
            if ($msg !== '') {
                $errors[$name] = $msg;
                continue;
            }
            if ($isExisting && $declaredLength <= 0 && in_array($type, ['text', 'textarea'], true)) {
                $raw = (string)$data[$name];
                $cap = $type === 'textarea' ? self::TEXTAREA_MAX : self::TEXT_MAX;
                if (mb_strlen(trim($raw)) > $cap) {
                    $label = isset($def['label']) && $def['label'] !== '' ? (string)$def['label'] : $name;
                    $warnings[$name] = $label . ' 已超过默认长度上限 ' . $cap . '，本次保存已放行，建议拆分或精简';
                }
            }
            $index = isset($def['index']) ? (string)$def['index'] : '';
            $value = $data[$name];
            $value = is_array($value) ? implode(',', $value) : trim((string)$value);
            if ($index === 'unique' && $value !== '' && is_callable($uniqueCheck)) {
                if (call_user_func($uniqueCheck, (string)$name, $value)) {
                    $label = isset($def['label']) && $def['label'] !== '' ? (string)$def['label'] : $name;
                    $errors[$name] = $label . ' 已存在相同的值，不能重复';
                }
            }
        }
        return $errors;
    }

    /** 是否为真实存在的日期 */
    private static function isRealDate($value)
    {
        $parts = explode('-', $value);
        if (count($parts) !== 3) {
            return false;
        }
        return checkdate((int)$parts[1], (int)$parts[2], (int)$parts[0]);
    }

    /**
     * 链接校验：允许绝对地址与站内相对地址
     *
     * 图片/附件字段常存 /uploads/... 这类相对路径，不能一律要求 http(s)。
     */
    private static function isValidUrl($value)
    {
        if ($value === '') {
            return true;
        }
        if (strpos($value, '/') === 0) {
            return strpos($value, '//') !== 0 || filter_var($value, FILTER_VALIDATE_URL) !== false;
        }
        return filter_var($value, FILTER_VALIDATE_URL) !== false;
    }
}