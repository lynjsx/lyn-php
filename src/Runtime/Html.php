<?php

declare(strict_types=1);

namespace Lyn\Runtime;

use Stringable;

final class Html
{
    private const VOID_TAGS = [
        'area' => true,
        'base' => true,
        'br' => true,
        'col' => true,
        'embed' => true,
        'hr' => true,
        'img' => true,
        'input' => true,
        'link' => true,
        'meta' => true,
        'param' => true,
        'source' => true,
        'track' => true,
        'wbr' => true,
    ];

    private const BOOLEAN_ATTRS = [
        'disabled' => true,
        'checked' => true,
        'selected' => true,
        'readonly' => true,
        'required' => true,
        'multiple' => true,
        'hidden' => true,
        'open' => true,
        'autofocus' => true,
        'novalidate' => true,
    ];

    /**
     * Attributes that hold a URL the browser loads or goes to. A javascript: URL there runs as script on the page,
     * so a value in a scheme not in SAFE_SCHEMES becomes about:blank (see safeUrl()).
     */
    private const URL_ATTRS = [
        'href' => true,
        'xlink:href' => true,
        'src' => true,
        'action' => true,
        'formaction' => true,
        'poster' => true,
        'cite' => true,
        'srcset' => true,
        'data' => true,
    ];

    /** Where data:image/ URLs are kept: attributes that load an image, never ones the browser goes to (href). */
    private const IMAGE_ATTRS = ['src' => true, 'poster' => true, 'srcset' => true];

    /** blob: URLs are made by the page's own script; data: is kept for images only (see safeUrl()). */
    private const SAFE_SCHEMES = ['http' => true, 'https' => true, 'mailto' => true, 'tel' => true, 'sms' => true, 'blob' => true];

    /**
     * Attributes whose values are the strings "true" and "false" rather than present or absent: aria-expanded="false"
     * says something, and spellcheck or draggable left out means the browser's default, not false.
     */
    private const STRING_BOOLEANS = ['draggable' => true, 'spellcheck' => true, 'contenteditable' => true];

