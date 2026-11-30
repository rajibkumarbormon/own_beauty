# Product data for the live shop

Files here are loaded into the shop database when the admin presses **Update website** (or the cron runs `update.php`).

- `products/<id>.json`: one product. New id = new product. Existing id = product is updated.
  Stock and "sold" of an existing product are kept unless the file has `"forceStock": true`.
  A file is applied once; it is applied again only when it changes.
- `delete-products.json`: list of product ids to remove, e.g. `["p123","e456"]`.
- Product photos go in `img/<id>.webp|jpg|png` with a matching entry in `pics.json`.

Fields: n (name), b (brand), c (category), k (skin concern), p (price), o (old price), stock,
d (description), use (how to use), ing (ingredients), tag, group/vtype/vlabel/vcolor (size or colour options).
