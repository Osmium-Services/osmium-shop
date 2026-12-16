<?php

declare(strict_types=1);

namespace Osmium\Modules\Shop\Models;

/**
 * Server-side clean-up of the shop's description HTML (products, brands, categories), with the same allow-lists as
 * the DOMPurify config of each editor. The browser check is only a courtesy: this runs on save whatever sent the
 * request. Parsed with the HTML5 parser, so it reads the markup the way a visitor's browser will. Pure.
 */
class ShopHtml
{
    /** public/product-edit-editors.js, plus title and itemprop which existing descriptions carry */
    private const PRODUCT_TAGS = [
        'p', 'br', 'b', 'strong', 'i', 'em', 'u', 'span', 'div', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'ul', 'ol', 'li', 'a',
        'table', 'thead', 'tbody', 'tfoot', 'tr', 'th', 'td', 'caption', 'colgroup', 'col', 'hr', 'img', 'code', 'pre',
        'blockquote', 'sup', 'sub',
    ];
    private const PRODUCT_ATTRIBUTES = [
        'href', 'target', 'class', 'style', 'src', 'alt', 'width', 'height', 'colspan', 'rowspan', 'scope', 'title', 'itemprop',
    ];

    /** public/brand-description.js */
    private const BRAND_TAGS = ['p', 'br', 'div', 'b', 'strong', 'i', 'em', 'u', 'a', 'ul', 'ol', 'li'];
    private const BRAND_ATTRIBUTES = ['href', 'target', 'title'];

    /** public/product-categories.js */
    private const CATEGORY_TAGS = [
        'p', 'br', 'b', 'strong', 'i', 'em', 'u', 'ul', 'ol', 'li', 'a', 'span', 'div', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6',
    ];
    private const CATEGORY_ATTRIBUTES = ['href', 'target', 'class', 'style', 'title'];

    private const URL_ATTRIBUTES = ['href', 'src'];
    private const DROPPED_WITH_CONTENT = ['script', 'style', 'iframe', 'object', 'embed', 'template', 'noscript', 'svg', 'math'];

    /** Product description, technical specification and FAQ */
    public static function product(string $html): string
    {
        return self::sanitize(html: $html, tags: self::PRODUCT_TAGS, attributes: self::PRODUCT_ATTRIBUTES, keepDataAttributes: true);
    }

    public static function brand(string $html): string
    {
        return self::sanitize(html: $html, tags: self::BRAND_TAGS, attributes: self::BRAND_ATTRIBUTES, keepDataAttributes: false);
    }

    public static function category(string $html): string
    {
        return self::sanitize(html: $html, tags: self::CATEGORY_TAGS, attributes: self::CATEGORY_ATTRIBUTES, keepDataAttributes: true);
    }

    /**
     * Tags and attributes outside the allow-list are removed; links and images keep only web, mail, phone or relative
     * addresses, and images may also be embedded ones.
     *
     * @param array<int, string> $tags
     * @param array<int, string> $attributes
     */
    private static function sanitize(string $html, array $tags, array $attributes, bool $keepDataAttributes): string
    {
        $isBlank = \trim($html) === '';
        if ($isBlank) return '';

        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><body>' . $html, LIBXML_NOERROR, 'UTF-8');
        $body = $document->body;
        if ($body === null) return '';

        self::cleanChildren(parent: $body, tags: $tags, attributes: $attributes, keepDataAttributes: $keepDataAttributes);

        return \trim($body->innerHTML);
    }

    /**
     * @param array<int, string> $tags
     * @param array<int, string> $attributes
     */
    private static function cleanChildren(\Dom\Element $parent, array $tags, array $attributes, bool $keepDataAttributes): void
    {
        foreach (\iterator_to_array($parent->childNodes) as $child) {
            $isElement = $child instanceof \Dom\Element;
            if (!$isElement) {
                $isText = $child instanceof \Dom\Text;
                if (!$isText) $parent->removeChild($child); // Comments
                continue;
            }

            $tag = \strtolower($child->localName);

            $dropWhole = \in_array($tag, self::DROPPED_WITH_CONTENT, true);
            if ($dropWhole) {
                $parent->removeChild($child);
                continue;
            }

            self::cleanChildren(parent: $child, tags: $tags, attributes: $attributes, keepDataAttributes: $keepDataAttributes);

            $isAllowed = \in_array($tag, $tags, true);
            if (!$isAllowed) {
                self::unwrap($parent, $child); // Keep the text, lose the tag
                continue;
            }

            self::cleanAttributes(element: $child, allowed: $attributes, keepDataAttributes: $keepDataAttributes);
        }
    }

    private static function unwrap(\Dom\Element $parent, \Dom\Element $element): void
    {
        while ($element->firstChild !== null) {
            $parent->insertBefore($element->firstChild, $element);
        }
        $parent->removeChild($element);
    }

    /** @param array<int, string> $allowed */
    private static function cleanAttributes(\Dom\Element $element, array $allowed, bool $keepDataAttributes): void
    {
        foreach (\iterator_to_array($element->attributes) as $attribute) {
            $name = \strtolower($attribute->name);
            $isDataAttribute = \str_starts_with($name, 'data-') || \str_starts_with($name, 'aria-');
            $isAllowed = \in_array($name, $allowed, true) || ($keepDataAttributes && $isDataAttribute);
            $isUrl = \in_array($name, self::URL_ATTRIBUTES, true);
            $isUnsafeUrl = $isUrl && !self::isSafeUrl(url: $attribute->value, isImageSource: $name === 'src' && $element->localName === 'img');

            if (!$isAllowed || $isUnsafeUrl) $element->removeAttribute($attribute->name);
        }
    }

    private static function isSafeUrl(string $url, bool $isImageSource): bool
    {
        $url = \preg_replace('/[\x00-\x20\x7f]+/', '', $url) ?? ''; // Browsers ignore control characters and spaces inside a scheme
        $hasScheme = \preg_match('/^([a-z][a-z0-9+.\-]*):/i', $url, $match) === 1;
        if (!$hasScheme) return true; // Relative address, fragment or query

        $isEmbeddedImage = $isImageSource && \preg_match('#^data:image/(png|jpe?g|gif|webp|avif);#i', $url) === 1;

        return $isEmbeddedImage || \in_array(\strtolower($match[1]), ['http', 'https', 'mailto', 'tel'], true);
    }
}
