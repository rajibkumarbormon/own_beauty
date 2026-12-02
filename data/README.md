# Product data for the live shop

Files here are loaded into the shop database when the admin presses **Update website** (or the cron runs `update.php`).

- `products/<id>.json`: one product. New id = new product. Existing id = product is updated.
  Stock and "sold" of an existing product are kept unless the file has `"forceStock": true`.
  A file is applied once; it is applied again only when it changes.
- `delete-products.json`: list of product ids to remove, e.g. `["p123","e456"]`.
- `pdesc/<key>.json`: long description of a product (`h` = simple HTML, plus full `d`, `use`, `ing`).
  A product points to it with `"dk":"<key>"`. Loaded only on the product page, so the shop stays fast.
- `categories.json`: categories that must exist (`[{"id":"Fragrance"}]`). New ones are added to the menu.
- `catalog.json`: `{"replace":true,"ids":[...]}` removes every product that is not in the list (whole catalogue swap).
- Photos: `img` / `imgs` are blob ids (uploaded in the admin) or `m:<id>` = a photo from the photo packs.
  The packs live in the `photos` branch of this repository (`packs/NN.zip`, listed in `/photo-packs.json`)
  and are installed into `media/` by Update website, or Admin → Import → "Install product photos".
- `seed/wc-convert.py` turns a WooCommerce product export (CSV) into these files.
- Product photos go in `img/<id>.webp|jpg|png` with a matching entry in `pics.json`.

Fields: n (name), b (brand), c (category), k (skin concern), p (price), o (old price), stock,
d (description), use (how to use), ing (ingredients), tag, group/vtype/vlabel/vcolor (size or colour options).
- `seed/seo-products.py` tidies product names and writes slug, seoTitle, seoDesc, short text and expiry for every product.
- `seed/own-details.py` rebuilds the long details in our own order (benefits, who it suits, how to use, ingredients, origin, our promise) without copied prose.
