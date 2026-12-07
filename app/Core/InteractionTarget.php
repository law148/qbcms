<?php
/**
 * InteractionTarget - 互动目标统一解析器
 *
 * 定位：把互动记录里的「(target_type, article_id, target_key)」解析为可展示的
 * 「标题 + 链接 + 图片 + 存在性」，供会员中心的收藏 / 点赞 / 评论三处列表与
 * 仪表板概览共用同一套卡片与同一套口径。
 *
 * 设计纪律：
 * - 记录已删除 / 已下架，或历史行无法归属（target_type='model' 而 target_key 为空）
 *   时，一律返回 resolved=false 并给出 reason，由调用方降级为统一占位文案；
 * - 绝不按记录 ID 猜测模型：不同自定义模型的同号记录会被指派成错误标题，
 *   宁可显示「不可解析」也不显示错误内容。
 * - 只读：不写库、不改互动表结构、不递增 SCHEMA_REVISION。
 *
 * @package qbcms\Core
 */
namespace qbcms\Core;

class InteractionTarget
{
    /** 目标类型 */
    const TYPE_ARTICLE     = 'article';
    const TYPE_MODEL       = 'model';
    const TYPE_TOPIC       = 'topic';
    const TYPE_GUESTBOOK   = 'guestbook';
    /** 相册（相册插件） */
    const TYPE_ALBUM       = 'album';
    /** 相册图片（相册插件，评论目标） */
    const TYPE_ALBUM_PHOTO = 'album_photo';

    /** 解析结果原因 */
    const REASON_OK             = 'ok';
    const REASON_DELETED        = 'deleted';
    const REASON_UNATTRIBUTABLE = 'unattributable';
    const REASON_UNSUPPORTED    = 'unsupported';

    /** 解析失败时对外统一使用的占位文案（三处列表口径一致） */
    const PLACEHOLDER = '内容已删除或不可解析';

    /** 模型标题字段候选（按优先级取第一个既有值） */
    private static $titleCandidates = ['title', 'name', 'subject', 'question', 'heading'];

    /** 模型图片字段候选（按优先级取第一个既有值） */
    private static $imageCandidates = ['thumb', 'image', 'cover', 'pic', 'logo', 'avatar', 'photo'];

    /** 不作为标题的字段类型 */
    private static $nonTitleTypes = ['image', 'images', 'file', 'editor', 'textarea'];

    /** 进程内缓存：同一请求内同目标多次解析只查一次 */
    private static $cache = [];

    /**
     * 清空进程内缓存（测试用）
     */
    public static function flush()
    {
        self::$cache = [];
    }

    /**
     * 解析单条互动记录（接受互动表原始行，读取 target_type / article_id / target_key）
     *
     * @param array $row 互动记录行
     * @return array
     */
    public static function resolveRow(array $row)
    {
        $targetId = 0;
        if (isset($row['article_id'])) {
            $targetId = (int)$row['article_id'];
        } elseif (isset($row['target_id'])) {
            $targetId = (int)$row['target_id'];
        }
        $targetType = isset($row['target_type']) ? (string)$row['target_type'] : '';
        $targetKey  = isset($row['target_key']) ? (string)$row['target_key'] : '';
        return self::resolve($targetType, $targetId, $targetKey);
    }

    /**
     * 批量解析：返回 index => 解析结果（不修改调用方数组）
     *
     * @param array $rows
     * @return array
     */
    public static function resolveMany(array $rows)
    {
        $out = [];
        foreach ($rows as $i => $row) {
            $out[$i] = self::resolveRow((array)$row);
        }
        return $out;
    }

    /**
     * 解析目标
     *
     * @param string $targetType 目标类型（空串视同 article）
     * @param int    $targetId   目标 ID（互动表的 article_id 列）
     * @param string $targetKey  目标模型标识（仅 target_type=model 时有值）
     * @return array
     */
    public static function resolve($targetType, $targetId, $targetKey = '')
    {
        $type = strtolower(trim((string)$targetType));
        if ($type === '') {
            $type = self::TYPE_ARTICLE;
        }
        $targetId = (int)$targetId;
        $key = strtolower(trim((string)$targetKey));
        if (!preg_match('/^[a-z][a-z0-9_]{0,63}$/', $key)) {
            $key = '';
        }

        $cacheKey = $type . '|' . $targetId . '|' . $key;
        if (isset(self::$cache[$cacheKey])) {
            return self::$cache[$cacheKey];
        }

        if ($targetId <= 0) {
            return self::$cache[$cacheKey] = self::fail(self::REASON_DELETED, $type, $targetId, $key);
        }

        switch ($type) {
            case self::TYPE_ARTICLE:
                $result = self::resolveArticle($targetId);
                break;
            case self::TYPE_MODEL:
                $result = self::resolveModel($targetId, $key);
                break;
            case self::TYPE_TOPIC:
                $result = self::resolveTopic($targetId);
                break;
            case self::TYPE_GUESTBOOK:
                $result = self::resolveGuestbook($targetId);
                break;
            case self::TYPE_ALBUM:
                $result = self::resolveAlbum($targetId);
                break;
            case self::TYPE_ALBUM_PHOTO:
                $result = self::resolveAlbumPhoto($targetId);
                break;
            default:
                $result = self::fail(self::REASON_UNSUPPORTED, $type, $targetId, $key);
        }
        return self::$cache[$cacheKey] = $result;
    }

