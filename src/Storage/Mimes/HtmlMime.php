<?php

namespace ST_system\Storage\Mimes;

use ST_system\Storage\Mimes\Mime;
use ST_system\Storage\Mimes\Traits\Extractable;
use ST_system\Storage\Mimes\Traits\Linkable;

class HtmlMime extends Mime {

    use Extractable;
    use Linkable;

    /** rel у <link>, при которых адрес - ресурс страницы, а не другая страница */
    private const ASSET_RELS = ['stylesheet', 'icon', 'shortcut', 'apple-touch-icon', 'apple-touch-icon-precomposed',
        'mask-icon', 'preload', 'prefetch', 'modulepreload', 'manifest', 'image_src', 'fluid-icon'];

    /** Атрибуты ленивой загрузки (Tilda и типовые скрипты), в которых лежит адрес картинки */
    private const LAZY_ATTRS = ['data-original', 'data-content-cover-bg', 'data-src', 'data-bg', 'data-background',
        'data-lazy-src', 'data-img-zoom-url'];

    /** meta, в content которых адрес картинки или видео страницы */
    private const META_IMAGES = ['og:image', 'og:image:url', 'og:image:secure_url', 'og:video', 'twitter:image',
        'twitter:image:src', 'image', 'thumbnail', 'msapplication-tileimage'];

    public function get($data) {
        return (string)$data;
    }

    /**
     * Адреса, на которые ссылается страница: страницы (a, area, iframe, link rel=canonical/alternate...)
     * и ресурсы (link rel=stylesheet/icon/preload, script, img и srcset, source, video poster,
     * audio, track, embed, object, input type=image, meta og:image и twitter:image, атрибуты
     * ленивой загрузки, url() и @import в style-атрибутах и блоках <style>).
     *
     * С базой $base адреса абсолютные: относительные разрешаются по <base href>, если он есть,
     * иначе по $base, и остаются только http(s). Без базы - значения как в разметке. Ссылки,
     * которые никуда не ведут (якорь, data:, javascript:, mailto:, tel:), пропускаются.
     * Повторы убираются: одна запись на адрес и вид.
     *
     * @return list<array{url: string, raw: string, kind: string, tag: string, attr: string}>
     *         kind - page или asset, tag и attr - где ссылка найдена (у CSS - attr url или import)
     */
    public function links(string $base = ''): array {
        $xpath = $this->getXPath();
        $items = [];

        $baseNode = $base !== '' ? $xpath->query('//base[@href]')->item(0) : null;
        if ($baseNode instanceof \DOMElement && !self::isInertRef($baseNode->getAttribute('href')))
            $base = self::resolveUrl($base, $baseNode->getAttribute('href'));

        $add = function(string $raw, string $kind, string $tag, string $attr) use (&$items, $base): void {
            $items[] = self::linkEntry($raw, $base, $kind, $tag, $attr);
        };

        foreach ($xpath->query('//*[@href or @src or @srcset or @poster or @data or @content or @style]') as $el) {
            /** @var \DOMElement $el */
            $tag = strtolower($el->nodeName);

            switch ($tag) {
                case 'a':
                case 'area':
                    if ($el->hasAttribute('href')) $add($el->getAttribute('href'), 'page', $tag, 'href');
                    break;
                case 'iframe':
                case 'frame':
                    if ($el->hasAttribute('src')) $add($el->getAttribute('src'), 'page', $tag, 'src');
                    break;
                case 'link':
                    if (!$el->hasAttribute('href')) break;
                    $rels = preg_split('/\s+/', strtolower(trim($el->getAttribute('rel')))) ?: [];
                    $add($el->getAttribute('href'), array_intersect($rels, self::ASSET_RELS) ? 'asset' : 'page', $tag, 'href');
                    break;
                case 'meta':
                    $name = strtolower($el->getAttribute('property') ?: ($el->getAttribute('name') ?: $el->getAttribute('itemprop')));
                    if (in_array($name, self::META_IMAGES, true))
                        $add($el->getAttribute('content'), 'asset', $tag, 'content');
                    break;
                case 'object':
                    if ($el->hasAttribute('data')) $add($el->getAttribute('data'), 'asset', $tag, 'data');
                    break;
                case 'input':
                    if (strtolower($el->getAttribute('type')) === 'image' && $el->hasAttribute('src'))
                        $add($el->getAttribute('src'), 'asset', $tag, 'src');
                    break;
                case 'image':
                case 'use':
                    if ($el->hasAttribute('href')) $add($el->getAttribute('href'), 'asset', $tag, 'href');
                    break;
                default:
                    if (in_array($tag, ['script', 'img', 'source', 'video', 'audio', 'track', 'embed'], true) && $el->hasAttribute('src'))
                        $add($el->getAttribute('src'), 'asset', $tag, 'src');
                    if ($tag === 'video' && $el->hasAttribute('poster'))
                        $add($el->getAttribute('poster'), 'asset', $tag, 'poster');
            }

            if ($el->hasAttribute('srcset') && in_array($tag, ['img', 'source'], true))
                foreach (self::srcsetRefs($el->getAttribute('srcset')) as $raw)
                    $add($raw, 'asset', $tag, 'srcset');

            if ($el->hasAttribute('style'))
                foreach (self::cssRefs($el->getAttribute('style')) as $ref)
                    $add($ref['raw'], 'asset', $tag, 'style');
        }

        $lazy = implode(' or ', array_map(function($attr) { return '@'.$attr; }, array_merge(self::LAZY_ATTRS, ['data-srcset'])));
        foreach ($xpath->query("//*[{$lazy}]") as $el) {
            /** @var \DOMElement $el */
            $tag = strtolower($el->nodeName);

            foreach (self::LAZY_ATTRS as $attr)
                if ($el->hasAttribute($attr)) $add($el->getAttribute($attr), 'asset', $tag, $attr);

            if ($el->hasAttribute('data-srcset'))
                foreach (self::srcsetRefs($el->getAttribute('data-srcset')) as $raw)
                    $add($raw, 'asset', $tag, 'data-srcset');
        }

        foreach ($xpath->query('//style') as $el)
            foreach (self::cssRefs($el->textContent) as $ref)
                $add($ref['raw'], 'asset', 'style', $ref['attr']);

        return self::uniqueLinks($items);
    }

    protected function loadDom(string $html): \DOMDocument {
        $dom = new \DOMDocument();

        libxml_use_internal_errors(true);
        $dom->loadHTML(mb_encode_numericentity(
            $html,
            [0x80, 0x10FFFF, 0, 0x1FFFFF],
            'UTF-8'
        ));
        libxml_clear_errors();

        return $dom;
    }

    public function purge(bool $storage = true): void {
        $this->purgeDom();
        parent::purge($storage);
    }
}
