<?php
namespace adminc;

use qbcms\Core\Controller;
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

        $this->adminDisplay('tag_guide', [
            'registry'   => $registry,
            'categories' => $categories,
            'modelList'  => $modelList,
            'keyword'    => $keyword,
            'category'   => $category,
            'model'      => $model,
            'admin'      => $this->getAdmin(),
        ]);
    }
}