    // ================================================================
    // 各目标类型解析
    // ================================================================

    /**
     * 文章目标（含 target_type 为空串的旧行）
     */
    private static function resolveArticle($id)
    {
        $table = self::db()->table('articles');
        $row = self::fetchRow($table, $id);
        if (!self::rowUsable($row)) {
            return self::fail(self::REASON_DELETED, self::TYPE_ARTICLE, $id, '');
        }
        return self::ok(
            self::TYPE_ARTICLE,
            $id,
            '',
            isset($row['title']) ? (string)$row['title'] : '',
            \article_url($id),
            isset($row['thumb']) ? (string)$row['thumb'] : '',
            isset($row['create_time']) ? (int)$row['create_time'] : 0
        );
    }

    /**
     * 自定义模型目标：必须带 target_key，否则判为不可归属
     */
    private static function resolveModel($id, $key)
    {
        if ($key === '') {
            // 历史行：引入 target_key 之前的记录缺少模型归属，按记录 ID 猜模型会串号
            return self::fail(self::REASON_UNATTRIBUTABLE, self::TYPE_MODEL, $id, '');
        }

        try {
            $model = DynamicModel::of($key);
        } catch (\Throwable $e) {
            return self::fail(self::REASON_DELETED, self::TYPE_MODEL, $id, $key);
        }

        $row = self::fetchRow($model->fullTable(), $id);
        if (!self::rowUsable($row)) {
            return self::fail(self::REASON_DELETED, self::TYPE_MODEL, $id, $key);
        }

        $time = 0;
        foreach (['create_time', 'publish_time', 'update_time'] as $tf) {
            if (isset($row[$tf]) && (int)$row[$tf] > 0) {
                $time = (int)$row[$tf];
                break;
            }
        }

        return self::ok(
            self::TYPE_MODEL,
            $id,
            $key,
            self::modelTitle($model, $row),
            \content_url($key, $id),
            self::modelImage($model, $row),
            $time
        );
    }

    /**
     * 专题目标
     */
    private static function resolveTopic($id)
    {
        $row = self::fetchRow(self::db()->table('topics'), $id);
        if (!self::rowUsable($row)) {
            return self::fail(self::REASON_DELETED, self::TYPE_TOPIC, $id, '');
        }
        return self::ok(
            self::TYPE_TOPIC,
            $id,
            '',
            isset($row['title']) ? (string)$row['title'] : '',
            \topic_url($id),
            isset($row['image']) ? (string)$row['image'] : '',
            isset($row['create_time']) ? (int)$row['create_time'] : 0
        );
    }

    /**
     * 留言板目标（无逐条链接，标题取内容摘要）
     */
    private static function resolveGuestbook($id)
    {
        $row = self::fetchRow(self::db()->table('guestbook'), $id);
        if (!self::rowUsable($row)) {
            return self::fail(self::REASON_DELETED, self::TYPE_GUESTBOOK, $id, '');
        }
        $content = isset($row['content']) ? trim(strip_tags((string)$row['content'])) : '';
        $title = mb_substr($content, 0, 40);
        if ($title === '') {
            $title = '留言板内容';
        }
        return self::ok(
            self::TYPE_GUESTBOOK,
            $id,
            '',
            $title,
            \guestbook_url(),
            '',
            isset($row['create_time']) ? (int)$row['create_time'] : 0
        );
    }

    /**
     * 相册目标（相册插件的相册；相册表缺失时按已删除处理，不抛异常）
     */
    private static function resolveAlbum($id)
    {
        $row = self::fetchRow(self::db()->table('album'), $id);
        if (!self::rowUsable($row)) {
            return self::fail(self::REASON_DELETED, self::TYPE_ALBUM, $id, '');
        }
        return self::ok(
            self::TYPE_ALBUM,
            $id,
            '',
            isset($row['title']) ? (string)$row['title'] : ('相册#' . $id),
            '/album-' . $id . '.html',
            '',
            self::rowTime($row, ['create_time', 'created_at'])
        );
    }

