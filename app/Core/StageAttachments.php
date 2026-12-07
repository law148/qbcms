<?php
namespace qbcms\Core;

/**
 * 阶段附件（环节上传的回执/内部资料）元数据
 *
 * 存储：qbcms_business_stage.attachments（TEXT，JSON 数组）
 *   [{"path":"/uploads/...","visible":0|1,"name":"原文件名","time":上传时间,"size":字节}]
 *
 * 兼容：历史版本存的是纯字符串路径数组，读取时归一化为「仅内部」（visible=0），
 *       不因数据格式变化影响后台展示与会员端过滤。
 *
 * 边界：只描述「附件有什么、会员能不能看」，不负责权限判断与渲染；
 *       后台可见全部，会员端只取 visible() 的结果。
 */
class StageAttachments
{
    /** 会员可见 */
    const VISIBLE_MEMBER = 1;
    /** 仅内部可见（默认） */
    const VISIBLE_INTERNAL = 0;

    /**
     * 归一化为元数据数组
     *
     * @param string|array|null $raw 数据库原值或已解码数组
     * @return array<int,array{path:string,visible:int,name:string,time:int,size:int}>
     */
    public static function normalize($raw)
    {
        $list = [];
        if (is_string($raw)) {
            $raw = trim($raw);
            if ($raw === '') {
                return [];
            }
            $decoded = json_decode($raw, true);
            $items = is_array($decoded) ? $decoded : [$raw];
        } elseif (is_array($raw)) {
            $items = $raw;
        } else {
            return [];
        }
        foreach ($items as $it) {
            if (is_string($it)) {
                $path = trim($it);
                if ($path === '') {
                    continue;
                }
                $list[] = [
                    'path'    => $path,
                    'visible' => self::VISIBLE_INTERNAL,
                    'name'    => basename($path),
                    'time'    => 0,
                    'size'    => 0,
                ];
                continue;
            }
            if (is_array($it) && !empty($it['path'])) {
                $path = (string)$it['path'];
                $name = isset($it['name']) ? trim((string)$it['name']) : '';
                $list[] = [
                    'path'    => $path,
                    'visible' => ((int)($it['visible'] ?? 0) === self::VISIBLE_MEMBER) ? self::VISIBLE_MEMBER : self::VISIBLE_INTERNAL,
                    'name'    => $name !== '' ? $name : basename($path),
                    'time'    => (int)($it['time'] ?? 0),
                    'size'    => (int)($it['size'] ?? 0),
                ];
            }
        }
        return $list;
    }

    /**
     * 编码为存储字符串
     */
    public static function encode(array $items)
    {
        return json_encode(array_values($items), JSON_UNESCAPED_UNICODE);
    }

    /**
     * 会员端可见的附件
     */
    public static function visible($raw)
    {
        $out = [];
        foreach (self::normalize($raw) as $item) {
            if ((int)$item['visible'] === self::VISIBLE_MEMBER) {
                $out[] = $item;
            }
        }
        return $out;
    }

    /**
     * 仅取路径（兼容需要纯路径列表的调用方）
     */
    public static function paths($raw)
    {
        $out = [];
        foreach (self::normalize($raw) as $item) {
            $out[] = $item['path'];
        }
        return $out;
    }

    /**
     * 追加一个附件
     *
     * @param string|array|null $raw
     * @param string $path    站点相对路径（/uploads/...）
     * @param int    $visible 1=会员可见，0=仅内部
     * @param string $origName 上传时的原始文件名
     * @param int    $size    字节
     * @param int    $time    上传时间（0=当前）
     * @return string 编码后的存储值
     */
    public static function add($raw, $path, $visible = self::VISIBLE_INTERNAL, $origName = '', $size = 0, $time = 0)
    {
        $list = self::normalize($raw);
        foreach ($list as $item) {
            if ($item['path'] === (string)$path) {
                return self::encode($list); // 幂等：同路径不重复追加
            }
        }
        $list[] = [
            'path'    => (string)$path,
            'visible' => ((int)$visible === self::VISIBLE_MEMBER) ? self::VISIBLE_MEMBER : self::VISIBLE_INTERNAL,
            'name'    => trim((string)$origName) !== '' ? trim((string)$origName) : basename((string)$path),
            'time'    => (int)$time > 0 ? (int)$time : time(),
            'size'    => max(0, (int)$size),
        ];
        return self::encode($list);
    }

    /**
     * 设置某个附件的会员可见性（其余附件保持不变）
     *
     * @return string|null 未找到该路径时返回 null
     */
    public static function setVisible($raw, $path, $visible)
    {
        $list = self::normalize($raw);
        $found = false;
        foreach ($list as $k => $item) {
            if ($item['path'] === (string)$path) {
                $list[$k]['visible'] = ((int)$visible === self::VISIBLE_MEMBER) ? self::VISIBLE_MEMBER : self::VISIBLE_INTERNAL;
                $found = true;
            }
        }
        return $found ? self::encode($list) : null;
    }

    /**
     * 移除一个附件
     */
    public static function remove($raw, $path)
    {
        $list = [];
        foreach (self::normalize($raw) as $item) {
            if ($item['path'] !== (string)$path) {
                $list[] = $item;
            }
        }
        return self::encode($list);
    }

    /**
     * 体积可读文本
     */
    public static function humanSize($bytes)
    {
        $bytes = (int)$bytes;
        if ($bytes <= 0) {
            return '-';
        }
        $units = ['B', 'KB', 'MB', 'GB'];
        $i = 0;
        $val = (float)$bytes;
        while ($val >= 1024 && $i < count($units) - 1) {
            $val /= 1024;
            $i++;
        }
        return ($i === 0 ? (string)(int)$val : number_format($val, 1)) . ' ' . $units[$i];
    }

    /**
     * 可见性文案
     */
    public static function visibleLabel($visible)
    {
        return ((int)$visible === self::VISIBLE_MEMBER) ? '会员可见' : '仅内部';
    }
}