<?php
namespace adminc;

use qbcms\Core\Controller;
use qbcms\Core\View;

/**
 * 标签生成器控制器（L2）
 *
 * 交互流程：
 * 1. 下拉选择标签（GET ?tag=xxx 或默认第一个）
 * 2. AJAX 获取标签元数据 → 前端渲染参数表单
 * 3. 必填项自动填充默认值，非必填留空即表示"不使用"
 * 4. 参数变化 debounce 自动调用 apiPreview 实时预览
 * 5. 同时展示生成的标准代码（可复制）
 */
class TagGeneratorController extends Controller
{
    public function __construct() {
        parent::__construct();
        $this->checkAdminLogin();
    }

    /**
     * 生成器首页：支持 ?tag=xxx 预选中标签，默认第一个
     */
    public function index() {
        $tagNames = $this->generatableTags();
        $registry = View::getTagRegistry();

        $tagName = trim(input('tag', '', 'get'));
        if ($tagName === '' || !isset($registry[$tagName])) {
            $tagName = $tagNames[0] ?? 'arclist';
        }

        $this->adminDisplay('mod_tag_generator', [
            'tagName'       => $tagName,
            'tagNames'      => $tagNames,
            'registry'      => $registry,
            'admin'         => $this->getAdmin(),
        ]);
    }

    /**
     * AJAX：获取单个标签的完整元数据（供前端动态渲染参数表单）
     */
    public function apiTagInfo() {
        $name = trim(input('name', '', 'get'));
        $registry = View::getTagRegistry();
        if (!isset($registry[$name])) {
            $this->json(['error' => '未知标签'], 404);
            return;
        }
        $this->json([
            'name'          => $name,
            'category'      => $registry[$name]['category'] ?? '',
            'description'   => $registry[$name]['description'] ?? '',
            'params'        => $registry[$name]['params'] ?? [],
            'fields'        => $registry[$name]['fields'] ?? [],
            'example'       => $registry[$name]['example'] ?? '',
            'singleLine'    => in_array($name, ['sitevar', 'include'], true),
            'previewable'   => isset($registry[$name]['previewable']) ? (bool)$registry[$name]['previewable'] : true,
            'previewNote'   => $registry[$name]['previewNote'] ?? '',
        ], 200);
    }

