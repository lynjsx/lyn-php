# Example: a site with pages

```bash
./bin/lyn serve examples/site     # http://127.0.0.1:8080
./bin/lyn list examples/site      # the URLs
```

- `ui/pages/Layout.lyn` wraps every page. Its theme switch is an island: switch to dark, follow links, and it
  stays dark, because only the page inside `<main>` is swapped. Its cart count reads `context('cart')`, which
  the product pages' "Add to cart" buttons change.
- `ui/pages/Index.lyn` is `/`. Its search box calls `navigate()` from an event handler.
- `ui/pages/Products/Index.lyn` is `/products`; `?sort=price&q=tea` fill its optional parameters.
- `ui/pages/Products/Product.lyn` picks its own URL with `#[Route('/products/{sku}')]`, redirects
  `/products/tea`, and shows the 404 page for unknown products with `Page::notFound()`.
- `ui/pages/NotFound.lyn` renders for URLs no page matches.
- `public/index.php` serves it all in production: point the web server's document root at `public/` and send
  every URL that isn't a file to `index.php`.

While `lyn serve` runs, edit a file in `ui/` and save: the open page updates and keeps its state (the theme,
the quantity, the cart). Break a tag to see the error over the page, then fix it.

Set `"navigation": "ssr"` in `lyn.json` to compare: every link becomes a full page load, and the theme resets.
