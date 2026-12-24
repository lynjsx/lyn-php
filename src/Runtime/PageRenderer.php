<?php

declare(strict_types=1);

namespace Lyn\Runtime;

final class PageRenderer
{
    public static function renderDocument(
        RawHtml|string $body,
        string $title = 'Lyn App',
        string $runtimePath = '/lyn.js',
        ?string $compiledBundlePath = null,
        bool $inlineRuntime = false,
        string $headExtra = '',
        string $rpcPath = '/_lyn/rpc',
        array $runtimeParts = [],
    ): string {
        $bodyHtml = $body instanceof RawHtml ? $body->html : $body;
        $chunks = ComponentRegistry::scriptChunks();

        $scripts = '';
        // The core, then its parts ('nav', 'hmr'), served at $runtimePath?part=...
        if ($inlineRuntime) {
            $runtimeCode = BrowserRuntime::source();
            foreach ($runtimeParts as $part) {
                $runtimeCode .= "\n" . BrowserRuntime::source($part);
            }
            $scripts .= "<script data-lyn-runtime>\n{$runtimeCode}\n</script>\n";
        } else {
            $separator = str_contains($runtimePath, '?') ? '&' : '?';
            foreach ([null, ...$runtimeParts] as $part) {
                $src = $part === null ? $runtimePath : $runtimePath . $separator . 'part=' . $part;
                $scripts .= '<script data-lyn-runtime src="' . Html::escape($src) . "\"></script>\n";
            }
        }

        if ($compiledBundlePath !== null) {
            $scripts .= '<script src="' . Html::escape($compiledBundlePath) . "\"></script>\n";
        } else {
            // One script, or while debugging (ComponentRegistry::debug()), one per component
            foreach ($chunks as $chunk) {
                // Never let script text close the <script> element early
                $safeJs = str_ireplace(['</script', '<!--'], ['<\/script', '<\!--'], $chunk);
                $scripts .= "<script data-lyn-components>\n{$safeJs}\n</script>\n";
            }
        }

        $safeTitle = Html::escape($title);
        $rpcMeta = '<meta name="lyn-rpc" content="' . Html::escape($rpcPath) . '">';
        // (a bundle may hold the code of components that this page doesn't show yet)
        if (($compiledBundlePath !== null || ComponentRegistry::asksForPermissions()) && \Lyn\Permissions::isActive()) {
            $permsJson = json_encode(\Lyn\Permissions::effectivePermissions(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '[]';
            $rpcMeta .= "\n    " . '<meta name="lyn-permissions" content="' . Html::escape($permsJson) . '">';
        }

        return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{$safeTitle}</title>
    {$rpcMeta}
    {$headExtra}
</head>
<body>
{$bodyHtml}
{$scripts}</body>
</html>
HTML;
    }
}
