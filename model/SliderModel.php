<?php
namespace model;

use qbcms\Core\Model;

/**
 * 轮播图模型
 */
class SliderModel extends Model
{
    protected $table = 'sliders';

    /**
     * 获取列表（支持关键词搜索）
     * @param int $page
     * @param int $pageSize
     * @param string $keyword
     * @return array [list, total, totalPages, page, pageSize]
     */
    public function getList($page = 1, $pageSize = 20, $keyword = '') {
        $where = '1=1';
        $params = [];

        if (!empty($keyword)) {
            $where .= " AND name LIKE ?";
            $params[] = "%{$keyword}%";
        }

        $total = (int)$this->db->fetchColumn(
            "SELECT COUNT(*) FROM {$this->getTable()} WHERE {$where}",
            $params
        );

        $offset = ($page - 1) * $pageSize;
        $list = $this->db->fetchAll(
            "SELECT * FROM {$this->getTable()} WHERE {$where} ORDER BY id DESC LIMIT {$offset}, {$pageSize}",
            $params
        );

        // 解析 config JSON
        foreach ($list as &$row) {
            $row['config'] = !empty($row['config']) ? json_decode($row['config'], true) : [];
        }
        unset($row);

        // v1.11.1：统计独立轮播的实际子项数（列表「数量」列按真实张数显示）
        if (!empty($list)) {
            $ids  = array_map('intval', array_column($list, 'id'));
            $ph   = implode(',', array_fill(0, count($ids), '?'));
            $rows = $this->db->fetchAll(
                "SELECT slider_id, COUNT(*) AS cnt FROM {$this->db->table('slider_items')} WHERE slider_id IN ({$ph}) GROUP BY slider_id",
                $ids
            );
            $counts = [];
            foreach ($rows as $r) {
                $counts[(int)$r['slider_id']] = (int)$r['cnt'];
            }
            foreach ($list as &$row) {
                $row['items_count'] = isset($counts[(int)$row['id']]) ? $counts[(int)$row['id']] : 0;
            }
            unset($row);
        }

        $totalPages = $pageSize > 0 ? ceil($total / $pageSize) : 1;

        return [
            'list' => $list,
            'total' => $total,
            'totalPages' => $totalPages,
            'page' => $page,
            'pageSize' => $pageSize,
        ];
    }

    /**
     * 按 ID 获取（含解析后的 config）
     */
    public function findById($id, $fields = '*') {
        $row = parent::findById($id, $fields);
        if ($row) {
            $row['config'] = !empty($row['config']) ? json_decode($row['config'], true) : [];
        }
        return $row;
    }

    /**
     * 按名称查找
     */
    public function findByName($name) {
        return $this->find('name = ?', [$name]);
    }

    /**
     * 保存轮播配置
     */
    public function saveSlider($data, $id = 0) {
        $save = [
            'name'       => trim($data['name'] ?? ''),
            'type'       => in_array($data['type'] ?? '', ['custom', 'article']) ? ($data['type'] ?? 'custom') : 'custom',
            'width'      => max(0, (int)($data['width'] ?? 0)),
            'height'     => min(2000, max(50, (int)($data['height'] ?? 400))),
            'num'        => min(20, max(1, (int)($data['num'] ?? 5))),
            'status'     => isset($data['status']) ? (int)$data['status'] : 1,
            // v1.11.1：切换效果只接受后台提供的三种，非法值回退滑动（此前原样入库）
            'effect'     => in_array($data['effect'] ?? '', ['slide', 'fade', 'cube'], true) ? ($data['effect'] ?? 'slide') : 'slide',
            'autoplay'   => isset($data['autoplay']) ? (int)$data['autoplay'] : 1,
            'update_time'=> time(),
        ];

        // 文章轮播配置存入 config 字段
        if ($save['type'] === 'article') {
            $config = [
                'cids'   => $data['cids'] ?? [],        // 栏目ID数组
                'filter' => in_array($data['filter'] ?? '', ['all', 'recommend', 'top']) ? ($data['filter'] ?? 'all') : 'all',
                'order'  => in_array($data['order'] ?? '', ['time', 'hits', 'rand']) ? ($data['order'] ?? 'time') : 'time',
            ];
            $save['config'] = json_encode($config, JSON_UNESCAPED_UNICODE);
        } else {
            $save['config'] = '';
        }

        if ($id > 0) {
            return $this->updateById($id, $save);
        }
        $save['create_time'] = time();
        return $this->insert($save);
    }