    public static function escape(mixed $value): string
    {
        if ($value === null || is_bool($value)) {
            return '';
        }

        if ($value instanceof RawHtml) {
            return $value->html;
        }

        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function text(mixed $value): string
    {
        if ($value === null || is_bool($value)) {
            return '';
        }

        if ($value instanceof RawHtml) {
            return $value->html;
        }

        if (is_array($value)) {
            return implode('', array_map(static fn (mixed $item): string => self::text($item), $value));
        }

        if (is_scalar($value) || $value instanceof Stringable) {
            return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }

        return '';
    }

    /**
     * The element $tag (a name as markup writes one: a letter, then letters, digits, _ and -) with $attrs and
     * $children. Compiled markup calls it with the tag names written in its source; a $tag that isn't such a name
     * would write markup of its own into the page, so it throws.
     */
    public static function element(string $tag, array $attrs = [], mixed ...$children): RawHtml
    {
        if (preg_match('/^[A-Za-z][A-Za-z0-9_-]*$/D', $tag) !== 1) {
            throw new \InvalidArgumentException('Not a tag name: ' . json_encode($tag, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
        }
        $lowerTag = strtolower($tag);
        unset($attrs['key']); // key={...} identifies list rows in the browser; it is not an attribute
        // html={...}: trusted HTML as the element's content, not escaped. data-pe-html marks it, so that the browser
        // never takes island markers inside it for its own (sanitized HTML keeps data-* attributes)
        if (array_key_exists('html', $attrs)) {
            $html = $attrs['html'];
            $children = [$html instanceof RawHtml ? $html : new RawHtml($html === null || $html === false ? '' : (string) $html)];
            $marked = [];
            foreach ($attrs as $name => $value) { // where html was, as the browser sets it
                $marked += $name === 'html' ? ['data-pe-html' => true] : [$name => $value];
            }
            $attrs = $marked;
        }
        // value={...} works on <textarea> and <select> as in the browser: the text, or the option to select
        if ($lowerTag === 'textarea' && array_key_exists('value', $attrs)) {
            $children = [$attrs['value'] === null || $attrs['value'] === false ? '' : $attrs['value']];
            unset($attrs['value']);
            if (is_string($children[0]) && preg_match('/^[\r\n]/', $children[0]) === 1) {
                array_unshift($children, "\n"); // browsers leave out the first line break after <textarea>
            }
        }
        if ($lowerTag === 'select' && array_key_exists('value', $attrs)) {
            $selected = $attrs['value'];
            unset($attrs['value']);
            $inner = self::selectOptions(self::renderChildren($children), $selected);
            return new RawHtml('<' . $tag . self::renderAttributes($attrs) . ">{$inner}</{$tag}>");
        }
        $attrString = self::renderAttributes($attrs);

        if (isset(self::VOID_TAGS[$lowerTag])) {
            return new RawHtml("<{$tag}{$attrString}>");
        }

        if ($lowerTag === 'style') {
            $css = implode('', array_map(static function (mixed $c): string {
                if ($c instanceof RawHtml) {
                    return $c->html;
                }
                return is_scalar($c) || $c instanceof Stringable ? (string) $c : '';
            }, $children));
            $css = str_ireplace('</style', '<\/style', $css);
            return new RawHtml("<{$tag}{$attrString}>{$css}</{$tag}>");
        }

        $inner = self::renderChildren($children);
        return new RawHtml("<{$tag}{$attrString}>{$inner}</{$tag}>");
    }

    /** Marks the options whose value is $selected (one of them, for an array) and unmarks the others. */
    private static function selectOptions(string $html, mixed $selected): string
    {
        $wanted = array_map(
            static fn (mixed $v): string => is_bool($v) ? ($v ? '1' : '') : (string) $v,
            is_array($selected) ? array_values($selected) : [$selected ?? ''],
        );
        $found = false;
        return (string) preg_replace_callback('~<option\b([^>]*)>(.*?)(?=</option>|<option\b|</select>|</optgroup>|$)~is', static function (array $m) use ($wanted, &$found, $selected): string {
            $attrs = (string) preg_replace('~\sselected(?:="[^"]*")?(?=[\s>/]|$)~i', '', $m[1]);
            $value = preg_match('~\svalue="([^"]*)"~i', $attrs, $v)
                ? html_entity_decode($v[1], ENT_QUOTES | ENT_HTML5, 'UTF-8')
                : trim(html_entity_decode(strip_tags($m[2]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            if (in_array($value, $wanted, true) && (!$found || is_array($selected))) {
                $found = true;
                $attrs .= ' selected';
            }
            return "<option{$attrs}>{$m[2]}";
        }, $html);
    }

    /** Children joined (code compiled before markup was folded into strings calls it). */
    public static function fragment(mixed ...$children): RawHtml
    {
        return new RawHtml(self::renderChildren($children));
    }

    public static function renderChildren(array $children): string
    {
        $out = '';
        foreach ($children as $child) {
            if ($child === null || is_bool($child)) {
                continue;
            }
            if (is_array($child)) {
                $out .= self::renderChildren($child);
                continue;
            }
            if ($child instanceof RawHtml) {
                $out .= $child->html;
                continue;
            }
            $out .= self::text($child);
        }

        return $out;
    }

    public static function renderAttributes(array $attrs): string
    {
        $out = '';
        foreach ($attrs as $name => $value) {
            $out .= self::attribute((string) $name, $value);
        }
        return $out;
    }

    /**
     * One attribute as it is written in a tag, with the space before it: ` name="value"`, ` name` for true (or a
     * boolean attribute such as disabled that is truthy), nothing for null or false. A style given as an array is
     * joined into declarations; any other array is a space-separated list, as class takes it. aria-* and the
     * attributes in STRING_BOOLEANS write true and false out. A URL attribute keeps only safe URLs (safeUrl()). The
     * compiler writes static markup with this, and calls it for values known only at runtime; the browser's
     * applyAttr() in runtime/lyn.js does the same.
     */
    public static function attribute(string $name, mixed $value): string
    {
        $name = self::normalizeAttrName($name);
        $lower = strtolower($name);
        if (is_bool($value) && (isset(self::STRING_BOOLEANS[$lower]) || str_starts_with($lower, 'aria-'))) {
            return ' ' . $name . '="' . ($value ? 'true' : 'false') . '"';
        }
        if ($value === null || $value === false) {
            return '';
        }
        if (is_array($value)) {
            $value = $name === 'style' ? self::styleDeclarations($value) : self::tokenList($value);
        }
        if ($value === true || (isset(self::BOOLEAN_ATTRS[$lower]) && $value)) {
            return ' ' . $name;
        }
        $value = (string) $value;
        if (isset(self::URL_ATTRS[$lower])) {
            $value = self::safeUrl($value, $lower);
        }
        return ' ' . $name . '="' . htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"';
    }

    /**
     * $url, or about:blank when its scheme could run script on the page (javascript:, vbscript:) or open a page of
     * its own (data:text/html): kept are URLs without a scheme (/path, ?q, #id, //host/path), the schemes in
     * SAFE_SCHEMES, and data:image/ on attributes that load an image (src, poster, srcset; $attribute). Each URL of a
     * srcset is checked. The scheme is read as a browser reads it: after leading spaces and control
     * characters, with tabs and line breaks anywhere taken out ("java\tscript:" is javascript:).
     */
    public static function safeUrl(string $url, ?string $attribute = null): string
    {
        if ($attribute === 'srcset') {
            // Each candidate is "URL [descriptor]"; one unsafe URL blanks the whole list
            foreach (explode(',', $url) as $candidate) {
                $first = preg_split('/[\t\n\f\r ]+/', trim($candidate))[0] ?? '';
                if (self::safeUrl($first, 'src') !== $first) {
                    return 'about:blank';
                }
            }
            return $url;
        }
        $bare = str_replace(["\t", "\n", "\r"], '', ltrim($url, "\x00..\x20"));
        if (!preg_match('/^([a-z][a-z0-9+.\-]*):/i', $bare, $m)) {
            return $url;
        }
        $scheme = strtolower($m[1]);
        $image = $attribute !== null && isset(self::IMAGE_ATTRS[$attribute]);
        return isset(self::SAFE_SCHEMES[$scheme]) || ($scheme === 'data' && $image && stripos($bare, 'data:image/') === 0) ? $url : 'about:blank';
    }

    /**
     * style={['color' => $c]}: each property and value escaped for CSS, so that a ; { or } in a value stays part of
     * it ("red;position:fixed" can't add a declaration). Escapes already in a value (\201C, \;) are kept.
     */
    private static function styleDeclarations(array $map): string
    {
        $chunks = [];
        foreach ($map as $prop => $propVal) {
            if ($propVal !== null && $propVal !== false) {
                $chunks[] = self::cssEscape((string) $prop) . ':' . self::cssEscape((string) $propVal);
            }
        }
        return implode(';', $chunks);
    }

    /** Puts a backslash before ; { } and before a backslash that ends $css (it would escape the ; after it). */
    private static function cssEscape(string $css): string
    {
        return (string) preg_replace_callback('/\\\\[\s\S]?|[;{}]/', static fn (array $m): string => strlen($m[0]) === 2 ? $m[0] : '\\' . $m[0], $css);
    }

    /** class={['a', 'b' => $on]} and any other attribute given an array: the values, and the keys whose value is truthy. */
    private static function tokenList(array $value): string
    {
        $tokens = [];
        foreach ($value as $k => $v) {
            if ($v) {
                $tokens[] = is_int($k) ? (string) $v : (string) $k;
            }
        }
        return implode(' ', $tokens);
    }

    /**
     * A value between tags as HTML: text escaped, markup as it is, lists joined, nothing for null and booleans
     * (as renderChildren() renders each child).
     */
    public static function child(mixed $value): string
    {
        if (is_string($value)) {
            return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }
        if ($value instanceof RawHtml) {
            return $value->html;
        }
        if (is_int($value)) {
            return (string) $value;
        }
        if (is_array($value)) {
            return self::renderChildren($value);
        }
        return $value === null || is_bool($value) ? '' : self::text($value);
    }

    private static function normalizeAttrName(string $name): string
    {
        return match ($name) {
            'className' => 'class',
            'htmlFor' => 'for',
            default => $name,
        };
    }

    public static function isVoidTag(string $tag): bool
    {
        return isset(self::VOID_TAGS[strtolower($tag)]);
    }
}
