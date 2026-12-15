<?php
namespace adminc;

use qbcms\Core\Controller;
use qbcms\Core\View;

/**
 * 轮播图管理控制器
 */
class SliderController extends Controller
{
    public function __construct() {
        parent::__construct();
        $this->checkAdminLogin();
    }

    /**
     * 轮播列表
     */
    public function index() {
        $sliderModel = $this->model('Slider');

        $page = (int)input('page', 1, 'get');
        $keyword = input('keyword', '', 'get');
        if ($page < 1) $page = 1;
        $pageSize = (int)input('pageSize', get_admin_pagesize('slider'), 'get');
        if ($pageSize < 1 || !in_array($pageSize, [10, 20, 50, 100], true)) {
            $pageSize = get_admin_pagesize('slider');
        }

        $result = $sliderModel->getList($page, $pageSize, $keyword);

        $this->adminDisplay('slider_index', [
            'list'       => $result['list'],
            'total'      => $result['total'],
            'totalPages' => $result['totalPages'],
            'page'       => $result['page'],
            'pageSize'   => $result['pageSize'],
            'keyword'    => $keyword,
            'admin'      => $this->getAdmin(),
        ]);
    }

    /**
     * 添加/编辑表单
     */
    public function create() {
        $this->form(0);
    }

    public function edit() {
        $id = (int)input('id', 0, 'get');
        $this->form($id);
    }

    private function form($id) {
        $sliderModel = $this->model('Slider');
        $catModel = $this->model('Category');

$slider = $id > 0 ? $sliderModel->findById($id) : [];

        // 「选择栏目」只列能供轮播取图文的栏目，避免把单页、友情链接、专题聚合等
        // 入口/聚合型栏目混进来（它们本身不承载图文，勾了也取不到内容）。
        // 判定：文章模型（内容在 articles 表）+ 未设置转向 + 未绑定单页 + 前台可见。
        // 说明：自定义模型的栏目内容存独立动态表，暂不被 SliderModel::getArticleItems 支持，
        // 因此同样不列；将来支持后把对应 model 名加入即可。
        $isUsableCategory = function ($cat) {
            if (strtolower(trim((string)($cat['model'] ?? ''))) !== 'article') {
                return false;
            }
            if ((int)($cat['page_id'] ?? 0) > 0) {
                return false;
            }
            if ((string)($cat['link_type'] ?? 'default') !== 'default') {
                return false;
            }
            if (isset($cat['is_visible']) && (int)$cat['is_visible'] !== 1) {
                return false;
            }
            return true;
        };

        $catTree = [];
        $listedIds = [];
        foreach ($catModel->getChildren(0, true) as $cat) {
            if (!$isUsableCategory($cat)) {
                continue;
            }
            $catTree[] = $cat;
            $listedIds[(int)$cat['id']] = true;
            foreach ($catModel->getChildren($cat['id'], true) as $child) {
                if (!$isUsableCategory($child)) {
                    continue;
                }
                $child['name'] = '　└ ' . $child['name'];
                $catTree[] = $child;
                $listedIds[(int)$child['id']] = true;
            }
        }

        // 已保存的勾选里若含本次未列出的栏目（历史上选过、或栏目类型后来改过），
        // 补到列表末尾并标注，避免用户只改其它字段就保存时把这些勾选悄悄清掉。
        $selectedCids = array_map('intval', (array)($slider['config']['cids'] ?? []));
        foreach ($selectedCids as $cid) {
            if ($cid <= 0 || isset($listedIds[$cid])) {
                continue;
            }
            $extra = $catModel->findById($cid);
            if (!$extra) {
                continue;
            }
            $extra['name'] = $extra['name'] . '（该栏目类型暂无图文可取）';
            $catTree[] = $extra;
            $listedIds[$cid] = true;
        }

        // 当前子项（独立轮播）
        $items = [];
        if ($id > 0 && ($slider['type'] ?? 'custom') === 'custom') {
            $items = $sliderModel->getItems($id);
        }

        $this->adminDisplay('slider_form', [
            'slider'     => $slider,
            'items'      => $items,
            'categories' => $catTree,
            'isEdit'     => $id > 0,
            'admin'      => $this->getAdmin(),
        ]);
    }