    /**
     * 相册图片目标（相册插件的单张图片，作为评论/互动目标）
     *
     * 说明：相册插件未安装时 album_photo 表不存在，fetchRow 返回 null，
     * 按「已删除」统一降级，不影响其它目标类型的解析。
     */
    private static function resolveAlbumPhoto($id)
    {
        $row = self::fetchRow(self::db()->table('album_photo'), $id);
        if (!self::rowUsable($row)) {
            return self::fail(self::REASON_DELETED, self::TYPE_ALBUM_PHOTO, $id, '');
        }
        // 回收站中的图片按已删除处理
        if (isset($row['is_deleted']) && (int)$row['is_deleted'] === 1) {
            return self::fail(self::REASON_DELETED, self::TYPE_ALBUM_PHOTO, $id, '');
        }
        $title = (isset($row['title']) && trim((string)$row['title']) !== '')
            ? (string)$row['title']
            : ('图片#' . $id);
        return self::ok(
            self::TYPE_ALBUM_PHOTO,
            $id,
            '',
            $title,
            '/photo-' . $id . '.html',
            isset($row['image_path']) ? (string)$row['image_path'] : '',
            self::rowTime($row, ['created_at', 'create_time'])
        );
    }

    /**
     * 取行内时间：按候选字段返回首个可解析为 Unix 时间戳的值
     * （兼容整型时间列与 DATETIME 字符串，如相册插件的 created_at）
     */
    private static function rowTime(array $row, array $fields)
    {
        foreach ($fields as $f) {
            if (!isset($row[$f]) || $row[$f] === '' || $row[$f] === null) {
                continue;
            }
            $v = $row[$f];
            if (is_numeric($v) && (int)$v > 0) {
                return (int)$v;
            }
            $ts = strtotime((string)$v);
            if ($ts !== false && $ts > 0) {
                return (int)$ts;
            }
        }
        return 0;
    }

    // ================================================================
    // 模型元数据取值
    // ================================================================

    /**
     * 按模型定义取标题：候选字段 → 首个可搜索文本字段 → 记录#id
     */
    private static function modelTitle(DynamicModel $model, array $row)
    {
        $fields = $model->fields();
        foreach (self::$titleCandidates as $cand) {
            if (array_key_exists($cand, $fields) && $model->hasColumn($cand) && !empty($row[$cand])) {
                return (string)$row[$cand];
            }
        }
        foreach ($fields as $fname => $def) {
            $type = isset($def['type']) ? (string)$def['type'] : 'text';
            if (empty($def['searchable']) || in_array($type, self::$nonTitleTypes, true)) {
                continue;
            }
            if ($model->hasColumn($fname) && !empty($row[$fname])) {
                return (string)$row[$fname];
            }
        }
        return '记录#' . (int)(isset($row['id']) ? $row['id'] : 0);
    }

    /**
     * 按模型定义取图片：取候选字段中首个既有值的实际列
     */
    private static function modelImage(DynamicModel $model, array $row)
    {
        $fields = $model->fields();
        foreach (self::$imageCandidates as $cand) {
            if (array_key_exists($cand, $fields) && $model->hasColumn($cand) && !empty($row[$cand])) {
                return (string)$row[$cand];
            }
        }
        return '';
    }

    // ================================================================
    // 基础设施
    // ================================================================

    /** @return \qbcms\Core\Database */
    private static function db()
    {
        return Database::getInstance();
    }

    /**
     * 取单行（表名表达式须来自 table()/fullTable()，不含用户输入）
     * @return array|null
     */
    private static function fetchRow($tableExpr, $id)
    {
        try {
            $row = self::db()->fetch('SELECT * FROM ' . $tableExpr . ' WHERE id = ?', [(int)$id]);
        } catch (\Throwable $e) {
            return null;
        }
        return is_array($row) ? $row : null;
    }

    /**
     * 目标行是否可访问（存在且有 status 列时须为 1）
     */
    private static function rowUsable($row)
    {
        if (!is_array($row)) {
            return false;
        }
        if (array_key_exists('status', $row) && (int)$row['status'] !== 1) {
            return false;
        }
        return true;
    }

    /**
     * 构造成功结果
     */
    private static function ok($type, $id, $key, $title, $url, $thumb, $time)
    {
        return [
            'resolved' => true,
            'reason'   => self::REASON_OK,
            'type'     => $type,
            'key'      => $key,
            'id'       => (int)$id,
            'title'    => (string)$title,
            'url'      => (string)$url,
            'thumb'    => (string)$thumb,
            'time'     => (int)$time,
        ];
    }

    /**
     * 构造失败结果（title 统一为占位文案，url 置空）
     */
    private static function fail($reason, $type, $id, $key)
    {
        return [
            'resolved' => false,
            'reason'   => $reason,
            'type'     => $type,
            'key'      => $key,
            'id'       => (int)$id,
            'title'    => self::PLACEHOLDER,
            'url'      => '',
            'thumb'    => '',
            'time'     => 0,
        ];
    }
}