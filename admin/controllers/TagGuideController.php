<?php
namespace adminc;

use qbcms\Core\Controller;
use qbcms\Core\ModelRegistry;
use qbcms\Core\View;

/**
 * 模板标签手册控制器（L1）
 *
 * 元数据统一来自 View::getTagRegistry()：
 * 内置标签在模板引擎注册后，手册自动同步，无需手工维护文档。
 */
class TagGuideController extends Controller
{
    public function __construct() {
        parent::__construct();
        $this->checkAdminLogin();
    }

    /**
     * 标签手册首页：搜索 + 分类展示
     */
    public function index() {
        $keyword = trim(input('keyword', '', 'get'));
        $category = trim(input('category', '', 'get'));
        $model    = trim(input('model', '', 'get'));

        $rawRegistry = View::getTagRegistry();

        // 将关联数组转为索引数组，并注入 'name' 键
        $registry = [];
        foreach ($rawRegistry as $tagName => $tag) {
            $tag['name'] = $tagName;
            $registry[] = $tag;
        }

        // 分类列表（按注册顺序去重）
        $categories = [];
        foreach ($registry as $tag) {
            $c = $tag['category'] ?? '其他';
            if (!isset($categories[$c])) {
                $categories[$c] = $c;
            }
        }

        // model 维度列表（去重）
        $modelList = [];
        foreach ($registry as $tag) {
            $m = $tag['model'] ?? ($tag['category'] ?? '其他');
            if (!isset($modelList[$m])) {
                $modelList[$m] = $m;
            }
        }

        // 搜索过滤
        if ($keyword !== '' || $category !== '' || $model !== '') {
            $registry = array_filter($registry, function ($tag) use ($keyword, $category, $model) {
                $tagCat = $tag['category'] ?? '其他';
                $tagModel = $tag['model'] ?? $tagCat;
                if ($category !== '' && $tagCat !== $category) {
                    return false;
                }
                if ($model !== '' && $tagModel !== $model) {
                    return false;
                }
                if ($keyword === '') {
                    return true;
                }
                $haystack = $tag['name'] . ' ' . $tag['description'] . ' ' . $tagCat;
                // 拼接参数名与示例，便于按参数名搜索
                if (!empty($tag['params'])) {
                    foreach ($tag['params'] as $p) {
                        $haystack .= ' ' . $p['name'];
                    }
                }
                return mb_stripos($haystack, $keyword) !== false;
            });
        }

        // 自定义模型栏目的调用代码：按栏目给出可直接复制的 contentlist 代码
        // （栏目为自定义模型时才有意义；内置模型走 arclist / catlist 等既有标签）
        $columnTags = [];
        try {
            $modelRegistry = ModelRegistry::instance();
            $catList = (new \model\CategoryModel())->findAll('*', 'status = 1', [], 'sort_order ASC, id ASC');
            foreach ($catList as $col) {
                $mName = strtolower(trim((string)($col['model'] ?? '')));
                if ($mName === '') {
                    continue;
                }
                $mDef = $modelRegistry->get($mName);
                if (!is_array($mDef) || !empty($mDef['is_system'])) {
                    continue;
                }
                // 模型已停用：前台 contentlist 输出为空，手册不给出用不了的代码
                if (isset($mDef['status']) && (int)$mDef['status'] !== 1) {
                    continue;
                }
                $mTitle = (isset($mDef['title']) && $mDef['title'] !== '') ? (string)$mDef['title'] : $mName;
                $mFields = (isset($mDef['fields']) && is_array($mDef['fields'])) ? $mDef['fields'] : [];
                $titleField = 'id';
                foreach (['title', 'name', 'subject'] as $cand) {
                    if (array_key_exists($cand, $mFields)) {
                        $titleField = $cand;
                        break;
                    }
                }
                // 该栏目下已归属的内容条数：内容是否归属栏目由内容自身的「栏目」字段决定，
                // 手册里同时给出条数，便于判断「按栏目取」会不会取到内容。
                $contentCount = 0;
                try {
                    $dynModel = \qbcms\Core\DynamicModel::of($mName, $modelRegistry);
                    $cntWhere = 'category_id = ?';
                    if ($dynModel->hasColumn('status')) {
                        $cntWhere .= ' AND status = 1';
                    }
                    $contentCount = (int)$this->db->fetchColumn(
                        'SELECT COUNT(*) FROM ' . $dynModel->fullTable() . ' WHERE ' . $cntWhere,
                        [(int)$col['id']]
                    );
                } catch (\Throwable $e) {
                    $contentCount = 0;
                }

                $body = "\n" . '    <li><a href="[field:url]">[field:' . $titleField . ']</a> <span>[field:time]</span></li>'
                    . "\n" . '{/qbcms:contentlist}';

                $columnTags[] = [
                    'id'            => (int)$col['id'],
                    'name'          => (string)($col['name'] ?? ''),
                    'alias'         => (string)($col['alias'] ?? ''),
                    'model'         => $mName,
                    'model_title'   => $mTitle,
                    'visible'       => ((int)($col['is_visible'] ?? 1)) === 1,
                    'content_count' => $contentCount,
                    // 只输出归属本栏目的内容
                    'code_column'   => '{qbcms:contentlist name="' . $mName . '" cid="' . (int)$col['id'] . '" num="10"}' . $body,
                    // 输出该模型全部已发布内容
                    'code_model'    => '{qbcms:contentlist name="' . $mName . '" num="10"}' . $body,
                ];
            }
        } catch (\Throwable $e) {
            $columnTags = [];
        }

        $this->adminDisplay('tag_guide', [
            'registry'   => $registry,
            'categories' => $categories,
            'modelList'  => $modelList,
            'columnTags' => $columnTags,
            'keyword'    => $keyword,
            'category'   => $category,
            'model'      => $model,
            'admin'      => $this->getAdmin(),
        ]);
    }
}