    /**
     * 保存轮播配置
     */
    public function save() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('Slider'));
        }

        $id = (int)input('id', 0, 'post');
        $data = [
            'name'     => input('name', '', 'post'),
            'type'     => input('type', 'custom', 'post'),
            'width'    => (int)input('width', 0, 'post'),
            'height'   => (int)input('height', 400, 'post'),
            'num'      => (int)input('num', 5, 'post'),
            'status'   => (int)input('status', 1, 'post'),
            'effect'   => input('effect', 'slide', 'post'),
            'autoplay' => (int)input('autoplay', 1, 'post'),
        ];

        // 文章轮播配置
        if ($data['type'] === 'article') {
            $data['cids']   = input('cids', [], 'post');
            $data['filter'] = input('filter', 'all', 'post');
            $data['order']  = input('order', 'time', 'post');
        }

        $sliderModel = $this->model('Slider');
        // v1.11.1 修复：新建时 saveSlider() 返回新插入的自增 id，此前直接丢弃返回值，
        // 使下方 `if ($id > 0)` 恒为假，新建独立轮播上传的图片全部不入库。
        $savedId = (int)$sliderModel->saveSlider($data, $id);
        if ($id > 0) {
            $savedId = $id;
        }

        // 保存独立轮播子项（新建用返回的自增 id，编辑用原 id）
        if ($data['type'] === 'custom' && $savedId > 0) {
            $items = input('items', [], 'post');
            $sliderModel->saveItems($savedId, $items);
        }

        // 清除缓存（同时清除 name 和 id 两种缓存键）
        $this->clearSliderCache($data['name'], $id);

        redirect(admin_url('Slider', 'index', ['saved' => 1]));
    }

    /**
     * 删除轮播
     */
    public function delete() {
        // M1 修复：删除操作强制 POST，防止 CSRF 诱导
        if (PHP_SAPI !== 'cli' && $_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('Slider'));
        }
        $id = (int)input('id', 0, 'post');
        if ($id > 0) {
            $sliderModel = $this->model('Slider');
            $slider = $sliderModel->findById($id);
            if ($slider) {
                $this->clearSliderCache($slider['name']);
                $sliderModel->deleteSlider($id);
            }
        }
        redirect(admin_url('Slider', 'index', ['deleted' => 1]));
    }

    /**
     * AJAX 预览接口
     */
    public function preview() {
        $id = (int)input('id', 0, 'get');
        if ($id <= 0) {
            json_output(['success' => false, 'message' => '参数错误']);
        }

        $sliderModel = $this->model('Slider');
        $slider = $sliderModel->findById($id);
        if (!$slider) {
            json_output(['success' => false, 'message' => '轮播不存在']);
        }

        // 获取渲染数据
        $publicSlider = $sliderModel->getPublicSlider($slider['name']);
        if (!$publicSlider || empty($publicSlider['items'])) {
            json_output(['success' => false, 'message' => '暂无数据']);
        }

        $html = \qbcms\Core\View::renderSlider($publicSlider);

        json_output(['success' => true, 'html' => $html, 'width' => $slider['width'], 'height' => $slider['height']]);
    }

    /**
     * 清除轮播缓存（同时清除 name 和 id 两种缓存键）
     */
    private function clearSliderCache($name, $id = 0) {
        // v1.11.1 修复：缓存写入用的是 md5(SLIDER_CACHE_SCHEMA.'|'.name) 与 id_{id}_{schema}，
        // 此前按 md5(name)/id_{id} 删除，永远删不到真实缓存文件，保存后 1 小时内前台看不到改动。
        $schema = \qbcms\Core\View::SLIDER_CACHE_SCHEMA;
        $files = [
            CACHE_PATH . '/slider/' . md5($schema . '|' . $name) . '.json',
            CACHE_PATH . '/slider/' . md5($name) . '.json',
        ];
        if ($id > 0) {
            $files[] = CACHE_PATH . '/slider/id_' . $id . '_' . $schema . '.json';
            $files[] = CACHE_PATH . '/slider/id_' . $id . '.json';
        }
        foreach ($files as $f) {
            if (file_exists($f)) {
                @unlink($f);
            }
        }
    }
}