    /**
     * AJAX：根据标签名 + 参数数组 → 返回生成的代码 + 预览 HTML
     */
    public function apiGenerate() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->json(['error' => '仅支持 POST'], 405);
            return;
        }

        $tagName = trim(input('tag', '', 'post'));
        $registry = View::getTagRegistry();
        if (!isset($registry[$tagName])) {
            $this->json(['error' => '未知标签'], 404);
            return;
        }

        $params = (array)input('params', [], 'post');
        // 预览条数：优先取用户显式传参，否则自动用 params[num]，最后回退 5
        $previewNum = (int)input('preview_num', 0, 'post');
        if ($previewNum <= 0) {
            $previewNum = isset($params['num']) ? max(1, min(50, (int)$params['num'])) : 5;
        } else {
            $previewNum = max(1, min(50, $previewNum));
        }

        $singleLine = in_array($tagName, ['sitevar', 'include'], true);
        if ($singleLine) {
            $code = $this->buildSingleLineCode($tagName, $params);
        } else {
            $code = $this->buildBlockCode($tagName, $registry[$tagName], $params);
        }

        // 预览：轻量条数替换
        $previewCode = $code;
        if (!$singleLine && strpos($previewCode, 'page="true"') === false) {
            $previewCode = preg_replace('/num="[^"]*"/', 'num="' . $previewNum . '"', $previewCode, 1);
        }

        $html = '';
        $error = '';
        try {
            $html = $this->view->previewTag($previewCode, []);
        } catch (\Throwable $e) {
            $error = $e->getMessage();
        }

        $this->json([
            'code'    => $code,
            'html'    => $html,
            'error'   => $error,
        ], 200);
    }

    /**
     * AJAX：直接按给定标签代码渲染预览
     *
     * 供「标签生成器」与「自定义标签编辑」共用：调用方自行拼好完整标签代码
     * （可含 {qbcms:} / [field:] / {var:} 等），服务端按完整解析流水线渲染后回传 HTML。
     *
     * 请求：POST code=<完整标签代码>
     * 返回：{ html: <渲染结果>, error: <错误信息>, code: <回显代码> }
     */
    public function apiPreview() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->json(['error' => '仅支持 POST'], 405);
            return;
        }

        $code = (string)input('code', '', 'post');
        if (trim($code) === '') {
            $this->json(['html' => '', 'error' => '标签代码为空', 'code' => ''], 200);
            return;
        }

        $html  = '';
        $error = '';
        try {
            // 复用 View 的完整解析流水线（不写模板缓存）
            $html = $this->view->previewTag($code, []);
        } catch (\Throwable $e) {
            $error = $e->getMessage();
        }

        $this->json([
            'html'  => $html,
            'error' => $error,
            'code'  => $code,
        ], 200);
    }

    /**
     * 可生成标签列表（排除纯语法类）
     */
    private function generatableTags() {
        $registry = View::getTagRegistry();
        $exclude = ['custom', 'if', 'foreach', 'var'];
        $names = [];
        foreach ($registry as $name => $meta) {
            if (!in_array($name, $exclude, true)) {
                $names[] = $name;
            }
        }
        return $names;
    }

    /**
     * 构建块级标签代码（只包含有值的参数；留空 = 不使用）
     */
    private function buildBlockCode($tagName, $meta, $params) {
        $attrs = [];
        foreach (($meta['params'] ?? []) as $p) {
            $pname = $p['name'];
            $val = trim((string)($params[$pname] ?? ''));
            // 留空表示不使用该参数（不写入标签属性）
            if ($val === '') {
                continue;
            }
            $attrs[$pname] = $val;
        }

        $attrStr = '';
        foreach ($attrs as $k => $v) {
            $attrStr .= ' ' . $k . '="' . $v . '"';
        }

        // 使用注册示例中的循环体，若无可取前4个字段拼一段
        $loop = $meta['example'] ?? '';
        if ($loop === '') {
            $sampleFields = array_slice($meta['fields'] ?? ['title', 'url'], 0, 4);
            $loop = '';
            foreach ($sampleFields as $f) {
                $loop .= '    <li>[field:' . $f . ']</li>' . "\n";
            }
        } else {
            // 从 example 提取标签体（去掉首尾标签行）
            $loop = preg_replace('/^\{qbcms:[^\}]+\}\s*/', '', $loop);
            $loop = preg_replace('/\s*\{\/qbcms:[^\}]+\}\s*$/', '', $loop);
        }

        return '{qbcms:' . $tagName . $attrStr . '}' . "\n" . $loop . '{/qbcms:' . $tagName . '}';
    }

    /**
     * 构建单行标签代码
     */
    private function buildSingleLineCode($tagName, $params) {
        if ($tagName === 'include') {
            $file = trim((string)($params['file'] ?? ''));
            if ($file === '') {
                $file = 'header.html';
            }
            return '{include:' . $file . '}';
        }

        // sitevar
        $registry = View::getTagRegistry();
        $meta = $registry['sitevar'] ?? [];
        $lines = [];
        foreach (($meta['params'] ?? []) as $p) {
            $pname = $p['name'];
            $val = trim((string)($params[$pname] ?? ''));
            if ($val === '' && !empty($p['default'])) {
                $val = $p['default'];
            }
            if ($val === '') {
                continue;
            }
            $lines[] = '{qbcms:' . $pname . '}';
        }
        if (empty($lines)) {
            $lines = ['{qbcms:site_name}', '{qbcms:site_keywords}', '{qbcms:site_description}'];
        }
        return implode("\n", $lines);
    }
}
