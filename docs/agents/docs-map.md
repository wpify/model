# Docs map — source → documentation pages

When a change under `src/` alters behavior, signatures, properties, attributes, or defaults, update every page mapped to the changed file(s) below, plus `llms.txt` if pages are added/removed/renamed. Keep this map current: new source files and new pages get a row in the same commit that introduces them.

Pages that always apply to broad changes: `docs/guides/troubleshooting.md` (new/changed error messages), `docs/concepts/persistence.md` (any save/delete semantics), `docs/concepts/property-resolution.md` (Model/Repository resolution or coercion logic).

| Source file(s) | Documentation pages |
| --- | --- |
| `src/Model.php` | `docs/reference/model.md`, `docs/concepts/property-resolution.md`, `docs/concepts/architecture.md`, `docs/guides/model-properties.md` |
| `src/Repository.php` | `docs/reference/repository.md`, `docs/concepts/property-resolution.md`, `docs/concepts/persistence.md` |
| `src/Manager.php` | `docs/reference/manager.md`, `docs/getting-started/installation.md`, `docs/concepts/architecture.md` |
| `src/Attributes/Meta.php` | `docs/reference/attributes.md`, `docs/guides/meta-fields.md`, `docs/concepts/persistence.md` |
| `src/Attributes/Column.php` | `docs/reference/attributes.md`, `docs/guides/custom-tables.md`, `docs/reference/custom-table-repository.md` |
| `src/Attributes/*Relation*.php` | `docs/reference/attributes.md`, `docs/guides/relations.md` |
| `src/Attributes/` (any other) | `docs/reference/attributes.md`, `docs/guides/model-properties.md` |
| `src/Interfaces/*`, `src/Exceptions/*` | `docs/reference/model.md`, `docs/reference/repository.md`, `docs/guides/troubleshooting.md` |
| `src/Post.php`, `src/PostRepository.php` | `docs/reference/models/post.md`, `docs/guides/custom-post-types.md`, `docs/guides/querying.md`, `docs/getting-started/quickstart.md` |
| `src/Page.php`, `src/PageRepository.php`, `src/Attachment.php`, `src/AttachmentRepository.php` | `docs/reference/models/post.md` |
| `src/Term.php`, `src/TermRepository.php` | `docs/reference/models/term.md`, `docs/guides/custom-taxonomies.md`, `docs/guides/querying.md` |
| `src/Category.php`, `src/CategoryRepository.php`, `src/PostTag.php`, `src/PostTagRepository.php` | `docs/reference/models/term.md` |
| `src/User.php`, `src/UserRepository.php` | `docs/reference/models/user.md`, `docs/guides/querying.md` |
| `src/Comment.php`, `src/CommentRepository.php` | `docs/reference/models/comment.md` |
| `src/Site.php`, `src/SiteRepository.php` | `docs/reference/models/site.md`, `docs/guides/multisite.md` |
| `src/Menu.php`, `src/MenuRepository.php`, `src/MenuItem.php`, `src/MenuItemRepository.php` | `docs/reference/models/menu.md`, `docs/guides/menus.md` |
| `src/CustomTableRepository.php` | `docs/reference/custom-table-repository.md`, `docs/guides/custom-tables.md`, `docs/reference/transactions.md` |
| `src/Transaction.php` | `docs/reference/transactions.md`, `docs/concepts/persistence.md`, `docs/guides/troubleshooting.md` |
| `src/Product.php`, `src/ProductRepository.php`, `src/ProductCat.php`, `src/ProductCatRepository.php` | `docs/reference/models/product.md`, `docs/guides/woocommerce.md` |
| `src/Order*.php` (all order/order-item classes) | `docs/reference/models/order.md`, `docs/guides/woocommerce.md` |
| `composer.json` (PHP requirement, package name) | `docs/getting-started/installation.md`, `README.md` |
