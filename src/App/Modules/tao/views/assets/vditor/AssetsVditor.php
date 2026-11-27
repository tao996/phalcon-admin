<?php

namespace App\Modules\tao\views\assets\vditor;

/**
 * Vditor（Markdown 编辑器）静态资源与初始化。
 *
 * 资源已 vendor 到 tao/views/assets/vditor/<version>/dist，走 /mstatic 本地路径，
 * 不依赖外网 CDN，离线开发也能用。Vditor 的图标 / 语言包 / Lute / 预览主题 /
 * 表情等按需资源全部从下方的 cdn 根地址加载，所以必须显式配置 cdn。
 *
 * 用法：
 * <pre>
 * 1. 模板里放容器（不要用 textarea）：
 *      <div id="content"></div>
 * 2. 在模板头部（或底部脚本前）调用：
 *      AssetsVditor::render(['value' => $chapter['body_markdown']]);
 * 3. 提交时取内容：
 *      admin.form.submitFirst(
 *        () => admin.iframe.close(true),
 *        (data) => Object.assign(data, {body_markdown: vditor.getValue()})
 *      )
 * </pre>
 */
class AssetsVditor
{
    public static string $version = '3.10.7';

    /**
     * Vditor 的 cdn 选项：包根目录，**不要带 /dist**。
     * Vditor 内部会自行拼接 /dist/js/...、/dist/css/...，多写一层会变成 dist/dist。
     */
    public static function cdn(): string
    {
        return '/mstatic/tao/assets/vditor/' . self::$version;
    }

    /** 页面直接引用主 CSS/JS 时的地址（需要带 /dist） */
    public static function assetBase(): string
    {
        return self::cdn() . '/dist';
    }

    /**
     * @param array<string, mixed> $config Vditor options；不能包含 JS 函数，
     *        需要自定义 click 等回调时请在模板自己的 <script> 里覆盖。
     */
    public static function render(array $config = []): void
    {
        $cdn = self::cdn();
        $assets = self::assetBase();
        echo '<link rel="stylesheet" href="' . $assets . '/index.min.css">';
        echo '<script src="' . $assets . '/index.min.js"></script>';

        $options = array_merge([
            'cdn' => $cdn,
            'lang' => 'zh_CN',
            'mode' => 'wysiwyg',
            'theme' => 'classic',
            'icon' => 'ant',
            'height' => 520,
            'minHeight' => 400,
            'placeholder' => '请输入章节正文（Markdown）；图片可写相对路径 images/xxx',
            // 章节编辑器会被复用；关闭 localStorage 缓存，避免串章内容。
            'cache' => ['enable' => false],
            'preview' => [
                'theme' => [
                    'current' => 'light',
                    'path' => $assets . '/css/content-theme',
                ],
                'hljs' => ['style' => 'github'],
                'markdown' => ['toc' => false],
            ],
            'hint' => [
                'emojiPath' => $assets . '/images/emoji',
            ],
            // 图片由「教材图片」页统一管理，不放置上传按钮；
            // 也不加载 mermaid / 数学公式等重型按需资源。
            'toolbar' => [
                'emoji', 'headings', 'bold', 'italic', 'strike', '|',
                'line', 'quote', 'list', 'ordered-list', 'check',
                'outdent', 'indent', 'code', 'inline-code', '|',
                'undo', 'redo', 'link', 'table', '|',
                'edit-mode', 'both', 'preview', 'fullscreen', 'outline',
            ],
        ], $config);

        echo '<script>var vditor = new Vditor("content", '
            . json_encode(
                $options,
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
            )
            . ');</script>';
    }
}