    /**
     * 删除轮播（连带删除子项）
     */
    public function deleteSlider($id) {
        $this->db->query("DELETE FROM {$this->db->table('slider_items')} WHERE slider_id = ?", [$id]);
        return $this->deleteById($id);
    }

    /**
     * 获取前台可用的轮播（含子项）
     * @param string $name 轮播名称
     * @return array|null
     */
    public function getPublicSlider($name) {
        $slider = $this->find('name = ? AND status = 1', [$name]);
        if (!$slider) return null;

        $slider['config'] = !empty($slider['config']) ? json_decode($slider['config'], true) : [];

        if ($slider['type'] === 'custom') {
            // v1.11.1：独立轮播按「数量上限」截断
            $num = (int)($slider['num'] ?? 0);
            $slider['items'] = $this->getItems($slider['id'], $num > 0 ? $num : 0);
        } else {
            $slider['items'] = $this->getArticleItems($slider);
        }

        return $slider;
    }

    /**
     * 获取独立轮播子项
     */
    public function getItems($sliderId, $limit = 0) {
        $table = $this->db->table('slider_items');
        $limitSql = $limit > 0 ? " LIMIT {$limit}" : '';
        return $this->db->fetchAll(
            "SELECT * FROM {$table} WHERE slider_id = ? AND status = 1 ORDER BY sort_order ASC, id ASC{$limitSql}",
            [$sliderId]
        );
    }

    /**
     * 获取文章轮播子项（动态查询）
     */
    public function getArticleItems($slider) {
        $config = $slider['config'] ?? [];
        $num = (int)$slider['num'];
        if ($num <= 0) $num = 5;

        $where = 'status = 1';
        $params = [];

        // 栏目筛选
        $cids = $config['cids'] ?? [];
        $cids = array_filter(array_map('intval', (array)$cids));
        if (!empty($cids)) {
            $placeholders = implode(',', array_fill(0, count($cids), '?'));
            $where .= " AND category_id IN ({$placeholders})";
            $params = array_merge($params, $cids);
        }

        // 属性筛选
        $filter = $config['filter'] ?? 'all';
        if ($filter === 'recommend') {
            $where .= " AND is_recommend = 1";
        } elseif ($filter === 'top') {
            $where .= " AND is_top = 1";
        }

        // 排序
        $order = $config['order'] ?? 'time';
        $orderSql = 'id DESC';
        if ($order === 'hits') {
            $orderSql = 'hits DESC, id DESC';
        } elseif ($order === 'rand') {
            $orderSql = 'RANDOM()';
        }

        $articleTable = $this->db->table('articles');
        $rows = $this->db->fetchAll(
            "SELECT id, title, thumb as image FROM {$articleTable} WHERE {$where} ORDER BY {$orderSql} LIMIT {$num}",
            $params
        );

        // 构造与 custom 类型一致的 item 结构
        $items = [];
        foreach ($rows as $row) {
            $items[] = [
                'id'    => 'a_' . $row['id'],
                'title' => $row['title'],
                'image' => $row['image'],
                // 文章详情规范地址为 /{栏目别名}/{id}.html（前台 Router 经栏目别名映射到 Article@index）；
                // article_url() 按文章所属栏目自动生成，旧地址 /article-{id}.html 由 Router 301 兼容
                'link'  => article_url($row['id']),
            ];
        }
        return $items;
    }

    /**
     * 保存子项（批量）
     */
    public function saveItems($sliderId, $items) {
        $table = $this->db->table('slider_items');
        // 先清空旧数据
        $this->db->query("DELETE FROM {$table} WHERE slider_id = ?", [$sliderId]);

        foreach ($items as $index => $item) {
            if (empty($item['image'])) continue;
            $this->db->insert('slider_items', [
                'slider_id'  => $sliderId,
                'title'      => trim($item['title'] ?? ''),
                'image'      => trim($item['image']),
                'link'       => trim($item['link'] ?? ''),
                'sort_order' => (int)($item['sort_order'] ?? $index),
                'status'     => 1,
                'create_time'=> time(),
            ]);
        }
    }

    /**
     * 更新单个字段
     */
    public function updateField($id, $field, $value) {
        return $this->updateById($id, [$field => $value]);
    }
}